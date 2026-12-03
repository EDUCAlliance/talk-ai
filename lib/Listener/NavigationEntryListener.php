<?php

declare(strict_types=1);

namespace OCA\EducAI\Listener;

use OCA\EducAI\AppInfo\Application;
use OCA\EducAI\Service\AppIconService;
use OCA\EducAI\Service\BrandingService;
use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;

/**
 * Adds the Talk AI entry of the app menu, with the configured name and icon.
 *
 * The entry is not declared in appinfo/info.xml. Nextcloud 35 processes a declared entry after the
 * ones apps add, so it replaced the configured name and icon with the package metadata. Since
 * Nextcloud 34 an app that is limited to groups also runs for users outside them, so the entry
 * checks access itself. Nextcloud dispatches the event when it builds the menu, after the login,
 * also for the API the desktop and mobile clients read the menu from.
 *
 * @template-implements IEventListener<LoadAdditionalEntriesEvent>
 */
class NavigationEntryListener implements IEventListener {
	public function __construct(
		private IUserSession $userSession,
		private IAppManager $appManager,
		private INavigationManager $navigationManager,
		private IURLGenerator $urlGenerator,
		private BrandingService $brandingService,
		private AppIconService $appIconService,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof LoadAdditionalEntriesEvent) {
			return;
		}

		$user = $this->userSession->getUser();
		if ($user === null || !$this->appManager->isEnabledForUser(Application::APP_ID, $user)) {
			return;
		}

		$this->navigationManager->add([
			'id' => Application::APP_ID,
			'order' => 100,
			'href' => $this->urlGenerator->linkToRoute('educai.page.index'),
			'name' => $this->brandingService->getDisplayName(),
			'icon' => $this->appIconService->getAppNavigationIcon(),
			'type' => INavigationManager::TYPE_APPS,
			'app' => Application::APP_ID,
		]);
	}
}
