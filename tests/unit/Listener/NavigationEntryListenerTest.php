<?php

declare(strict_types=1);

namespace OCA\EducAI\Tests\Unit\Listener;

use OCA\EducAI\AppInfo\Application;
use OCA\EducAI\Listener\NavigationEntryListener;
use OCA\EducAI\Service\AppIconService;
use OCA\EducAI\Service\BrandingService;
use OCP\App\IAppManager;
use OCP\EventDispatcher\Event;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Navigation\Events\LoadAdditionalEntriesEvent;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Since Nextcloud 34 an app that is limited to groups also runs for users outside them, and
 * Nextcloud 35 lets an entry declared in appinfo/info.xml replace the one an app adds. The menu entry
 * therefore comes only from this listener: with the configured name and icon, and only for users the
 * app is enabled for.
 */
final class NavigationEntryListenerTest extends TestCase {
	/** @var list<mixed> */
	private array $added = [];

	public function testUserWithAccessGetsTheEntryWithTheConfiguredNameAndIcon(): void {
		$this->listener(enabledForUser: true)->handle(new LoadAdditionalEntriesEvent());

		self::assertSame([[
			'id' => 'educai',
			'order' => 100,
			'href' => '/apps/educai/',
			'name' => 'EDUC AI',
			'icon' => '/apps/educai/api/v1/app-icon/white?v=7',
			'type' => 'link',
			'app' => 'educai',
		]], $this->added);
	}

	public function testUserOutsideTheGroupsOfTheAppGetsNoEntry(): void {
		$this->listener(enabledForUser: false)->handle(new LoadAdditionalEntriesEvent());

		self::assertSame([], $this->added);
	}

	public function testNoEntryWithoutALoggedInUser(): void {
		$this->listener(enabledForUser: true, loggedIn: false)->handle(new LoadAdditionalEntriesEvent());

		self::assertSame([], $this->added);
	}

	public function testOtherEventsAreIgnored(): void {
		$this->listener(enabledForUser: true)->handle(new Event());

		self::assertSame([], $this->added);
	}

	public function testTheMenuEntryIsNotDeclaredInInfoXml(): void {
		$info = simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml');
		self::assertNotFalse($info);
		self::assertCount(0, $info->navigations, 'A declared entry replaces the configured name and icon on Nextcloud 35 and is shown without an access check.');

		$application = (string)file_get_contents(__DIR__ . '/../../../lib/AppInfo/Application.php');
		self::assertStringContainsString('registerEventListener(LoadAdditionalEntriesEvent::class, NavigationEntryListener::class)', $application);
	}

	private function listener(bool $enabledForUser, bool $loggedIn = true): NavigationEntryListener {
		$user = $this->createMock(IUser::class);
		$session = $this->mockWith(IUserSession::class, ['getUser']);
		$session->method('getUser')->willReturn($loggedIn ? $user : null);

		$appManager = $this->mockWith(IAppManager::class, ['isEnabledForUser']);
		$appManager->method('isEnabledForUser')->willReturnCallback(
			static fn (string $appId, ?IUser $forUser = null): bool => $appId === Application::APP_ID && $forUser === $user && $enabledForUser,
		);

		$navigation = $this->createMock(INavigationManager::class);
		$navigation->method('add')->willReturnCallback(function (mixed $entry): void {
			$this->added[] = $entry;
		});

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRoute')->willReturnCallback(static fn (string $route): string => $route === 'educai.page.index' ? '/apps/educai/' : '');
		$branding = $this->createMock(BrandingService::class);
		$branding->method('getDisplayName')->willReturn('EDUC AI');
		$icons = $this->createMock(AppIconService::class);
		$icons->method('getAppNavigationIcon')->willReturn('/apps/educai/api/v1/app-icon/white?v=7');

		return new NavigationEntryListener($session, $appManager, $navigation, $urls, $branding, $icons);
	}

	/**
	 * The unit-test bootstrap declares most OCP interfaces without methods.
	 *
	 * @param class-string $class
	 * @param list<string> $methods
	 */
	private function mockWith(string $class, array $methods): MockObject {
		$builder = $this->getMockBuilder($class);
		$missing = array_values(array_filter($methods, static fn (string $method): bool => !method_exists($class, $method)));
		if ($missing !== []) {
			$builder->addMethods($missing);
		}
		return $builder->getMock();
	}
}
