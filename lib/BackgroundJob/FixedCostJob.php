<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BackgroundJob;

use OCA\Faktura\Service\FixedCostService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Fixed costs: creates the drafts of due periods, books drafts whose
 * receipt is in on their due day, and sends contract and missing-receipt
 * reminders (see FixedCostService::runDue()).
 */
class FixedCostJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private FixedCostService $fixedCosts,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		$this->fixedCosts->runDue();
	}
}
