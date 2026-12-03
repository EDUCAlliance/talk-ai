<?php

declare(strict_types=1);

namespace OCA\EducAI\Service;

use Closure;
use OCA\EducAI\Exception\AgentRunInterruptedException;
use OCA\EducAI\Exception\ContextLengthExceededException;
use OCA\EducAI\Exception\ProviderAttemptBudgetExceededException;
use OCA\EducAI\ToolProvider\ToolProviderRegistry;
use Psr\Log\LoggerInterface;

/**
 * @psalm-import-type BuiltInToolLoadoutEntry from \OCA\EducAI\TypeDefinitions
 * @psalm-import-type LlmToolCall from \OCA\EducAI\TypeDefinitions
 * @psalm-import-type McpToolLoadoutEntry from \OCA\EducAI\TypeDefinitions
 * @psalm-import-type ToolDefinitionBuildResult from \OCA\EducAI\TypeDefinitions
 * @psalm-import-type ToolMapEntry from \OCA\EducAI\TypeDefinitions
 * @psalm-type PreparedToolCall=array{
 *     toolCall:LlmToolCall,
 *     toolName:?string,
 *     toolContext:?ToolMapEntry,
 *     arguments:?array<string,mixed>,
 *     rejection:?array{code:string,message:string,details:array<string,mixed>}
 * }
 */
class AgentExecutor {
	/** Characters of one tool result the model receives; providers fit their output to it. */
	public const TOOL_OUTPUT_LIMIT = 4000;
	/**
	 * Built-in tools that page through one document. They take `offset` and `limit` and return JSON with
	 * `success`, `action` "read", `content`, `offset`, `total_length`, `returned_length`, `has_more` and
	 * `next_offset`. Their results may be longer than TOOL_OUTPUT_LIMIT, within the read budget of the request.
	 */
	public const PAGED_READ_TOOLS = [
		BuiltInToolProvider::TOOL_WIKI_READ_PAGE,
		BuiltInToolProvider::TOOL_ROOM_READ,
	];
	/**
	 * Characters of paged reads the model receives in one request. The default is what twelve turns of
	 * TOOL_OUTPUT_LIMIT could deliver before, so a whole request does not grow; one read may use a third of it.
	 */
	public const DEFAULT_READ_OUTPUT_BUDGET = 48000;
	public const MIN_READ_OUTPUT_BUDGET = 12000;
	public const MAX_READ_OUTPUT_BUDGET = 480000;
	private const READ_BUDGET_SHARE_PER_CALL = 3;
	/** One read at the default and at the largest budget; paged read tools size their own limits with these. */
	public const DEFAULT_READ_OUTPUT_LIMIT = 16000;
	public const MAX_READ_OUTPUT_LIMIT = 160000;
	/** Below this remainder a read could deliver little more than its own metadata. */
	private const READ_OUTPUT_MINIMUM = 1000;
	private const READ_BUDGET_EXHAUSTED_MESSAGE = 'Not executed: this request has already read as much text as one request allows. '
		. 'Answer the user now with what you have read. If the task is not finished, say what is missing and name the '
		. 'document or page and this offset, so that the user can ask you to continue from there.';
	/**
	 * Appended to the system prompt of the last turn, which is kept for the answer. The wording carries the
	 * turn where `tool_choice` has no effect: without "plain text" a model that has called tools for many
	 * turns calls one again.
	 */
	private const ANSWER_TURN_INSTRUCTIONS = "\n\n## Last Step Of This Request\n"
		. "This request has used all its tool steps. A tool call in this reply would be discarded and the user would get no answer, "
		. "so reply in plain text now with what you have gathered.\n"
		. "If the task is not finished, say clearly what is done and what is still missing. If you were reading a document or a wiki page, "
		. "name it and the `next_offset` to continue from, so that the user can ask you to go on.\n";
	/**
	 * Closes the last tool result the answer turn sees. Models follow the newest tool result more reliably than
	 * the system prompt, and some providers ignore `tool_choice`.
	 */
	private const ANSWER_TURN_NOTICE = "\n\n[Step limit reached. No further tool call is possible in this request: a tool call now would be "
		. "discarded and the user would get no answer. Reply to the user in plain text now.]";
	/** What the model reads for the tool calls of a turn that ran into a limit on tool calls; none of them is executed. */
	private const TOOL_LIMIT_REJECTIONS = [
		'max_tool_calls' => ['tool_call_limit_reached', 'Not executed: this request has used all its tool calls.'],
		'repetition_limit' => ['repeated_tool_call', 'Not executed: this request repeated a tool call without progress.'],
	];
	private const DEFAULT_MAX_TURNS = 12;
	private const HARD_MAX_TURNS = 16;
	private const DEFAULT_MAX_TOOL_CALLS = 24;
	private const HARD_MAX_TOOL_CALLS = 24;
	public const DEFAULT_MAX_WALL_CLOCK_SECONDS = 300;
	/**
	 * Queue processing leases must exceed this hard execution bound so a live
	 * agent run cannot be reclaimed merely because it uses its allowed budget.
	 */
	public const HARD_MAX_WALL_CLOCK_SECONDS = 900;
	private const TRACE_PREFLIGHT_ERROR = 'provider_trace_preflight_failed';

	private LLMClient $llmClient;
	private McpClient $mcpClient;
	private ToolRegistry $toolRegistry;
	private ToolProviderRegistry $toolProviderRegistry;
	private ToolExecutionPolicyService $toolExecutionPolicyService;
	private ToolArgumentNormalizer $toolArgumentNormalizer;
	private ?TraceService $traceService;
	private LoggerInterface $logger;

	/** @var Closure():float */
	private Closure $clock;

	public function __construct(
		LLMClient $llmClient,
		McpClient $mcpClient,
		ToolRegistry $toolRegistry,
		ToolProviderRegistry $toolProviderRegistry,
		LoggerInterface $logger,
		?ToolExecutionPolicyService $toolExecutionPolicyService = null,
		?ToolArgumentNormalizer $toolArgumentNormalizer = null,
		?TraceService $traceService = null,
		?callable $clock = null,
	) {
		$this->llmClient = $llmClient;
		$this->mcpClient = $mcpClient;
		$this->toolRegistry = $toolRegistry;
		$this->toolProviderRegistry = $toolProviderRegistry;
		$this->toolExecutionPolicyService = $toolExecutionPolicyService ?? new ToolExecutionPolicyService();
		$this->toolArgumentNormalizer = $toolArgumentNormalizer ?? new ToolArgumentNormalizer();
		$this->traceService = $traceService;
		$this->logger = $logger;
		$this->clock = $clock !== null
			? Closure::fromCallable($clock)
			: static fn (): float => hrtime(true) / 1_000_000_000;
	}

