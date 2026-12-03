<?php

declare(strict_types=1);

namespace OCA\EducAI\Tests\Unit\AppInfo;

use Closure;
use LogicException;
use OCA\EducAI\AppInfo\Application;
use OCA\EducAI\Service\AppIconService;
use OCA\EducAI\Service\BrandingService;
use OCP\App\IAppManager;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Services\IInitialState;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IL10N;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;

/**
 * Since Nextcloud 34 an app that is limited to groups is booted for every user. Nextcloud filters
 * the menu entry from appinfo/info.xml, but the one boot() adds for the branded name and icon was
 * shown to everyone: users outside the groups saw it with a broken icon and an error page.
 */
final class ApplicationNavigationTest extends TestCase {
	public function testUserWithoutAccessGetsNoMenuEntry(): void {
		self::assertSame([], $this->menuEntriesAddedByBoot(false));
	}

	public function testUserWithAccessGetsTheMenuEntry(): void {
		$entries = $this->menuEntriesAddedByBoot(true);

		self::assertCount(1, $entries);
		self::assertInstanceOf(Closure::class, $entries[0]);
	}

	/** @return list<mixed> what boot() passed to INavigationManager::add() */
	private function menuEntriesAddedByBoot(bool $enabledForUser): array {
		$entries = [];
		$navigation = $this->mockWith(INavigationManager::class, ['add']);
		$navigation->method('add')->willReturnCallback(static function (mixed $entry) use (&$entries): void {
			$entries[] = $entry;
		});
		$appManager = $this->mockWith(IAppManager::class, ['isEnabledForUser']);
		$appManager->expects(self::once())
			->method('isEnabledForUser')
			->with(Application::APP_ID)
			->willReturn($enabledForUser);

		$services = [
			INavigationManager::class => $navigation,
			IAppManager::class => $appManager,
			IURLGenerator::class => $this->createMock(IURLGenerator::class),
			IL10N::class => $this->createMock(IL10N::class),
			AppIconService::class => $this->createMock(AppIconService::class),
			BrandingService::class => $this->createMock(BrandingService::class),
			IInitialState::class => $this->mockWith(IInitialState::class, ['provideLazyInitialState']),
			IConfig::class => $this->createMock(IConfig::class),
			IJobList::class => $this->createMock(IJobList::class),
		];
		$context = $this->mockWith(IBootContext::class, ['injectFn']);
		$context->method('injectFn')->willReturnCallback(static function (Closure $fn) use ($services): mixed {
			$arguments = [];
			foreach ((new ReflectionFunction($fn))->getParameters() as $parameter) {
				$type = $parameter->getType();
				$name = $type instanceof ReflectionNamedType ? $type->getName() : (string)$type;
				$arguments[] = $services[$name] ?? throw new LogicException('No test double for ' . $name);
			}
			return $fn(...$arguments);
		});

		(new ReflectionClass(Application::class))->newInstanceWithoutConstructor()->boot($context);

		return $entries;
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
