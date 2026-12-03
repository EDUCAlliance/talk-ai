<?php

declare(strict_types=1);

namespace OCA\EducAI\Migration;

use OCP\IConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Throwable;

/**
 * The app Custom menu (side_menu) names apps after `app.navigation.name` in their app configuration.
 * educai:branding:set writes it as well; this carries a name that was set before that over once.
 *
 * This step depends on Nextcloud interfaces only. An update through the App Store page or
 * `occ app:update` runs it in the process that has already loaded the classes of the previous
 * version; 3.1.0 called a new BrandingService method here, which the old class did not have, and the
 * update stopped with Nextcloud in maintenance mode. The name in Custom menu is cosmetic, so a
 * failure is reported and does not stop the update.
 */
class SyncBrandedMenuName implements IRepairStep {
	private const APP_ID = 'educai';
	private const MENU_NAME_KEY = 'app.navigation.name';
	private const DEFAULT_DISPLAY_NAME = 'Talk AI';
	private const LEGACY_EDUC_NAME = 'EDUC AI';

	public function __construct(
		private IConfig $config,
	) {
	}

	public function getName(): string {
		return 'Show the Talk AI display name in Custom menu';
	}

	public function run(IOutput $output): void {
		try {
			$name = $this->config->getAppValue(self::APP_ID, 'display_name', '');
			if ($name === '') {
				// Same default as BrandingService::getDisplayName() for the internal 2.40.0.1 distribution.
				$name = $this->config->getAppValue(self::APP_ID, 'installed_version', '') === '2.40.0.1'
					? self::LEGACY_EDUC_NAME : self::DEFAULT_DISPLAY_NAME;
			}
			if ($name === self::DEFAULT_DISPLAY_NAME || $this->config->getAppValue(self::APP_ID, self::MENU_NAME_KEY, '') !== '') {
				return;
			}
			$this->config->setAppValue(self::APP_ID, self::MENU_NAME_KEY, $name);
			$output->info('Custom menu now shows the configured Talk AI display name.');
		} catch (Throwable $e) {
			$output->warning('Could not pass the Talk AI display name on to Custom menu: ' . $e->getMessage()
				. ' Run "occ educai:branding:set" with the name to set it.');
		}
	}
}
