<?php

declare(strict_types=1);

namespace OCA\EducAI\Migration;

use OCA\EducAI\Service\BrandingService;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * The app Custom menu (side_menu) names apps after `app.navigation.name` in their app configuration.
 * educai:branding:set writes it as well; this carries a name that was set before that over once.
 */
class SyncBrandedMenuName implements IRepairStep {
	public function __construct(
		private BrandingService $brandingService,
	) {
	}

	public function getName(): string {
		return 'Show the Talk AI display name in Custom menu';
	}

	public function run(IOutput $output): void {
		if ($this->brandingService->adoptDisplayNameForCustomMenu()) {
			$output->info('Custom menu now shows the configured Talk AI display name.');
		}
	}
}
