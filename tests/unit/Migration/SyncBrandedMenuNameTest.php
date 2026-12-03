<?php

declare(strict_types=1);

namespace OCA\EducAI\Tests\Unit\Migration;

use OCA\EducAI\Migration\SyncBrandedMenuName;
use OCP\IConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;

final class SyncBrandedMenuNameTest extends TestCase {
	/** @var array<string,string> */
	private array $values = [];

	public function testCopiesABrandedNameForCustomMenu(): void {
		$output = $this->syncWith(['installed_version' => '3.0.2', 'display_name' => 'EDUC AI']);

		$this->assertSame('EDUC AI', $this->values['app.navigation.name']);
		$this->assertSame([['info', 'Custom menu now shows the configured Talk AI display name.']], $output->messages);
	}

	public function testKeepsANameCustomMenuAlreadyHas(): void {
		$this->syncWith(['installed_version' => '3.0.2', 'display_name' => 'EDUC AI', 'app.navigation.name' => 'Assistant']);

		$this->assertSame('Assistant', $this->values['app.navigation.name']);
	}

	public function testLeavesInstallationsWithoutBrandingAlone(): void {
		foreach ([['display_name' => 'Talk AI'], ['display_name' => '']] as $values) {
			$output = $this->syncWith(['installed_version' => '3.0.2'] + $values);

			$this->assertArrayNotHasKey('app.navigation.name', $this->values);
			$this->assertSame([], $output->messages);
		}
	}

	public function testTheInternalDistributionKeepsItsDefaultName(): void {
		$this->syncWith(['installed_version' => '2.40.0.1', 'display_name' => '']);

		$this->assertSame('EDUC AI', $this->values['app.navigation.name']);
	}

	public function testAFailureIsReportedAndDoesNotStopTheUpdate(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willThrowException(new RuntimeException('database gone'));
		$output = new RecordingOutput();

		(new SyncBrandedMenuName($config))->run($output);

		$this->assertCount(1, $output->messages);
		$this->assertSame('warning', $output->messages[0][0]);
		$this->assertStringContainsString('database gone', $output->messages[0][1]);
	}

	/**
	 * An update through the App Store page or `occ app:update` runs repair steps in a process that has
	 * already loaded the classes of the previous version. A step that needs a service of this app gets
	 * the old class; in 3.1.0 that stopped the update from 3.0.2 and left Nextcloud in maintenance mode.
	 */
	public function testDependsOnNextcloudInterfacesOnly(): void {
		$constructor = (new ReflectionClass(SyncBrandedMenuName::class))->getConstructor();
		foreach ($constructor?->getParameters() ?? [] as $parameter) {
			$type = $parameter->getType();
			$this->assertInstanceOf(ReflectionNamedType::class, $type);
			$this->assertStringStartsWith('OCP\\', $type->getName());
		}
		$source = (string)file_get_contents(__DIR__ . '/../../../lib/Migration/SyncBrandedMenuName.php');
		$this->assertDoesNotMatchRegularExpression('/^use OCA\\\\/m', $source);
	}

	/** @param array<string,string> $values */
	private function syncWith(array $values): RecordingOutput {
		$this->values = $values;
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturnCallback(function (string $app, string $key, string $default): string {
			$this->assertSame('educai', $app);
			return $this->values[$key] ?? $default;
		});
		$config->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
			$this->assertSame('educai', $app);
			$this->values[$key] = $value;
		});
		$output = new RecordingOutput();
		(new SyncBrandedMenuName($config))->run($output);
		return $output;
	}
}

final class RecordingOutput implements IOutput {
	/** @var list<array{0:string,1:string}> */
	public array $messages = [];

	public function debug(string $message): void {
		$this->messages[] = ['debug', $message];
	}

	public function info($message) {
		$this->messages[] = ['info', $message];
	}

	public function warning($message) {
		$this->messages[] = ['warning', $message];
	}

	public function startProgress($max = 0) {
	}

	public function advance($step = 1, $description = '') {
	}

	public function finishProgress() {
	}
}
