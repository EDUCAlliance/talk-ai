<?php

declare(strict_types=1);

namespace OCA\EducAI\Service;

use OCA\EducAI\Db\Settings;
use OCA\EducAI\Db\SettingsMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

class SettingsService {
	/** Code of the InvalidArgumentException for an invalid chunk size or overlap. */
	public const INVALID_CHUNK_SETTINGS = 4221;

	public const DEFAULT_TEMPERATURE = 0.2;
	public const DEFAULT_MAX_OUTPUT_TOKENS = 32768;
	/** Administrative ceiling, not a guarantee of any model's output capacity. */
	public const MAX_OUTPUT_TOKENS = 131072;
	public const DEFAULT_LLM_CHAT_TIMEOUT = 90;
	public const DEFAULT_LLM_STREAM_TIMEOUT = 240;
	public const DEFAULT_LLM_MODELS_TIMEOUT = 20;
	public const APP_ICON_MODE_DEFAULT = 'default';
	public const APP_ICON_MODE_CUSTOM = 'custom';
	public const APP_ICON_UPLOAD_PREFIX = 'educai-upload://';
	public const CLEARABLE_CREDENTIALS = ['secondaryApiKey', 'embeddingApiKey', 'visionApiKey', 'speechApiKey', 'doclingApiKey'];
	/** '' keeps the request unchanged; the others are sent to Docling Serve as `pipeline`. */
	public const DOCLING_PIPELINES = ['', 'standard', 'vlm'];
	public const DOCLING_DEFAULT_VLM_PRESET = 'default';
	private const DOCLING_PRESET_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/';
	private const APP_ID = 'educai';

	private SettingsMapper $mapper;
	private CredentialService $credentialService;
	private TalkBotRegistrationService $talkBotRegistrationService;
	private LoggerInterface $logger;

	public function __construct(
		SettingsMapper $mapper,
		CredentialService $credentialService,
		TalkBotRegistrationService $talkBotRegistrationService,
		LoggerInterface $logger,
		private EmbeddingConfigurationService $embeddingConfiguration,
		private ?IConfig $config = null,
	) {
		$this->mapper = $mapper;
		$this->credentialService = $credentialService;
		$this->talkBotRegistrationService = $talkBotRegistrationService;
		$this->logger = $logger;
	}

	/**
	 * Get the global settings.
	 * Note: This returns the Settings entity as-is. Sensitive fields are
	 * encrypted in the database and will be masked in JSON serialization.
	 *
	 * @return Settings
	 */
	public function getSettings(): Settings {
		$settings = $this->mapper->getSettings();

		// Check for and migrate any unencrypted credentials
		$this->migrateCredentialsIfNeeded($settings);

		return $settings;
	}

	/**
	 * Migrate plaintext credentials to encrypted storage.
	 * This is called on every getSettings() to transparently migrate
	 * any existing plaintext credentials.
	 */
	private function migrateCredentialsIfNeeded(Settings $settings): void {
		$needsUpdate = false;

		// Check API key
		$apiKey = $settings->getApiKey();
		if ($this->credentialService->needsMigration($apiKey)) {
			$this->logger->info('EducAI: Migrating API key to encrypted storage');
			$settings->setApiKey($this->credentialService->encrypt($apiKey));
			$needsUpdate = true;
		}

		// Check webhook secret
		$webhookSecret = $settings->getWebhookSecret();
		if ($this->credentialService->needsMigration($webhookSecret)) {
			$this->logger->info('EducAI: Migrating webhook secret to encrypted storage');
			$settings->setWebhookSecret($this->credentialService->encrypt($webhookSecret));
			$needsUpdate = true;
		}

		// Check embedding API key
		$embeddingApiKey = $settings->getEmbeddingApiKey();
		if ($this->credentialService->needsMigration($embeddingApiKey)) {
			$this->logger->info('EducAI: Migrating embedding API key to encrypted storage');
			$settings->setEmbeddingApiKey($this->credentialService->encrypt($embeddingApiKey));
			$needsUpdate = true;
		}

		$visionApiKey = $settings->getVisionApiKey();
		if ($this->credentialService->needsMigration($visionApiKey)) {
			$this->logger->info('EducAI: Migrating vision API key to encrypted storage');
			$settings->setVisionApiKey($this->credentialService->encrypt($visionApiKey));
			$needsUpdate = true;
		}

		$speechApiKey = $settings->getSpeechApiKey();
		if ($this->credentialService->needsMigration($speechApiKey)) {
			$this->logger->info('EducAI: Migrating speech API key to encrypted storage');
			$settings->setSpeechApiKey($this->credentialService->encrypt($speechApiKey));
			$needsUpdate = true;
		}

		$doclingApiKey = $settings->getDoclingApiKey();
		if ($this->credentialService->needsMigration($doclingApiKey)) {
			$this->logger->info('EducAI: Migrating Docling API key to encrypted storage');
			$settings->setDoclingApiKey($this->credentialService->encrypt($doclingApiKey));
			$needsUpdate = true;
		}

		$secondaryApiKey = $settings->getSecondaryApiKey();
		if ($this->credentialService->needsMigration($secondaryApiKey)) {
			$this->logger->info('EducAI: Migrating secondary API key to encrypted storage');
			$settings->setSecondaryApiKey($this->credentialService->encrypt($secondaryApiKey));
			$needsUpdate = true;
		}

		if ($needsUpdate) {
			$settings->setUpdatedAt(time());
			$this->mapper->update($settings);
			$this->logger->info('EducAI: Credential migration completed');
		}
	}