	/**
	 * @param string $systemPrompt
	 * @param array<int,array<string,mixed>> $messages
	 * @param array<int,McpToolLoadoutEntry> $toolLoadout MCP tools assigned to the bot
	 * @param array<string,mixed> $llmOptions
	 * @return array<string,mixed>
	 */
	public function run(string $systemPrompt, array $messages, array $toolLoadout, array $llmOptions = []): array {
		$botId = isset($llmOptions['bot_id']) && is_int($llmOptions['bot_id']) ? $llmOptions['bot_id'] : null;
		$traceRunId = isset($llmOptions['trace_run_id']) && is_numeric($llmOptions['trace_run_id'])
			? (int)$llmOptions['trace_run_id']
			: null;
		$explicitBuiltInTools = array_key_exists('built_in_tools', $llmOptions) && is_array($llmOptions['built_in_tools'])
			? $llmOptions['built_in_tools']
			: null;
		$onPartialResult = isset($llmOptions['on_partial_result']) && is_callable($llmOptions['on_partial_result'])
			? $llmOptions['on_partial_result']
			: null;
		$onToolProgress = array_key_exists('on_tool_progress', $llmOptions)
			? (is_callable($llmOptions['on_tool_progress']) ? $llmOptions['on_tool_progress'] : null)
			: $onPartialResult;
		$toolChoice = $llmOptions['tool_choice'] ?? null;
		$initialToolChoice = $llmOptions['initial_tool_choice'] ?? null;
		$model = isset($llmOptions['model']) && is_string($llmOptions['model']) ? $llmOptions['model'] : null;
		$maxTurns = $this->resolveBoundedLimit(
			$llmOptions['max_turns'] ?? self::DEFAULT_MAX_TURNS,
			self::DEFAULT_MAX_TURNS,
			self::HARD_MAX_TURNS
		);
		$maxToolCalls = $this->resolveBoundedLimit(
			$llmOptions['max_tool_calls'] ?? self::DEFAULT_MAX_TOOL_CALLS,
			self::DEFAULT_MAX_TOOL_CALLS,
			self::HARD_MAX_TOOL_CALLS
		);
		$maxProviderAttempts = $this->resolveBoundedLimit(
			$llmOptions['max_provider_attempts'] ?? ProviderAttemptBudget::DEFAULT_LIMIT,
			ProviderAttemptBudget::DEFAULT_LIMIT,
			ProviderAttemptBudget::HARD_LIMIT
		);
		$providerAttemptBudget = new ProviderAttemptBudget($maxProviderAttempts);
		$maxWallClockSeconds = $this->resolveBoundedLimit(
			$llmOptions['max_wall_clock_seconds'] ?? self::DEFAULT_MAX_WALL_CLOCK_SECONDS,
			self::DEFAULT_MAX_WALL_CLOCK_SECONDS,
			self::HARD_MAX_WALL_CLOCK_SECONDS
		);
		$abortCallback = isset($llmOptions['abort_callback']) && is_callable($llmOptions['abort_callback'])
			? $llmOptions['abort_callback']
			: null;
		$runControl = new AgentRunControl($maxWallClockSeconds, $abortCallback, $this->clock);
		$readOutputBudget = $this->resolveReadOutputBudget($llmOptions['read_output_budget'] ?? null);
		$reads = [
			'limit' => intdiv($readOutputBudget, self::READ_BUDGET_SHARE_PER_CALL),
			'remaining' => $readOutputBudget,
			'delivered' => [],
		];

		try {
			$runControl->assertCanContinue();
			$toolDefinitions = $this->buildToolDefinitions(
				$toolLoadout,
				$botId,
				$explicitBuiltInTools,
				$runControl
			);
		} catch (AgentRunInterruptedException $e) {
			return $this->buildInterruptedRunResult(
				$e,
				$messages,
				[],
				null,
				AgentTurn::COMPATIBILITY_NATIVE,
				0,
				$providerAttemptBudget,
				[]
			);
		}
		$toolMap = $toolDefinitions['map'];
		$toolsForLlm = $toolDefinitions['definitions'];
		$builtInTools = $toolDefinitions['builtIn'];
		$knownToolNames = array_keys($toolMap);

		$this->logger->info('EducAI: Agent starting', [
			'tools_requested' => count($toolLoadout),
			'tools_loaded' => count($toolsForLlm),
			'built_in_tools' => count($builtInTools),
			'tool_names' => $knownToolNames,
			'trace_run_id' => $traceRunId,
			'max_turns' => $maxTurns,
			'max_tool_calls' => $maxToolCalls,
			'max_provider_attempts' => $maxProviderAttempts,
			'max_wall_clock_seconds' => $maxWallClockSeconds,
			'read_output_budget' => $readOutputBudget,
		]);

		if (count($toolLoadout) > 0 && count($toolsForLlm) === 0) {
			$this->logger->warning('EducAI: No tools could be loaded from MCP endpoints and no built-in tools are available');
		}

		if (count($toolsForLlm) > 0) {
			$systemPrompt .= "\n\n## Tool Calling Instructions\n";
			$systemPrompt .= "Use structured tool calls when a tool is needed. Read each tool result before answering, and do not invent tool output.\n";
		}

		$requestOptions = array_intersect_key($llmOptions, array_flip([
			'temperature',
			'max_tokens',
			'presence_penalty',
			'frequency_penalty',
			'top_p',
			'stream_options',
			'legacy_tool_call_compatibility',
		]));
		$requestOptions['tools'] = $toolsForLlm;
		$requestOptions['temperature'] = $this->resolveTemperatureOption(
			$requestOptions['temperature'] ?? SettingsService::DEFAULT_TEMPERATURE
		);
		$requestOptions['provider_attempt_budget'] = $providerAttemptBudget;
		$requestOptions['agent_run_control'] = $runControl;
		if ($traceRunId !== null) {
			$requestOptions['trace_run_id'] = $traceRunId;
		}

		$toolInvocations = [];
		$logicalTurns = 0;
		$toolCallCount = 0;
		$recentToolCalls = [];
		$recentToolBatches = [];
		$finishReason = null;
		$compatibilitySource = AgentTurn::COMPATIBILITY_NATIVE;
		$rateLimitHeaders = [];
		$toolLimitReached = null;

		while (true) {
			try {
				$runControl->assertCanContinue();
			} catch (AgentRunInterruptedException $e) {
				return $this->buildInterruptedRunResult(
					$e,
					$messages,
					$toolInvocations,
					$finishReason,
					$compatibilitySource,
					$logicalTurns,
					$providerAttemptBudget,
					$rateLimitHeaders
				);
			}

			if ($logicalTurns >= $maxTurns) {
				return $this->buildRunResult(
					'budget_exhausted',
					'max_turns',
					'',
					$messages,
					$toolInvocations,
					$finishReason,
					$compatibilitySource,
					$logicalTurns,
					$providerAttemptBudget,
					$rateLimitHeaders
				);
			}

			if ($providerAttemptBudget->getRemaining() <= 0) {
				return $this->buildRunResult(
					'budget_exhausted',
					'provider_attempts',
					'',
					$messages,
					$toolInvocations,
					$finishReason,
					$compatibilitySource,
					$logicalTurns,
					$providerAttemptBudget,
					$rateLimitHeaders
				);
			}

			$turnNumber = $logicalTurns + 1;
			// The last turn is kept for the answer: a tool call there could never be followed by one. A limit
			// on tool calls ends the tool use earlier, and the turn after it is the answer turn.
			$answerTurn = $toolsForLlm !== [] && $maxTurns > 1 && ($turnNumber === $maxTurns || $toolLimitReached !== null);
			$answerTurnReason = $toolLimitReached ?? 'max_turns';
			$turnSystemPrompt = $answerTurn ? $systemPrompt . self::ANSWER_TURN_INSTRUCTIONS : $systemPrompt;
			$turnMessages = $answerTurn ? $this->withAnswerTurnNotice($messages) : $messages;
			$turnOptions = $requestOptions;
			if ($answerTurn) {
				$turnOptions['tool_choice'] = 'none';
			} else {
				$turnOptions['tool_choice'] = $logicalTurns === 0 && $initialToolChoice !== null
					? $initialToolChoice
					: $toolChoice;
			}

			$streamedAssistantDeltaEmitted = false;
			$turn = null;
			while ($turn === null) {
				try {
					$this->recordLlmRequestTrace(
						$traceRunId,
						'agent_loop',
						$turnSystemPrompt,
						$turnMessages,
						$model,
						$turnOptions,
						$onPartialResult !== null,
						['turn' => $turnNumber] + ($answerTurn ? ['answer_turn' => true] : [])
					);

					if ($onPartialResult !== null) {
						$turn = $this->llmClient->streamAgentTurn(
							$turnSystemPrompt,
							$turnMessages,
							$knownToolNames,
							static function (array $delta) use ($onPartialResult, &$streamedAssistantDeltaEmitted): void {
								if (isset($delta['content']) && is_string($delta['content']) && $delta['content'] !== '') {
									$streamedAssistantDeltaEmitted = true;
									$onPartialResult($delta['content']);
								}
							},
							$model,
							$turnOptions
						);
					} else {
						$turn = $this->llmClient->sendAgentTurn(
							$turnSystemPrompt,
							$turnMessages,
							$knownToolNames,
							$model,
							$turnOptions
						);
					}
				} catch (AgentRunInterruptedException $e) {
					return $this->buildInterruptedRunResult(
						$e,
						$messages,
						$toolInvocations,
						$finishReason,
						$compatibilitySource,
						$logicalTurns,
						$providerAttemptBudget,
						$rateLimitHeaders
					);
				} catch (ProviderAttemptBudgetExceededException $e) {
					return $this->buildRunResult(
						'budget_exhausted',
						'provider_attempts',
						'',
						$messages,
						$toolInvocations,
						$finishReason,
						$compatibilitySource,
						$logicalTurns,
						$providerAttemptBudget,
						$rateLimitHeaders
					);
				} catch (\Throwable $e) {
					if ($answerTurn && $turnOptions['tool_choice'] === 'none' && !$streamedAssistantDeltaEmitted
						&& $providerAttemptBudget->getRemaining() > 0 && $this->isRejectedProviderRequest($e)) {
						// `tool_choice: none` only backs up the instructions of the answer turn. A provider that
						// does not accept the request gets the same turn again without it.
						$this->logger->warning('EducAI: Provider rejected the answer turn, sending it again without tool_choice', [
							'exception' => $e,
							'trace_run_id' => $traceRunId,
						]);
						$turnOptions['tool_choice'] = null;
						continue;
					}

					$contextOverflow = $e instanceof ContextLengthExceededException;
					$this->logger->error('EducAI: Agent provider turn failed', ['exception' => $e]);
					$this->traceService?->recordEvent($traceRunId, 'error', [
						'status' => 'error',
						'payload' => ['stage' => 'agent_loop', 'turn' => $turnNumber],
						'error_message' => $contextOverflow ? ContextLengthExceededException::MESSAGE : 'Provider request failed',
					]);

					return $this->buildRunResult(
						'error',
						$contextOverflow ? ContextLengthExceededException::REASON : 'provider_error',
						'',
						$messages,
						$toolInvocations,
						$finishReason,
						$compatibilitySource,
						$logicalTurns,
						$providerAttemptBudget,
						$rateLimitHeaders
					);
				}
			}

			$logicalTurns++;
			$finishReason = $turn->getStopReason();
			$compatibilitySource = $turn->getCompatibilitySource();
			$rateLimitHeaders = $turn->getRateLimitHeaders();
			$text = $turn->getText();
			$toolCalls = $turn->getToolCalls();

			$this->recordAgentTurnTrace($traceRunId, $turn, $logicalTurns);

			$assistantMessage = [
				'role' => 'assistant',
				'content' => $text,
			];
			if ($toolCalls !== []) {
				$assistantMessage['tool_calls'] = array_map(
					$this->toolCallForHistory(...),
					$toolCalls
				);
				if ($text === '') {
					$assistantMessage['content'] = null;
				}
			}
			$messages[] = $assistantMessage;

			if ($finishReason === 'content_filter') {
				return $this->buildRunResult(
					'error',
					'content_filter',
					'',
					$messages,
					$toolInvocations,
					$finishReason,
					$compatibilitySource,
					$logicalTurns,
					$providerAttemptBudget,
					$rateLimitHeaders
				);
			}

			if ($finishReason === 'length') {
				// Never repair or replay a truncated tool batch. A valid-looking
				// argument object does not prove that the provider finished it.
				foreach ($toolCalls as $toolCall) {
					$rejection = $this->rejectToolCall(
						$toolCall,
						'incomplete_tool_call',
						'The tool call was truncated by the provider and was not executed.',
						$traceRunId
					);
					$messages[] = $rejection['message'];
					$toolInvocations[] = $rejection['invocation'];
				}
				return $this->buildRunResult(
					'incomplete',
					'length',
					$toolCalls === [] ? $text : '',
					$messages,
					$toolInvocations,
					$finishReason,
					$compatibilitySource,
					$logicalTurns,
					$providerAttemptBudget,
					$rateLimitHeaders
				);
			}

			if ($toolCalls === []) {
				if ($turn->isEmpty()) {
					return $this->buildRunResult(
						$answerTurn ? 'budget_exhausted' : 'error',
						$answerTurn ? $answerTurnReason : 'empty_response',
						'',
						$messages,
						$toolInvocations,
						$finishReason,
						$compatibilitySource,
						$logicalTurns,
						$providerAttemptBudget,
						$rateLimitHeaders
					);
				}

				if ($onPartialResult !== null && !$streamedAssistantDeltaEmitted) {
					$onPartialResult($text);
				}

				// An answer on the answer turn was written without the tools the model might still have wanted.
				return $this->buildRunResult(
					$answerTurn ? 'incomplete' : 'completed',
					$answerTurn ? $answerTurnReason : 'final_response',
					$text,
					$messages,
					$toolInvocations,
					$finishReason,
					$compatibilitySource,
					$logicalTurns,
					$providerAttemptBudget,
					$rateLimitHeaders
				);
			}

			if ($answerTurn) {
				// The model called a tool all the same. Nothing is executed on the answer turn.
				return $this->buildRunResult(
					'budget_exhausted',
					$answerTurnReason,
					'',
					$messages,
					$toolInvocations,
					$finishReason,
					$compatibilitySource,
					$logicalTurns,
					$providerAttemptBudget,
					$rateLimitHeaders
				);
			}

			$batchSize = count($toolCalls);
			$preparedToolCalls = array_map(
				fn (array $toolCall): array => $this->prepareToolCall($toolCall, $toolMap),
				$toolCalls
			);
			$prospectiveToolBatches = $recentToolBatches;
			$prospectiveToolCalls = $recentToolCalls;
			$limitReached = null;
			if ($toolCallCount + $batchSize > $maxToolCalls) {
				$limitReached = 'max_tool_calls';
			} else {
				$toolCallCount += $batchSize;
				$repetitionLimitReached = false;
				$batchSignature = $this->buildToolCallBatchSignature($preparedToolCalls);
				if ($batchSignature !== '') {
					$prospectiveToolBatches[] = $batchSignature;
					$batchThreshold = $this->toolExecutionPolicyService->loopThresholdForToolCalls($toolCalls, $toolMap);
					$repetitionLimitReached = $this->countTrailingMatchingToolSignatures($prospectiveToolBatches) >= $batchThreshold;
				}

				foreach ($preparedToolCalls as $preparedToolCall) {
					$callSignature = $this->buildToolCallBatchSignature([$preparedToolCall]);
					if ($callSignature === '') {
						continue;
					}
					$prospectiveToolCalls[] = $callSignature;
					$callThreshold = $this->toolExecutionPolicyService->loopThresholdForToolCalls(
						[$preparedToolCall['toolCall']],
						$toolMap
					);
					if ($this->countTrailingMatchingToolSignatures($prospectiveToolCalls) >= $callThreshold) {
						$repetitionLimitReached = true;
						break;
					}
				}
				if ($repetitionLimitReached) {
					$limitReached = 'repetition_limit';
				}
			}

			if ($limitReached !== null) {
				if ($toolsForLlm === [] || $logicalTurns >= $maxTurns) {
					// No turn is left for an answer, or there is no tool the model could be asked to leave alone.
					return $this->buildRunResult(
						'budget_exhausted',
						$limitReached,
						'',
						$messages,
						$toolInvocations,
						$finishReason,
						$compatibilitySource,
						$logicalTurns,
						$providerAttemptBudget,
						$rateLimitHeaders
					);
				}

				// None of these calls is executed. The model learns that, and the next turn is its answer.
				[$rejectionCode, $rejectionMessage] = self::TOOL_LIMIT_REJECTIONS[$limitReached];
				foreach ($toolCalls as $toolCall) {
					$rejection = $this->rejectToolCall($toolCall, $rejectionCode, $rejectionMessage, $traceRunId);
					$messages[] = $rejection['message'];
					$toolInvocations[] = $rejection['invocation'];
				}
				$toolLimitReached = $limitReached;
				continue;
			}
			$recentToolBatches = $prospectiveToolBatches;
			$recentToolCalls = $prospectiveToolCalls;

			if ($onToolProgress !== null) {
				$toolNames = [];
				foreach ($preparedToolCalls as $preparedToolCall) {
					if ($preparedToolCall['rejection'] !== null) {
						continue;
					}
					$displayName = $this->toolProgressName($preparedToolCall['toolName'], $builtInTools);
					if ($displayName !== null) {
						$toolNames[] = $displayName;
					}
				}
				if ($toolNames !== []) {
					$onToolProgress('🔧 _Using tool' . (count($toolNames) === 1 ? '' : 's') . ': ' . implode(', ', $toolNames) . '..._');
				}
			}

			foreach ($preparedToolCalls as $preparedToolCall) {
				try {
					$runControl->assertCanContinue();
					$execution = $this->executePreparedToolCall(
						$preparedToolCall,
						$builtInTools,
						$traceRunId,
						$runControl,
						$reads
					);
				} catch (AgentRunInterruptedException $e) {
					return $this->buildInterruptedRunResult(
						$e,
						$messages,
						$toolInvocations,
						$finishReason,
						$compatibilitySource,
						$logicalTurns,
						$providerAttemptBudget,
						$rateLimitHeaders
					);
				}

				$messages[] = $execution['message'];
				$toolInvocations[] = $execution['invocation'];
			}
		}
	}

