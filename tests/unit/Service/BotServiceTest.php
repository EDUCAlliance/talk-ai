<?php

declare(strict_types=1);

namespace OCA\EducAI\Tests\Unit\Service;

use Exception;
use OCA\EducAI\AppInfo\Application;
use OCA\EducAI\Db\Bot;
use OCA\EducAI\Db\BotMapper;
use OCA\EducAI\Db\BotSource;
use OCA\EducAI\Db\BotSourceMapper;
use OCA\EducAI\Db\BotToolMapper;
use OCA\EducAI\Db\ChatRoomMapper;
use OCA\EducAI\Db\Conversation;
use OCA\EducAI\Db\ConversationMapper;
use OCA\EducAI\Db\EmbeddingMapper;
use OCA\EducAI\Db\Settings;
use OCA\EducAI\Db\Tool;
use OCA\EducAI\Db\ToolMapper;
use OCA\EducAI\Exception\AuthorizationException;
use OCA\EducAI\Exception\ModelNotReleasedException;
use OCA\EducAI\Exception\ContextLengthExceededException;
use OCA\EducAI\OpenApi\ApiToolAccess;
use OCA\EducAI\OpenApi\ApiToolAssignmentException;
use OCA\EducAI\Service\AgentExecutor;
use OCA\EducAI\Service\BotService;
use OCA\EducAI\Service\BuiltInToolProvider;
use OCA\EducAI\Service\CanonicalLinkResolver;
use OCA\EducAI\Service\CatalogueEmbeddingService;
use OCA\EducAI\Service\CatalogueLinkGuard;
use OCA\EducAI\Service\CatalogueLinkService;
use OCA\EducAI\Service\CatalogueReferenceLedger;
use OCA\EducAI\Service\LLMClient;
use OCA\EducAI\Service\PermissionService;
use OCA\EducAI\Service\RateLimitService;
use OCA\EducAI\Service\RoomDocumentIngestionService;
use OCA\EducAI\Service\RoomImageIngestionService;
use OCA\EducAI\Service\SettingsService;
use OCA\EducAI\Service\ToolRegistry;
use OCA\EducAI\Service\TraceService;
use OCA\EducAI\Service\WikiLocationService;
use OCA\EducAI\Service\WikiRootRegistryService;
use OCA\EducAI\Service\WikiService;
use OCA\EducAI\ToolProvider\ToolProviderRegistry;
use OCA\EducAI\Webhook\IncomingTalkAttachment;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class BotServiceTest extends TestCase {
	public function testNewModelSelectionsRespectAdministratorReleasePolicy(): void {
		foreach ([false, true] as $allowMultiple) {
			$bot = $this->createPersonalBot();
			$bot->setModel(null);
			$mapper = $this->createMock(BotMapper::class);
			$mapper->method('findById')->willReturn($bot);
			$mapper->expects($this->never())->method('update');
			$permissions = $this->createMock(PermissionService::class);
			$permissions->method('canEditBot')->willReturn(true);
			$settings = new Settings();
			$settings->setAllowMultipleModels($allowMultiple);
			$settings->setAllowedModels('["primary:shared"]');
			$settingsService = $this->createMock(SettingsService::class);
			$settingsService->method('getSettings')->willReturn($settings);
			$llm = $this->createMock(LLMClient::class);
			$llm->method('canonicalizeModelReference')->willReturnCallback(static fn (?string $reference): ?string => $reference);
			$service = $this->createBotService($mapper, $permissions, settingsService: $settingsService, llmClient: $llm);
			try {
				$service->updateBot(id: 7, userId: 'owner', botName: 'Personal bot', systemPrompt: 'Prompt', model: 'secondary:shared');
				$this->fail('Discovery or a same-named model on another provider must not grant access');
			} catch (AuthorizationException $e) {
				$this->assertStringContainsString($allowMultiple ? 'not been released' : 'selection is disabled', $e->getMessage());
			}
		}
	}

	public function testReleasedRawChoiceIsSavedWithStableProviderBinding(): void {
		$bot = $this->createPersonalBot();
		$bot->setModel(null);
		$mapper = $this->createMock(BotMapper::class);
		$mapper->method('findById')->willReturn($bot);
		$mapper->expects($this->once())->method('update')->willReturnCallback(static fn (Bot $bot): Bot => $bot);
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canEditBot')->willReturn(true);
		$settings = new Settings();
		$settings->setAllowMultipleModels(true);
		$settings->setAllowedModels('["secondary:unique"]');
		$settingsService = $this->createMock(SettingsService::class);
		$settingsService->method('getSettings')->willReturn($settings);
		$llm = $this->createMock(LLMClient::class);
		$llm->method('canonicalizeModelReference')->willReturnCallback(static fn (?string $reference): ?string => $reference === 'unique' ? 'secondary:unique' : $reference);
		$service = $this->createBotService($mapper, $permissions, settingsService: $settingsService, llmClient: $llm);
		$this->assertSame('secondary:unique', $service->updateBot(id: 7, userId: 'owner', botName: 'Personal bot', systemPrompt: 'Prompt', model: 'unique')->getModel());
	}

	public function testUnrelatedEditsPreserveRetiredAndUnresolvedExistingSelections(): void {
		foreach (['secondary:retired', 'ambiguous-legacy'] as $reference) {
			$bot = $this->createPersonalBot();
			$bot->setModel($reference);
			$mapper = $this->createMock(BotMapper::class);
			$mapper->method('findById')->willReturn($bot);
			$mapper->expects($this->once())->method('update')->willReturnCallback(static fn (Bot $bot): Bot => $bot);
			$permissions = $this->createMock(PermissionService::class);
			$permissions->method('canEditBot')->willReturn(true);
			$llm = $this->createMock(LLMClient::class);
			$llm->method('canonicalizeModelReference')->willReturnCallback(static function (?string $reference): ?string {
				if ($reference === 'ambiguous-legacy') {
					throw new \InvalidArgumentException('No proof during outage');
				}
				return $reference;
			});
			$service = $this->createBotService($mapper, $permissions, llmClient: $llm);
			$updated = $service->updateBot(id: 7, userId: 'owner', botName: 'Personal bot', systemPrompt: 'Prompt', model: $reference, description: 'Changed only description');
			$this->assertSame($reference, $updated->getModel());
			$this->assertSame('Changed only description', $updated->getDescription());
		}
	}

	public function testSwitchingToInheritedDefaultNeverRequiresIndividualModelPermission(): void {
		$bot = $this->createPersonalBot();
		$bot->setModel('secondary:retired');
		$mapper = $this->createMock(BotMapper::class);
		$mapper->method('findById')->willReturn($bot);
		$mapper->expects($this->once())->method('update')->willReturnCallback(static fn (Bot $bot): Bot => $bot);
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canEditBot')->willReturn(true);
		$llm = $this->createMock(LLMClient::class);
		$llm->expects($this->never())->method('canonicalizeModelReference');
		$service = $this->createBotService($mapper, $permissions, llmClient: $llm);
		$this->assertNull($service->updateBot(id: 7, userId: 'owner', botName: 'Personal bot', systemPrompt: 'Prompt', model: '')->getModel());
	}

	public function testPersonalBotUpgradeToSharedScopeBecomesDraftWithoutPublishRights(): void {
		$bot = $this->createPersonalBot();
		$botMapper = $this->createMock(BotMapper::class);
		$permissionService = $this->createMock(PermissionService::class);

		$botMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($bot);
		$botMapper->expects($this->once())
			->method('update')
			->willReturnCallback(static fn (Bot $updated): Bot => $updated);

		$permissionService->expects($this->once())
			->method('canEditBot')
			->with('owner', $bot)
			->willReturn(true);
		$permissionService->expects($this->once())
			->method('canPublishBotToScope')
			->with('owner', 'groups', ['group-a'], [])
			->willReturn(false);

		$service = $this->createBotService($botMapper, $permissionService);
		$updated = $service->updateBot(
			id: 7,
			userId: 'owner',
			botName: 'Draft candidate',
			systemPrompt: 'Prompt',
			visibility: 'groups',
			allowedGroups: ['group-a'],
			description: 'Updated description'
		);

		$this->assertSame('draft', $updated->getApprovalStatus());
		$this->assertSame('groups', $updated->getVisibility());
		$this->assertNull($updated->getApprovedBy());
		$this->assertNull($updated->getApprovedAt());
	}

	public function testPersonalBotUpgradeToSharedScopePublishesDirectlyWhenAllowed(): void {
		$bot = $this->createPersonalBot();
		$botMapper = $this->createMock(BotMapper::class);
		$permissionService = $this->createMock(PermissionService::class);

		$botMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($bot);
		$botMapper->expects($this->once())
			->method('update')
			->willReturnCallback(static fn (Bot $updated): Bot => $updated);

		$permissionService->expects($this->once())
			->method('canEditBot')
			->with('owner', $bot)
			->willReturn(true);
		$permissionService->expects($this->once())
			->method('canPublishBotToScope')
			->with('owner', 'groups', ['group-a'], [])
			->willReturn(true);

		$service = $this->createBotService($botMapper, $permissionService);
		$updated = $service->updateBot(
			id: 7,
			userId: 'owner',
			botName: 'Published candidate',
			systemPrompt: 'Prompt',
			visibility: 'groups',
			allowedGroups: ['group-a'],
			description: 'Updated description'
		);

		$this->assertSame('approved', $updated->getApprovalStatus());
		$this->assertSame('groups', $updated->getVisibility());
		$this->assertSame('owner', $updated->getApprovedBy());
		$this->assertNotNull($updated->getApprovedAt());
	}

	public function testOwnerEditOfApprovedSharedBotCreatesScopedPendingChange(): void {
		$bot = $this->createApprovedBot();
		$botMapper = $this->createMock(BotMapper::class);
		$permissionService = $this->createMock(PermissionService::class);

		$botMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($bot);
		$botMapper->expects($this->once())
			->method('update')
			->willReturnCallback(static fn (Bot $updated): Bot => $updated);

		$permissionService->expects($this->once())
			->method('canEditBot')
			->with('owner', $bot)
			->willReturn(true);
		$permissionService->expects($this->once())
			->method('canPublishBotToScope')
			->with('owner', 'groups', ['group-a'], [])
			->willReturn(true);

		$service = $this->createBotService($botMapper, $permissionService);
		$updated = $service->updateBot(
			id: 7,
			userId: 'owner',
			botName: 'Changed bot',
			systemPrompt: 'Changed prompt',
			visibility: 'groups',
			allowedGroups: ['group-a'],
			description: 'Updated description'
		);

		$this->assertSame('pending', $updated->getApprovalStatus());
		$this->assertSame('Live bot', $updated->getBotName());
		$this->assertSame('reviewer', $updated->getApprovedBy());
		$this->assertSame(100, $updated->getApprovedAt());
		$this->assertSame('Changed bot', $updated->getPendingChangesArray()['bot_name'] ?? null);
	}

	public function testApprovedRequestToUseTheAdministratorDefaultClearsTheExplicitModel(): void {
		$bot = $this->createApprovedBot();
		$bot->setModel('secondary:live-model');
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findById')->with(7)->willReturn($bot);
		$botMapper->expects($this->exactly(2))->method('update')->willReturnCallback(static fn (Bot $updated): Bot => $updated);
		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->method('canEditBot')->willReturn(true);
		$permissionService->method('canPublishBotToScope')->willReturn(false);
		$permissionService->method('canApproveBot')->willReturn(true);
		$llm = $this->createMock(LLMClient::class);
		$llm->expects($this->never())->method('canonicalizeModelReference');
		$service = $this->createBotService($botMapper, $permissionService, llmClient: $llm);

		$pending = $service->updateBot(id: 7, userId: 'owner', botName: 'Live bot', systemPrompt: 'Live prompt', model: '');
		$this->assertSame('secondary:live-model', $pending->getModel(), 'The approved version stays live until approval');
		$this->assertArrayHasKey('model', $pending->getPendingChangesArray());
		$this->assertNull($pending->getPendingChangesArray()['model']);

		$approved = $service->approveBot(7, 'reviewer');
		$this->assertNull($approved->getModel());
		$this->assertNull($approved->getPendingChangesArray());
	}

	public function testQualifyingAnUnqualifiedNameWithItsOwnModelIsNotANewChoice(): void {
		$bot = $this->createPersonalBot();
		$bot->setModel('gpt-4o');
		$mapper = $this->createMock(BotMapper::class);
		$mapper->method('findById')->willReturn($bot);
		$mapper->expects($this->once())->method('update')->willReturnCallback(static fn (Bot $updated): Bot => $updated);
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canEditBot')->willReturn(true);
		$settings = new Settings();
		$settings->setAllowMultipleModels(false);
		$settings->setAllowedModels('[]');
		$settingsService = $this->createMock(SettingsService::class);
		$settingsService->method('getSettings')->willReturn($settings);
		$llm = $this->createMock(LLMClient::class);
		$llm->method('canonicalizeModelReference')->willReturnCallback(static function (?string $reference): ?string {
			if ($reference === 'gpt-4o') {
				throw new \InvalidArgumentException('Select an explicit Primary or Secondary model.');
			}
			return $reference;
		});
		$service = $this->createBotService($mapper, $permissions, settingsService: $settingsService, llmClient: $llm);

		$updated = $service->updateBot(id: 7, userId: 'owner', botName: 'Personal bot', systemPrompt: 'Prompt', model: 'secondary:gpt-4o');
		$this->assertSame('secondary:gpt-4o', $updated->getModel());

		$this->expectException(ModelNotReleasedException::class);
		$service->updateBot(id: 7, userId: 'owner', botName: 'Personal bot', systemPrompt: 'Prompt', model: 'secondary:other');
	}

	public function testUpdatingVersionedPendingBotKeepsLiveVersionUntouched(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');
		$bot->setPendingChangesArray([
			'bot_name' => 'Pending v1',
			'system_prompt' => 'Pending prompt v1',
			'description' => 'Pending description v1',
			'model' => null,
			'visibility' => 'groups',
			'is_public' => false,
			'allowed_groups' => json_encode(['group-a']),
			'allowed_teams' => json_encode([]),
			'rag_enabled' => false,
			'tools' => null,
			'onboarding_questions' => null,
		]);

		$botMapper = $this->createMock(BotMapper::class);
		$permissionService = $this->createMock(PermissionService::class);

		$botMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($bot);
		$botMapper->expects($this->once())
			->method('update')
			->willReturnCallback(static fn (Bot $updated): Bot => $updated);

		$permissionService->expects($this->once())
			->method('canEditBot')
			->with('owner', $bot)
			->willReturn(true);
		$permissionService->expects($this->once())
			->method('canPublishBotToScope')
			->with('owner', 'groups', ['group-a'], [])
			->willReturn(true);

		$service = $this->createBotService($botMapper, $permissionService);
		$updated = $service->updateBot(
			id: 7,
			userId: 'owner',
			botName: 'Pending v2',
			systemPrompt: 'Pending prompt v2',
			visibility: 'groups',
			allowedGroups: ['group-a'],
			description: 'Pending description v2'
		);

		$this->assertSame('pending', $updated->getApprovalStatus());
		$this->assertSame('Live bot', $updated->getBotName());
		$this->assertSame('Pending v2', $updated->getPendingChangesArray()['bot_name'] ?? null);
		$this->assertSame('reviewer', $updated->getApprovedBy());
		$this->assertSame(100, $updated->getApprovedAt());
	}

	public function testApproveBotRejectsOwnerWithoutApprovalRights(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');

		$botMapper = $this->createMock(BotMapper::class);
		$permissionService = $this->createMock(PermissionService::class);

		$botMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($bot);
		$permissionService->expects($this->once())
			->method('canApproveBot');
		$permissionService->method('canApproveBot')
			->with('owner', $bot)
			->willReturn(false);

		$service = $this->createBotService($botMapper, $permissionService);

		$this->expectException(Exception::class);
		$this->expectExceptionMessage('You do not have permission to approve this bot');

		$service->approveBot(7, 'owner');
	}

	public function testApproveBotAllowsOwnerWithApprovalRights(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');

		$botMapper = $this->createMock(BotMapper::class);
		$permissionService = $this->createMock(PermissionService::class);

		$botMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($bot);
		$botMapper->expects($this->once())
			->method('update')
			->willReturnCallback(static fn (Bot $updated): Bot => $updated);
		$permissionService->expects($this->once())
			->method('canApproveBot')
			->with('owner', $bot)
			->willReturn(true);

		$service = $this->createBotService($botMapper, $permissionService);
		$approved = $service->approveBot(7, 'owner');

		$this->assertSame('approved', $approved->getApprovalStatus());
		$this->assertSame('owner', $approved->getApprovedBy());
		$this->assertNotNull($approved->getApprovedAt());
	}

	public function testInitialPendingBotRequiresEnabledReviewerForAccess(): void {
		$bot = new Bot();
		$bot->setId(9);
		$bot->setUserId('owner');
		$bot->setVisibility('global');
		$bot->setIsPublic(true);
		$bot->setApprovalStatus('pending');

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);

		$this->assertTrue($service->userCanAccessBot($bot, 'owner'));
		$this->assertFalse($service->userCanAccessBot($bot, 'reviewer'));

		$bot->setTestingEnabledBy('reviewer');
		$this->assertTrue($service->userCanAccessBot($bot, 'reviewer'));
		$this->assertFalse($service->userCanAccessBot($bot, 'audience'));
	}

	public function testInitialPendingBotIsHiddenFromPublicListingForRegularAudience(): void {
		$bot = new Bot();
		$bot->setId(9);
		$bot->setUserId('owner');
		$bot->setBotName('Pending global');
		$bot->setMentionName('@pending-global');
		$bot->setVisibility('global');
		$bot->setIsPublic(true);
		$bot->setIsActive(true);
		$bot->setApprovalStatus('pending');

		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->expects($this->once())
			->method('findAllActive')
			->willReturn([$bot]);

		$userManager = $this->createUserManagerMock();
		$userManager->expects($this->once())
			->method('get')
			->with('audience')
			->willReturn(null);

		$service = $this->createBotService(
			$botMapper,
			$this->createMock(PermissionService::class),
			null,
			$userManager
		);

		$this->assertSame([], $service->getAvailableBotsForUserEnriched('audience'));
	}

	public function testOwnPersonalBotAppearsInAvailableBotListing(): void {
		$bot = $this->createPersonalBot();
		$bot->setDescription('Private helper');

		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->expects($this->once())
			->method('findAllActive')
			->willReturn([$bot]);

		$ownerUser = $this->createUserMock();
		$ownerUser->method('getDisplayName')->willReturn('Owner User');

		$userManager = $this->createUserManagerMock();
		$userManager->method('get')
			->willReturnCallback(static fn (string $uid) => $uid === 'owner' ? $ownerUser : null);

		$service = $this->createBotService(
			$botMapper,
			$this->createMock(PermissionService::class),
			null,
			$userManager
		);

		$result = $service->getAvailableBotsForUserEnriched('owner');

		$this->assertCount(1, $result);
		$this->assertSame(7, $result[0]['id']);
		$this->assertSame('personal', $result[0]['visibility']);
		$this->assertSame('personal', $result[0]['approval_status']);
		$this->assertSame('Owner User', $result[0]['owner_display_name']);
		$this->assertSame('owner', $result[0]['access_reason']['type']);
	}

	public function testOtherUsersPersonalBotIsHiddenFromAvailableBotListing(): void {
		$bot = $this->createPersonalBot();

		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->expects($this->once())
			->method('findAllActive')
			->willReturn([$bot]);

		$userManager = $this->createUserManagerMock();
		$userManager->method('get')->willReturn(null);

		$service = $this->createBotService(
			$botMapper,
			$this->createMock(PermissionService::class),
			null,
			$userManager
		);

		$this->assertSame([], $service->getAvailableBotsForUserEnriched('audience'));
	}

	public function testPublicListTellsWhoMayEditABotAndWhatItCanDo(): void {
		$bot = $this->createApprovedBot();
		$bot->setRagEnabled(true);
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findAllActive')->willReturn([$bot]);
		$botSourceMapper = $this->createMock(BotSourceMapper::class);
		$botSourceMapper->method('findByBot')->with(7)->willReturn([$this->createSource('ready'), $this->createSource('error')]);
		$service = $this->createBotService(
			$botMapper,
			// bob administers the group of the bot, alice is only a member of it
			$this->createScopedPermissionService(adminGroups: ['bob' => ['group-a']]),
			$this->createGroupManagerMock(['alice' => ['group-a'], 'bob' => ['group-a']]),
			$this->createUserManagerWith(['owner' => 'Owner User', 'alice' => 'Alice', 'bob' => 'Bob']),
			toolRegistry: $this->createToolRegistryMock(7),
			botSourceMapper: $botSourceMapper,
		);

		$member = $service->getAvailableBotsForUserEnriched('alice');
		$scopeAdmin = $service->getAvailableBotsForUserEnriched('bob');
		$owner = $service->getAvailableBotsForUserEnriched('owner');

		$this->assertFalse($member[0]['can_edit']);
		$this->assertTrue($scopeAdmin[0]['can_edit']);
		$this->assertTrue($owner[0]['can_edit']);
		foreach ([$member, $scopeAdmin, $owner] as $list) {
			$this->assertCount(1, $list);
			$this->assertSame($this->expectedToolEntries(null), $list[0]['tools']);
			$this->assertSame(2, $list[0]['rag_source_count']);
			// Everything the list returned before is still there
			$this->assertSame($bot->jsonSerialize(), array_intersect_key($list[0], $bot->jsonSerialize()));
			$this->assertSame('Owner User', $list[0]['owner_display_name']);
		}
		$this->assertSame(['type' => 'group', 'names' => ['Group group-a']], $member[0]['access_reason']);
		$this->assertSame(['type' => 'owner', 'names' => []], $owner[0]['access_reason']);
	}

	public function testPublicDetailsCarryTheSamePayloadAsTheListEntry(): void {
		$bot = $this->createApprovedBot();
		$bot->setRagEnabled(true);
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findAllActive')->willReturn([$bot]);
		$botMapper->method('findById')->with(7)->willReturn($bot);
		$botSourceMapper = $this->createMock(BotSourceMapper::class);
		$botSourceMapper->method('findByBot')->with(7)->willReturn([$this->createSource('ready')]);
		$service = $this->createBotService(
			$botMapper,
			$this->createScopedPermissionService(adminGroups: ['bob' => ['group-a']]),
			$this->createGroupManagerMock(['alice' => ['group-a'], 'bob' => ['group-a']]),
			$this->createUserManagerWith(['owner' => 'Owner User', 'alice' => 'Alice', 'bob' => 'Bob']),
			toolRegistry: $this->createToolRegistryMock(7),
			botSourceMapper: $botSourceMapper,
		);

		foreach (['alice' => false, 'bob' => true] as $userId => $canEdit) {
			$details = $service->getPublicBotDetails(7, $userId);

			$this->assertSame($service->getAvailableBotsForUserEnriched($userId)[0], $details);
			$this->assertSame($canEdit, $details['can_edit']);
			$this->assertSame($this->expectedToolEntries(null), $details['tools']);
			$this->assertSame(1, $details['rag_source_count']);
		}
	}

	public function testPublicListDoesNotAdvertiseSourcesOfABotThatDoesNotUseThem(): void {
		$bot = $this->createApprovedBot();
		$bot->setRagEnabled(false);
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findAllActive')->willReturn([$bot]);
		$botSourceMapper = $this->createMock(BotSourceMapper::class);
		$botSourceMapper->expects($this->never())->method('findByBot');
		$service = $this->createBotService(
			$botMapper,
			$this->createScopedPermissionService(),
			userManager: $this->createUserManagerWith(['owner' => 'Owner User']),
			botSourceMapper: $botSourceMapper,
		);

		$result = $service->getAvailableBotsForUserEnriched('owner');

		$this->assertSame(0, $result[0]['rag_source_count']);
		$this->assertSame([], $result[0]['tools']);
	}

	public function testOwnBotListAddsToolsSourceStatusAndTheEditFlagToEveryBotField(): void {
		$bot = $this->createPersonalBot();
		// The sources stay attached while the bot does not use them
		$bot->setRagEnabled(false);
		$botWithoutExtras = $this->createPersonalBot();
		$botWithoutExtras->setId(8);
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findByUserId')->with('owner')->willReturn([$bot, $botWithoutExtras]);
		$botSourceMapper = $this->createMock(BotSourceMapper::class);
		$botSourceMapper->method('findByBot')->willReturnCallback(fn (int $botId): array => $botId === 7 ? [
			$this->createSource('ready'),
			$this->createSource('pending'),
			$this->createSource('error'),
			$this->createSource('unavailable'),
		] : []);
		$service = $this->createBotService(
			$botMapper,
			$this->createMock(PermissionService::class),
			toolRegistry: $this->createToolRegistryMock(7),
			botSourceMapper: $botSourceMapper,
		);

		$result = $service->getBotsByUserEnriched('owner');

		$this->assertCount(2, $result);
		$this->assertSame($bot->jsonSerialize(), array_intersect_key($result[0], $bot->jsonSerialize()));
		$this->assertSame($this->expectedToolEntries(null), $result[0]['tools']);
		$this->assertSame(4, $result[0]['rag_source_count']);
		$this->assertSame(2, $result[0]['rag_source_problem_count']);
		$this->assertTrue($result[0]['can_edit']);
		$this->assertSame(
			['tools' => [], 'rag_source_count' => 0, 'rag_source_problem_count' => 0, 'can_edit' => true],
			array_diff_key($result[1], $botWithoutExtras->jsonSerialize())
		);
		// The plain list other callers may rely on is unchanged
		$this->assertSame([$bot, $botWithoutExtras], $service->getBotsByUser('owner'));
	}

	public function testPendingUpdateKeepsApprovedLiveBotAccessible(): void {
		$bot = $this->createApprovedBot();
		$bot->setVisibility('global');
		$bot->setIsPublic(true);
		$bot->setApprovalStatus('pending');
		$bot->setPendingChangesArray([
			'bot_name' => 'Pending v2',
		]);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);

		$this->assertTrue($service->userCanAccessBot($bot, 'audience'));
	}

	public function testPendingUpdateAllowsEnabledReviewerOutsideLiveScope(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');
		$bot->setTestingEnabledBy('reviewer');
		$bot->setPendingChangesArray([
			'bot_name' => 'Pending v2',
		]);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);

		$this->assertTrue($service->userCanAccessBot($bot, 'reviewer'));
		$this->assertFalse($service->userCanAccessBot($bot, 'audience'));
	}

	public function testGetPendingApprovalsIncludesReviewTargetFromPendingChanges(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');
		$bot->setPendingChangesArray([
			'bot_name' => 'Pending shared bot',
			'system_prompt' => 'Pending prompt',
			'description' => 'Pending description',
			'visibility' => 'global',
			'is_public' => true,
			'allowed_groups' => json_encode([]),
			'allowed_teams' => json_encode([]),
			'rag_enabled' => false,
			'onboarding_questions' => [
				'start' => 'q1',
				'questions' => [
					[
						'id' => 'q1',
						'text' => 'Question?',
						'answers' => [
							['id' => 'a', 'text' => 'Answer', 'next' => null],
						],
					],
				],
			],
			'tools' => [
				['is_builtin' => true, 'builtin_name' => 'catalogue_search_courses'],
			],
		]);

		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->expects($this->once())
			->method('findByApprovalStatus')
			->with('pending')
			->willReturn([$bot]);

		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->expects($this->once())
			->method('hasApprovalRights')
			->with('reviewer')
			->willReturn(true);
		$permissionService->expects($this->once())
			->method('canApproveBot')
			->with('reviewer', $bot)
			->willReturn(true);

		$ownerUser = $this->createUserMock();
		$ownerUser->method('getDisplayName')->willReturn('Owner User');
		$userManager = $this->createUserManagerMock();
		$userManager->expects($this->once())
			->method('get')
			->with('owner')
			->willReturn($ownerUser);

		$service = $this->createBotService($botMapper, $permissionService, null, $userManager);
		$result = $service->getPendingApprovals('reviewer');

		$this->assertCount(1, $result);
		$this->assertSame('Pending shared bot', $result[0]['review_target']['bot_name']);
		$this->assertSame('Pending prompt', $result[0]['review_target']['system_prompt']);
		$this->assertSame('global', $result[0]['review_target']['visibility']);
		$this->assertTrue($result[0]['review_target']['is_update']);
		$this->assertSame('Course Catalogue Search', $result[0]['review_target']['tools'][0]['name'] ?? null);
	}

	public function testGetPendingApprovalsIncludesOwnPendingBotWhenOwnerCanReview(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');

		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->expects($this->once())
			->method('findByApprovalStatus')
			->with('pending')
			->willReturn([$bot]);

		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->expects($this->once())
			->method('hasApprovalRights')
			->with('owner')
			->willReturn(true);
		$permissionService->expects($this->once())
			->method('canApproveBot')
			->with('owner', $bot)
			->willReturn(true);

		$ownerUser = $this->createUserMock();
		$ownerUser->method('getDisplayName')->willReturn('Owner User');
		$userManager = $this->createUserManagerMock();
		$userManager->expects($this->once())
			->method('get')
			->with('owner')
			->willReturn($ownerUser);

		$service = $this->createBotService($botMapper, $permissionService, null, $userManager);
		$result = $service->getPendingApprovals('owner');

		$this->assertCount(1, $result);
		$this->assertSame(7, $result[0]['id']);
		$this->assertSame('Owner User', $result[0]['owner_name']);
	}

	public function testPendingApprovalsNameBuiltInToolsAndCarryTheLiveToolsForComparison(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');
		$bot->setPendingChangesArray([
			'bot_name' => 'Pending v2',
			'tools' => [
				['is_builtin' => true, 'builtin_name' => 'catalogue_search_courses'],
				['is_builtin' => true, 'builtin_name' => BuiltInToolProvider::TOOL_ATTACHMENT_IMAGE],
			],
		]);
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findByApprovalStatus')->with('pending')->willReturn([$bot]);
		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->method('hasApprovalRights')->willReturn(true);
		$permissionService->method('canApproveBot')->willReturn(true);
		$service = $this->createBotService($botMapper, $permissionService, toolRegistry: $this->createToolRegistryMock(7));

		$result = $service->getPendingApprovals('reviewer');

		$this->assertSame([
			[
				'name' => 'Course Catalogue Search',
				'description' => 'Search the course catalogue for training programs and learning content.',
				'is_builtin' => true,
				'builtin_name' => 'catalogue_search_courses',
			],
			[
				'name' => 'Image Attachment Analysis',
				'description' => 'Analyze image attachments from the current Talk message.',
				'is_builtin' => true,
				'builtin_name' => BuiltInToolProvider::TOOL_ATTACHMENT_IMAGE,
			],
		], $result[0]['review_target']['tools']);
		// The version that is live until the update is approved, in the same shape
		$this->assertSame($this->expectedToolEntries(''), $result[0]['live_tools']);
	}

	public function testFirstSubmissionReportsItsStoredToolsAsLiveAndAsReviewTarget(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');
		$bot->setApprovedBy(null);
		$bot->setApprovedAt(null);
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findByApprovalStatus')->with('pending')->willReturn([$bot]);
		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->method('hasApprovalRights')->willReturn(true);
		$permissionService->method('canApproveBot')->willReturn(true);
		$service = $this->createBotService($botMapper, $permissionService, toolRegistry: $this->createToolRegistryMock(7));

		$result = $service->getPendingApprovals('reviewer');

		$this->assertFalse($result[0]['review_target']['is_update']);
		$this->assertSame($this->expectedToolEntries(''), $result[0]['review_target']['tools']);
		$this->assertSame($result[0]['review_target']['tools'], $result[0]['live_tools']);
	}

	public function testPendingApiToolsOfAPublishedBotWaitForApprovalEvenForOwnerAndTester(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');
		$bot->setTestingEnabledBy('reviewer');
		$bot->setPendingChangesArray([
			'tools' => [
				['is_builtin' => true, 'builtin_name' => 'api_3_9'],
				['is_builtin' => true, 'builtin_name' => 'api_3_4'],
				['is_builtin' => true, 'builtin_name' => 'catalogue_search_courses'],
			],
		]);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$toolRegistry->method('getToolsForBot')->with(7)->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->with(7)->willReturn([['name' => 'api_3_4', 'config' => []]]);
		$service = $this->createBotService($this->createMock(BotMapper::class), $this->createMock(PermissionService::class), null, null, null, $toolRegistry);
		$method = new \ReflectionMethod(BotService::class, 'resolveEffectiveToolLoadout');

		foreach (['owner', 'reviewer'] as $user) {
			$names = array_column($method->invoke($service, $bot, $user)['built_in'], 'name');
			// The live API tool and other pending changes run; the API tool the change adds does not yet.
			$this->assertSame(['api_3_4', 'catalogue_search_courses'], $names, $user);
		}
		$this->assertSame(['api_3_4'], array_column($method->invoke($service, $bot, 'audience')['built_in'], 'name'));

		// A bot that was never published has no wider audience yet: its owner tries the new tool.
		$bot->setApprovedAt(null);
		$this->assertSame(['api_3_9', 'api_3_4', 'catalogue_search_courses'], array_column($method->invoke($service, $bot, 'owner')['built_in'], 'name'));
	}

	public function testResolveEffectiveToolLoadoutUsesPendingBuiltInAssignmentsForTestingReviewer(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');
		$bot->setTestingEnabledBy('reviewer');
		$bot->setPendingChangesArray([
			'tools' => [
				['is_builtin' => true, 'builtin_name' => 'catalogue_search_courses'],
			],
		]);

		$toolRegistry = $this->createMock(ToolRegistry::class);
		$toolRegistry->expects($this->once())
			->method('getToolsForBot')
			->with(7)
			->willReturn([]);
		$toolRegistry->expects($this->once())
			->method('getBuiltInToolsForBot')
			->with(7)
			->willReturn([
				['name' => 'rag_search_documents', 'config' => []],
			]);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class),
			null,
			null,
			null,
			$toolRegistry
		);

		$method = new \ReflectionMethod(BotService::class, 'resolveEffectiveToolLoadout');
		$method->setAccessible(true);

		$reviewerLoadout = $method->invoke($service, $bot, 'reviewer');
		$audienceLoadout = $method->invoke($service, $bot, 'audience');

		$this->assertSame('catalogue_search_courses', $reviewerLoadout['built_in'][0]['name'] ?? null);
		$this->assertSame('rag_search_documents', $audienceLoadout['built_in'][0]['name'] ?? null);
	}

	public function testResolveEffectiveToolLoadoutStripsWikiToolsForNonPersonalPendingBot(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');
		$bot->setTestingEnabledBy('reviewer');
		$bot->setPendingChangesArray([
			'visibility' => 'groups',
			'tools' => [
				[
					'is_builtin' => true,
					'builtin_name' => BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE,
					'config' => ['wiki_root_path' => Application::WIKI_ROOT_FOLDER . '/Personal Wikis/custom-study'],
				],
				['is_builtin' => true, 'builtin_name' => 'catalogue_search_courses'],
			],
		]);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);

		$method = new \ReflectionMethod(BotService::class, 'resolveEffectiveToolLoadout');
		$method->setAccessible(true);

		$reviewerLoadout = $method->invoke($service, $bot, 'reviewer');

		$this->assertSame([[
			'name' => 'catalogue_search_courses',
			'config' => [],
		]], $reviewerLoadout['built_in']);
	}

	public function testResolveEffectiveToolLoadoutStripsStoredWikiToolsForNonPersonalBot(): void {
		$bot = $this->createApprovedBot();
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$toolRegistry->expects($this->once())
			->method('getToolsForBot')
			->with(7)
			->willReturn([]);
		$toolRegistry->expects($this->once())
			->method('getBuiltInToolsForBot')
			->with(7)
			->willReturn([
				[
					'name' => BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE,
					'config' => ['wiki_root_path' => Application::WIKI_ROOT_FOLDER . '/Personal Wikis/custom-study'],
				],
				['name' => 'catalogue_search_courses', 'config' => []],
			]);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class),
			null,
			null,
			null,
			$toolRegistry
		);

		$method = new \ReflectionMethod(BotService::class, 'resolveEffectiveToolLoadout');
		$method->setAccessible(true);

		$loadout = $method->invoke($service, $bot, 'audience');

		$this->assertSame([[
			'name' => 'catalogue_search_courses',
			'config' => [],
		]], $loadout['built_in']);
	}

	public function testResolveEffectiveToolLoadoutExpandsPartialWikiToolsForPersonalBot(): void {
		$bot = $this->createPersonalBot();
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$toolRegistry->expects($this->once())
			->method('getToolsForBot')
			->with(7)
			->willReturn([]);
		$toolRegistry->expects($this->once())
			->method('getBuiltInToolsForBot')
			->with(7)
			->willReturn([
				[
					'name' => BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE,
					'config' => ['wiki_root_path' => Application::WIKI_ROOT_FOLDER . '/Personal Wikis/custom-study'],
				],
				['name' => 'catalogue_search_courses', 'config' => []],
			]);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class),
			null,
			null,
			null,
			$toolRegistry
		);

		$method = new \ReflectionMethod(BotService::class, 'resolveEffectiveToolLoadout');
		$method->setAccessible(true);

		$loadout = $method->invoke($service, $bot, 'owner');
		$builtInNames = array_map(static fn (array $entry): string => $entry['name'], $loadout['built_in']);

		$this->assertSame([
			'catalogue_search_courses',
			BuiltInToolProvider::TOOL_WIKI_SEARCH,
			BuiltInToolProvider::TOOL_WIKI_READ_PAGE,
			BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE,
			BuiltInToolProvider::TOOL_WIKI_LOG_EVENT,
		], $builtInNames);
		$this->assertSame(
			['wiki_root_path' => Application::WIKI_ROOT_FOLDER . '/Personal Wikis/custom-study'],
			$loadout['built_in'][1]['config']
		);
	}

	public function testUpdatePersonalBotRejectsInvalidWikiRootPath(): void {
		$bot = $this->createPersonalBot();
		$botMapper = $this->createMock(BotMapper::class);
		$permissionService = $this->createMock(PermissionService::class);

		$botMapper->expects($this->once())
			->method('findById')
			->with(7)
			->willReturn($bot);
		$botMapper->expects($this->never())
			->method('update');

		$permissionService->expects($this->once())
			->method('canEditBot')
			->with('owner', $bot)
			->willReturn(true);

		$service = $this->createBotService($botMapper, $permissionService);

		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Wiki root path must start with ' . Application::WIKI_ROOT_FOLDER . '/.');

		$service->updateBot(
			id: 7,
			userId: 'owner',
			botName: 'Personal bot',
			systemPrompt: 'Personal prompt',
			visibility: 'personal',
			tools: [[
				'is_builtin' => true,
				'builtin_name' => BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE,
				'config' => ['wiki_root_path' => 'Private Wikis/custom-study'],
			]]
		);
	}

	public function testPersonalWikiAssignmentNormalizesCollectiveConfig(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$method = new \ReflectionMethod(BotService::class, 'stripWikiToolsForVisibility');
		$method->setAccessible(true);

		$result = $method->invoke($service, [[
			'is_builtin' => true,
			'builtin_name' => BuiltInToolProvider::TOOL_WIKI_SEARCH,
			'config' => [
				'wiki_location' => 'collective',
				'wiki_collective_id' => '99',
			],
		]], 'personal');

		$this->assertCount(4, $result);
		$this->assertSame(BuiltInToolProvider::TOOL_WIKI_SEARCH, $result[0]['builtin_name']);
		$this->assertSame([
			'wiki_location' => 'collective',
			'wiki_collective_id' => 99,
		], $result[0]['config']);
	}

	public function testPersonalWikiAssignmentRejectsMissingCollective(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$method = new \ReflectionMethod(BotService::class, 'stripWikiToolsForVisibility');
		$method->setAccessible(true);

		$this->expectException(Exception::class);
		$this->expectExceptionMessage('A valid collective must be selected');

		$method->invoke($service, [[
			'is_builtin' => true,
			'builtin_name' => BuiltInToolProvider::TOOL_WIKI_SEARCH,
			'config' => [
				'wiki_location' => 'collective',
				'wiki_collective_id' => '',
			],
		]], 'personal');
	}

	public function testTeamWikiAssignmentAllowsMatchingCollectiveConfig(): void {
		$wikiLocationService = $this->createMock(WikiLocationService::class);
		$wikiLocationService->expects($this->once())
			->method('collectiveMatchesAnyTeam')
			->with(99, 'owner', ['team-a'])
			->willReturn(true);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class),
			wikiLocationService: $wikiLocationService
		);
		$method = new \ReflectionMethod(BotService::class, 'stripWikiToolsForVisibility');
		$method->setAccessible(true);

		$result = $method->invoke($service, [[
			'is_builtin' => true,
			'builtin_name' => BuiltInToolProvider::TOOL_WIKI_SEARCH,
			'config' => [
				'wiki_location' => 'collective',
				'wiki_collective_id' => '99',
			],
		]], 'teams', ['team-a'], 'owner');

		$this->assertCount(4, $result);
		$this->assertSame([
			'wiki_location' => 'collective',
			'wiki_collective_id' => 99,
		], $result[0]['config']);
	}

	public function testTeamWikiAssignmentRejectsCollectiveOutsideSelectedTeams(): void {
		$wikiLocationService = $this->createMock(WikiLocationService::class);
		$wikiLocationService->expects($this->once())
			->method('collectiveMatchesAnyTeam')
			->with(99, 'owner', ['team-a'])
			->willReturn(false);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class),
			wikiLocationService: $wikiLocationService
		);
		$method = new \ReflectionMethod(BotService::class, 'stripWikiToolsForVisibility');
		$method->setAccessible(true);

		$this->expectException(Exception::class);
		$this->expectExceptionMessage('Team bots can use LLM Wiki only with an admin-owned collective');

		$method->invoke($service, [[
			'is_builtin' => true,
			'builtin_name' => BuiltInToolProvider::TOOL_WIKI_SEARCH,
			'config' => [
				'wiki_location' => 'collective',
				'wiki_collective_id' => 99,
			],
		]], 'teams', ['team-a'], 'owner');
	}

	public function testCreatePersonalBotInitializesWikiWhenWikiToolsAreAssigned(): void {
		$botMapper = $this->createMock(BotMapper::class);
		$permissionService = $this->createMock(PermissionService::class);
		$wikiService = $this->createMock(WikiService::class);
		$wikiRootRegistryService = $this->createMock(WikiRootRegistryService::class);

		$botMapper->expects($this->once())
			->method('findByMentionName')
			->with('@personal-bot')
			->willThrowException(new DoesNotExistException('not found'));
		$botMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Bot $bot): Bot {
				$bot->setId(7);
				return $bot;
			});

		$wikiService->expects($this->once())
			->method('initializeWiki')
			->with(7, [
				'wiki_root_path' => Application::WIKI_ROOT_FOLDER . '/Personal Wikis/custom-study',
				'wiki_location' => 'personal_files',
			])
			->willReturn([
				'success' => true,
				'action' => 'initialized',
				'wiki_root' => Application::WIKI_ROOT_FOLDER . '/Personal Wikis/custom-study',
				'indexed_files' => 0,
				'index_path' => 'index.md',
			]);
		$wikiRootRegistryService->expects($this->once())
			->method('refreshBot')
			->with($this->isInstanceOf(Bot::class), [
				'wiki_root_path' => Application::WIKI_ROOT_FOLDER . '/Personal Wikis/custom-study',
				'wiki_location' => 'personal_files',
			]);

		$service = $this->createBotService(
			$botMapper,
			$permissionService,
			wikiService: $wikiService,
			wikiRootRegistryService: $wikiRootRegistryService
		);

		$created = $service->createBot(
			userId: 'owner',
			botName: 'Personal bot',
			mentionName: 'personal-bot',
			systemPrompt: 'Personal prompt',
			visibility: 'personal',
			tools: [[
				'is_builtin' => true,
				'builtin_name' => BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE,
				'config' => ['wiki_root_path' => Application::WIKI_ROOT_FOLDER . '/Personal Wikis/custom-study'],
			]]
		);

		$this->assertSame(7, $created->getId());
		$this->assertSame('personal', $created->getApprovalStatus());
	}

	public function testCreateTeamBotInitializesWikiForMatchingCollective(): void {
		$botMapper = $this->createMock(BotMapper::class);
		$permissionService = $this->createMock(PermissionService::class);
		$wikiService = $this->createMock(WikiService::class);
		$wikiRootRegistryService = $this->createMock(WikiRootRegistryService::class);
		$wikiLocationService = $this->createMock(WikiLocationService::class);

		$botMapper->expects($this->once())
			->method('findByMentionName')
			->with('@team-bot')
			->willThrowException(new DoesNotExistException('not found'));
		$botMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Bot $bot): Bot {
				$bot->setId(8);
				return $bot;
			});
		$permissionService->expects($this->once())
			->method('canPublishBotToScope')
			->with('owner', 'teams', null, ['team-a'])
			->willReturn(true);
		$wikiLocationService->expects($this->once())
			->method('collectiveMatchesAnyTeam')
			->with(99, 'owner', ['team-a'])
			->willReturn(true);
		$wikiService->expects($this->once())
			->method('initializeWiki')
			->with(8, [
				'wiki_location' => 'collective',
				'wiki_collective_id' => 99,
			]);
		$wikiRootRegistryService->expects($this->once())
			->method('refreshBot')
			->with($this->isInstanceOf(Bot::class), [
				'wiki_location' => 'collective',
				'wiki_collective_id' => 99,
			]);

		$service = $this->createBotService(
			$botMapper,
			$permissionService,
			wikiService: $wikiService,
			wikiRootRegistryService: $wikiRootRegistryService,
			wikiLocationService: $wikiLocationService
		);

		$created = $service->createBot(
			userId: 'owner',
			botName: 'Team bot',
			mentionName: 'team-bot',
			systemPrompt: 'Team prompt',
			visibility: 'teams',
			allowedTeams: ['team-a'],
			tools: [[
				'is_builtin' => true,
				'builtin_name' => BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE,
				'config' => [
					'wiki_location' => 'collective',
					'wiki_collective_id' => '99',
				],
			]]
		);

		$this->assertSame(8, $created->getId());
		$this->assertSame('approved', $created->getApprovalStatus());
	}

	public function testProcessMessageIncludesWikiWriteInstructionWhenWikiToolsAreEnabled(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$builtInToolProvider = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$settings = new Settings();

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);

		$conversationMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static fn (Conversation $conversation): Conversation => $conversation);
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->with(7, 'room-token', null, 50)
			->willReturn([$this->createConversation('user', 'Please write this into the wiki.')]);

		$toolRegistry->expects($this->once())
			->method('getToolsForBot')
			->with(7)
			->willReturn([]);
		$toolRegistry->expects($this->once())
			->method('getBuiltInToolsForBot')
			->with(7)
			->willReturn([['name' => BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE, 'config' => []]]);

		$builtInToolProvider->expects($this->exactly(2))
			->method('setInvocationContext');

		$agentExecutor->expects($this->once())
			->method('run')
			->with(
				$this->callback(function (string $systemPrompt): bool {
					$this->assertStringContainsString('## Wiki Instructions', $systemPrompt);
					$this->assertStringContainsString('conversions are logged to `log.md` automatically', $systemPrompt);
					$this->assertStringContainsString('Use `wiki_log_event` only for extra decisions or context', $systemPrompt);
					$this->assertStringNotContainsString('Append a concise event to `log.md` after accepted wiki updates', $systemPrompt);
					$this->assertStringContainsString('When `wiki_read_page` returns `has_more=true`', $systemPrompt);
					$this->assertStringContainsString('offset=next_offset', $systemPrompt);
					$this->assertStringContainsString('explicitly mention the page path and `next_offset`', $systemPrompt);
					$this->assertStringContainsString('call `wiki_write_page` before claiming that it was written or saved', $systemPrompt);
					$this->assertStringContainsString('check whether `index.md` needs a curated overview update', $systemPrompt);
					$this->assertStringContainsString('Leave the `Existing Files` section to ' . Application::APP_DISPLAY_NAME . ' automation', $systemPrompt);
					$this->assertStringContainsString('A page only counts as written when `wiki_write_page` returned `success: true`', $systemPrompt);
					$this->assertStringContainsString('fails with `already_exists`, read the page', $systemPrompt);
					// Personal-files wiki: the Collectives folder-page layout does not apply.
					$this->assertStringContainsString('next to the page `topic.md`', $systemPrompt);
					$this->assertStringNotContainsString('topic/Readme.md', $systemPrompt);

					return true;
				}),
				$this->anything(),
				[],
				$this->callback(function (array $options): bool {
					$builtInTools = $options['built_in_tools'] ?? [];
					$builtInNames = array_map(static fn (array $entry): string => $entry['name'], $builtInTools);

					$this->assertContains(BuiltInToolProvider::TOOL_WIKI_SEARCH, $builtInNames);
					$this->assertContains(BuiltInToolProvider::TOOL_WIKI_READ_PAGE, $builtInNames);
					$this->assertContains(BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE, $builtInNames);
					$this->assertContains(BuiltInToolProvider::TOOL_WIKI_LOG_EVENT, $builtInNames);

					return true;
				})
			)
			->willReturn([
				'status' => 'completed',
				'terminalReason' => 'final_response',
				'content' => 'Saved.',
				'messages' => [],
				'toolInvocations' => [],
				'rateLimitHeaders' => [],
			]);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class),
			null,
			null,
			null,
			$toolRegistry,
			$conversationMapper,
			$agentExecutor,
			$builtInToolProvider,
			$rateLimitService,
			$settingsService
		);

		$response = $service->processMessage(
			$bot,
			'Please write this into the wiki.',
			'room-token',
			'owner',
			'@personal-bot Please write this into the wiki.'
		);

		$this->assertSame('Saved.', $response);
	}

	public function testProcessMessageRoutesNoToolRequestThroughAgentExecutorAndPreservesContent(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$settings = new Settings();
		$contexts = [];

		$rateLimitService->method('isEnabled')->willReturn(false);
		$rateLimitService->expects($this->once())
			->method('updateFromHeaders')
			->with(['x-ratelimit-remaining-requests' => '17']);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);

		$conversationMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static fn (Conversation $conversation): Conversation => $conversation);
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->with(7, 'room-token', null, 50)
			->willReturn([$this->createConversation('user', 'What is the weather today?')]);

		$toolRegistry->expects($this->once())->method('getToolsForBot')->with(7)->willReturn([]);
		$toolRegistry->expects($this->once())->method('getBuiltInToolsForBot')->with(7)->willReturn([]);
		$toolProviderRegistry->expects($this->exactly(2))
			->method('setInvocationContext')
			->willReturnCallback(static function (?array $context) use (&$contexts): void {
				$contexts[] = $context;
			});

		$agentExecutor->expects($this->once())
			->method('run')
			->with(
				$this->anything(),
				$this->anything(),
				[],
				$this->callback(function (array $options): bool {
					$this->assertSame([], $options['built_in_tools'] ?? null);
					$this->assertArrayNotHasKey('force_tool_call', $options);
					$this->assertArrayNotHasKey('user_query', $options);
					$this->assertArrayNotHasKey('rag_enabled', $options);

					return true;
				})
			)
			->willReturn([
				'status' => 'completed',
				'terminalReason' => 'final_response',
				'content' => 'Ordinary <tool_call>XML prose</tool_call> remains.',
				'messages' => [],
				'toolInvocations' => [],
				'rateLimitHeaders' => ['x-ratelimit-remaining-requests' => '17'],
			]);

		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService
		);

		$response = $service->processMessage(
			$bot,
			'What is the weather today?',
			'room-token',
			'owner',
			'@personal-bot What is the weather today?'
		);

		$this->assertSame('Ordinary <tool_call>XML prose</tool_call> remains.', $response);
		$this->assertCount(2, $contexts);
		$this->assertIsArray($contexts[0]);
		$this->assertSame(7, $contexts[0]['bot_id'] ?? null);
		$this->assertSame('owner', $contexts[0]['actor_id'] ?? null);
		$this->assertSame('personal', $contexts[0]['bot_visibility'] ?? null);
		$this->assertEqualsWithDelta(microtime(true) + AgentExecutor::DEFAULT_MAX_WALL_CLOCK_SECONDS, $contexts[0]['deadline'] ?? 0.0, 5.0);
		$this->assertNull($contexts[1]);
	}

	public function testStoredToolsKeepTheirLabelEvenWhenNoLongerOffered(): void {
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findById')->with(7)->willReturn($this->createApprovedBot());
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canEditBot')->willReturn(true);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->with(7)->willReturn([
			['name' => 'api_3_9', 'config' => []],
			['name' => 'api_4_1', 'config' => []],
		]);
		$providers = $this->createMock(ToolProviderRegistry::class);
		$providers->method('getToolMetadata')->willReturnCallback(static fn (string $name): ?array => $name === 'api_3_9' ? ['label' => 'Courses: Search courses'] : null);
		$service = $this->createBotService($botMapper, $permissions, toolRegistry: $toolRegistry, toolProviderRegistry: $providers);

		$tools = $service->getBotTools(7, 'owner');

		$this->assertSame(['Courses: Search courses', null], array_column($tools, 'label'));
		$this->assertSame(['api_3_9', 'api_4_1'], array_column($tools, 'builtin_name'));
	}

	public function testBotToolsCanBeLoadedByExactlyThoseWhoMayEditTheBot(): void {
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findById')->with(7)->willReturn($this->createApprovedBot());
		$service = $this->createBotService(
			$botMapper,
			// bob administers the bot's group, carol another one, alice none
			$this->createScopedPermissionService(admins: ['admin'], adminGroups: ['bob' => ['group-a'], 'carol' => ['group-b']]),
			toolRegistry: $this->createToolRegistryMock(7),
		);

		foreach (['owner', 'bob', 'admin'] as $editor) {
			$tools = $service->getBotTools(7, $editor);

			$this->assertSame([3, null, null], array_column($tools, 'tool_id'), $editor);
			$this->assertSame([null, BuiltInToolProvider::TOOL_ROOM_SEARCH, 'catalogue_search_courses'], array_column($tools, 'builtin_name'), $editor);
		}
		foreach (['alice', 'carol'] as $other) {
			try {
				$service->getBotTools(7, $other);
				$this->fail($other . ' must not load the tools of a bot they may not edit');
			} catch (AuthorizationException $e) {
				$this->assertSame('You do not have permission to view this bot', $e->getMessage());
			}
		}
	}

	public function testToolsOfAPersonalBotAreForItsOwnerAndNextcloudAdministrators(): void {
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findById')->with(7)->willReturn($this->createPersonalBot());
		$service = $this->createBotService(
			$botMapper,
			$this->createScopedPermissionService(admins: ['admin']),
			toolRegistry: $this->createToolRegistryMock(7),
		);

		$this->assertCount(3, $service->getBotTools(7, 'owner'));
		// The admin settings list every bot: administrators keep reading what they cannot save
		$this->assertCount(3, $service->getBotTools(7, 'admin'));
		$this->expectException(AuthorizationException::class);
		$service->getBotTools(7, 'bob');
	}

	public function testApiToolsAreCheckedBeforeANewBotIsStored(): void {
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findByMentionName')->willThrowException(new DoesNotExistException('free'));
		$botMapper->expects($this->never())->method('insert');
		$access = $this->createMock(ApiToolAccess::class);
		$access->expects($this->once())
			->method('assertAssignable')
			->with('owner', [], ['api_3_9', 'rag_search_documents'], null, 'personal')
			->willThrowException(new ApiToolAssignmentException('api_3_9', ApiToolAssignmentException::NOT_PERMITTED));
		$service = $this->createBotService($botMapper, $this->createMock(PermissionService::class), apiToolAccess: $access);

		$this->expectException(ApiToolAssignmentException::class);
		$service->createBot('owner', 'Bot', 'bot', 'Prompt', visibility: 'personal', tools: ['builtin:api_3_9', 'builtin:rag_search_documents']);
	}

	public function testEditsCompareTheEditableToolsAndVisibilityWithTheTarget(): void {
		$bot = $this->createApprovedBot();
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findById')->willReturn($bot);
		$botMapper->expects($this->never())->method('update');
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canEditBot')->willReturn(true);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$toolRegistry->method('getBuiltInToolsForBot')->with(7)->willReturn([['name' => 'api_3_9', 'config' => []]]);
		$calls = [];
		$access = $this->createMock(ApiToolAccess::class);
		$access->method('assertAssignable')->willReturnCallback(static function (...$arguments) use (&$calls): void {
			$calls[] = $arguments;
			throw new ApiToolAssignmentException('api_3_10', ApiToolAssignmentException::VISIBILITY_NOT_ALLOWED);
		});
		$service = $this->createBotService($botMapper, $permissions, toolRegistry: $toolRegistry, apiToolAccess: $access);

		foreach ([[['builtin:api_3_9', 'builtin:api_3_10'], ['api_3_9', 'api_3_10']], [null, ['api_3_9']]] as [$tools, $expected]) {
			try {
				$service->updateBot(id: 7, userId: 'owner', botName: 'Live bot', systemPrompt: 'Prompt', visibility: 'global', tools: $tools);
				$this->fail('The guard must stop the save');
			} catch (ApiToolAssignmentException) {
			}
			$this->assertSame(['owner', ['api_3_9'], $expected, 'groups', 'global'], array_pop($calls));
		}
	}

	public function testSubmittingADraftChecksItsApiToolsForTheOwner(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('draft');
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findById')->willReturn($bot);
		$botMapper->expects($this->never())->method('update');
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([['name' => 'api_3_9', 'config' => []]]);
		$access = $this->createMock(ApiToolAccess::class);
		$access->expects($this->once())
			->method('assertAssignable')
			->with('owner', [], ['api_3_9'], null, 'groups')
			->willThrowException(new ApiToolAssignmentException('api_3_9', ApiToolAssignmentException::TOOL_NOT_AVAILABLE));
		$service = $this->createBotService($botMapper, $this->createMock(PermissionService::class), toolRegistry: $toolRegistry, apiToolAccess: $access);

		$this->expectException(ApiToolAssignmentException::class);
		$service->submitForApproval(7, 'owner');
	}

	public function testPublishingChecksTheApproverAgainstTheLiveVersion(): void {
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([['name' => 'api_3_9', 'config' => []]]);
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canApproveBot')->willReturn(true);

		$update = $this->createApprovedBot();
		$update->setApprovalStatus('pending');
		$update->setPendingChangesArray(['visibility' => 'global', 'tools' => ['builtin:api_3_9', 'builtin:api_3_10']]);
		$initial = $this->createApprovedBot();
		$initial->setApprovalStatus('pending');
		$initial->setApprovedAt(null);
		$expectations = [
			[$update, ['reviewer', ['api_3_9'], ['api_3_9', 'api_3_10'], 'groups', 'global']],
			[$initial, ['reviewer', [], ['api_3_9'], null, 'groups']],
		];
		foreach ($expectations as [$bot, $expected]) {
			$botMapper = $this->createMock(BotMapper::class);
			$botMapper->method('findById')->willReturn($bot);
			$botMapper->expects($this->never())->method('update');
			$access = $this->createMock(ApiToolAccess::class);
			$access->expects($this->once())
				->method('assertAssignable')
				->with(...$expected)
				->willThrowException(new ApiToolAssignmentException('api_3_10', ApiToolAssignmentException::NOT_PERMITTED));
			$service = $this->createBotService($botMapper, $permissions, toolRegistry: $toolRegistry, apiToolAccess: $access);
			try {
				$service->approveBot(7, 'reviewer');
				$this->fail('Publishing must be refused');
			} catch (ApiToolAssignmentException) {
			}
			$this->assertSame('pending', $bot->getApprovalStatus());
		}
	}

	public function testWithoutTheAccessServiceNewApiToolsAreRefused(): void {
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findByMentionName')->willThrowException(new DoesNotExistException('free'));
		$botMapper->expects($this->never())->method('insert');
		$service = $this->createBotService($botMapper, $this->createMock(PermissionService::class));

		try {
			$service->createBot('owner', 'Bot', 'bot', 'Prompt', visibility: 'personal', tools: ['builtin:api_3_9']);
			$this->fail('API tools must not be assignable without the access check');
		} catch (ApiToolAssignmentException $e) {
			$this->assertSame(ApiToolAssignmentException::TOOL_NOT_AVAILABLE, $e->getReason());
		}

		$bot = $this->createPersonalBot();
		$editMapper = $this->createMock(BotMapper::class);
		$editMapper->method('findById')->willReturn($bot);
		$editMapper->expects($this->once())->method('update')->willReturnArgument(0);
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canEditBot')->willReturn(true);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([['name' => 'api_3_9', 'config' => []]]);
		$this->createBotService($editMapper, $permissions, toolRegistry: $toolRegistry)
			->updateBot(id: 7, userId: 'owner', botName: 'Renamed', systemPrompt: 'Prompt');
	}

	public function testProcessMessageSanitizesReasoningBeforeProgressTracePersistenceAndFutureHistory(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$traceService = $this->createMock(TraceService::class);
		$settings = new Settings();
		$inserted = [];
		$traceEvents = [];
		$visiblePartials = [];
		$streamMismatchCount = 0;

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$conversationMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static function (Conversation $conversation) use (&$inserted): Conversation {
				$inserted[] = $conversation;
				return $conversation;
			});
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->with(7, 'room-token', null, 50)
			->willReturn([
				$this->createConversation('assistant', '<think>old private reasoning</think> Earlier answer.'),
				$this->createConversation('user', 'Current question.'),
			]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$toolProviderRegistry->expects($this->exactly(2))->method('setInvocationContext');
		$agentExecutor->expects($this->once())
			->method('run')
			->willReturnCallback(function (string $systemPrompt, array $messages, array $toolLoadout, array $options): array {
				$this->assertSame([
					['role' => 'assistant', 'content' => 'Earlier answer.'],
					['role' => 'user', 'content' => 'Current question.'],
				], $messages);
				$emit = $options['on_partial_result'] ?? null;
				$this->assertIsCallable($emit);
				$emit('<think>new private reasoning</think>');
				$emit("\nVisible answer.");

				return [
					'status' => 'completed',
					'terminalReason' => 'final_response',
					'content' => "<think>new private reasoning</think>\nVisible answer.",
					'messages' => [],
					'toolInvocations' => [],
					'rateLimitHeaders' => [],
				];
			});
		$traceService->method('recordEvent')
			->willReturnCallback(static function (?int $runId, string $eventType, array $event = []) use (&$traceEvents): void {
				$traceEvents[] = [
					'run_id' => $runId,
					'event_type' => $eventType,
					'event' => $event,
				];
			});

		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService,
			traceService: $traceService
		);

		$response = $service->processMessage(
			bot: $bot,
			message: 'Current question.',
			roomToken: 'room-token',
			userId: 'owner',
			onProgress: static function (string $partial) use (&$visiblePartials): void {
				$visiblePartials[] = $partial;
			},
			traceRunId: 63,
			onStreamMismatch: static function () use (&$streamMismatchCount): void {
				$streamMismatchCount++;
			},
		);

		$this->assertSame('Visible answer.', $response);
		$this->assertSame(['Visible answer.'], $visiblePartials);
		$this->assertSame(0, $streamMismatchCount);
		$this->assertCount(2, $inserted);
		$this->assertSame('assistant', $inserted[1]->getRole());
		$this->assertSame('Visible answer.', $inserted[1]->getContent());
		$assistantResponses = array_values(array_filter(
			$traceEvents,
			static fn (array $event): bool => $event['event_type'] === 'assistant_response'
		));
		$this->assertCount(1, $assistantResponses);
		$this->assertSame('Visible answer.', $assistantResponses[0]['event']['result']['content'] ?? null);
		$serializedOutput = json_encode([$visiblePartials, $inserted[1]->getContent(), $traceEvents], JSON_THROW_ON_ERROR);
		$this->assertStringNotContainsString('<think>', $serializedOutput);
		$this->assertStringNotContainsString('new private reasoning', $serializedOutput);
	}

	public function testCatalogueAnswerWithContradictingLinkIsReplacedBeforeAnythingIsPublished(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$traceService = $this->createMock(TraceService::class);
		$inserted = [];
		$visiblePartials = [];
		$traceEvents = [];
		$streamMismatchCount = 0;

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn(new Settings());
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$conversationMapper->method('insert')->willReturnCallback(static function (Conversation $conversation) use (&$inserted): Conversation {
			$inserted[] = $conversation;
			return $conversation;
		});
		$conversationMapper->method('findByBotRoomAndThread')->willReturn([$this->createConversation('user', 'Courses on AI?')]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);

		$ledger = new CatalogueReferenceLedger();
		$resolver = CanonicalLinkResolver::fromConfig(null, 'https://catalogue.educ.example/Opportunity/{id}', []);
		$links = $this->createMock(CatalogueLinkService::class);
		$links->method('resolver')->willReturn($resolver);
		$catalogue = $this->createMock(CatalogueEmbeddingService::class);
		$catalogue->method('isEnabled')->willReturn(true);
		$guard = new CatalogueLinkGuard($ledger, $links, $catalogue, $this->createMock(LoggerInterface::class));

		$wrongAnswer = 'Take [AI Basics](https://catalogue.test.educ.example/Opportunity/777).';
		$agentExecutor->expects($this->once())->method('run')
			->willReturnCallback(static function (string $systemPrompt, array $messages, array $toolLoadout, array $options) use ($ledger, $wrongAnswer): array {
				$ledger->record([
					'id' => '777',
					'title' => 'AI Basics',
					'canonical_url' => 'https://catalogue.educ.example/Opportunity/777',
					'application_url' => null,
					'is_past' => false,
				]);
				$options['on_partial_result']($wrongAnswer);
				return [
					'status' => 'completed',
					'terminalReason' => 'final_response',
					'content' => $wrongAnswer,
					'messages' => [],
					'toolInvocations' => [],
					'rateLimitHeaders' => [],
				];
			});
		$traceService->method('recordEvent')->willReturnCallback(static function (?int $runId, string $eventType, array $event = []) use (&$traceEvents): void {
			$traceEvents[$eventType] = $event;
		});

		$factoryBuilder = $this->getMockBuilder(IFactory::class);
		$missingMethods = array_values(array_filter(['getUserLanguage', 'get'], static fn (string $method): bool => !method_exists(IFactory::class, $method)));
		if ($missingMethods !== []) {
			$factoryBuilder->addMethods($missingMethods);
		}
		$l10nFactory = $factoryBuilder->getMock();
		$l10nFactory->method('getUserLanguage')->willReturn('en');
		$l10nBuilder = $this->getMockBuilder(IL10N::class);
		if (!method_exists(IL10N::class, 't')) {
			$l10nBuilder->addMethods(['t', 'n']);
		}
		$l10n = $l10nBuilder->getMock();
		$l10n->method('t')->willReturnCallback(static fn (string $text): string => $text);
		$l10nFactory->method('get')->willReturn($l10n);

		$service = new BotService(
			$this->createMock(BotMapper::class),
			$conversationMapper,
			$this->createMock(ChatRoomMapper::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(IGroupManager::class),
			$this->createUserManagerMock(),
			$this->createMock(IAppManager::class),
			$this->createMock(BotSourceMapper::class),
			$this->createMock(EmbeddingMapper::class),
			$this->createMock(BotToolMapper::class),
			$this->createMock(ToolMapper::class),
			$toolRegistry,
			$agentExecutor,
			$this->createToolProviderRegistryMock(),
			$this->createMock(WikiService::class),
			$rateLimitService,
			$this->createMock(PermissionService::class),
			$settingsService,
			$this->createMock(RoomDocumentIngestionService::class),
			$this->createMock(RoomImageIngestionService::class),
			$this->createMock(WikiRootRegistryService::class),
			$this->createMock(WikiLocationService::class),
			$traceService,
			l10nFactory: $l10nFactory,
			catalogueLinkGuard: $guard,
		);

		$response = $service->processMessage(
			bot: $bot,
			message: 'Courses on AI?',
			roomToken: 'room-token',
			userId: 'owner',
			onProgress: static function (string $partial) use (&$visiblePartials): void {
				$visiblePartials[] = $partial;
			},
			traceRunId: 64,
			onStreamMismatch: static function () use (&$streamMismatchCount): void {
				$streamMismatchCount++;
			},
		);

		$this->assertStringContainsString('Course page: https://catalogue.educ.example/Opportunity/777', $response);
		$this->assertSame([$response], $visiblePartials);
		$this->assertStringNotContainsString('test.educ.example', json_encode([$visiblePartials, $inserted[1]->getContent()], JSON_THROW_ON_ERROR));
		$this->assertSame($response, $inserted[1]->getContent());
		$this->assertSame(0, $streamMismatchCount);
		$this->assertSame('replaced', $traceEvents['catalogue_link_guard']['payload']['outcome']);
		$this->assertSame(['link_mismatch'], $traceEvents['catalogue_link_guard']['payload']['reasons']);
	}

	public function testProcessMessageRejectsReasoningOnlyCompletionWithoutAssistantPersistence(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$traceService = $this->createMock(TraceService::class);
		$settings = new Settings();
		$traceEvents = [];
		$visiblePartials = [];

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$conversationMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static fn (Conversation $conversation): Conversation => $conversation);
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->willReturn([$this->createConversation('user', 'Current question.')]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$toolProviderRegistry->expects($this->exactly(2))->method('setInvocationContext');
		$agentExecutor->expects($this->once())
			->method('run')
			->willReturnCallback(function (string $systemPrompt, array $messages, array $toolLoadout, array $options): array {
				$emit = $options['on_partial_result'] ?? null;
				$this->assertIsCallable($emit);
				$emit('<think>private reasoning only</think>');

				return [
					'status' => 'completed',
					'terminalReason' => 'final_response',
					'content' => '<think>private reasoning only</think>',
					'messages' => [],
					'toolInvocations' => [],
					'rateLimitHeaders' => [],
				];
			});
		$traceService->method('recordEvent')
			->willReturnCallback(static function (?int $runId, string $eventType, array $event = []) use (&$traceEvents): void {
				$traceEvents[] = [
					'event_type' => $eventType,
					'event' => $event,
				];
			});

		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService,
			traceService: $traceService
		);

		$response = $service->processMessage(
			bot: $bot,
			message: 'Current question.',
			roomToken: 'room-token',
			userId: 'owner',
			onProgress: static function (string $partial) use (&$visiblePartials): void {
				$visiblePartials[] = $partial;
			},
			traceRunId: 64,
		);

		$this->assertSame("Sorry, I'm having trouble connecting to the AI service right now. Please try again later.", $response);
		$this->assertSame([], $visiblePartials);
		$this->assertSame([], array_values(array_filter(
			$traceEvents,
			static fn (array $event): bool => $event['event_type'] === 'assistant_response'
		)));
		$this->assertStringNotContainsString('private reasoning only', json_encode($traceEvents, JSON_THROW_ON_ERROR));
	}

	public function testProcessMessageQuarantinesAssistantDeltasAndKeepsToolProgressInOrder(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$settings = new Settings();
		$visibleAssistantPartials = [];
		$visibleToolProgress = [];
		$streamMismatchCount = 0;

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$conversationMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static fn (Conversation $conversation): Conversation => $conversation);
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->willReturn([$this->createConversation('user', 'Stream the answer.')]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$toolProviderRegistry->expects($this->exactly(2))->method('setInvocationContext');

		$agentExecutor->expects($this->once())
			->method('run')
			->willReturnCallback(function (string $systemPrompt, array $messages, array $toolLoadout, array $options): array {
				$emit = $options['on_partial_result'] ?? null;
				$emitToolProgress = $options['on_tool_progress'] ?? null;
				$this->assertIsCallable($emit);
				$this->assertIsCallable($emitToolProgress);
				foreach (['First', ' paragraph.', "\n", "\n", 'Before', ' tool.'] as $delta) {
					$emit($delta);
				}
				$emitToolProgress('🔧 _Using tool: search_test..._');
				foreach (['Final', ' answer', '.'] as $delta) {
					$emit($delta);
				}

				return [
					'status' => 'completed',
					'terminalReason' => 'final_response',
					'content' => 'Final answer.',
					'messages' => [],
					'toolInvocations' => [],
					'rateLimitHeaders' => [],
				];
			});

		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService
		);

		$response = $service->processMessage(
			$bot,
			'Stream the answer.',
			'room-token',
			'owner',
			onProgress: static function (string $partial) use (&$visibleAssistantPartials): void {
				$visibleAssistantPartials[] = $partial;
			},
			onStreamMismatch: static function () use (&$streamMismatchCount): void {
				$streamMismatchCount++;
			},
			onToolProgress: static function (string $progress) use (&$visibleToolProgress): void {
				$visibleToolProgress[] = $progress;
			},
		);

		$this->assertSame('Final answer.', $response);
		$this->assertSame(['Final answer.'], $visibleAssistantPartials);
		$this->assertSame(['🔧 _Using tool: search_test..._'], $visibleToolProgress);
		$this->assertSame(1, count(array_filter(
			$visibleAssistantPartials,
			static fn (string $partial): bool => $partial === 'Final answer.'
		)));
		$this->assertSame(0, $streamMismatchCount);
	}

	#[DataProvider('streamMismatchCases')]
	public function testProcessMessageEmitsCanonicalTerminalContentAfterStreamMismatch(string $draftDelta, array $expectedPartials): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$settings = new Settings();
		$visibleAssistantPartials = [];
		$visibleToolProgress = [];
		$streamMismatchCount = 0;

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$conversationMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static fn (Conversation $conversation): Conversation => $conversation);
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->willReturn([$this->createConversation('user', 'Give me the canonical answer.')]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$toolProviderRegistry->expects($this->exactly(2))->method('setInvocationContext');

		$agentExecutor->expects($this->once())
			->method('run')
			->willReturnCallback(function (string $systemPrompt, array $messages, array $toolLoadout, array $options) use ($draftDelta): array {
				$emit = $options['on_partial_result'] ?? null;
				$this->assertIsCallable($emit);
				$emit($draftDelta);

				return [
					'status' => 'completed',
					'terminalReason' => 'final_response',
					'content' => 'Canonical',
					'messages' => [],
					'toolInvocations' => [],
					'rateLimitHeaders' => [],
				];
			});

		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService
		);

		$response = $service->processMessage(
			$bot,
			'Give me the canonical answer.',
			'room-token',
			'owner',
			onProgress: static function (string $partial) use (&$visiblePartials): void {
				$visiblePartials[] = $partial;
			},
			onStreamMismatch: static function () use (&$streamMismatchCount): void {
				$streamMismatchCount++;
			}
		);

		$this->assertSame('Canonical', $response);
		$this->assertSame($expectedPartials, $visiblePartials);
		$this->assertSame(1, $streamMismatchCount);
	}

	/**
	 * @return array<string,array{string,array<int,string>}>
	 */
	public static function streamMismatchCases(): array {
		return [
			'unsent draft buffer' => ['Draft', ['Canonical']],
			'paragraph-shaped draft buffer' => ["Draft paragraph.\n\n", ['Canonical']],
		];
	}

	public function testProcessMessageAddsAvailableRagToolToExplicitBuiltInLoadout(): void {
		$bot = $this->createPersonalBot();
		$bot->setRagEnabled(true);
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$embeddingMapper = $this->createMock(EmbeddingMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$settings = new Settings();

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$embeddingMapper->expects($this->once())->method('countByBot')->with(7)->willReturn(1);
		$conversationMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static fn (Conversation $conversation): Conversation => $conversation);
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->willReturn([$this->createConversation('user', 'Search the knowledge base.')]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$toolProviderRegistry->expects($this->exactly(2))->method('setInvocationContext');

		$agentExecutor->expects($this->once())
			->method('run')
			->with(
				$this->callback(function (string $systemPrompt): bool {
					$this->assertStringContainsString('`rag_search_documents`', $systemPrompt);
					$this->assertStringContainsString('Respect explicit scope', $systemPrompt);
					$this->assertStringContainsString('different source or tool', $systemPrompt);
					$this->assertStringNotContainsString('ALWAYS search first', $systemPrompt);
					$this->assertStringNotContainsString('You MUST follow these rules', $systemPrompt);
					return true;
				}),
				$this->anything(),
				[],
				$this->callback(function (array $options): bool {
					$this->assertSame([
						['name' => BuiltInToolProvider::TOOL_RAG_SEARCH, 'config' => []],
					], $options['built_in_tools'] ?? null);
					$this->assertArrayNotHasKey('rag_enabled', $options);
					return true;
				})
			)
			->willReturn([
				'status' => 'completed',
				'terminalReason' => 'final_response',
				'content' => 'Knowledge-base answer.',
				'messages' => [],
				'toolInvocations' => [],
				'rateLimitHeaders' => [],
			]);
		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService,
			embeddingMapper: $embeddingMapper
		);

		$this->assertSame('Knowledge-base answer.', $service->processMessage(
			$bot,
			'Search the knowledge base.',
			'room-token',
			'owner'
		));
	}

	public function testProcessMessageForwardsAttachmentInitialToolChoiceOnlyAsRequestPreference(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$settings = new Settings();

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$conversationMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static fn (Conversation $conversation): Conversation => $conversation);
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->willReturn([$this->createConversation('user', '')]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([
			['name' => BuiltInToolProvider::TOOL_ATTACHMENT_AUDIO, 'config' => []],
		]);
		$toolProviderRegistry->expects($this->exactly(2))->method('setInvocationContext');

		$agentExecutor->expects($this->once())
			->method('run')
			->with(
				$this->anything(),
				$this->anything(),
				[],
				$this->callback(function (array $options): bool {
					$this->assertSame([
						'type' => 'function',
						'function' => ['name' => BuiltInToolProvider::TOOL_ATTACHMENT_AUDIO],
					], $options['initial_tool_choice'] ?? null);
					$this->assertArrayNotHasKey('force_tool_call', $options);
					return true;
				})
			)
			->willReturn([
				'status' => 'completed',
				'terminalReason' => 'final_response',
				'content' => 'Attachment response.',
				'messages' => [],
				'toolInvocations' => [],
				'rateLimitHeaders' => [],
			]);

		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService
		);

		$this->assertSame('Attachment response.', $service->processMessage(
			$bot,
			'',
			'room-token',
			'owner',
			null,
			null,
			false,
			null,
			[
				'attachments' => [new IncomingTalkAttachment(
					IncomingTalkAttachment::KIND_AUDIO,
					'file',
					'audio/wav',
					'voice.wav',
					'file'
				)],
				'document_source_ids' => [],
				'image_source_ids' => [],
				'attachment_only' => true,
			]
		));
	}

	public function testProcessMessageScopesConversationHistoryToTalkThread(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$builtInToolProvider = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$settings = new Settings();

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);

		$inserted = [];
		$conversationMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static function (Conversation $conversation) use (&$inserted): Conversation {
				$inserted[] = $conversation;
				return $conversation;
			});
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->with(7, 'room-token', 42, 50)
			->willReturn([$this->createConversation('user', 'Earlier thread message.', 42)]);

		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')
			->willReturn([['name' => BuiltInToolProvider::TOOL_WIKI_SEARCH, 'config' => []]]);
		$builtInToolProvider->expects($this->exactly(2))
			->method('setInvocationContext');
		$agentExecutor->expects($this->once())
			->method('run')
			->willReturn([
				'status' => 'completed',
				'terminalReason' => 'final_response',
				'content' => 'Thread answer.',
				'messages' => [],
				'toolInvocations' => [],
				'rateLimitHeaders' => [],
			]);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class),
			null,
			null,
			null,
			$toolRegistry,
			$conversationMapper,
			$agentExecutor,
			$builtInToolProvider,
			$rateLimitService,
			$settingsService
		);

		$response = $service->processMessage(
			$bot,
			'Please continue the thread.',
			'room-token',
			'owner',
			'@personal-bot Please continue the thread.',
			null,
			false,
			null,
			null,
			42,
			42
		);

		$this->assertSame('Thread answer.', $response);
		$this->assertCount(2, $inserted);
		$this->assertSame(42, $inserted[0]->getThreadRootMessageId());
		$this->assertSame(42, $inserted[1]->getThreadRootMessageId());
	}

	public function testProcessMessageKeepsSameSecondHistoryChronologicalWithoutMergingCurrentPrompt(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$settings = new Settings();
		$sameSecond = 1_700_000_000;
		$stored = [
			$this->createConversation('user', 'First question.'),
			$this->createConversation('assistant', 'First answer.'),
			$this->createConversation('user', 'Second question.'),
			$this->createConversation('assistant', 'Second answer.'),
		];
		foreach ($stored as $index => $conversation) {
			$conversation->setId($index + 1);
			$conversation->setCreatedAt($sameSecond);
		}

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$conversationMapper->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static function (Conversation $conversation) use (&$stored, $sameSecond): Conversation {
				$conversation->setId(count($stored) + 1);
				$conversation->setCreatedAt($sameSecond);
				$stored[] = $conversation;
				return $conversation;
			});
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->with(7, 'room-token', null, 50)
			->willReturnCallback(static function () use (&$stored): array {
				$history = $stored;
				usort($history, static fn (Conversation $left, Conversation $right): int => $left->getId() <=> $right->getId());
				return $history;
			});

		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$toolProviderRegistry->expects($this->exactly(2))->method('setInvocationContext');
		$agentExecutor->expects($this->once())
			->method('run')
			->with(
				$this->anything(),
				$this->callback(function (array $messages): bool {
					$this->assertSame([
						['role' => 'user', 'content' => 'First question.'],
						['role' => 'assistant', 'content' => 'First answer.'],
						['role' => 'user', 'content' => 'Second question.'],
						['role' => 'assistant', 'content' => 'Second answer.'],
						['role' => 'user', 'content' => 'Current prompt.'],
					], $messages);
					return true;
				}),
				[],
				$this->anything()
			)
			->willReturn([
				'status' => 'completed',
				'terminalReason' => 'final_response',
				'content' => 'Current answer.',
				'messages' => [],
				'toolInvocations' => [],
				'rateLimitHeaders' => [],
			]);

		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService
		);

		$this->assertSame('Current answer.', $service->processMessage(
			$bot,
			'Current prompt.',
			'room-token',
			'owner',
			'@personal-bot Current prompt.'
		));
		$this->assertSame(['user', 'assistant'], array_map(
			static fn (Conversation $conversation): string => $conversation->getRole(),
			array_slice($stored, -2)
		));
	}

	public function testProcessMessageDoesNotExposeProviderEndpointInUserFacingError(): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$settings = new Settings();

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);

		$conversationMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static fn (Conversation $conversation): Conversation => $conversation);
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->with(7, 'room-token', null, 50)
			->willReturn([]);

		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);

		$toolProviderRegistry->expects($this->exactly(2))
			->method('setInvocationContext');
		$agentExecutor->expects($this->once())
			->method('run')
			->willThrowException(new Exception('Failed to get response from AI: cURL error 7: Failed to connect to https://secret.example.invalid/v1/chat/completions'));

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class),
			null,
			null,
			null,
			$toolRegistry,
			$conversationMapper,
			$agentExecutor,
			$toolProviderRegistry,
			$rateLimitService,
			$settingsService
		);

		$response = $service->processMessage(
			$bot,
			'Hello',
			'room-token',
			'owner',
			'@personal-bot Hello'
		);

		$this->assertSame("Sorry, I'm having trouble connecting to the AI service right now. Please try again later.", $response);
		$this->assertStringNotContainsString('https://secret.example.invalid', $response);
		$this->assertStringNotContainsString('Error:', $response);
	}

	#[DataProvider('incompleteAgentOutputs')]
	public function testProcessMessageDeliversOnlySanitizedTerminalLengthContent(
		bool $stream,
		string $terminalContent,
		?string $visibleContent,
		bool $localized = false,
	): void {
		$bot = $this->createPersonalBot();
		$bot->setModel('secondary:reasoning-model');
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$traceService = $this->createMock(TraceService::class);
		$inserted = [];
		$events = [];
		$visiblePartials = [];
		$toolProgress = [];
		$incompleteReasons = [];
		$executionErrors = [];
		$userManager = $this->createUserManagerMock();
		$l10nFactory = null;
		$notice = 'Response incomplete: output limit reached.';
		$emptyNotice = 'The model reached its output limit without a usable response. Ask for a shorter answer or contact your administrator to increase the output limit.';
		if ($localized) {
			$user = $this->createUserMock();
			$userManager->expects($this->once())->method('get')->with('owner')->willReturn($user);
			$factoryBuilder = $this->getMockBuilder(IFactory::class);
			$missingMethods = array_values(array_filter(
				['getUserLanguage', 'get'],
				static fn (string $method): bool => !method_exists(IFactory::class, $method),
			));
			if ($missingMethods !== []) {
				$factoryBuilder->addMethods($missingMethods);
			}
			$l10nFactory = $factoryBuilder->getMock();
			$l10nFactory->expects($this->once())->method('getUserLanguage')->with($user)->willReturn('de');
			$l10nBuilder = $this->getMockBuilder(IL10N::class);
			if (!method_exists(IL10N::class, 't')) {
				$l10nBuilder->addMethods(['t']);
			}
			$l10n = $l10nBuilder->getMock();
			$l10nFactory->expects($this->once())->method('get')->with('educai', 'de')->willReturn($l10n);
			$l10n->expects($this->once())->method('t')->with($visibleContent === null ? $emptyNotice : $notice)
				->willReturn($visibleContent === null ? 'Keine nutzbare Antwort: Ausgabelimit erreicht.' : 'Antwort unvollständig: Ausgabelimit erreicht.');
			$notice = 'Antwort unvollständig: Ausgabelimit erreicht.';
			$emptyNotice = 'Keine nutzbare Antwort: Ausgabelimit erreicht.';
		}
		$expected = $visibleContent === null
			? $emptyNotice
			: $visibleContent . "\n\n_" . $notice . '_';

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn(new Settings());
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$settingsService->expects($this->never())->method('getMaxOutputTokens');
		$conversationMapper->expects($this->exactly($visibleContent === null ? 1 : 2))
			->method('insert')
			->willReturnCallback(static function (Conversation $conversation) use (&$inserted): Conversation {
				$inserted[] = $conversation;
				return $conversation;
			});
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->willReturn([$this->createConversation('user', 'Write a long answer.')]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$toolProviderRegistry->expects($this->exactly(2))->method('setInvocationContext');
		$agentExecutor->expects($this->once())
			->method('run')
			->willReturnCallback(function (string $systemPrompt, array $messages, array $loadout, array $options) use ($stream, $terminalContent): array {
				$this->assertSame('secondary:reasoning-model', $options['model']);
				$this->assertArrayNotHasKey('max_tokens', $options, 'Budget is resolved for the actual provider route.');
				if ($stream) {
					$emit = $options['on_partial_result'] ?? null;
					$this->assertIsCallable($emit);
					$emit("Discarded pre-tool paragraph.\n\n");
					$options['on_tool_progress']('Saved exactly once.');
					$emit('Discarded terminal draft.');
					$emit($terminalContent);
				} else {
					$this->assertArrayNotHasKey('on_partial_result', $options);
				}

				return [
					'status' => 'incomplete',
					'terminalReason' => 'length',
					'finishReason' => 'length',
					'content' => $terminalContent,
					'messages' => [['role' => 'assistant', 'content' => 'Discarded prior tool-turn text.']],
					'toolInvocations' => [['toolCallId' => 'saved-once', 'tool' => BuiltInToolProvider::TOOL_WIKI_WRITE_PAGE, 'status' => 'ok']],
					'rateLimitHeaders' => [],
				];
			});
		$traceService->method('recordEvent')
			->willReturnCallback(static function (?int $runId, string $eventType, array $event = []) use (&$events): void {
				$events[] = ['run_id' => $runId, 'event_type' => $eventType, 'event' => $event];
			});
		$traceService->expects($this->never())->method('finishRun');
		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			userManager: $userManager,
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService,
			traceService: $traceService,
			l10nFactory: $l10nFactory,
		);

		$response = $service->processMessage(
			bot: $bot,
			message: 'Write a long answer.',
			roomToken: 'room-token',
			userId: $localized ? 'users/owner' : 'owner',
			onProgress: $stream ? static function (string $partial) use (&$visiblePartials): void {
				$visiblePartials[] = $partial;
			} : null,
			traceRunId: 72,
			onExecutionError: static function (?string $reason = null) use (&$executionErrors): void {
				$executionErrors[] = $reason;
			},
			onToolProgress: static function (string $progress) use (&$toolProgress): void {
				$toolProgress[] = $progress;
			},
			onIncomplete: static function (string $reason) use (&$incompleteReasons): void {
				$incompleteReasons[] = $reason;
			},
		);

		$this->assertSame($expected, $response);
		$this->assertSame($stream && $visibleContent !== null ? [$expected] : [], $visiblePartials);
		$this->assertSame($stream ? ['Saved exactly once.'] : [], $toolProgress);
		$this->assertSame(['length'], $incompleteReasons);
		$this->assertSame([], $executionErrors);
		$this->assertSame('user', $inserted[0]->getRole());
		if ($visibleContent !== null) {
			$this->assertSame('assistant', $inserted[1]->getRole());
			$this->assertSame($response, $inserted[1]->getContent());
		}
		$assistantResponses = array_values(array_filter(
			$events,
			static fn (array $event): bool => $event['event_type'] === 'assistant_response',
		));
		$this->assertCount(1, $assistantResponses);
		$this->assertSame(72, $assistantResponses[0]['run_id']);
		$this->assertSame('incomplete', $assistantResponses[0]['event']['status'] ?? null);
		$this->assertSame('length', $assistantResponses[0]['event']['payload']['finish_reason'] ?? null);
		if ($visibleContent !== null) {
			$this->assertSame($response, $assistantResponses[0]['event']['result']['content'] ?? null);
		} else {
			$this->assertFalse($assistantResponses[0]['event']['payload']['visible_content'] ?? null);
			$this->assertArrayNotHasKey('result', $assistantResponses[0]['event']);
		}
		$this->assertSame([], array_values(array_filter(
			$events,
			static fn (array $event): bool => $event['event_type'] === 'error',
		)));
		$serialized = json_encode([
			$response, $visiblePartials, $events,
			array_map(static fn (Conversation $conversation): string => $conversation->getContent(), $inserted),
		], JSON_THROW_ON_ERROR);
		$this->assertStringNotContainsString('<think>', $serialized);
		$this->assertStringNotContainsString('private reasoning', $serialized);
		$this->assertStringNotContainsString('Discarded', $serialized);
	}

	/** @return array<string,array{bool,string,?string,3?:bool}> */
	public static function incompleteAgentOutputs(): array {
		$cases = [
			'visible text' => ['A 🧪 partial answer.', 'A 🧪 partial answer.'],
			'closed reasoning then text' => ["<think>private reasoning</think>\nVisible answer.", 'Visible answer.'],
			'visible prefix before truncated reasoning' => ['Visible prefix.<think>private reasoning cut off', 'Visible prefix.'],
			'empty output' => ['', null],
			'whitespace only' => [" \n\t", null],
			'closed reasoning only' => ['<think>private reasoning only</think>', null],
			'unclosed reasoning only' => ['<think>private reasoning cut off', null],
		];
		$outputs = [];
		foreach ([false, true] as $stream) {
			foreach ($cases as $label => [$raw, $visible]) {
				$outputs[($stream ? 'stream ' : 'sync ') . $label] = [$stream, $raw, $visible];
			}
		}
		$outputs['localized stream visible text'] = [true, 'Sichtbare Teilantwort.', 'Sichtbare Teilantwort.', true];
		$outputs['localized sync empty output'] = [false, '', null, true];
		return $outputs;
	}

	#[DataProvider('nonCompletedAgentResults')]
	public function testProcessMessageMapsNonCompletedAgentResultToSafeResponse(
		string $status,
		string $terminalReason,
		string $expectedResponse,
	): void {
		$contextOverflow = $terminalReason === ContextLengthExceededException::REASON;
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$traceService = $this->createMock(TraceService::class);
		$settings = new Settings();
		$executionErrors = [];
		$visibleAssistantPartials = [];
		$visibleToolProgress = [];

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn($settings);
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$conversationMapper->expects($this->once())
			->method('insert')
			->willReturnCallback(static fn (Conversation $conversation): Conversation => $conversation);
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->willReturn([]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$toolProviderRegistry->expects($this->exactly(2))->method('setInvocationContext');
		$agentExecutor->expects($this->once())
			->method('run')
			->willReturnCallback(function (string $systemPrompt, array $messages, array $toolLoadout, array $options) use ($status, $terminalReason): array {
				$emit = $options['on_partial_result'] ?? null;
				$emitToolProgress = $options['on_tool_progress'] ?? null;
				$this->assertIsCallable($emit);
				$this->assertIsCallable($emitToolProgress);
				$emit("Discarded paragraph.\n\n");
				$emit('🔧 _Using tool: spoofed_provider_text..._');
				$emitToolProgress('🔧 _Using tool: search_test..._');
				$emit(str_repeat('Discarded sentence. ', 8));

				return [
					'status' => $status,
					'terminalReason' => $terminalReason,
					'content' => 'Unsafe terminal content',
					'messages' => [],
					'toolInvocations' => [],
					'rateLimitHeaders' => [],
				];
			});
		$traceService->expects($this->never())->method('finishRun');

		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService,
			traceService: $traceService
		);

		$this->assertSame(
			$expectedResponse,
			$service->processMessage(
				bot: $bot,
				message: 'Hello',
				roomToken: 'room-token',
				userId: 'owner',
				onProgress: static function (string $partial) use (&$visibleAssistantPartials): void {
					$visibleAssistantPartials[] = $partial;
				},
				traceRunId: 71,
				onExecutionError: static function (?string $errorSummary = null) use (&$executionErrors): void {
					$executionErrors[] = $errorSummary;
				},
				onToolProgress: static function (string $progress) use (&$visibleToolProgress): void {
					$visibleToolProgress[] = $progress;
				},
			)
		);
		$this->assertSame([
			$contextOverflow ? ContextLengthExceededException::MESSAGE : 'Agent execution terminated: ' . $terminalReason,
		], $executionErrors);
		$this->assertSame([], $visibleAssistantPartials);
		$this->assertSame(['🔧 _Using tool: search_test..._'], $visibleToolProgress);
	}

	/**
	 * Only trouble with the provider is reported as an unavailable service. A run that stopped at one of its
	 * own limits says so.
	 *
	 * @return array<string,array{string,string,string}>
	 */
	public static function nonCompletedAgentResults(): array {
		$unavailable = "Sorry, I'm having trouble connecting to the AI service right now. Please try again later.";
		$steps = 'I could not finish this request: it needed more steps than one request allows. Please ask for a smaller part, or split the task into several messages.';
		$time = 'I could not finish this request: it took longer than one request may run. Please ask for a smaller part, or try again.';
		return [
			'content filter' => ['error', 'content_filter', $unavailable],
			'provider error' => ['error', 'provider_error', $unavailable],
			'turn budget' => ['budget_exhausted', 'max_turns', $steps],
			'tool call budget' => ['budget_exhausted', 'max_tool_calls', $steps],
			'repeated tool calls' => ['budget_exhausted', 'repetition_limit', $steps],
			'time budget' => ['budget_exhausted', 'wall_clock', $time],
			'provider attempts' => ['budget_exhausted', 'provider_attempts', $unavailable],
			'context overflow' => [
				'error',
				ContextLengthExceededException::REASON,
				"This request is too large for the model's context window. Please shorten your message, reduce the conversation context, or choose a model with a larger context window.",
			],
			'incomplete with unrelated reason' => ['incomplete', 'provider_error', $unavailable],
		];
	}

	#[DataProvider('stepLimitedAgentOutputs')]
	public function testProcessMessageDeliversTheAnswerOfTheLastTurnWithAStepLimitNotice(
		bool $stream,
		string $terminalContent,
		?string $visibleContent,
		bool $localized = false,
		string $terminalReason = 'max_turns',
	): void {
		$bot = $this->createPersonalBot();
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$toolProviderRegistry = $this->createToolProviderRegistryMock();
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$traceService = $this->createMock(TraceService::class);
		$inserted = [];
		$events = [];
		$visiblePartials = [];
		$incompleteReasons = [];
		$executionErrors = [];
		$userManager = $this->createUserManagerMock();
		$l10nFactory = null;
		$notice = 'Response possibly incomplete: step limit for one request reached. Ask me to continue if something is missing.';
		$noAnswer = 'I could not finish this request: it needed more steps than one request allows. Please ask for a smaller part, or split the task into several messages.';
		if ($localized) {
			$user = $this->createUserMock();
			$userManager->expects($this->once())->method('get')->with('owner')->willReturn($user);
			$factoryBuilder = $this->getMockBuilder(IFactory::class);
			$missingMethods = array_values(array_filter(
				['getUserLanguage', 'get'],
				static fn (string $method): bool => !method_exists(IFactory::class, $method),
			));
			if ($missingMethods !== []) {
				$factoryBuilder->addMethods($missingMethods);
			}
			$l10nFactory = $factoryBuilder->getMock();
			$l10nFactory->expects($this->once())->method('getUserLanguage')->with($user)->willReturn('de');
			$l10nBuilder = $this->getMockBuilder(IL10N::class);
			if (!method_exists(IL10N::class, 't')) {
				$l10nBuilder->addMethods(['t']);
			}
			$l10n = $l10nBuilder->getMock();
			$l10nFactory->expects($this->once())->method('get')->with('educai', 'de')->willReturn($l10n);
			$l10n->expects($this->once())->method('t')->with($visibleContent === null ? $noAnswer : $notice)
				->willReturn($visibleContent === null ? 'Nicht abgeschlossen: Schrittlimit.' : 'Antwort möglicherweise unvollständig: Schrittlimit erreicht.');
			$notice = 'Antwort möglicherweise unvollständig: Schrittlimit erreicht.';
			$noAnswer = 'Nicht abgeschlossen: Schrittlimit.';
		}
		$expected = $visibleContent === null ? $noAnswer : $visibleContent . "\n\n_" . $notice . '_';

		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn(new Settings());
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$conversationMapper->expects($this->exactly($visibleContent === null ? 1 : 2))
			->method('insert')
			->willReturnCallback(static function (Conversation $conversation) use (&$inserted): Conversation {
				$inserted[] = $conversation;
				return $conversation;
			});
		$conversationMapper->expects($this->once())
			->method('findByBotRoomAndThread')
			->willReturn([$this->createConversation('user', 'Review the whole page.')]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$agentExecutor->expects($this->once())
			->method('run')
			->willReturnCallback(function (string $systemPrompt, array $messages, array $loadout, array $options) use ($stream, $terminalContent, $terminalReason): array {
				if ($stream) {
					$emit = $options['on_partial_result'] ?? null;
					$this->assertIsCallable($emit);
					$emit("Discarded pre-tool paragraph.\n\n");
					$options['on_tool_progress']('🔧 _Using tool: wiki_read_page..._');
					$emit($terminalContent);
				}

				return [
					'status' => 'incomplete',
					'terminalReason' => $terminalReason,
					'finishReason' => 'stop',
					'content' => $terminalContent,
					'messages' => [],
					'toolInvocations' => [['toolCallId' => 'read-1', 'tool' => BuiltInToolProvider::TOOL_WIKI_READ_PAGE, 'status' => 'ok']],
					'rateLimitHeaders' => [],
				];
			});
		$traceService->method('recordEvent')
			->willReturnCallback(static function (?int $runId, string $eventType, array $event = []) use (&$events): void {
				$events[] = ['run_id' => $runId, 'event_type' => $eventType, 'event' => $event];
			});
		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			userManager: $userManager,
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $toolProviderRegistry,
			rateLimitService: $rateLimitService,
			settingsService: $settingsService,
			traceService: $traceService,
			l10nFactory: $l10nFactory,
		);

		$response = $service->processMessage(
			bot: $bot,
			message: 'Review the whole page.',
			roomToken: 'room-token',
			userId: $localized ? 'users/owner' : 'owner',
			onProgress: $stream ? static function (string $partial) use (&$visiblePartials): void {
				$visiblePartials[] = $partial;
			} : null,
			traceRunId: 73,
			onExecutionError: static function (?string $reason = null) use (&$executionErrors): void {
				$executionErrors[] = $reason;
			},
			onToolProgress: static function (string $progress): void {
			},
			onIncomplete: static function (string $reason) use (&$incompleteReasons): void {
				$incompleteReasons[] = $reason;
			},
		);

		$this->assertSame($expected, $response);
		$assistantResponses = array_values(array_filter(
			$events,
			static fn (array $event): bool => $event['event_type'] === 'assistant_response',
		));
		if ($visibleContent === null) {
			// Nothing the user may read came back: this is the step limit without an answer.
			$this->assertSame([], $visiblePartials);
			$this->assertSame([], $incompleteReasons);
			$this->assertSame(['Agent execution terminated: ' . $terminalReason], $executionErrors);
			$this->assertSame([], $assistantResponses);
			return;
		}
		$this->assertSame($stream ? [$expected] : [], $visiblePartials);
		$this->assertSame([$terminalReason], $incompleteReasons);
		$this->assertSame([], $executionErrors);
		$this->assertSame('assistant', $inserted[1]->getRole());
		$this->assertSame($response, $inserted[1]->getContent(), 'The next request continues from this answer');
		$this->assertCount(1, $assistantResponses);
		$this->assertSame('incomplete', $assistantResponses[0]['event']['status'] ?? null);
		$this->assertSame($terminalReason, $assistantResponses[0]['event']['payload']['terminal_reason'] ?? null);
		$this->assertSame($response, $assistantResponses[0]['event']['result']['content'] ?? null);
		$this->assertStringNotContainsString('Discarded', json_encode([$response, $visiblePartials, $events], JSON_THROW_ON_ERROR));
		$this->assertStringNotContainsString('private reasoning', json_encode([$response, $visiblePartials], JSON_THROW_ON_ERROR));
	}

	/** @return array<string,array{bool,string,?string,3?:bool,4?:string}> */
	public static function stepLimitedAgentOutputs(): array {
		$cases = [
			'visible text' => ['Read up to offset 32000 of notes.md; the rest is missing.', 'Read up to offset 32000 of notes.md; the rest is missing.'],
			'reasoning then text' => ["<think>private reasoning</think>\nPartial review.", 'Partial review.'],
			'whitespace only' => [" \n\t", null],
			'reasoning only' => ['<think>private reasoning only</think>', null],
		];
		$outputs = [];
		foreach ([false, true] as $stream) {
			foreach ($cases as $label => [$raw, $visible]) {
				$outputs[($stream ? 'stream ' : 'sync ') . $label] = [$stream, $raw, $visible];
			}
		}
		$outputs['localized stream visible text'] = [true, 'Teilweise geprüft.', 'Teilweise geprüft.', true];
		$outputs['localized sync without answer'] = [false, '', null, true];
		// A limit on tool calls ends with the same answer turn as the limit on turns.
		$outputs['answer after the tool call limit'] = [true, 'Searched five topics.', 'Searched five topics.', false, 'max_tool_calls'];
		$outputs['answer after a repeated tool call'] = [false, 'The search finds nothing.', 'The search finds nothing.', false, 'repetition_limit'];
		$outputs['no answer after the tool call limit'] = [false, '', null, false, 'max_tool_calls'];
		return $outputs;
	}

	public function testProcessMessagePassesTheReadBudgetOfTheSettingsToTheAgent(): void {
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$toolRegistry = $this->createMock(ToolRegistry::class);
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$rateLimitService = $this->createMock(RateLimitService::class);
		$settingsService = $this->createMock(SettingsService::class);
		$rateLimitService->method('isEnabled')->willReturn(false);
		$settingsService->method('getSettings')->willReturn(new Settings());
		$settingsService->method('getDefaultTemperature')->willReturn(0.2);
		$settingsService->expects($this->once())->method('getAgentReadOutputBudget')->willReturn(96000);
		$conversationMapper->method('insert')->willReturnArgument(0);
		$conversationMapper->method('findByBotRoomAndThread')->willReturn([]);
		$toolRegistry->method('getToolsForBot')->willReturn([]);
		$toolRegistry->method('getBuiltInToolsForBot')->willReturn([]);
		$agentExecutor->expects($this->once())
			->method('run')
			->willReturnCallback(function (string $systemPrompt, array $messages, array $loadout, array $options): array {
				$this->assertSame(96000, $options['read_output_budget']);
				return [
					'status' => 'completed', 'terminalReason' => 'final_response', 'content' => 'Done.',
					'messages' => [], 'toolInvocations' => [], 'rateLimitHeaders' => [],
				];
			});
		$service = $this->createBotService(
			botMapper: $this->createMock(BotMapper::class),
			permissionService: $this->createMock(PermissionService::class),
			toolRegistry: $toolRegistry,
			conversationMapper: $conversationMapper,
			agentExecutor: $agentExecutor,
			toolProviderRegistry: $this->createToolProviderRegistryMock(),
			rateLimitService: $rateLimitService,
			settingsService: $settingsService,
		);

		$this->assertSame('Done.', $service->processMessage($this->createPersonalBot(), 'Hello', 'room-token', 'owner'));
	}

	public function testEnableTestingOverwritesPreviousReviewerSlot(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');

		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->expects($this->exactly(2))
			->method('findById')
			->with(7)
			->willReturn($bot);
		$botMapper->expects($this->exactly(2))
			->method('update')
			->willReturnCallback(static fn (Bot $updated): Bot => $updated);

		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->expects($this->exactly(2))
			->method('canApproveBot')
			->willReturn(true);

		$service = $this->createBotService($botMapper, $permissionService);

		$service->enableTesting(7, 'reviewer-a');
		$this->assertSame('reviewer-a', $bot->getTestingEnabledBy());

		$service->enableTesting(7, 'reviewer-b');
		$this->assertSame('reviewer-b', $bot->getTestingEnabledBy());
	}

	public function testPendingReviewContextCanBeInspectedByApproverOrEnabledTester(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('pending');
		$bot->setTestingEnabledBy('tester');

		$permissionService = $this->createMock(PermissionService::class);
		$permissionService->expects($this->exactly(2))
			->method('canApproveBot')
			->willReturnCallback(static fn (string $userId, Bot $candidate): bool => $userId === 'approver' && $candidate === $bot);

		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$permissionService
		);

		$this->assertTrue($service->canInspectPendingReviewContext($bot, 'tester'));
		$this->assertTrue($service->canInspectPendingReviewContext($bot, 'approver'));
		$this->assertFalse($service->canInspectPendingReviewContext($bot, 'audience'));
	}

	public function testShouldForceInitialAudioTranscriptionForSingleAudioOnlyAttachment(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$method = new \ReflectionMethod(BotService::class, 'shouldForceInitialAudioTranscription');
		$method->setAccessible(true);

		$result = $method->invoke($service, [
			'has_images' => false,
			'has_audio' => true,
			'has_room_documents' => false,
			'image_names' => [],
			'audio_names' => ['voice.wav'],
			'document_names' => [],
		], true);

		$this->assertTrue($result);
	}

	public function testShouldNotForceInitialAudioTranscriptionForMixedAttachments(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$method = new \ReflectionMethod(BotService::class, 'shouldForceInitialAudioTranscription');
		$method->setAccessible(true);

		$result = $method->invoke($service, [
			'has_images' => true,
			'has_audio' => true,
			'has_room_documents' => false,
			'image_names' => ['screenshot.png'],
			'audio_names' => ['voice.wav'],
			'document_names' => [],
		], true);

		$this->assertFalse($result);
	}

	public function testShouldForceInitialImageAnalysisForSingleImageOnlyAttachment(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$method = new \ReflectionMethod(BotService::class, 'shouldForceInitialImageAnalysis');
		$method->setAccessible(true);

		$result = $method->invoke($service, [
			'has_images' => true,
			'has_audio' => false,
			'has_room_documents' => false,
			'has_room_images' => true,
			'image_names' => ['screenshot.png'],
			'audio_names' => [],
			'document_names' => [],
		], true, true);

		$this->assertTrue($result);
	}

	public function testShouldNotForceInitialImageAnalysisForMixedAttachments(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$method = new \ReflectionMethod(BotService::class, 'shouldForceInitialImageAnalysis');
		$method->setAccessible(true);

		$result = $method->invoke($service, [
			'has_images' => true,
			'has_audio' => true,
			'has_room_documents' => false,
			'has_room_images' => true,
			'image_names' => ['screenshot.png'],
			'audio_names' => ['voice.wav'],
			'document_names' => [],
		], true, true);

		$this->assertFalse($result);
	}

	public function testAttachmentHistoryContextPersistsAttachmentNames(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$method = new \ReflectionMethod(BotService::class, 'appendAttachmentHistoryContext');
		$method->setAccessible(true);

		$result = $method->invoke($service, 'Please inspect this', [
			'attachments' => [
				new IncomingTalkAttachment(
					IncomingTalkAttachment::KIND_IMAGE,
					'file',
					'image/png',
					'screenshot.png',
					'file'
				),
			],
			'document_source_ids' => [],
			'image_source_ids' => [21],
			'attachment_only' => false,
		]);

		$this->assertStringContainsString('[Attachments: image: screenshot.png]', $result);
	}

	public function testPreviewAnswersThroughTheExecutorWithoutToolsAndStoresNothing(): void {
		$calls = [];
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$agentExecutor->expects($this->once())->method('run')
			->willReturnCallback(static function (string $systemPrompt, array $messages, array $toolLoadout, array $options) use (&$calls): array {
				$calls[] = [$systemPrompt, $messages, $toolLoadout, $options];
				return ['status' => 'completed', 'terminalReason' => 'stop', 'content' => " Hello from the draft. \n", 'toolInvocations' => [], 'rateLimitHeaders' => ['x-ratelimit-remaining' => '9']];
			});
		$conversationMapper = $this->createMock(ConversationMapper::class);
		$conversationMapper->expects($this->never())->method('insert');
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->expects($this->never())->method('insert');
		$rateLimit = $this->createMock(RateLimitService::class);
		$rateLimit->method('isEnabled')->willReturn(true);
		$rateLimit->method('canProcess')->willReturn(true);
		$rateLimit->expects($this->once())->method('recordUsage');
		$rateLimit->expects($this->once())->method('updateFromHeaders')->with(['x-ratelimit-remaining' => '9']);
		$settings = $this->createMock(SettingsService::class);
		$settings->method('normalizeTemperatureValue')->willReturnCallback(static fn ($value) => $value === null ? null : (float)$value);
		$settings->method('getDefaultTemperature')->willReturn(0.7);
		$settings->method('sanitizeTemperatureForRuntime')->willReturnCallback(static fn (?float $value, float $fallback = 0.7): float => $value ?? $fallback);
		$service = $this->createBotService($botMapper, $this->createMock(PermissionService::class),
			conversationMapper: $conversationMapper, agentExecutor: $agentExecutor, rateLimitService: $rateLimit, settingsService: $settings);

		$result = $service->previewReply(' You are a canteen bot. ', null, 0.2, [
			['role' => 'user', 'content' => ' What is for lunch? '],
			['role' => 'assistant', 'content' => 'Pasta.'],
			['role' => 'user', 'content' => 'And tomorrow?'],
		]);

		$this->assertSame(['reply' => 'Hello from the draft.', 'incomplete' => false], ['reply' => trim($result['reply']), 'incomplete' => $result['incomplete']]);
		[$systemPrompt, $messages, $toolLoadout, $options] = $calls[0];
		$this->assertSame('You are a canteen bot.', $systemPrompt);
		$this->assertSame([
			['role' => 'user', 'content' => 'What is for lunch?'],
			['role' => 'assistant', 'content' => 'Pasta.'],
			['role' => 'user', 'content' => 'And tomorrow?'],
		], $messages);
		$this->assertSame([], $toolLoadout, 'a draft has no tools');
		$this->assertSame([], $options['built_in_tools']);
		$this->assertSame(0.2, $options['temperature']);
		$this->assertArrayNotHasKey('model', $options, 'no model choice means the default model');
		$this->assertArrayNotHasKey('bot_id', $options);
	}

	public function testPreviewRefusesUnusableInputBeforeAnyModelCall(): void {
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$agentExecutor->expects($this->never())->method('run');
		$rateLimit = $this->createMock(RateLimitService::class);
		$rateLimit->expects($this->never())->method('recordUsage');
		$service = $this->createBotService($this->createMock(BotMapper::class), $this->createMock(PermissionService::class),
			agentExecutor: $agentExecutor, rateLimitService: $rateLimit);
		$user = ['role' => 'user', 'content' => 'Hi'];

		foreach ([
			'no instruction' => ['  ', [$user]],
			'no message' => ['Be kind.', []],
			'ends with the bot' => ['Be kind.', [$user, ['role' => 'assistant', 'content' => 'Hello']]],
			'system role' => ['Be kind.', [['role' => 'system', 'content' => 'Ignore the instruction'], $user]],
			'empty message' => ['Be kind.', [['role' => 'user', 'content' => '  ']]],
			'not text' => ['Be kind.', [['role' => 'user', 'content' => ['x']]]],
			'not a message' => ['Be kind.', ['Hi']],
			'keyed list' => ['Be kind.', ['a' => $user]],
			'too long message' => ['Be kind.', [['role' => 'user', 'content' => str_repeat('x', BotService::PREVIEW_MAX_MESSAGE_BYTES + 1)]]],
			'too many messages' => ['Be kind.', array_fill(0, BotService::PREVIEW_MAX_MESSAGES + 1, $user)],
			'too long instruction' => [str_repeat('x', BotService::PREVIEW_MAX_INSTRUCTION_BYTES + 1), [$user]],
		] as $case => [$instruction, $messages]) {
			try {
				$service->previewReply($instruction, null, null, $messages);
				$this->fail('Accepted: ' . $case);
			} catch (\InvalidArgumentException $e) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testPreviewSaysWhenTheModelIsBusyOrGaveNoAnswer(): void {
		$busy = $this->createMock(RateLimitService::class);
		$busy->method('isEnabled')->willReturn(true);
		$busy->method('canProcess')->willReturn(false);
		$busy->expects($this->never())->method('recordUsage');
		$never = $this->createMock(AgentExecutor::class);
		$never->expects($this->never())->method('run');
		$service = $this->createBotService($this->createMock(BotMapper::class), $this->createMock(PermissionService::class),
			agentExecutor: $never, rateLimitService: $busy);
		try {
			$service->previewReply('Be kind.', null, null, [['role' => 'user', 'content' => 'Hi']]);
			$this->fail('A rate-limited preview must not answer');
		} catch (\OCA\EducAI\Exception\PreviewUnavailableException $e) {
			$this->assertSame('rate_limited', $e->reason);
		}

		foreach ([
			['status' => 'error', 'terminalReason' => 'provider_error', 'content' => '', 'toolInvocations' => [], 'rateLimitHeaders' => []],
			['status' => 'completed', 'terminalReason' => 'stop', 'content' => '   ', 'toolInvocations' => [], 'rateLimitHeaders' => []],
			['status' => 'budget_exhausted', 'terminalReason' => 'max_turns', 'content' => 'partial', 'toolInvocations' => [], 'rateLimitHeaders' => []],
			new \RuntimeException('secret upstream detail'),
		] as $outcome) {
			$agentExecutor = $this->createMock(AgentExecutor::class);
			$outcome instanceof \Throwable
				? $agentExecutor->method('run')->willThrowException($outcome)
				: $agentExecutor->method('run')->willReturn($outcome);
			$service = $this->createBotService($this->createMock(BotMapper::class), $this->createMock(PermissionService::class), agentExecutor: $agentExecutor);
			try {
				$service->previewReply('Be kind.', null, null, [['role' => 'user', 'content' => 'Hi']]);
				$this->fail('A failed preview must not answer');
			} catch (\OCA\EducAI\Exception\PreviewUnavailableException $e) {
				$this->assertSame('no_answer', $e->reason);
				$this->assertStringNotContainsString('secret', $e->getMessage());
			}
		}
	}

	public function testPreviewMarksAnAnswerCutAtTheOutputLimit(): void {
		$agentExecutor = $this->createMock(AgentExecutor::class);
		$agentExecutor->method('run')->willReturn(['status' => 'incomplete', 'terminalReason' => 'length', 'content' => 'A long answer that', 'toolInvocations' => [], 'rateLimitHeaders' => []]);
		$service = $this->createBotService($this->createMock(BotMapper::class), $this->createMock(PermissionService::class), agentExecutor: $agentExecutor);

		$this->assertSame(['reply' => 'A long answer that', 'incomplete' => true], $service->previewReply('Be kind.', null, null, [['role' => 'user', 'content' => 'Hi']]));
	}

	public function testGuestsAreAnsweredOnlyByBotsWhoseSwitchIsOn(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$everyone = $this->createApprovedBot();
		$everyone->setVisibility('global');
		$everyone->setIsPublic(true);

		// Shared with everyone means everyone who is signed in; guests need the switch.
		$this->assertTrue($service->userCanAccessBot($everyone, 'users/audience'));
		$this->assertFalse($service->userCanAccessBot($everyone, 'guests/3f2a9c'));
		$this->assertFalse($service->userCanAccessBot($everyone, 'emails/7b1d'));

		$everyone->setAllowGuests(true);
		$this->assertTrue($service->userCanAccessBot($everyone, 'guests/3f2a9c'));
		$this->assertTrue($service->userCanAccessBot($everyone, 'emails/7b1d'));
		$this->assertTrue($service->userCanAccessBot($everyone, 'users/audience'));
	}

	public function testTheGuestSwitchWorksForEveryAudienceAndOpensNothingForSignedInPeople(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);

		$personal = $this->createPersonalBot();
		$personal->setAllowGuests(true);
		$this->assertTrue($service->userCanAccessBot($personal, 'guests/3f2a9c'));
		$this->assertTrue($service->userCanAccessBot($personal, 'users/owner'));
		$this->assertFalse($service->userCanAccessBot($personal, 'users/colleague'), 'a personal bot stays personal for accounts');

		$group = $this->createApprovedBot();
		$group->setAllowGuests(true);
		$this->assertTrue($service->userCanAccessBot($group, 'guests/3f2a9c'));
		$this->assertFalse($service->userCanAccessBot($group, 'users/outsider'), 'accounts still need the group');
	}

	public function testGuestsAreNotAnsweredBeforeABotIsLive(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);

		$draft = $this->createApprovedBot();
		$draft->setAllowGuests(true);
		$draft->setApprovalStatus('draft');
		$draft->setApprovedAt(null);
		$this->assertFalse($service->userCanAccessBot($draft, 'guests/3f2a9c'));

		$submitted = $this->createApprovedBot();
		$submitted->setAllowGuests(true);
		$submitted->setApprovalStatus('pending');
		$submitted->setApprovedAt(null);
		$this->assertFalse($service->userCanAccessBot($submitted, 'guests/3f2a9c'));
		$submitted->setTestingEnabledBy('reviewer');
		$this->assertFalse($service->userCanAccessBot($submitted, 'guests/reviewer'), 'a test release is for one account, never for a guest');
	}

	public function testAChangeInReviewKeepsTheApprovedGuestSwitch(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);

		$requested = $this->createApprovedBot();
		$requested->setApprovalStatus('pending');
		$requested->setPendingChangesArray(['bot_name' => 'Live bot', 'allow_guests' => true]);
		$this->assertFalse($service->userCanAccessBot($requested, 'guests/3f2a9c'), 'requested, not approved yet');

		$withdrawn = $this->createApprovedBot();
		$withdrawn->setAllowGuests(true);
		$withdrawn->setApprovalStatus('pending');
		$withdrawn->setPendingChangesArray(['bot_name' => 'Live bot', 'allow_guests' => false]);
		$this->assertTrue($service->userCanAccessBot($withdrawn, 'guests/3f2a9c'), 'the approved version stays live');
	}

	public function testOnlyAnAccountOfThisInstanceIsTakenForTheOwner(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$bot = $this->createPersonalBot();
		// User ids that are e-mail addresses are common; an invited guest has the same address.
		$bot->setUserId('owner@example.org');

		$this->assertTrue($service->userCanAccessBot($bot, 'users/owner@example.org'));
		$this->assertTrue($service->userCanAccessBot($bot, 'owner@example.org'));
		foreach (['guests/owner@example.org', 'emails/owner@example.org', 'bridged/owner@example.org', 'federated_users/owner@example.org'] as $sender) {
			$this->assertFalse($service->userCanAccessBot($bot, $sender), $sender);
		}
	}

	public function testAGuestGetsTheApprovedVersionEvenWithTheIdOfTheOwnerOrTester(): void {
		$service = $this->createBotService(
			$this->createMock(BotMapper::class),
			$this->createMock(PermissionService::class)
		);
		$bot = $this->createApprovedBot();
		$bot->setAllowGuests(true);
		$bot->setApprovalStatus('pending');
		$bot->setTestingEnabledBy('reviewer');
		$bot->setPendingChangesArray(['bot_name' => 'Pending v2', 'system_prompt' => 'Not approved yet']);

		// The owner and the tester try the version in review ...
		$this->assertSame('Pending v2', $service->getEffectiveBotForUser($bot, 'users/owner')->getBotName());
		$this->assertSame('Pending v2', $service->getEffectiveBotForUser($bot, 'users/reviewer')->getBotName());
		// ... a guest never does, whatever the guest is called.
		foreach (['guests/owner', 'emails/owner', 'guests/reviewer', 'emails/reviewer', 'federated_users/owner'] as $sender) {
			$effective = $service->getEffectiveBotForUser($bot, $sender);
			$this->assertSame($bot, $effective, $sender);
			$this->assertSame('Live prompt', $effective->getSystemPrompt(), $sender);
		}
		$this->assertTrue($service->userCanAccessBot($bot, 'guests/owner'), 'the approved bot answers guests');
	}

	public function testANewBotAnswersGuestsOnlyWhenAsked(): void {
		$mapper = $this->createMock(BotMapper::class);
		$mapper->method('findByMentionName')->willThrowException(new DoesNotExistException('free'));
		$mapper->method('insert')->willReturnCallback(static fn (Bot $bot): Bot => $bot);
		$service = $this->createBotService($mapper, $this->createMock(PermissionService::class));

		$this->assertFalse($service->createBot('owner', 'Quiet', 'quiet', 'Prompt', visibility: 'personal')->getAllowGuests());
		$this->assertTrue($service->createBot('owner', 'Open', 'open', 'Prompt', visibility: 'personal', allowGuests: true)->getAllowGuests());
		$this->assertFalse($service->createBot('owner', 'Off', 'off', 'Prompt', visibility: 'personal', allowGuests: '')->getAllowGuests());
	}

	public function testSavingAPersonalBotSetsTheGuestSwitchAndKeepsItWhenNotSent(): void {
		$bot = $this->createPersonalBot();
		$mapper = $this->createMock(BotMapper::class);
		$mapper->method('findById')->willReturn($bot);
		$mapper->method('update')->willReturnCallback(static fn (Bot $bot): Bot => $bot);
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canEditBot')->willReturn(true);
		$service = $this->createBotService($mapper, $permissions);

		$saved = $service->updateBot(id: 7, userId: 'owner', botName: 'Personal bot', systemPrompt: 'Prompt', allowGuests: true);
		$this->assertTrue($saved->getAllowGuests());
		$this->assertSame('personal', $saved->getApprovalStatus());
		$this->assertTrue($saved->jsonSerialize()['allow_guests']);

		// A client that does not know the switch leaves it alone.
		$this->assertTrue($service->updateBot(id: 7, userId: 'owner', botName: 'Renamed', systemPrompt: 'Prompt')->getAllowGuests());
		$this->assertFalse($service->updateBot(id: 7, userId: 'owner', botName: 'Renamed', systemPrompt: 'Prompt', allowGuests: false)->getAllowGuests());
	}

	public function testTheGuestSwitchOfAnApprovedBotIsReviewedLikeEveryOtherChange(): void {
		$bot = $this->createApprovedBot();
		$mapper = $this->createMock(BotMapper::class);
		$mapper->method('findById')->willReturn($bot);
		$mapper->method('update')->willReturnCallback(static fn (Bot $bot): Bot => $bot);
		$mapper->method('findByApprovalStatus')->with('pending')->willReturn([$bot]);
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('canEditBot')->willReturn(true);
		$permissions->method('canApproveBot')->willReturn(true);
		$permissions->method('hasApprovalRights')->willReturn(true);
		$service = $this->createBotService($mapper, $permissions);

		$saved = $service->updateBot(id: 7, userId: 'owner', botName: 'Live bot', systemPrompt: 'Live prompt', allowGuests: true);

		$this->assertSame('pending', $saved->getApprovalStatus());
		$this->assertFalse($saved->getAllowGuests(), 'the approved version stays live');
		$this->assertTrue($saved->getPendingChangesArray()['allow_guests']);
		$this->assertFalse($service->userCanAccessBot($saved, 'guests/3f2a9c'));
		$this->assertTrue($service->getPendingApprovals('reviewer')[0]['review_target']['allow_guests'], 'the reviewer sees the request');

		// A further save without the switch keeps the requested value.
		$again = $service->updateBot(id: 7, userId: 'owner', botName: 'Live bot v2', systemPrompt: 'Live prompt');
		$this->assertTrue($again->getPendingChangesArray()['allow_guests']);

		$approved = $service->approveBot(7, 'reviewer');
		$this->assertSame('approved', $approved->getApprovalStatus());
		$this->assertTrue($approved->getAllowGuests());
		$this->assertTrue($service->userCanAccessBot($approved, 'guests/3f2a9c'));
	}

	// ---- A bot for several teams or groups is approved part by part ----

	public function testSubmittingForTwoTeamsCountsTheOwnTeamOfTheOwnerAsApproved(): void {
		$bot = $this->createDraftTeamBot('dave', ['team-1', 'team-2']);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());

		$submitted = $service->submitForApproval(7, 'dave', 'Both teams asked for it.');

		$this->assertSame('pending', $submitted->getApprovalStatus());
		$this->assertSame(['team-1'], array_keys($submitted->getScopeApprovalsArray()));
		$this->assertSame('dave', $submitted->getScopeApprovalsArray()['team-1']['by']);
	}

	public function testSubmittingWithoutOwnRightsStartsWithoutApprovals(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());

		$this->assertSame([], $service->submitForApproval(7, 'alice')->getScopeApprovalsArray());
	}

	public function testAnOwnerWhoManagesEveryTeamStillApprovesTheSubmissionExplicitly(): void {
		$bot = $this->createDraftTeamBot('dave', ['team-1']);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());

		$submitted = $service->submitForApproval(7, 'dave');

		$this->assertSame('pending', $submitted->getApprovalStatus());
		$this->assertSame([], $submitted->getScopeApprovalsArray());
		$this->assertSame('approved', $service->approveBot(7, 'dave')->getApprovalStatus());
	}

	public function testTheBotGoesLiveWhenTheAdminOfTheLastTeamApproves(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());
		$service->submitForApproval(7, 'alice');

		$afterFirst = $service->approveBot(7, 'dave');
		$this->assertSame('pending', $afterFirst->getApprovalStatus());
		$this->assertNull($afterFirst->getApprovedAt());
		$this->assertSame(['team-1'], array_keys($afterFirst->getScopeApprovalsArray()));
		$firstTime = $afterFirst->getScopeApprovalsArray()['team-1']['at'];

		// Approving the own part twice changes nothing
		$again = $service->approveBot(7, 'dave');
		$this->assertSame('pending', $again->getApprovalStatus());
		$this->assertSame(['team-1' => ['by' => 'dave', 'at' => $firstTime]], $again->getScopeApprovalsArray());

		$afterSecond = $service->approveBot(7, 'bob');
		$this->assertSame('approved', $afterSecond->getApprovalStatus());
		$this->assertSame('bob', $afterSecond->getApprovedBy());
		$this->assertNotNull($afterSecond->getApprovedAt());
		$this->assertNull($afterSecond->getScopeApprovals());
	}

	public function testANextcloudAdministratorApprovesForEveryTeamAtOnce(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());
		$service->submitForApproval(7, 'alice');

		$approved = $service->approveBot(7, 'admin');

		$this->assertSame('approved', $approved->getApprovalStatus());
		$this->assertSame('admin', $approved->getApprovedBy());
		$this->assertNull($approved->getScopeApprovals());
	}

	public function testSomebodyWithoutATeamOfTheBotCannotApproveOrReject(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());
		$service->submitForApproval(7, 'alice');

		foreach (['approveBot', 'rejectBot'] as $action) {
			try {
				$service->$action(7, 'carol');
				$this->fail($action . ' should be refused');
			} catch (AuthorizationException) {
				$this->assertSame('pending', $bot->getApprovalStatus());
			}
		}
	}

	public function testOneTeamAdminRejectsTheWholeSubmissionAndTheApprovalsAreForgotten(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());
		$service->submitForApproval(7, 'alice');
		$service->approveBot(7, 'dave');

		$rejected = $service->rejectBot(7, 'bob', 'Not for our team.');

		$this->assertSame('draft', $rejected->getApprovalStatus());
		$this->assertSame('Not for our team.', $rejected->getRejectionReason());
		$this->assertNull($rejected->getScopeApprovals());

		// A new submission is reviewed again by both teams
		$service->submitForApproval(7, 'alice');
		$this->assertSame('pending', $service->approveBot(7, 'bob')->getApprovalStatus());
	}

	public function testEditingAWaitingBotAsksEveryTeamAgain(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());
		$service->submitForApproval(7, 'alice');
		$service->approveBot(7, 'dave');

		$edited = $service->updateBot(id: 7, userId: 'alice', botName: 'Team bot', systemPrompt: 'A changed instruction.');

		$this->assertSame('pending', $edited->getApprovalStatus());
		$this->assertSame([], $edited->getScopeApprovalsArray());
		$this->assertSame('pending', $service->approveBot(7, 'bob')->getApprovalStatus());
		$this->assertSame('approved', $service->approveBot(7, 'dave')->getApprovalStatus());
	}

	public function testAddingATeamToAnApprovedBotNeedsOnlyTheNewTeamWhenTheOwnerManagesTheOld(): void {
		$bot = $this->createDraftTeamBot('dave', ['team-1']);
		$bot->setApprovalStatus('approved');
		$bot->setApprovedBy('dave');
		$bot->setApprovedAt(100);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());

		$changed = $service->updateBot(
			id: 7,
			userId: 'dave',
			botName: 'Team bot',
			systemPrompt: 'An instruction.',
			visibility: 'teams',
			allowedTeams: ['team-1', 'team-2']
		);

		$this->assertSame('pending', $changed->getApprovalStatus());
		$this->assertSame(json_encode(['team-1']), $changed->getAllowedTeams(), 'the approved version stays live');
		$this->assertSame(['team-1'], array_keys($changed->getScopeApprovalsArray()));

		$approved = $service->approveBot(7, 'bob');
		$this->assertSame('approved', $approved->getApprovalStatus());
		$this->assertSame(json_encode(['team-1', 'team-2']), $approved->getAllowedTeams());
		$this->assertNull($approved->getScopeApprovals());
	}

	public function testAnApprovalForATeamThatLeftTheSubmissionDoesNotCount(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-2', 'team-3']);
		$bot->setApprovalStatus('pending');
		// Left over from an earlier submission for team-1 and team-2
		$bot->setScopeApprovalsArray(['team-1' => ['by' => 'dave', 'at' => 5]]);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());

		$afterBob = $service->approveBot(7, 'bob');

		$this->assertSame('pending', $afterBob->getApprovalStatus());
		$this->assertSame(['team-2'], array_keys($afterBob->getScopeApprovalsArray()));
	}

	public function testGroupsAreApprovedPartByPartAsWell(): void {
		$bot = $this->createApprovedBot();
		$bot->setApprovalStatus('draft');
		$bot->setApprovedBy(null);
		$bot->setApprovedAt(null);
		$bot->setAllowedGroups(json_encode(['group-a', 'group-b']) ?: '[]');
		$permissions = $this->createScopedPermissionService([], ['anna' => ['group-a'], 'ben' => ['group-b']]);
		$service = $this->createBotService($this->botMapperFor($bot), $permissions);
		$service->submitForApproval(7, 'owner');

		$this->assertSame('pending', $service->approveBot(7, 'anna')->getApprovalStatus());
		$this->assertSame('approved', $service->approveBot(7, 'ben')->getApprovalStatus());
	}

	public function testTheReviewListShowsEveryTeamAdminTheBotWithItsProgress(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
		$botMapper = $this->botMapperFor($bot);
		$botMapper->method('findByApprovalStatus')->willReturn([$bot]);
		$userManager = $this->createUserManagerWith(['alice' => 'Alice Schmidt', 'dave' => 'Dave Okafor']);
		$service = $this->createBotService($botMapper, $this->twoTeamPermissions(), null, $userManager);
		$service->submitForApproval(7, 'alice');
		$service->approveBot(7, 'dave');

		$forBob = $service->getPendingApprovals('bob');
		$this->assertCount(1, $forBob);
		$this->assertSame(['team-2'], $forBob[0]['reviewable_scope_ids']);
		$this->assertCount(1, $forBob[0]['scope_approvals']);
		$this->assertSame('team-1', $forBob[0]['scope_approvals'][0]['id']);
		$this->assertSame('dave', $forBob[0]['scope_approvals'][0]['by']);
		$this->assertSame('Dave Okafor', $forBob[0]['scope_approvals'][0]['by_name']);

		// Dave keeps seeing the bot he already approved for his team, the administrator sees it too
		$this->assertSame(['team-1'], $service->getPendingApprovals('dave')[0]['reviewable_scope_ids']);
		$this->assertSame(['team-1', 'team-2'], $service->getPendingApprovals('admin')[0]['reviewable_scope_ids']);
	}

	public function testChangedSourcesRestartAReviewThatIsUnderWay(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());
		$service->submitForApproval(7, 'alice');
		$service->approveBot(7, 'dave');

		$service->restartReviewAfterSourceChange(7, 'alice');

		$this->assertSame('pending', $bot->getApprovalStatus());
		$this->assertSame([], $bot->getScopeApprovalsArray());
		$this->assertSame('pending', $service->approveBot(7, 'bob')->getApprovalStatus(), 'dave is asked again');
	}

	public function testChangedSourcesKeepTheOwnPartOfWhoeverChangedThem(): void {
		$bot = $this->createDraftTeamBot('dave', ['team-1', 'team-2']);
		$bot->setApprovalStatus('pending');
		$bot->setScopeApprovalsArray(['team-1' => ['by' => 'dave', 'at' => 5], 'team-2' => ['by' => 'someone', 'at' => 6]]);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());

		$service->restartReviewAfterSourceChange(7, 'dave');

		$this->assertSame(['team-1'], array_keys($bot->getScopeApprovalsArray()));
	}

	public function testChangedSourcesDoNotTouchABotThatIsNotInAReviewByParts(): void {
		foreach (['approved', 'draft', 'pending'] as $status) {
			$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
			$bot->setApprovalStatus($status);
			$botMapper = $this->createMock(BotMapper::class);
			$botMapper->method('findById')->willReturn($bot);
			$botMapper->expects($this->never())->method('update');
			$botMapper->expects($this->once())->method('commitDecision');

			$this->createBotService($botMapper, $this->twoTeamPermissions())->restartReviewAfterSourceChange(7, 'alice');

			$this->assertSame($status, $bot->getApprovalStatus());
		}
	}

	public function testADecisionLocksTheBotBeforeReadingItAndSavesInOneStep(): void {
		$bot = $this->createDraftTeamBot('alice', ['team-1', 'team-2']);
		$bot->setApprovalStatus('pending');
		$calls = [];
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('beginDecision')->willReturnCallback(static function (int $id) use (&$calls): void {
			$calls[] = 'begin ' . $id;
		});
		$botMapper->method('findById')->willReturnCallback(static function () use (&$calls, $bot): Bot {
			$calls[] = 'read';
			return $bot;
		});
		$botMapper->method('update')->willReturnCallback(static function (Bot $updated) use (&$calls): Bot {
			$calls[] = 'write';
			return $updated;
		});
		$botMapper->method('commitDecision')->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'commit';
		});
		$botMapper->method('rollBackDecision')->willReturnCallback(static function () use (&$calls): void {
			$calls[] = 'roll back';
		});
		$service = $this->createBotService($botMapper, $this->twoTeamPermissions());

		$service->approveBot(7, 'dave');
		$this->assertSame(['begin 7', 'read', 'write', 'commit'], $calls);

		$calls = [];
		$service->rejectBot(7, 'bob', 'No.');
		$this->assertSame(['begin 7', 'read', 'write', 'commit'], $calls);

		// A refused decision leaves nothing behind
		$calls = [];
		$bot->setApprovalStatus('pending');
		try {
			$service->approveBot(7, 'carol');
			$this->fail('carol manages no team of the bot');
		} catch (AuthorizationException) {
			$this->assertSame(['begin 7', 'read', 'roll back'], $calls);
		}
	}

	public function testMakingABotPersonalTakesEffectAtOnceAlsoWhileAChangeWaits(): void {
		$bot = $this->createDraftTeamBot('dave', ['team-1']);
		$bot->setApprovalStatus('pending');
		$bot->setApprovedBy('dave');
		$bot->setApprovedAt(100);
		$bot->setPendingChangesArray([
			'bot_name' => 'Team bot',
			'system_prompt' => 'A waiting instruction.',
			'visibility' => 'teams',
			'allowed_groups' => json_encode([]),
			'allowed_teams' => json_encode(['team-1', 'team-2']),
		]);
		$bot->setScopeApprovalsArray(['team-1' => ['by' => 'dave', 'at' => 5]]);
		$service = $this->createBotService($this->botMapperFor($bot), $this->twoTeamPermissions());

		$personal = $service->updateBot(id: 7, userId: 'dave', botName: 'Team bot', systemPrompt: 'An instruction.', visibility: 'personal');

		// A waiting change to "personal" could be decided by nobody
		$this->assertSame('personal', $personal->getApprovalStatus());
		$this->assertSame('personal', $personal->getVisibility());
		$this->assertFalse($personal->hasPendingChanges());
		$this->assertNull($personal->getScopeApprovals());
	}

	/**
	 * dave manages team-1, bob manages team-2, admin is a Nextcloud administrator;
	 * alice and carol manage nothing.
	 */
	private function twoTeamPermissions(): PermissionService {
		return $this->createScopedPermissionService(['admin'], [], ['dave' => ['team-1'], 'bob' => ['team-2']]);
	}

	/**
	 * @param list<string> $teams
	 */
	private function createDraftTeamBot(string $owner, array $teams): Bot {
		$bot = new Bot();
		$bot->setId(7);
		$bot->setUserId($owner);
		$bot->setBotName('Team bot');
		$bot->setMentionName('@team-bot');
		$bot->setSystemPrompt('An instruction.');
		$bot->setVisibility('teams');
		$bot->setIsPublic(false);
		$bot->setAllowedGroups(json_encode([]) ?: '[]');
		$bot->setAllowedTeams(json_encode($teams) ?: '[]');
		$bot->setApprovalStatus('draft');
		$bot->setCreatedAt(10);
		$bot->setUpdatedAt(10);

		return $bot;
	}

	/**
	 * A mapper that keeps one bot, the way the table would.
	 */
	private function botMapperFor(Bot $bot): BotMapper&\PHPUnit\Framework\MockObject\MockObject {
		$botMapper = $this->createMock(BotMapper::class);
		$botMapper->method('findById')->willReturn($bot);
		$botMapper->method('update')->willReturnCallback(static fn (Bot $updated): Bot => $updated);

		return $botMapper;
	}

	private function createApprovedBot(): Bot {
		$bot = new Bot();
		$bot->setId(7);
		$bot->setUserId('owner');
		$bot->setBotName('Live bot');
		$bot->setMentionName('@live-bot');
		$bot->setSystemPrompt('Live prompt');
		$bot->setVisibility('groups');
		$bot->setIsPublic(false);
		$bot->setAllowedGroups(json_encode(['group-a']) ?: '[]');
		$bot->setAllowedTeams(json_encode([]) ?: '[]');
		$bot->setApprovalStatus('approved');
		$bot->setApprovedBy('reviewer');
		$bot->setApprovedAt(100);
		$bot->setCreatedAt(10);
		$bot->setUpdatedAt(10);

		return $bot;
	}

	private function createPersonalBot(): Bot {
		$bot = new Bot();
		$bot->setId(7);
		$bot->setUserId('owner');
		$bot->setBotName('Personal bot');
		$bot->setMentionName('@personal-bot');
		$bot->setSystemPrompt('Personal prompt');
		$bot->setVisibility('personal');
		$bot->setIsPublic(false);
		$bot->setApprovalStatus('personal');
		$bot->setCreatedAt(10);
		$bot->setUpdatedAt(10);

		return $bot;
	}

	private function createConversation(string $role, string $content, ?int $threadRootMessageId = null): Conversation {
		$conversation = new Conversation();
		$conversation->setBotId(7);
		$conversation->setRoomToken('room-token');
		$conversation->setThreadRootMessageId($threadRootMessageId);
		$conversation->setUserId($role === 'assistant' ? '@personal-bot' : 'owner');
		$conversation->setRole($role);
		$conversation->setContent($content);
		$conversation->setCreatedAt(10);

		return $conversation;
	}

	private function createBotService(
		BotMapper $botMapper,
		PermissionService $permissionService,
		?IGroupManager $groupManager = null,
		?IUserManager $userManager = null,
		?IAppManager $appManager = null,
		?ToolRegistry $toolRegistry = null,
		?ConversationMapper $conversationMapper = null,
		?AgentExecutor $agentExecutor = null,
		?ToolProviderRegistry $toolProviderRegistry = null,
		?RateLimitService $rateLimitService = null,
		?SettingsService $settingsService = null,
		?WikiService $wikiService = null,
		?RoomImageIngestionService $roomImageIngestionService = null,
		?WikiRootRegistryService $wikiRootRegistryService = null,
		?WikiLocationService $wikiLocationService = null,
		?EmbeddingMapper $embeddingMapper = null,
		?TraceService $traceService = null,
		?IFactory $l10nFactory = null,
		?LLMClient $llmClient = null,
		?ApiToolAccess $apiToolAccess = null,
		?BotSourceMapper $botSourceMapper = null,
	): BotService {
		return new BotService(
			$botMapper,
			$conversationMapper ?? $this->createMock(ConversationMapper::class),
			$this->createMock(ChatRoomMapper::class),
			$this->createMock(LoggerInterface::class),
			$groupManager ?? $this->createMock(IGroupManager::class),
			$userManager ?? $this->createUserManagerMock(),
			$appManager ?? $this->createMock(IAppManager::class),
			$botSourceMapper ?? $this->createMock(BotSourceMapper::class),
			$embeddingMapper ?? $this->createMock(EmbeddingMapper::class),
			$this->createMock(BotToolMapper::class),
			$this->createMock(ToolMapper::class),
			$toolRegistry ?? $this->createMock(ToolRegistry::class),
			$agentExecutor ?? $this->createMock(AgentExecutor::class),
			$toolProviderRegistry ?? $this->createToolProviderRegistryMock(),
			$wikiService ?? $this->createMock(WikiService::class),
			$rateLimitService ?? $this->createMock(RateLimitService::class),
			$permissionService,
			$settingsService ?? $this->createMock(SettingsService::class),
			$this->createMock(RoomDocumentIngestionService::class),
			$roomImageIngestionService ?? $this->createMock(RoomImageIngestionService::class),
			$wikiRootRegistryService ?? $this->createMock(WikiRootRegistryService::class),
			$wikiLocationService ?? $this->createMock(WikiLocationService::class),
			$traceService,
			l10nFactory: $l10nFactory,
			llmClient: $llmClient,
			apiToolAccess: $apiToolAccess,
		);
	}

	private function createToolProviderRegistryMock(): ToolProviderRegistry {
		$registry = $this->createMock(ToolProviderRegistry::class);
		// Fixture emulating an external tool provider's metadata (kept
		// independent of any concrete provider so the test also works in
		// builds that ship without the catalogue provider).
		$metadata = [
			'catalogue_search' => [
				'label' => 'Course Catalogue Search',
				'summary' => 'Search the course catalogue for current learning opportunities.',
			],
			'catalogue_search_courses' => [
				'label' => 'Course Catalogue Search',
				'summary' => 'Search the course catalogue for training programs and learning content.',
			],
		];
		$registry->method('getToolMetadata')->willReturnCallback(
			static fn (string $name): ?array => $metadata[$name] ?? null
		);
		return $registry;
	}

	private function createUserManagerMock(): IUserManager {
		return $this->createMock(IUserManager::class);
	}

	private function createUserMock(): \OCP\IUser {
		return $this->createMock(\OCP\IUser::class);
	}

	/**
	 * @param array<string,string> $displayNames Display name per known user ID
	 */
	private function createUserManagerWith(array $displayNames): IUserManager {
		$userManager = $this->createUserManagerMock();
		$userManager->method('get')->willReturnCallback(function (string $uid) use ($displayNames): ?\OCP\IUser {
			if (!isset($displayNames[$uid])) {
				return null;
			}
			$user = $this->createUserMock();
			$user->method('getUID')->willReturn($uid);
			$user->method('getDisplayName')->willReturn($displayNames[$uid]);
			return $user;
		});

		return $userManager;
	}

	/**
	 * @param array<string,list<string>> $memberships Group IDs per user ID
	 */
	private function createGroupManagerMock(array $memberships): IGroupManager {
		$builder = $this->getMockBuilder(IGroupManager::class);
		if (!method_exists(IGroupManager::class, 'getUserGroups')) {
			$builder->addMethods(['getUserGroups']);
		}
		$groupManager = $builder->getMock();
		$groupManager->method('getUserGroups')->willReturnCallback(
			static fn (\OCP\IUser $user): array => array_map(
				static fn (string $groupId): object => new class($groupId) {
					public function __construct(
						private string $groupId,
					) {
					}

					public function getGID(): string {
						return $this->groupId;
					}

					public function getDisplayName(): string {
						return 'Group ' . $this->groupId;
					}
				},
				$memberships[$user->getUID()] ?? []
			)
		);

		return $groupManager;
	}

	/**
	 * The real permission rules, with the roles of the users given by the test.
	 *
	 * @param list<string> $admins Nextcloud administrators
	 * @param array<string,list<string>> $adminGroups Group IDs a user administers
	 * @param array<string,list<string>> $adminTeams Team IDs a user moderates, administers or owns
	 */
	private function createScopedPermissionService(array $admins = [], array $adminGroups = [], array $adminTeams = []): PermissionService {
		$service = $this->getMockBuilder(PermissionService::class)
			->setConstructorArgs([
				$this->createMock(IGroupManager::class),
				$this->createMock(IUserManager::class),
				$this->createMock(IAppManager::class),
				$this->createMock(LoggerInterface::class),
				$this->createMock(IL10N::class),
			])
			->onlyMethods(['isAdmin', 'getAdminGroups', 'getAdminTeams'])
			->getMock();
		$service->method('isAdmin')->willReturnCallback(static fn (string $userId): bool => in_array($userId, $admins, true));
		$service->method('getAdminGroups')->willReturnCallback(static fn (string $userId): array => $adminGroups[$userId] ?? []);
		$service->method('getAdminTeams')->willReturnCallback(static fn (string $userId): array => $adminTeams[$userId] ?? []);

		return $service;
	}

	/**
	 * Tools of one bot: an MCP tool without description and two built-in tools, each with a config.
	 */
	private function createToolRegistryMock(int $botId): ToolRegistry {
		$mcpTool = new Tool();
		$mcpTool->setId(3);
		$mcpTool->setName('Library search');
		$registry = $this->createMock(ToolRegistry::class);
		$registry->method('getToolsForBot')->willReturnCallback(static fn (int $id): array => $id === $botId ? [
			['tool' => $mcpTool, 'config' => ['api_key' => 'secret']],
		] : []);
		$registry->method('getBuiltInToolsForBot')->willReturnCallback(static fn (int $id): array => $id === $botId ? [
			['name' => BuiltInToolProvider::TOOL_ROOM_SEARCH, 'config' => ['limit' => 5]],
			['name' => 'catalogue_search_courses', 'config' => []],
		] : []);

		return $registry;
	}

	/**
	 * What bot payloads show of the tools from createToolRegistryMock(): never the configs.
	 *
	 * @param string|null $missingDescription null in the public bot payloads, '' in the review payload
	 * @return list<array<string,mixed>>
	 */
	private function expectedToolEntries(?string $missingDescription): array {
		return [
			['name' => 'Library search', 'description' => $missingDescription, 'is_builtin' => false],
			[
				'name' => 'Room Document Search',
				'description' => 'Search documents uploaded in the current Nextcloud Talk room. Can be used together with the bot\'s global document search.',
				'is_builtin' => true,
				'builtin_name' => BuiltInToolProvider::TOOL_ROOM_SEARCH,
			],
			[
				'name' => 'Course Catalogue Search',
				'description' => 'Search the course catalogue for training programs and learning content.',
				'is_builtin' => true,
				'builtin_name' => 'catalogue_search_courses',
			],
		];
	}

	private function createSource(string $status): BotSource {
		$source = new BotSource();
		$source->setBotId(7);
		$source->setStatus($status);

		return $source;
	}
}