	/**
	 * Update settings
	 *
	 * @param string $apiProvider
	 * @param string $apiKey
	 * @param string $apiEndpoint
	 * @param string $defaultModel
	 * @param mixed $defaultTemperature
	 * @param string|null $webhookSecret
	 * @param bool|null $allowMultipleModels
	 * @param array<int,string>|null $allowedModels
	 * @param string|null $embeddingApiEndpoint
	 * @param string|null $embeddingApiKey
	 * @param string|null $embeddingModel
	 * @param int|null $ragChunkSize
	 * @param int|null $ragChunkOverlap
	 * @param bool|null $ragEnabled
	 * @param bool|null $catalogueEnabled
	 * @param string|null $catalogueApiEndpoint
	 * @param int|null $catalogueReindexHours
	 * @param bool|null $doclingEnabled
	 * @param string|null $doclingApiEndpoint
	 * @param string|null $doclingApiKey
	 * @param string|null $visionApiEndpoint
	 * @param string|null $visionApiKey
	 * @param string|null $visionModel
	 * @param string|null $speechApiEndpoint
	 * @param string|null $speechApiKey
	 * @param string|null $speechModel
	 * @param bool|null $rateLimitEnabled
	 * @param int|null $rateLimitSecond
	 * @param int|null $rateLimitMinute
	 * @param int|null $rateLimitHour
	 * @param int|null $rateLimitDay
	 * @param string|null $rateLimitQueueMessage
	 * @param int|null $conversationContextTokens
	 * @param string|null $embeddingRateLimitMode
	 * @param int|null $embeddingRateLimitSecond
	 * @param int|null $embeddingRateLimitMinute
	 * @param int|null $embeddingRateLimitHour
	 * @param int|null $embeddingRateLimitDay
	 * @param string|null $appIconUrl
	 * @param string|null $appIconMode
	 * @param string|null $appIconBlackUrl
	 * @param string|null $appIconWhiteUrl
	 * @param string|null $doclingApiProfile
	 * @param string|null $doclingAuthMode
	 * @param mixed $maxOutputTokens Integer or digit string; null preserves the saved value.
	 * @param mixed $modelOutputTokenLimits Model reference => token limit; null preserves, [] clears.
	 * @param array<int,string>|null $clearCredentials Optional credentials to remove (see CLEARABLE_CREDENTIALS);
	 *                                                 a new non-empty value for the same key in this call wins.
	 * @return Settings
	 */
	public function updateSettings(
		string $apiProvider,
		string $apiKey,
		string $apiEndpoint,
		string $defaultModel,
		$defaultTemperature = self::DEFAULT_TEMPERATURE,
		?string $webhookSecret = null,
		?bool $allowMultipleModels = null,
		?array $allowedModels = null,
		?string $embeddingApiEndpoint = null,
		?string $embeddingApiKey = null,
		?string $embeddingModel = null,
		?int $ragChunkSize = null,
		?int $ragChunkOverlap = null,
		?bool $ragEnabled = null,
		?bool $catalogueEnabled = null,
		?string $catalogueApiEndpoint = null,
		?int $catalogueReindexHours = null,
		?bool $doclingEnabled = null,
		?string $doclingApiEndpoint = null,
		?string $doclingApiKey = null,
		?string $visionApiEndpoint = null,
		?string $visionApiKey = null,
		?string $visionModel = null,
		?string $speechApiEndpoint = null,
		?string $speechApiKey = null,
		?string $speechModel = null,
		?bool $rateLimitEnabled = null,
		?int $rateLimitSecond = null,
		?int $rateLimitMinute = null,
		?int $rateLimitHour = null,
		?int $rateLimitDay = null,
		?string $rateLimitQueueMessage = null,
		?int $conversationContextTokens = null,
		?string $embeddingRateLimitMode = null,
		?int $embeddingRateLimitSecond = null,
		?int $embeddingRateLimitMinute = null,
		?int $embeddingRateLimitHour = null,
		?int $embeddingRateLimitDay = null,
		?string $secondaryApiEndpoint = null,
		?string $secondaryApiKey = null,
		?string $fallbackModel = null,
		?int $llmChatTimeout = null,
		?int $llmStreamTimeout = null,
		?int $llmModelsTimeout = null,
		?string $appIconUrl = null,
		?string $appIconMode = null,
		?string $appIconBlackUrl = null,
		?string $appIconWhiteUrl = null,
		?string $doclingApiProfile = null,
		?string $doclingAuthMode = null,
		mixed $maxOutputTokens = null,
		mixed $modelOutputTokenLimits = null,
		?array $clearCredentials = null,
	): Settings {
		LLMClient::validateModelReference($defaultModel);
		LLMClient::validateModelReference($fallbackModel);
		foreach ($allowedModels ?? [] as $reference) {
			if (!is_string($reference)) {
				throw new \InvalidArgumentException('Allowed models must contain model references.');
			}
			LLMClient::validateModelReference($reference);
		}
		$this->validateDoclingOptions($doclingApiProfile, $doclingAuthMode);
		$this->validateOutputTokenOptions($maxOutputTokens, $modelOutputTokenLimits);
		$clear = array_fill_keys(self::validateClearCredentials($clearCredentials), true);
		$settings = $this->mapper->getSettings();
		if ($ragChunkSize !== null || $ragChunkOverlap !== null) {
			$this->validateChunkSettings($ragChunkSize ?? $settings->getRagChunkSize(), $ragChunkOverlap ?? $settings->getRagChunkOverlap());
		}
		$previousSettings = clone $settings;
		$shouldSyncTalkBot = false;
		$talkBotSecret = '';
		
		$settings->setApiProvider($apiProvider);
		if (!empty($apiKey)) {
			// Encrypt API key before storing
			$settings->setApiKey($this->credentialService->encrypt($apiKey));
		}
		$settings->setApiEndpoint($apiEndpoint);
		$settings->setDefaultModel($defaultModel);
		if ($secondaryApiEndpoint !== null) {
			$settings->setSecondaryApiEndpoint($secondaryApiEndpoint !== '' ? $secondaryApiEndpoint : null);
		}
		if ($secondaryApiKey !== null && $secondaryApiKey !== '') {
			$settings->setSecondaryApiKey($this->credentialService->encrypt($secondaryApiKey));
		} elseif (isset($clear['secondaryApiKey'])) {
			$settings->setSecondaryApiKey(null);
		}
		if ($fallbackModel !== null) {
			$settings->setFallbackModel($fallbackModel !== '' ? $fallbackModel : null);
		}
		if ($defaultTemperature !== null) {
			$settings->setDefaultTemperature($this->normalizeTemperatureValue($defaultTemperature, false, 'default temperature'));
		} elseif ($settings->getDefaultTemperature() === null) {
			$settings->setDefaultTemperature(self::DEFAULT_TEMPERATURE);
		}
		// Only update the webhook secret when a non-empty value is provided.
		// This prevents accidentally clearing the stored secret when the UI leaves
		// the field blank (it is intentionally not prefilled for security).
		if ($webhookSecret !== null) {
			$normalizedSecret = trim((string)$webhookSecret);
			if ($normalizedSecret !== '') {
				// Encrypt webhook secret before storing
				$settings->setWebhookSecret($this->credentialService->encrypt($normalizedSecret));
				$shouldSyncTalkBot = true;
				$talkBotSecret = $normalizedSecret;
			}
		}
		if ($allowMultipleModels !== null) {
			$settings->setAllowMultipleModels($allowMultipleModels);
		}
		if ($allowedModels !== null) {
			// store as JSON array of strings
			$encoded = json_encode(array_values(array_map('strval', $allowedModels)));
			$settings->setAllowedModels($encoded === false ? '[]' : $encoded);
		}
		if ($embeddingApiEndpoint !== null) {
			$settings->setEmbeddingApiEndpoint($embeddingApiEndpoint !== '' ? $embeddingApiEndpoint : null);
		}
		if ($embeddingApiKey !== null && $embeddingApiKey !== '') {
			// Encrypt embedding API key before storing
			$settings->setEmbeddingApiKey($this->credentialService->encrypt($embeddingApiKey));
		} elseif (isset($clear['embeddingApiKey'])) {
			$settings->setEmbeddingApiKey(null);
		}
		if ($embeddingModel !== null) {
			$settings->setEmbeddingModel($embeddingModel !== '' ? $embeddingModel : null);
		}
		if ($embeddingRateLimitMode !== null) {
			$settings->setEmbeddingRateLimitMode($this->normalizeEmbeddingRateLimitMode($embeddingRateLimitMode));
		}
		if (
			$embeddingRateLimitMode !== null
			|| $embeddingRateLimitSecond !== null
			|| $embeddingRateLimitMinute !== null
			|| $embeddingRateLimitHour !== null
			|| $embeddingRateLimitDay !== null
		) {
			$settings->setEmbeddingRateLimitSecond($embeddingRateLimitSecond !== null && $embeddingRateLimitSecond > 0 ? $embeddingRateLimitSecond : null);
			$settings->setEmbeddingRateLimitMinute($embeddingRateLimitMinute !== null && $embeddingRateLimitMinute > 0 ? $embeddingRateLimitMinute : 100);
			$settings->setEmbeddingRateLimitHour($embeddingRateLimitHour !== null && $embeddingRateLimitHour > 0 ? $embeddingRateLimitHour : 2000);
			$settings->setEmbeddingRateLimitDay($embeddingRateLimitDay !== null && $embeddingRateLimitDay > 0 ? $embeddingRateLimitDay : 4000);
		}
		if ($ragChunkSize !== null) {
			$settings->setRagChunkSize($ragChunkSize);
		}
		if ($ragChunkOverlap !== null) {
			$settings->setRagChunkOverlap($ragChunkOverlap);
		}
		if ($ragEnabled !== null) {
			$settings->setRagEnabled($ragEnabled);
		}
		if ($catalogueEnabled !== null) {
			$settings->setCatalogueEnabled($catalogueEnabled);
		}
		if ($catalogueApiEndpoint !== null) {
			$settings->setCatalogueApiEndpoint($catalogueApiEndpoint !== '' ? $catalogueApiEndpoint : null);
		}
		if ($catalogueReindexHours !== null) {
			$settings->setCatalogueReindexHours($catalogueReindexHours > 0 ? $catalogueReindexHours : 24);
		}
		if ($doclingEnabled !== null) {
			$settings->setDoclingEnabled($doclingEnabled);
		}
		if ($doclingApiEndpoint !== null) {
			$settings->setDoclingApiEndpoint($doclingApiEndpoint !== '' ? $doclingApiEndpoint : null);
		}
		if ($doclingApiKey !== null && $doclingApiKey !== '') {
			$settings->setDoclingApiKey($this->credentialService->encrypt($doclingApiKey));
		} elseif (isset($clear['doclingApiKey'])) {
			$settings->setDoclingApiKey(null);
		}
		if ($doclingApiProfile !== null) {
			$settings->setDoclingApiProfile($doclingApiProfile);
		}
		if ($doclingAuthMode !== null) {
			$settings->setDoclingAuthMode($doclingAuthMode);
		}
		if ($visionApiEndpoint !== null) {
			$settings->setVisionApiEndpoint($visionApiEndpoint !== '' ? $visionApiEndpoint : null);
		}
		if ($visionApiKey !== null && $visionApiKey !== '') {
			$settings->setVisionApiKey($this->credentialService->encrypt($visionApiKey));
		} elseif (isset($clear['visionApiKey'])) {
			$settings->setVisionApiKey(null);
		}
		if ($visionModel !== null) {
			$settings->setVisionModel($visionModel !== '' ? $visionModel : null);
		}
		if ($speechApiEndpoint !== null) {
			$settings->setSpeechApiEndpoint($speechApiEndpoint !== '' ? $speechApiEndpoint : null);
		}
		if ($speechApiKey !== null && $speechApiKey !== '') {
			$settings->setSpeechApiKey($this->credentialService->encrypt($speechApiKey));
		} elseif (isset($clear['speechApiKey'])) {
			$settings->setSpeechApiKey(null);
		}
		if ($speechModel !== null) {
			$settings->setSpeechModel($speechModel !== '' ? $speechModel : null);
		}
		if ($rateLimitEnabled !== null) {
			$settings->setRateLimitEnabled($rateLimitEnabled);
		}
		if ($rateLimitEnabled !== null || $rateLimitSecond !== null || $rateLimitMinute !== null || $rateLimitHour !== null || $rateLimitDay !== null) {
			$settings->setRateLimitSecond($rateLimitSecond !== null && $rateLimitSecond > 0 ? $rateLimitSecond : null);
			$settings->setRateLimitMinute($rateLimitMinute !== null && $rateLimitMinute > 0 ? $rateLimitMinute : 30);
			$settings->setRateLimitHour($rateLimitHour !== null && $rateLimitHour > 0 ? $rateLimitHour : 200);
			$settings->setRateLimitDay($rateLimitDay !== null && $rateLimitDay > 0 ? $rateLimitDay : 1000);
		}
		if ($rateLimitQueueMessage !== null) {
			$settings->setRateLimitQueueMessage($rateLimitQueueMessage !== '' ? $rateLimitQueueMessage : null);
		}
		if ($conversationContextTokens !== null) {
			$settings->setConversationContextTokens($conversationContextTokens > 0 ? $conversationContextTokens : 8000);
		}
		if ($maxOutputTokens !== null) {
			$settings->setMaxOutputTokens((int)$maxOutputTokens);
		}
		if ($modelOutputTokenLimits !== null) {
			$settings->setModelOutputTokenLimits(json_encode((object)array_map(
				static fn ($limit): int => (int)$limit,
				$modelOutputTokenLimits
			), JSON_THROW_ON_ERROR));
		}
		if ($llmChatTimeout !== null) {
			$settings->setLlmChatTimeout($this->normalizePositiveInteger($llmChatTimeout, self::DEFAULT_LLM_CHAT_TIMEOUT));
		}
		if ($llmStreamTimeout !== null) {
			$settings->setLlmStreamTimeout($this->normalizePositiveInteger($llmStreamTimeout, self::DEFAULT_LLM_STREAM_TIMEOUT));
		}
		if ($llmModelsTimeout !== null) {
			$settings->setLlmModelsTimeout($this->normalizePositiveInteger($llmModelsTimeout, self::DEFAULT_LLM_MODELS_TIMEOUT));
		}
		if ($appIconMode !== null || $appIconBlackUrl !== null || $appIconWhiteUrl !== null) {
			$this->updateAppIconConfig(
				$settings,
				$appIconMode,
				$appIconBlackUrl,
				$appIconWhiteUrl
			);
		} elseif ($appIconUrl !== null) {
			$this->updateLegacyAppIconUrl($settings, $appIconUrl);
		}
		$settings->setUpdatedAt(time());

		$updatedSettings = $this->mapper->update($settings);
		$this->embeddingConfiguration->recordChange($previousSettings, $updatedSettings);

		if ($shouldSyncTalkBot) {
			$this->talkBotRegistrationService->syncRegistration($talkBotSecret);
		}

		return $updatedSettings;
	}