	private function resolveBoundedLimit(mixed $value, int $default, int $hardLimit): int {
		if (!is_numeric($value)) {
			return $default;
		}

		return max(1, min($hardLimit, (int)$value));
	}

	/**
	 * The conversation as the answer turn sees it. Only the request carries the notice: the messages of the
	 * run keep the tool result as the tool returned it.
	 *
	 * @param array<int,array<string,mixed>> $messages
	 * @return array<int,array<string,mixed>>
	 */
	private function withAnswerTurnNotice(array $messages): array {
		$last = array_key_last($messages);
		if ($last !== null && ($messages[$last]['role'] ?? null) === 'tool' && is_string($messages[$last]['content'] ?? null)) {
			$messages[$last]['content'] .= self::ANSWER_TURN_NOTICE;
		}

		return $messages;
	}

	/**
	 * A passage the model has already received in this request is not sent a second time: it gets the offset to
	 * go on from. Models that ask for the same page several times in one turn would use up the read budget.
	 * A document whose length has changed since is read as a new one.
	 *
	 * @param array<string,array{total:int,ranges:array<int,array{0:int,1:int}>}> $delivered Character ranges per
	 *        document that were sent in this request, merged and sorted
	 */
	private function withoutRepeatedRead(string $toolName, string $output, array &$delivered): string {
		$page = json_decode($output, true);
		if (!is_array($page) || ($page['success'] ?? null) !== true || ($page['action'] ?? null) !== 'read'
			|| !is_string($page['content'] ?? null) || !is_int($page['offset'] ?? null) || !is_int($page['total_length'] ?? null)) {
			return $output;
		}
		$document = $page['document_id'] ?? $page['resolved_path'] ?? $page['path'] ?? null;
		if (!is_int($document) && !is_string($document)) {
			return $output;
		}

		$key = $toolName . ':' . $document;
		$total = $page['total_length'];
		$ranges = ($delivered[$key]['total'] ?? null) === $total ? $delivered[$key]['ranges'] : [];
		$start = $page['offset'];
		$end = $start + mb_strlen($page['content'], 'UTF-8');
		foreach ($ranges as [$from, $to]) {
			if ($start < $from || $start >= $to) {
				continue;
			}
			$hasMore = $to < $total;
			$page['content'] = '';
			$page['returned_length'] = 0;
			$page['has_more'] = $hasMore;
			$page['next_offset'] = $hasMore ? $to : null;
			$page['already_returned'] = 'Characters ' . $from . ' to ' . $to . ' of this text were returned earlier in this request and are not repeated. '
				. ($hasMore ? 'Continue with offset=' . $to . '.' : 'There is no more text after them.');

			return json_encode($page, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		}
		if ($end === $start) {
			return $output;
		}

		$ranges[] = [$start, $end];
		usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
		$merged = [];
		foreach ($ranges as [$from, $to]) {
			$last = count($merged) - 1;
			if ($last >= 0 && $from <= $merged[$last][1]) {
				$merged[$last][1] = max($merged[$last][1], $to);
			} else {
				$merged[] = [$from, $to];
			}
		}
		$delivered[$key] = ['total' => $total, 'ranges' => $merged];

		return $output;
	}

	/**
	 * Whether the provider refused the request itself (HTTP 400, 422 or 501), as it does for a parameter it
	 * does not support. Outages, timeouts and a context that is too long are not such a refusal.
	 */
	private function isRejectedProviderRequest(\Throwable $exception): bool {
		for ($candidate = $exception; $candidate !== null; $candidate = $candidate->getPrevious()) {
			if ($candidate instanceof ContextLengthExceededException) {
				return false;
			}
			if (in_array($candidate->getCode(), [400, 422, 501], true)) {
				return true;
			}
		}

		return false;
	}

	private function resolveReadOutputBudget(mixed $value): int {
		if (!is_numeric($value)) {
			return self::DEFAULT_READ_OUTPUT_BUDGET;
		}

		return max(self::MIN_READ_OUTPUT_BUDGET, min(self::MAX_READ_OUTPUT_BUDGET, (int)$value));
	}

	/**
	 * @param array<string,mixed> $toolCall
	 * @return array<string,mixed>
	 */
	private function toolCallForHistory(array $toolCall): array {
		unset($toolCall['argument_error']);
		return $toolCall;
	}

	/**
	 * @param array<int,array<string,mixed>> $messages
	 * @param array<int,array<string,mixed>> $toolInvocations
	 * @param array<string,string> $rateLimitHeaders
	 * @return array<string,mixed>
	 */
	private function buildRunResult(
		string $status,
		string $terminalReason,
		string $content,
		array $messages,
		array $toolInvocations,
		?string $finishReason,
		string $compatibilitySource,
		int $logicalTurns,
		ProviderAttemptBudget $providerAttemptBudget,
		array $rateLimitHeaders,
	): array {
		return [
			'status' => $status,
			'terminalReason' => $terminalReason,
			'content' => $content,
			'messages' => $messages,
			'toolInvocations' => $toolInvocations,
			'finishReason' => $finishReason,
			'compatibilitySource' => $compatibilitySource,
			'logicalTurns' => $logicalTurns,
			'providerAttempts' => $providerAttemptBudget->getConsumed(),
			'rateLimitHeaders' => $rateLimitHeaders,
		];
	}

	/**
	 * @param array<int,array<string,mixed>> $messages
	 * @param array<int,array<string,mixed>> $toolInvocations
	 * @param array<string,int|string> $rateLimitHeaders
	 * @return array<string,mixed>
	 */
	private function buildInterruptedRunResult(
		AgentRunInterruptedException $exception,
		array $messages,
		array $toolInvocations,
		?string $finishReason,
		string $compatibilitySource,
		int $logicalTurns,
		ProviderAttemptBudget $providerAttemptBudget,
		array $rateLimitHeaders,
	): array {
		return $this->buildRunResult(
			$exception->getReason() === AgentRunInterruptedException::REASON_WALL_CLOCK ? 'budget_exhausted' : 'error',
			$exception->getReason(),
			'',
			$messages,
			$toolInvocations,
			$finishReason,
			$compatibilitySource,
			$logicalTurns,
			$providerAttemptBudget,
			$rateLimitHeaders
		);
	}

	private function recordAgentTurnTrace(?int $traceRunId, AgentTurn $turn, int $logicalTurn): void {
		$this->traceService?->recordEvent($traceRunId, 'llm_response', [
			'status' => 'ok',
			'payload' => [
				'stage' => 'agent_loop',
				'logical_turn' => $logicalTurn,
				'model' => $turn->getModel(),
				'model_reference' => $turn->getModelReference(),
				'model_endpoint' => $turn->getModelEndpoint(),
				'usage' => $turn->getUsage(),
				'finish_reason' => $turn->getStopReason(),
				'content_length' => strlen($turn->getText()),
				'tool_calls' => count($turn->getToolCalls()),
				'compatibility_source' => $turn->getCompatibilitySource(),
			],
		]);
	}

	/**
	 * @param array<string,mixed> $toolCall
	 * @param array<string,ToolMapEntry> $toolMap
	 * @return PreparedToolCall
	 */
	private function prepareToolCall(array $toolCall, array $toolMap): array {
		$toolName = $toolCall['function']['name'] ?? null;
		if (!is_string($toolName) || trim($toolName) === '') {
			return [
				'toolCall' => $toolCall,
				'toolName' => null,
				'toolContext' => null,
				'arguments' => null,
				'rejection' => [
					'code' => 'malformed_tool_call',
					'message' => 'The tool call did not contain a valid tool name.',
					'details' => [],
				],
			];
		}
		$toolName = trim($toolName);

		$toolContext = $toolMap[$toolName] ?? null;
		if ($toolContext === null) {
			return [
				'toolCall' => $toolCall,
				'toolName' => $toolName,
				'toolContext' => null,
				'arguments' => null,
				'rejection' => [
					'code' => 'unknown_tool',
					'message' => 'The requested tool is not available for this run.',
					'details' => [],
				],
			];
		}

		$decodedArguments = $this->decodeToolCallArguments($toolCall);
		if ($decodedArguments['error'] !== null) {
			return [
				'toolCall' => $toolCall,
				'toolName' => $toolName,
				'toolContext' => $toolContext,
				'arguments' => null,
				'rejection' => [
					'code' => 'invalid_tool_arguments_json',
					'message' => $decodedArguments['error'],
					'details' => [],
				],
			];
		}

		$arguments = $this->toolArgumentNormalizer->filterToSchema($decodedArguments['arguments'], $toolContext);
		$arguments = $this->toolArgumentNormalizer->coerceToSchema($arguments, $toolContext);
		$missingArguments = $this->toolArgumentNormalizer->missingRequiredArguments($arguments, $toolContext);
		if ($missingArguments !== []) {
			return [
				'toolCall' => $toolCall,
				'toolName' => $toolName,
				'toolContext' => $toolContext,
				'arguments' => $arguments,
				'rejection' => [
					'code' => 'missing_required_arguments',
					'message' => 'The tool call is missing required arguments: ' . implode(', ', $missingArguments) . '.',
					'details' => ['missing' => array_values($missingArguments)],
				],
			];
		}

		return [
			'toolCall' => $toolCall,
			'toolName' => $toolName,
			'toolContext' => $toolContext,
			'arguments' => $arguments,
			'rejection' => null,
		];
	}

	/**
	 * Talk shows the provider's label where there is one (an OpenAPI tool is
	 * called api_<connection>_<operation>). The line is rendered as Markdown,
	 * so the label keeps only words and plain punctuation (no dots or slashes,
	 * which Talk would turn into links): an admin-written label cannot add a
	 * mention, a link or formatting.
	 *
	 * @param array<string,mixed> $builtInTools
	 */
	private function toolProgressName(?string $toolName, array $builtInTools): ?string {
		$label = $toolName !== null ? ($builtInTools[$toolName]['label'] ?? null) : null;
		if (is_string($label)) {
			$label = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[^\p{L}\p{N}\s:,()&+\'-]/u', '', $label)));
			if ($label !== '') {
				return mb_substr($label, 0, 80);
			}
		}
		return $this->safeToolProgressName($toolName);
	}

	private function safeToolProgressName(?string $toolName): ?string {
		if ($toolName === null || strlen($toolName) > 64) {
			return null;
		}

		return preg_match('/\A[A-Za-z0-9](?:[A-Za-z0-9_-]{0,62}[A-Za-z0-9])?\z/D', $toolName) === 1
			? $toolName
			: null;
	}

	/**
	 * @param PreparedToolCall $preparedToolCall
	 * @param array<string,mixed> $builtInTools
	 * @return array{message:array<string,mixed>,invocation:array<string,mixed>}
	 */
	private function executePreparedToolCall(
		array $preparedToolCall,
		array $builtInTools,
		?int $traceRunId,
		AgentRunControl $runControl,
		array &$reads,
	): array {
		$toolCall = $preparedToolCall['toolCall'];
		$callId = is_string($toolCall['id'] ?? null) ? $toolCall['id'] : '';
		$rejection = $preparedToolCall['rejection'];
		if ($rejection !== null) {
			return $this->rejectToolCall(
				$toolCall,
				$rejection['code'],
				$rejection['message'],
				$traceRunId,
				$rejection['details']
			);
		}

		$toolName = $preparedToolCall['toolName'];
		$toolContext = $preparedToolCall['toolContext'];
		$arguments = $preparedToolCall['arguments'];
		if ($toolName === null || $toolContext === null || $arguments === null) {
			return $this->rejectToolCall(
				$toolCall,
				'malformed_tool_call',
				'The tool call could not be prepared for execution.',
				$traceRunId
			);
		}

		$isBuiltIn = isset($builtInTools[$toolName]);
		$invokeName = is_string($toolContext['invokeName'] ?? null) ? $toolContext['invokeName'] : $toolName;
		$readAllowance = null;
		if ($isBuiltIn && in_array($toolName, self::PAGED_READ_TOOLS, true)) {
			$readAllowance = min($reads['limit'], $reads['remaining']);
			if ($readAllowance < self::READ_OUTPUT_MINIMUM) {
				return $this->rejectToolCall(
					$toolCall,
					'read_budget_exhausted',
					self::READ_BUDGET_EXHAUSTED_MESSAGE,
					$traceRunId,
					['offset' => is_numeric($arguments['offset'] ?? null) ? max(0, (int)$arguments['offset']) : 0]
				);
			}
			// Content never needs more characters than its serialized form, so the allowance bounds the read.
			$requestedLimit = is_numeric($arguments['limit'] ?? null) ? (int)$arguments['limit'] : 0;
			$arguments['limit'] = $requestedLimit > 0 ? min($requestedLimit, $readAllowance) : $readAllowance;
		}
		if ((($toolContext['policy'] ?? [])['read_only'] ?? false) !== true) {
			// This call may change what was read before: a read after it gets the passage again.
			$reads['delivered'] = [];
		}
		$this->traceService?->recordToolCall($traceRunId, $toolName, $arguments, $callId);
		$start = microtime(true);
		$status = 'ok';

		try {
			if ($isBuiltIn) {
				$builtInConfig = is_array($toolContext['config'] ?? null) ? $toolContext['config'] : [];
				$result = $builtInConfig === []
					? $this->toolProviderRegistry->executeTool($toolName, $arguments)
					: $this->toolProviderRegistry->executeTool($toolName, $arguments, $builtInConfig);
			} else {
				$result = $this->mcpClient->callTool(
					$toolContext['tool'],
					$invokeName,
					$arguments,
					$toolContext['config'],
					$runControl
				);
			}

			if (($result['isError'] ?? false) === true) {
				$status = 'error';
				// Built-in tools may report a safe, actionable error; MCP errors stay generic.
				$builtInError = $isBuiltIn ? $this->safeBuiltInToolError($result) : null;
				$output = $builtInError !== null
					? $this->encodeToolError($builtInError['code'], $builtInError['message'], $toolName, $builtInError['details'])
					: $this->encodeToolError(
						'tool_execution_failed',
						'The tool reported an execution error.',
						$toolName
					);
			} else {
				$output = $this->sanitizeOutput($result, $readAllowance, $isBuiltIn && $toolName === BuiltInToolProvider::TOOL_WIKI_SEARCH);
				if ($readAllowance !== null) {
					$output = $this->withoutRepeatedRead($toolName, $output, $reads['delivered']);
					$reads['remaining'] = max(0, $reads['remaining'] - mb_strlen($output, 'UTF-8'));
				}
			}
		} catch (AgentRunInterruptedException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->error('EducAI: Tool execution failed', [
				'tool' => $toolName,
				'exception' => $e,
				'trace_run_id' => $traceRunId,
			]);
			$status = 'error';
			$output = $this->encodeToolError(
				'tool_execution_failed',
				'The tool could not be executed.',
				$toolName
			);
		}

		$durationMs = (int)round((microtime(true) - $start) * 1000);
		$this->traceService?->recordToolResult(
			$traceRunId,
			$toolName,
			$status,
			$output,
			$durationMs,
			$status === 'error' ? $output : null
		);

		return [
			'message' => $this->buildToolResultMessage($callId, $output),
			'invocation' => [
				'tool' => $toolName,
				'toolCallId' => $callId,
				'arguments' => $arguments,
				'status' => $status,
				'duration_ms' => $durationMs,
				'response' => $output,
			],
		];
	}

	/**
	 * @param array<string,mixed> $toolCall
	 * @param array<string,mixed> $details
	 * @return array{message:array<string,mixed>,invocation:array<string,mixed>}
	 */
	private function rejectToolCall(
		array $toolCall,
		string $code,
		string $message,
		?int $traceRunId,
		array $details = [],
	): array {
		$callId = is_string($toolCall['id'] ?? null) ? $toolCall['id'] : '';
		$toolName = $toolCall['function']['name'] ?? null;
		$safeToolName = is_string($toolName) && trim($toolName) !== '' ? trim($toolName) : 'unknown';
		$output = $this->encodeToolError($code, $message, $safeToolName, $details);

		$this->traceService?->recordEvent($traceRunId, 'tool_rejected', [
			'status' => 'error',
			'payload' => [
				'tool' => $safeToolName,
				'tool_call_id' => $callId,
				'code' => $code,
			],
		]);

		return [
			'message' => $this->buildToolResultMessage($callId, $output),
			'invocation' => [
				'tool' => $safeToolName,
				'toolCallId' => $callId,
				'arguments' => null,
				'status' => 'error',
				'duration_ms' => 0,
				'response' => $output,
			],
		];
	}

	/**
	 * @param array<string,mixed> $toolCall
	 * @return array{arguments:array<string,mixed>,error:?string}
	 */
	private function decodeToolCallArguments(array $toolCall): array {
		$argumentError = $toolCall['argument_error'] ?? null;
		if (is_string($argumentError) && $argumentError !== '') {
			return [
				'arguments' => [],
				'error' => $argumentError === ProviderResponseNormalizer::ARGUMENT_ERROR_NOT_OBJECT
					? 'Tool arguments must be a JSON object.'
					: 'Tool arguments must contain valid JSON.',
			];
		}

		$rawArguments = $toolCall['function']['arguments'] ?? '{}';
		if (!is_string($rawArguments) || trim($rawArguments) === '') {
			return ['arguments' => [], 'error' => 'Tool arguments must contain valid JSON.'];
		}

		$trimmed = trim($rawArguments);
		if (($trimmed[0] ?? '') !== '{') {
			return ['arguments' => [], 'error' => 'Tool arguments must be a JSON object.'];
		}

		try {
			$decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return ['arguments' => [], 'error' => 'Tool arguments must contain valid JSON.'];
		}

		if (!is_array($decoded)) {
			return ['arguments' => [], 'error' => 'Tool arguments must be a JSON object.'];
		}

		return ['arguments' => $decoded, 'error' => null];
	}

	/**
	 * The structured error of a built-in tool result, if it carries one.
	 *
	 * @param array<string,mixed> $result
	 * @return array{code:string,message:string,details:array<string,int|float|bool|string>}|null
	 */
	private function safeBuiltInToolError(array $result): ?array {
		$error = $result['error'] ?? null;
		if (!is_array($error) || !is_string($error['code'] ?? null) || preg_match('/^[a-z_]{1,64}$/', $error['code']) !== 1
			|| !is_string($error['message'] ?? null) || trim($error['message']) === '') {
			return null;
		}
		$details = [];
		foreach (is_array($error['details'] ?? null) ? $error['details'] : [] as $key => $value) {
			if (is_string($key) && (is_int($value) || is_float($value) || is_bool($value) || is_string($value))) {
				$details[$key] = is_string($value) ? $this->truncateUtf8($value, 300) : $value;
			}
		}

		return [
			'code' => $error['code'],
			'message' => $this->truncateUtf8($this->ensureValidUtf8($error['message']), 1000),
			'details' => $details,
		];
	}

	/**
	 * @param array<string,mixed> $details
	 */
	private function encodeToolError(string $code, string $message, string $toolName, array $details = []): string {
		$error = [
			'code' => $code,
			'message' => $message,
			'tool' => $toolName,
		];
		if ($details !== []) {
			$error['details'] = $details;
		}

		return json_encode(
			['ok' => false, 'error' => $error],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
		) ?: '{"ok":false,"error":{"code":"tool_error","message":"Tool error"}}';
	}

	/**
	 * Build a stable tool batch signature for loop detection.
	 *
	 * The signature includes normalized arguments so repeated searches with
	 * different queries do not count as the same loop pattern.
	 *
	 * @param array<int,PreparedToolCall> $preparedToolCalls
	 */
	private function buildToolCallBatchSignature(array $preparedToolCalls): string {
		$parts = [];
		foreach ($preparedToolCalls as $preparedToolCall) {
			$toolCall = $preparedToolCall['toolCall'];
			$name = $toolCall['function']['name'] ?? null;
			if (!is_string($name) || trim($name) === '') {
				continue;
			}

			$arguments = $preparedToolCall['arguments'];
			if ($arguments === null) {
				$payload = $toolCall['function']['arguments'] ?? '{}';
				$arguments = $this->decodeArguments($payload);
			}
			$normalizedArguments = $this->normalizeToolSignatureValue($arguments);
			$encodedArguments = json_encode($normalizedArguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			if ($encodedArguments === false) {
				$encodedArguments = '{}';
			}

			if (strlen($encodedArguments) > 400) {
				$encodedArguments = substr($encodedArguments, 0, 400);
			}

			$parts[] = trim($name) . ':' . $encodedArguments;
		}

		return implode('|', $parts);
	}

	private function normalizeToolSignatureValue(array|bool|float|int|string|null $value): array|bool|float|int|string|null {
		if (is_array($value)) {
			if (!array_is_list($value)) {
				ksort($value);
			}

			$normalized = [];
			foreach ($value as $key => $item) {
				$normalized[$key] = $this->normalizeToolSignatureValue($item);
			}

			return $normalized;
		}

		if (is_string($value)) {
			$normalized = preg_replace('/\s+/', ' ', trim($value)) ?? trim($value);
			if (strlen($normalized) > 250) {
				return substr($normalized, 0, 250);
			}

			return $normalized;
		}

		if (is_float($value)) {
			return round($value, 6);
		}

		return $value;
	}

	/**
	 * @param array<int,string> $recentToolCalls
	 */
	private function countTrailingMatchingToolSignatures(array $recentToolCalls): int {
		if (count($recentToolCalls) === 0) {
			return 0;
		}

		$lastSignature = $recentToolCalls[count($recentToolCalls) - 1];
		$count = 0;
		for ($i = count($recentToolCalls) - 1; $i >= 0; $i--) {
			if ($recentToolCalls[$i] !== $lastSignature) {
				break;
			}
			$count++;
		}

		return $count;
	}

	/**
	 * @param array<int,array<string,mixed>> $messages
	 * @param array<string,mixed> $options
	 * @param array<string,mixed> $metadata
	 */
	private function recordLlmRequestTrace(
		?int $traceRunId,
		string $stage,
		string $systemPrompt,
		array $messages,
		?string $model,
		array $options,
		bool $streaming,
		array $metadata = [],
	): void {
		if ($this->traceService === null) {
			return;
		}

		$tracePayload = $this->buildTraceChatCompletionPayload($systemPrompt, $messages, $model, $options, $streaming);
		$providerPayload = $tracePayload['payload'] ?? [];
		$payload = array_merge([
			'stage' => $stage,
			'model' => $model,
			'streaming' => $streaming,
			'message_count' => count($messages),
			'tool_count' => isset($providerPayload['tools']) && is_array($providerPayload['tools']) ? count($providerPayload['tools']) : 0,
			'tool_choice' => $providerPayload['tool_choice'] ?? null,
			'temperature' => $providerPayload['temperature'] ?? null,
			'max_tokens' => $providerPayload['max_tokens'] ?? null,
			'max_completion_tokens' => $providerPayload['max_completion_tokens'] ?? null,
			'request_endpoint' => $tracePayload['endpoint'] ?? null,
			'request_model_reference' => $tracePayload['model_reference'] ?? null,
			'request_payload' => $providerPayload !== [] ? $providerPayload : $tracePayload,
		], $metadata);

		if (isset($tracePayload['trace_payload_error'])) {
			$payload['trace_payload_error'] = $tracePayload['trace_payload_error'];
		}

		$this->traceService->recordEvent($traceRunId, 'llm_request', [
			'payload' => $payload,
		]);
	}

	/**
	 * @param array<int,array<string,mixed>> $messages
	 * @param array<string,mixed> $options
	 * @return array<string,mixed>
	 */
	private function buildTraceChatCompletionPayload(string $systemPrompt, array $messages, ?string $model, array $options, bool $streaming): array {
		try {
			return $this->llmClient->buildTraceChatCompletionPayload($systemPrompt, $messages, $model, $options, $streaming);
		} catch (AgentRunInterruptedException|ProviderAttemptBudgetExceededException $e) {
			throw $e;
		} catch (\Throwable $e) {
			return [
				'endpoint' => null,
				'model_reference' => $model,
				'payload' => [
					'model' => $model,
					'messages' => array_merge([['role' => 'system', 'content' => $systemPrompt]], $messages),
					'temperature' => $options['temperature'] ?? null,
					'max_tokens' => $options['max_tokens'] ?? null,
					'stream' => $streaming ?: null,
					'tools' => $options['tools'] ?? null,
					'tool_choice' => $options['tool_choice'] ?? null,
				],
				'trace_payload_error' => self::TRACE_PREFLIGHT_ERROR,
			];
		}
	}

	/**
	 * @param array<int,McpToolLoadoutEntry> $toolLoadout
	 * @param int|null $botId Bot ID to filter built-in tools (null = no built-in tools)
	 * @param array<int,BuiltInToolLoadoutEntry>|null $explicitBuiltInTools
	 * @return ToolDefinitionBuildResult
	 */
	private function buildToolDefinitions(
		array $toolLoadout,
		?int $botId = null,
		?array $explicitBuiltInTools = null,
		?AgentRunControl $runControl = null,
	): array {
		$definitions = [];
		$map = [];
		$builtIn = [];

		$assignedBuiltInNames = [];
		$assignedBuiltInConfigs = [];
		if ($explicitBuiltInTools !== null) {
			$assignedBuiltInTools = $explicitBuiltInTools;
		} elseif ($botId !== null) {
			$assignedBuiltInTools = $this->toolRegistry->getBuiltInToolsForBot($botId);
		} else {
			$assignedBuiltInTools = [];
		}
		foreach ($assignedBuiltInTools as $entry) {
			$name = $entry['name'] ?? null;
			if (!is_string($name) || $name === '') {
				continue;
			}
			$assignedBuiltInNames[] = $name;
			$assignedBuiltInConfigs[$name] = isset($entry['config']) && is_array($entry['config']) ? $entry['config'] : [];
		}

		// Get available built-in tool definitions from provider
		$builtInToolDefs = $this->toolProviderRegistry->getAvailableTools();
		$availableNames = array_column($builtInToolDefs, 'name');
		foreach ($builtInToolDefs as $toolDef) {
			$name = $toolDef['name'] ?? null;
			if (!is_string($name)) {
				continue;
			}

			$assignedName = in_array($name, $assignedBuiltInNames, true) ? $name : null;
			// Providers may retain old loadout names without exposing duplicate tools
			// or rewriting saved bot assignments. Canonical assignments take priority.
			if ($assignedName === null && is_array($toolDef['aliases'] ?? null)) {
				foreach ($toolDef['aliases'] as $alias) {
					if (is_string($alias) && !in_array($alias, $availableNames, true)
						&& in_array($alias, $assignedBuiltInNames, true)) {
						$assignedName = $alias;
						break;
					}
				}
			}
			// A tool may come with the assignment of another one instead of being assigned on its own.
			if ($assignedName === null && is_string($toolDef['implied_by'] ?? null)
				&& in_array($toolDef['implied_by'], $assignedBuiltInNames, true)) {
				$assignedName = $toolDef['implied_by'];
			}
			if ($assignedName === null) {
				continue;
			}

			$definition = [
				'type' => 'function',
				'function' => [
					'name' => $name,
					'description' => $toolDef['description'] ?? '',
					'parameters' => $toolDef['schema'] ?? ['type' => 'object', 'properties' => new \stdClass()],
				],
			];
			$policy = isset($toolDef['policy']) && is_array($toolDef['policy'])
				? $toolDef['policy']
				: $this->toolExecutionPolicyService->builtInPolicy($name);
			$definitions[] = $definition;
			$builtIn[$name] = [
				'name' => $name,
				'definition' => $definition,
				'config' => $assignedBuiltInConfigs[$assignedName] ?? [],
				'policy' => $policy,
				'label' => is_string($toolDef['label'] ?? null) ? $toolDef['label'] : null,
			];
			// Also add to map for schema filtering
			$map[$name] = [
				'tool' => null, // No MCP tool for built-in
				'config' => $assignedBuiltInConfigs[$assignedName] ?? [],
				'definition' => $definition,
				'invokeName' => $name,
				'policy' => $policy,
			];
		}

		// Add MCP tools
		foreach ($toolLoadout as $entry) {
			$tool = $entry['tool'];
			$config = $entry['config'];
			try {
				$runControl?->assertCanContinue();
				$descriptors = $this->mcpClient->listTools($tool, [], $runControl);
			} catch (AgentRunInterruptedException $e) {
				throw $e;
			} catch (\Throwable $e) {
				$this->logger->error('Failed to list tools for MCP endpoint', [
					'tool_id' => $tool->getId(),
					'exception' => $e,
				]);
				continue;
			}
			foreach ($descriptors as $descriptor) {
				$name = $descriptor['name'] ?? null;
				if (!is_string($name)) {
					continue;
				}
				$exposedName = $name;
				if (isset($map[$exposedName])) {
					// Preserve all tools by assigning deterministic aliases on name collision.
					$exposedName = $this->buildMcpAliasName($name, (int)$tool->getId(), $map);
					$this->logger->warning('EducAI: MCP tool name collision detected, aliasing tool', [
						'original_name' => $name,
						'alias' => $exposedName,
						'tool_id' => $tool->getId(),
					]);
				}
				$definition = [
					'type' => 'function',
					'function' => [
						'name' => $exposedName,
						'description' => $descriptor['description'] ?? '',
						'parameters' => $this->schemaFromMcpDescriptor($descriptor),
					],
				];
				$annotations = isset($descriptor['annotations']) && is_array($descriptor['annotations'])
					? $descriptor['annotations']
					: [];
				$policy = isset($descriptor['policy']) && is_array($descriptor['policy'])
					? $descriptor['policy']
					: $this->toolExecutionPolicyService->mcpPolicy($exposedName, $name, (string)($descriptor['description'] ?? ''), $annotations);
				$definitions[] = $definition;
				$map[$exposedName] = [
					'tool' => $tool,
					'config' => $config,
					'definition' => $definition,
					'invokeName' => $name,
					'policy' => $policy,
				];
			}
		}

		return [
			'definitions' => $definitions,
			'map' => $map,
			'builtIn' => $builtIn,
		];
	}

	/**
	 * MCP's canonical field is inputSchema. Keep schema as a legacy fallback for
	 * descriptors produced by older/local adapters.
	 *
	 * @param array<string,mixed> $descriptor
	 * @return array<string,mixed>|\stdClass
	 */
	private function schemaFromMcpDescriptor(array $descriptor): array|\stdClass {
		$schema = $descriptor['inputSchema'] ?? $descriptor['schema'] ?? null;
		if (!is_array($schema) && !($schema instanceof \stdClass)) {
			return ['type' => 'object', 'properties' => new \stdClass()];
		}

		$schema = $this->normalizeJsonSchemaProperties((array)$schema);

		// OpenAI/Azure and Anthropic require tool parameters to be a JSON Schema
		// object. Guarantee that even when the MCP server omits the type.
		if (!isset($schema['type'])) {
			$schema['type'] = 'object';
		}
		if (($schema['type'] ?? null) === 'object' && !isset($schema['properties'])) {
			$schema['properties'] = new \stdClass();
		}

		return $schema;
	}

	/**
	 * json_decode($json, true) turns an empty JSON object ("properties": {}) into
	 * an empty PHP array ([]), which re-encodes to a JSON array. Azure/Anthropic
	 * then reject the tool schema ("[] is not of type 'object'"), which breaks
	 * every argument-less MCP tool (e.g. mensa_openings, list_campuses). Force any
	 * "properties" map back to an object (recursively) so empty ones serialize as
	 * {} again.
	 *
	 * @param array<string,mixed> $schema
	 * @return array<string,mixed>
	 */
	private function normalizeJsonSchemaProperties(array $schema): array {
		if (array_key_exists('properties', $schema)) {
			$properties = $schema['properties'];
			if ($properties === [] || $properties instanceof \stdClass) {
				$schema['properties'] = new \stdClass();
			} elseif (is_array($properties)) {
				$normalized = [];
				foreach ($properties as $name => $subSchema) {
					$normalized[$name] = is_array($subSchema)
						? $this->normalizeJsonSchemaProperties($subSchema)
						: $subSchema;
				}
				$schema['properties'] = $normalized;
			}
		}

		return $schema;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function decodeArguments(string $payload): array {
		$decoded = json_decode($payload, true);
		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * @param array<string,mixed> $result
	 */
	private function sanitizeOutput(array $result, ?int $pagedReadLimit = null, bool $wikiSearch = false): string {
		$textContent = $this->extractTextFromToolPayload($result);
		if ($wikiSearch) {
			return $this->sanitizeWikiSearchOutput($textContent ?? json_encode($result, JSON_THROW_ON_ERROR));
		}
		if ($textContent !== null) {
			if ($pagedReadLimit !== null) {
				return $this->sanitizePagedReadOutput($textContent, $pagedReadLimit);
			}
			return $this->truncateUtf8($textContent, self::TOOL_OUTPUT_LIMIT);
		}

		$encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
		if ($encoded === false) {
			return 'Received invalid tool response';
		}
		return $this->truncateUtf8($encoded, self::TOOL_OUTPUT_LIMIT);
	}

	/** Keep whole search entries and pagination metadata within the model's budget. */
	private function sanitizeWikiSearchOutput(string $text): string {
		$result = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($result)) {
			throw new \RuntimeException('Invalid wiki search response');
		}
		$list = ($result['action'] ?? null) === 'list';
		$key = $list ? 'pages' : 'results';
		$entries = $result[$key] ?? [];
		if (!is_array($entries)) {
			throw new \RuntimeException('Invalid wiki search entries');
		}
		$encode = static function (int $count) use ($result, $list, $key, $entries): string {
			$result[$key] = array_slice($entries, 0, $count);
			$result['returned_count'] = $count;
			if ($list) {
				$next = (int)($result['offset'] ?? 0) + $count;
				$result['has_more'] = $next < (int)($result['total'] ?? 0);
				$result['next_offset'] = $result['has_more'] ? $next : null;
			} else {
				$result['results_omitted'] = $count < count($entries);
				$result['omitted_count'] = count($entries) - $count;
			}
			return json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
		};
		$minimum = min(1, count($entries));
		$best = $encode($minimum);
		if (mb_strlen($best, 'UTF-8') > self::TOOL_OUTPUT_LIMIT) {
			throw new \RuntimeException('Wiki search metadata or entry exceeds the tool output limit');
		}
		$low = $minimum;
		$high = count($entries);
		while ($low <= $high) {
			$count = intdiv($low + $high, 2);
			$candidate = $encode($count);
			if (mb_strlen($candidate, 'UTF-8') <= self::TOOL_OUTPUT_LIMIT) {
				$best = $candidate;
				$low = $count + 1;
			} else {
				$high = $count - 1;
			}
		}
		return $best;
	}

	/** Keep pagination offsets aligned with the content actually sent to the model. */
	private function sanitizePagedReadOutput(string $text, int $limit): string {
		if (mb_strlen($text, 'UTF-8') <= $limit) {
			return $text;
		}
		$page = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
		if (is_array($page) && ($page['success'] ?? null) === true && is_string($page['action'] ?? null) && $page['action'] !== 'read') {
			// Not a page of a document, for example the list of documents: an ordinary result.
			return $this->truncateUtf8($text, self::TOOL_OUTPUT_LIMIT);
		}
		if (!is_array($page) || ($page['success'] ?? null) !== true || ($page['action'] ?? null) !== 'read'
			|| !is_string($page['content'] ?? null) || !is_int($page['offset'] ?? null)
			|| !is_int($page['total_length'] ?? null) || $page['offset'] < 0) {
			throw new \RuntimeException('Read result cannot be represented within the tool output limit');
		}
		$content = $page['content'];
		$available = mb_strlen($content, 'UTF-8');
		$encode = static function (int $length) use ($page, $content): string {
			$page['content'] = mb_substr($content, 0, $length, 'UTF-8');
			$page['returned_length'] = $length;
			$page['has_more'] = $page['offset'] + $length < $page['total_length'];
			$page['next_offset'] = $page['has_more'] ? $page['offset'] + $length : null;
			return json_encode($page, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		};
		// Metadata may itself be too large. Never advertise a continuation that
		// makes no progress, or cut serialized JSON and silently skip unseen text.
		$minimum = min(1, $available);
		$best = $encode($minimum);
		if (mb_strlen($best, 'UTF-8') > $limit) {
			throw new \RuntimeException('Read result metadata exceeds the tool output limit');
		}
		$low = $minimum;
		$high = $available;
		while ($low <= $high) {
			$length = intdiv($low + $high, 2);
			$candidate = $encode($length);
			if (mb_strlen($candidate, 'UTF-8') <= $limit) {
				$best = $candidate;
				$low = $length + 1;
			} else {
				$high = $length - 1;
			}
		}
		return $best;
	}

	private function truncateUtf8(string $text, int $maxLength): string {
		$text = $this->ensureValidUtf8($text);
		if (mb_strlen($text, 'UTF-8') <= $maxLength) {
			return $text;
		}

		return mb_substr($text, 0, $maxLength, 'UTF-8') . '...';
	}

	private function ensureValidUtf8(string $text): string {
		if (mb_check_encoding($text, 'UTF-8')) {
			return $text;
		}

		return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
	}

	/**
	 * Extract text-bearing content blocks from a tool payload.
	 *
	 * @param array<string,mixed> $payload
	 */
	private function extractTextFromToolPayload(array $payload): ?string {
		$parts = [];

		if (isset($payload['content']) && is_array($payload['content'])) {
			foreach ($payload['content'] as $item) {
				if (is_array($item) && ($item['type'] ?? null) === 'text' && isset($item['text']) && is_string($item['text'])) {
					$text = trim($item['text']);
					if ($text !== '') {
						$parts[] = $text;
					}
				} elseif (is_string($item)) {
					$text = trim($item);
					if ($text !== '') {
						$parts[] = $text;
					}
				}
			}
		}

		if (count($parts) > 0) {
			return implode("\n\n", $parts);
		}

		if (isset($payload['text']) && is_string($payload['text']) && trim($payload['text']) !== '') {
			return trim($payload['text']);
		}

		return null;
	}

	private function resolveTemperatureOption($value): float {
		if (!is_numeric($value)) {
			return SettingsService::DEFAULT_TEMPERATURE;
		}

		$temperature = (float)$value;
		if (!is_finite($temperature) || $temperature < 0.0 || $temperature > 1.0) {
			return SettingsService::DEFAULT_TEMPERATURE;
		}

		return round($temperature, 2);
	}

	/**
	 * Build a stable alias name for MCP tools when multiple tools share the same exposed name.
	 *
	 * @param array<string,mixed> $existingMap
	 */
	private function buildMcpAliasName(string $name, int $toolId, array $existingMap): string {
		$sanitized = preg_replace('/[^a-zA-Z0-9_-]/', '_', $name) ?? $name;
		$sanitized = trim($sanitized, '_');
		if ($sanitized === '') {
			$sanitized = 'tool';
		}
		$suffix = '__mcp' . $toolId;
		$maxBaseLength = max(1, 64 - strlen($suffix));
		$base = substr($sanitized, 0, $maxBaseLength);
		$candidate = $base . $suffix;
		$counter = 2;
		while (isset($existingMap[$candidate])) {
			$counterSuffix = $suffix . '_' . $counter;
			$maxLength = max(1, 64 - strlen($counterSuffix));
			$candidate = substr($sanitized, 0, $maxLength) . $counterSuffix;
			$counter++;
		}
		return $candidate;
	}

	/**
	 * @return array{role:string,tool_call_id:string,content:string}
	 */
	private function buildToolResultMessage(string $toolCallId, string $content): array {
		return [
			'role' => 'tool',
			'tool_call_id' => $toolCallId,
			'content' => $content,
		];
	}

}
