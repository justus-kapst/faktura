<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BackgroundJob;

use OCA\Faktura\Service\DunningAutoService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Automatic dunning: checked every hour, acts once a day per company from
 * the configured hour (see DunningAutoService).
 */
class DunningJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private DunningAutoService $auto,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
	}

	protected function run($argument): void {
		$this->auto->runAll();
	}
}