	/**
	 * Characters of wiki pages and uploaded documents one request may read (see AgentExecutor).
	 *
	 * The default fits models with a small context window. Administrators of larger models raise it with
	 * `occ config:app:set educai agent_read_budget_chars --value=<characters>`.
	 */
	public function getAgentReadOutputBudget(): int {
		$value = trim((string)($this->config?->getAppValue(self::APP_ID, 'agent_read_budget_chars', '') ?? ''));
		if (preg_match('/^[0-9]{1,9}$/D', $value) !== 1) {
			return AgentExecutor::DEFAULT_READ_OUTPUT_BUDGET;
		}

		return max(AgentExecutor::MIN_READ_OUTPUT_BUDGET, min(AgentExecutor::MAX_READ_OUTPUT_BUDGET, (int)$value));
	}

	public function getDefaultTemperature(): float {
		return $this->sanitizeTemperatureForRuntime(
			$this->mapper->getSettings()->getDefaultTemperature(),
			self::DEFAULT_TEMPERATURE
		);
	}

	/**
	 * Resolve one model response's budget, independently of conversation memory.
	 * Callers should pass the resolved endpoint-qualified reference. Unqualified
	 * direct lookups retain a primary-endpoint fallback without model discovery.
	 */
	public function getMaxOutputTokens(?string $modelReference = null): int {
		$settings = $this->mapper->getSettings();
		$reference = trim((string)$modelReference);
		if ($reference === '') {
			$reference = trim($settings->getDefaultModel());
		}
		if ($reference !== '' && preg_match('/^(primary|secondary):/', $reference) !== 1) {
			$reference = 'primary:' . $reference;
		}
		$overrides = $settings->getModelOutputTokenLimitsArray();
		$limit = $overrides[$reference] ?? null;
		if ($this->isValidOutputTokenLimit($limit)) {
			return (int)$limit;
		}
		$global = $settings->getMaxOutputTokens();
		return $this->isValidOutputTokenLimit($global) ? (int)$global : self::DEFAULT_MAX_OUTPUT_TOKENS;
	}

	/** Validate before any settings or encrypted credentials can be changed. */
	public function validateOutputTokenOptions(mixed $maxOutputTokens, mixed $modelOutputTokenLimits): void {
		if ($maxOutputTokens !== null && !$this->isValidOutputTokenLimit($maxOutputTokens)) {
			throw new \InvalidArgumentException('Maximum output tokens must be an integer between 1 and 131072');
		}
		if ($modelOutputTokenLimits === null) {
			return;
		}
		if (!is_array($modelOutputTokenLimits)) {
			throw new \InvalidArgumentException('Model output token limits must be a model-to-limit map');
		}
		foreach ($modelOutputTokenLimits as $reference => $limit) {
			if (!is_string($reference) || strlen($reference) > 512
				|| preg_match('/^(primary|secondary):[^\s\x00-\x1f\x7f]+$/uD', $reference) !== 1) {
				throw new \InvalidArgumentException('Each output limit needs an exact primary: or secondary: model reference');
			}
			if (!$this->isValidOutputTokenLimit($limit)) {
				throw new \InvalidArgumentException('Model output tokens must be integers between 1 and 131072');
			}
		}
	}

	private function isValidOutputTokenLimit(mixed $value): bool {
		return (is_int($value) || (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1))
			&& (int)$value >= 1 && (int)$value <= self::MAX_OUTPUT_TOKENS;
	}

	/**
	 * @param mixed $value
	 */
	public function normalizeTemperatureValue($value, bool $allowNull = true, string $fieldName = 'temperature'): ?float {
		if ($value === null || $value === '') {
			if ($allowNull) {
				return null;
			}

			throw new \InvalidArgumentException(ucfirst($fieldName) . ' is required');
		}

		if (is_bool($value)) {
			throw new \InvalidArgumentException('Invalid ' . $fieldName . ' value');
		}

		if (is_string($value)) {
			$value = trim($value);
			if ($value === '') {
				if ($allowNull) {
					return null;
				}
				throw new \InvalidArgumentException(ucfirst($fieldName) . ' is required');
			}
		}

		if (!is_numeric($value)) {
			throw new \InvalidArgumentException('Invalid ' . $fieldName . ' value');
		}

		$temperature = (float)$value;
		if (!is_finite($temperature) || $temperature < 0.0 || $temperature > 1.0) {
			throw new \InvalidArgumentException(ucfirst($fieldName) . ' must be between 0.0 and 1.0');
		}

		return round($temperature, 2);
	}

	public function sanitizeTemperatureForRuntime(?float $value, float $fallback = self::DEFAULT_TEMPERATURE): float {
		if ($value === null || !is_finite($value) || $value < 0.0 || $value > 1.0) {
			return $fallback;
		}

		return round($value, 2);
	}

	public function normalizePositiveInteger(?int $value, int $fallback): int {
		return $value !== null && $value > 0 ? $value : $fallback;
	}

	public function normalizeAppIconUrl(?string $value): ?string {
		$url = trim((string)$value);
		if ($url === '') {
			return null;
		}

		if (strlen($url) > 1024) {
			throw new \InvalidArgumentException('App icon URL must be 1024 characters or shorter');
		}

		if (str_starts_with($url, self::APP_ICON_UPLOAD_PREFIX)) {
			if (!$this->isValidUploadedIconReference($url)) {
				throw new \InvalidArgumentException('App icon upload reference is invalid');
			}

			return $url;
		}

		if (preg_match('/^https?:\/\//i', $url) === 1) {
			if (filter_var($url, FILTER_VALIDATE_URL) === false) {
				throw new \InvalidArgumentException('App icon URL must be a valid http(s) URL');
			}

			return $url;
		}

		if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
			return $url;
		}

		throw new \InvalidArgumentException('App icon URL must be an http(s) URL, an absolute Nextcloud path, or an uploaded SVG reference');
	}

	private function isValidUploadedIconReference(string $value): bool {
		$parts = parse_url($value);
		if (!is_array($parts)) {
			return false;
		}

		return ($parts['scheme'] ?? '') === 'educai-upload'
			&& in_array((string)($parts['host'] ?? ''), ['black', 'white'], true);
	}

	public function normalizeAppIconMode(?string $value): string {
		$mode = trim((string)($value ?? self::APP_ICON_MODE_DEFAULT));
		if ($mode === '') {
			$mode = self::APP_ICON_MODE_DEFAULT;
		}

		if (!in_array($mode, [
			self::APP_ICON_MODE_DEFAULT,
			self::APP_ICON_MODE_CUSTOM,
		], true)) {
			throw new \InvalidArgumentException('App icon mode must be default or custom');
		}

		return $mode;
	}

	private function updateLegacyAppIconUrl(Settings $settings, ?string $appIconUrl): void {
		$normalized = $this->normalizeAppIconUrl($appIconUrl);
		$settings->setAppIconUrl($normalized);
		if ($normalized === null) {
			$settings->setAppIconMode(self::APP_ICON_MODE_DEFAULT);
			$settings->setAppIconPreset(null);
			$settings->setAppIconBlackUrl(null);
			$settings->setAppIconWhiteUrl(null);
			return;
		}

		$settings->setAppIconMode(self::APP_ICON_MODE_CUSTOM);
		$settings->setAppIconPreset(null);
		$settings->setAppIconBlackUrl($normalized);
		$settings->setAppIconWhiteUrl($normalized);
	}

	private function updateAppIconConfig(
		Settings $settings,
		?string $appIconMode,
		?string $appIconBlackUrl,
		?string $appIconWhiteUrl
	): void {
		$mode = $this->normalizeAppIconMode($appIconMode);
		if ($mode === self::APP_ICON_MODE_DEFAULT) {
			$settings->setAppIconMode(self::APP_ICON_MODE_DEFAULT);
			$settings->setAppIconPreset(null);
			$settings->setAppIconBlackUrl(null);
			$settings->setAppIconWhiteUrl(null);
			$settings->setAppIconUrl(null);
			return;
		}

		if ($mode === self::APP_ICON_MODE_CUSTOM) {
			$blackUrl = $this->normalizeAppIconUrl($appIconBlackUrl);
			$whiteUrl = $this->normalizeAppIconUrl($appIconWhiteUrl);
			if ($blackUrl === null || $whiteUrl === null) {
				throw new \InvalidArgumentException('Custom app icon mode requires both black and white icon URLs');
			}

			$settings->setAppIconMode(self::APP_ICON_MODE_CUSTOM);
			$settings->setAppIconPreset(null);
			$settings->setAppIconBlackUrl($blackUrl);
			$settings->setAppIconWhiteUrl($whiteUrl);
			$settings->setAppIconUrl($blackUrl);
			return;
		}
	}

	/**
	 * Get API key (for internal use only).
	 * Returns the decrypted API key.
	 *
	 * @return string
	 */
	public function getApiKey(): string {
		$encryptedKey = $this->mapper->getSettings()->getApiKey();
		return $this->credentialService->decrypt($encryptedKey ?? '');
	}

	public function getSecondaryApiKey(): ?string {
		return $this->decryptOptionalCredential($this->mapper->getSettings()->getSecondaryApiKey());
	}

	/**
	 * Get webhook secret (for internal use only).
	 * Returns the decrypted webhook secret.
	 *
	 * @return string
	 */
	public function getWebhookSecret(): string {
		$encryptedSecret = $this->mapper->getSettings()->getWebhookSecret();
		return $this->credentialService->decrypt($encryptedSecret ?? '');
	}

	/**
	 * Get embedding API key (for internal use only).
	 * Returns the decrypted embedding API key.
	 *
	 * @return string|null
	 */
	public function getEmbeddingApiKey(): ?string {
		$encryptedKey = $this->mapper->getSettings()->getEmbeddingApiKey();
		if ($encryptedKey === null || $encryptedKey === '') {
			return null;
		}
		$decrypted = $this->credentialService->decrypt($encryptedKey);
		return $decrypted !== '' ? $decrypted : null;
	}

	public function getVisionApiKey(): ?string {
		return $this->decryptOptionalCredential($this->mapper->getSettings()->getVisionApiKey());
	}

	public function getSpeechApiKey(): ?string {
		return $this->decryptOptionalCredential($this->mapper->getSettings()->getSpeechApiKey());
	}

	public function getDoclingApiKey(): ?string {
		return $this->decryptOptionalCredential($this->mapper->getSettings()->getDoclingApiKey());
	}

	public function getEmbeddingEndpoint(): ?string {
		return $this->mapper->getSettings()->getEmbeddingApiEndpoint();
	}

	public function getEmbeddingModel(): ?string {
		return $this->mapper->getSettings()->getEmbeddingModel();
	}

	/**
	 * @return array{
	 *     rag_enabled: bool,
	 *     embedding_api_endpoint: ?string,
	 *     embedding_api_key: ?string,
	 *     embedding_model: ?string,
	 *     embedding_rate_limit_mode: string,
	 *     embedding_rate_limit_second: ?int,
	 *     embedding_rate_limit_minute: int,
	 *     embedding_rate_limit_hour: int,
	 *     embedding_rate_limit_day: int,
	 *     rag_chunk_size: ?int,
	 *     rag_chunk_overlap: ?int
	 * }
	 */
	public function getRagConfig(): array {
		$settings = $this->mapper->getSettings();

		// Decrypt the embedding API key
		$embeddingApiKey = $settings->getEmbeddingApiKey();
		$decryptedEmbeddingKey = null;
		if ($embeddingApiKey !== null && $embeddingApiKey !== '') {
			$decryptedEmbeddingKey = $this->credentialService->decrypt($embeddingApiKey);
			if ($decryptedEmbeddingKey === '') {
				$decryptedEmbeddingKey = null;
			}
		}

		return [
			'rag_enabled' => (bool)$settings->getRagEnabled(),
			'embedding_api_endpoint' => $settings->getEmbeddingApiEndpoint(),
			'embedding_api_key' => $decryptedEmbeddingKey,
			'embedding_model' => $settings->getEmbeddingModel(),
			'embedding_rate_limit_mode' => $this->normalizeEmbeddingRateLimitMode($settings->getEmbeddingRateLimitMode()),
			'embedding_rate_limit_second' => $settings->getEmbeddingRateLimitSecond(),
			'embedding_rate_limit_minute' => $settings->getEmbeddingRateLimitMinute() ?? 100,
			'embedding_rate_limit_hour' => $settings->getEmbeddingRateLimitHour() ?? 2000,
			'embedding_rate_limit_day' => $settings->getEmbeddingRateLimitDay() ?? 4000,
			'rag_chunk_size' => $settings->getRagChunkSize(),
			'rag_chunk_overlap' => $settings->getRagChunkOverlap(),
		];
	}

	/**
	 * @return array{
	 *     catalogue_enabled: bool,
	 *     catalogue_api_endpoint: ?string,
	 *     catalogue_reindex_hours: int,
	 *     catalogue_last_indexed: ?int,
	 *     catalogue_course_count: int
	 * }
	 */
	public function getCatalogueConfig(): array {
		$settings = $this->mapper->getSettings();
		return [
			'catalogue_enabled' => (bool)$settings->getCatalogueEnabled(),
			'catalogue_api_endpoint' => $settings->getCatalogueApiEndpoint(),
			'catalogue_reindex_hours' => $settings->getCatalogueReindexHours() ?? 24,
			'catalogue_last_indexed' => $settings->getCatalogueLastIndexed(),
			'catalogue_course_count' => $settings->getCatalogueCourseCount() ?? 0,
		];
	}

	/** @return array{link_field:string,link_template:?string,link_origins:list<string>} */
	public function getCatalogueLinkConfig(): array {
		$settings = $this->mapper->getSettings();
		$template = $settings->getCatalogueLinkTemplate();
		return [
			'link_field' => $settings->getCatalogueLinkField() ?: CanonicalLinkResolver::DEFAULT_LINK_FIELD,
			'link_template' => $template !== null && $template !== '' ? $template : null,
			'link_origins' => $settings->getCatalogueLinkOriginsArray(),
		];
	}

	/**
	 * Validates and stores normalized course-link settings. Null leaves a value unchanged.
	 *
	 * Links are not part of the searchable text, so this never invalidates vectors.
	 *
	 * @param array<mixed>|null $origins
	 * @throws \OCA\EducAI\Exception\CatalogueLinkConfigurationException
	 */
	public function updateCatalogueLinkConfig(?string $linkField, ?string $linkTemplate, ?array $origins): void {
		if ($linkField === null && $linkTemplate === null && $origins === null) {
			return;
		}
		$current = $this->getCatalogueLinkConfig();
		$resolver = CanonicalLinkResolver::fromConfig(
			$linkField ?? $current['link_field'],
			$linkTemplate ?? $current['link_template'],
			$origins ?? $current['link_origins'],
		);
		$settings = $this->mapper->getSettings();
		$settings->setCatalogueLinkField($resolver->linkField());
		$settings->setCatalogueLinkTemplate($resolver->template());
		$settings->setCatalogueLinkOrigins($resolver->configuredOrigins() === [] ? null : json_encode($resolver->configuredOrigins(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
		$settings->setUpdatedAt(time());
		$this->mapper->update($settings);
	}

	/**
	 * Update catalogue index statistics
	 */
	public function updateCatalogueIndexStats(int $courseCount): void {
		$settings = $this->mapper->getSettings();
		$settings->setCatalogueLastIndexed(time());
		$settings->setCatalogueCourseCount($courseCount);
		$settings->setUpdatedAt(time());
		$this->mapper->update($settings);
	}

	/**
	 * Which processing path Docling Serve is asked for. The request stays as it always was
	 * unless a pipeline is chosen; the model behind a VLM preset is configured on the Docling
	 * server, never here.
	 *
	 * @return array{pipeline: string, vlm_preset: string}
	 */
	public function getDoclingPipelineOptions(): array {
		$pipeline = (string)($this->config?->getAppValue(self::APP_ID, 'docling_pipeline', '') ?? '');
		$preset = trim((string)($this->config?->getAppValue(self::APP_ID, 'docling_vlm_preset', self::DOCLING_DEFAULT_VLM_PRESET) ?? ''));

		return [
			'pipeline' => in_array($pipeline, self::DOCLING_PIPELINES, true) ? $pipeline : '',
			'vlm_preset' => preg_match(self::DOCLING_PRESET_PATTERN, $preset) === 1 ? $preset : self::DOCLING_DEFAULT_VLM_PRESET,
		];
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function updateDoclingPipelineOptions(?string $pipeline, ?string $vlmPreset): void {
		$this->validateDoclingPipelineOptions($pipeline, $vlmPreset);
		if ($this->config === null) {
			return;
		}
		if ($pipeline !== null) {
			$this->config->setAppValue(self::APP_ID, 'docling_pipeline', $pipeline);
		}
		if ($vlmPreset !== null) {
			$vlmPreset = trim($vlmPreset);
			$this->config->setAppValue(self::APP_ID, 'docling_vlm_preset', $vlmPreset !== '' ? $vlmPreset : self::DOCLING_DEFAULT_VLM_PRESET);
		}
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	public function validateDoclingPipelineOptions(?string $pipeline, ?string $vlmPreset): void {
		if ($pipeline !== null && !in_array($pipeline, self::DOCLING_PIPELINES, true)) {
			throw new \InvalidArgumentException('Invalid Docling pipeline');
		}
		if ($vlmPreset !== null && trim($vlmPreset) !== '' && preg_match(self::DOCLING_PRESET_PATTERN, trim($vlmPreset)) !== 1) {
			throw new \InvalidArgumentException('Invalid Docling VLM preset');
		}
	}

	/**
	 * @param string|null $pipeline Unsaved pipeline choice; null uses the saved one
	 * @param string|null $vlmPreset Unsaved preset name; null uses the saved one
	 * @return array{
	 *     docling_enabled: bool,
	 *     docling_api_endpoint: ?string,
	 *     docling_api_profile: string,
	 *     docling_auth_mode: string,
	 *     docling_pipeline: string,
	 *     docling_vlm_preset: string,
	 *     api_key: ?string
	 * }
	 */
	public function getDoclingConfig(?string $profile = null, ?string $authMode = null, ?string $pipeline = null, ?string $vlmPreset = null): array {
		$settings = $this->mapper->getSettings();
		$profile ??= $settings->getDoclingApiProfile();
		$authMode ??= $settings->getDoclingAuthMode();
		$this->validateDoclingOptions($profile, $authMode);
		$this->validateDoclingPipelineOptions($pipeline, $vlmPreset);
		$saved = $this->getDoclingPipelineOptions();
		$pipeline ??= $saved['pipeline'];
		$vlmPreset = trim((string)($vlmPreset ?? $saved['vlm_preset']));
		$apiKey = '';
		if ($authMode !== 'none') {
			$apiKey = $this->decryptOptionalCredential($settings->getDoclingApiKey());
			if ($apiKey === null && $profile === 'legacy' && $authMode === 'bearer') {
				$apiKey = $this->credentialService->decrypt($settings->getApiKey() ?? '');
			}
		}

		return [
			'docling_enabled' => (bool)$settings->getDoclingEnabled(),
			'docling_api_endpoint' => $settings->getDoclingApiEndpoint(),
			'docling_api_profile' => $profile,
			'docling_auth_mode' => $authMode,
			// Only Docling Serve knows pipelines; the legacy endpoint keeps its request.
			'docling_pipeline' => $profile === 'docling_serve' ? $pipeline : '',
			'docling_vlm_preset' => $vlmPreset !== '' ? $vlmPreset : self::DOCLING_DEFAULT_VLM_PRESET,
			'api_key' => $apiKey,
		];
	}

	/** @return array<int,string> Unique names of the credentials to remove */
	public static function validateClearCredentials(mixed $clearCredentials): array {
		if ($clearCredentials === null) {
			return [];
		}
		if (!is_array($clearCredentials)) {
			throw new \InvalidArgumentException('Only optional credentials can be removed');
		}
		foreach ($clearCredentials as $name) {
			if (!is_string($name) || !in_array($name, self::CLEARABLE_CREDENTIALS, true)) {
				throw new \InvalidArgumentException('Only optional credentials can be removed');
			}
		}

		return array_values(array_unique($clearCredentials));
	}

	/**
	 * An overlap of the chunk size or more never advances through the text.
	 */
	private function validateChunkSettings(?int $chunkSize, ?int $chunkOverlap): void {
		$chunkSize ??= 750;
		$chunkOverlap ??= 50;
		if ($chunkSize < 1 || $chunkOverlap < 0 || $chunkOverlap >= $chunkSize) {
			throw new \InvalidArgumentException('The chunk overlap must be smaller than the chunk size', self::INVALID_CHUNK_SETTINGS);
		}
	}

	public function validateDoclingOptions(?string $profile, ?string $authMode): void {
		if ($profile !== null && !in_array($profile, ['legacy', 'docling_serve'], true)) {
			throw new \InvalidArgumentException('Invalid Docling API profile');
		}
		if ($authMode !== null && !in_array($authMode, ['bearer', 'x_api_key', 'none'], true)) {
			throw new \InvalidArgumentException('Invalid Docling authentication mode');
		}
	}

	/**
	 * @return array{
	 *     enabled: bool,
	 *     endpoint: ?string,
	 *     api_key: ?string,
	 *     model: ?string
	 * }
	 */
	public function getVisionConfig(): array {
		$settings = $this->mapper->getSettings();
		$model = $settings->getVisionModel();
		$endpoint = $settings->getVisionApiEndpoint();

		return [
			'enabled' => $model !== null && $model !== '',
			'endpoint' => $endpoint,
			'api_key' => $this->getVisionApiKey(),
			'model' => $model !== '' ? $model : null,
		];
	}

	/**
	 * @return array{
	 *     enabled: bool,
	 *     endpoint: ?string,
	 *     api_key: ?string,
	 *     model: ?string
	 * }
	 */
	public function getSpeechConfig(): array {
		$settings = $this->mapper->getSettings();
		$model = $settings->getSpeechModel();
		$endpoint = $settings->getSpeechApiEndpoint();

		return [
			'enabled' => $model !== null && $model !== '',
			'endpoint' => $endpoint,
			'api_key' => $this->getSpeechApiKey(),
			'model' => $model !== '' ? $model : null,
		];
	}

	/**
	 * @return array{
	 *     rate_limit_enabled: bool,
	 *     rate_limit_second: ?int,
	 *     rate_limit_minute: int,
	 *     rate_limit_hour: int,
	 *     rate_limit_day: int,
	 *     rate_limit_queue_message: ?string
	 * }
	 */
	public function getRateLimitConfig(): array {
		$settings = $this->mapper->getSettings();
		$second = $settings->getRateLimitSecond();
		$minute = $settings->getRateLimitMinute();
		$hour = $settings->getRateLimitHour();
		$day = $settings->getRateLimitDay();
		return [
			'rate_limit_enabled' => (bool)$settings->getRateLimitEnabled(),
			'rate_limit_second' => $second !== null && $second > 0 ? $second : null,
			'rate_limit_minute' => $minute !== null && $minute > 0 ? $minute : 30,
			'rate_limit_hour' => $hour !== null && $hour > 0 ? $hour : 200,
			'rate_limit_day' => $day !== null && $day > 0 ? $day : 1000,
			'rate_limit_queue_message' => $settings->getRateLimitQueueMessage(),
		];
	}

	private function normalizeEmbeddingRateLimitMode(?string $mode): string {
		return match ($mode) {
			'disabled', 'custom' => $mode,
			default => 'inherit',
		};
	}

	private function decryptOptionalCredential(?string $encryptedValue): ?string {
		if ($encryptedValue === null || $encryptedValue === '') {
			return null;
		}

		$decrypted = $this->credentialService->decrypt($encryptedValue);
		return $decrypted !== '' ? $decrypted : null;
	}
}
