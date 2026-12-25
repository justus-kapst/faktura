<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\ChangedFigures;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * No schema change: keeps the time of the update, so the reports can name the
 * periods whose figures it changed.
 */
class Version001340Date20261225180000 extends SimpleMigrationStep {
	public function __construct(
		private IAppConfig $config,
	) {
	}

	/**
	 * @param Closure(): \OCP\DB\ISchemaWrapper $schemaClosure
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		if ($this->config->getValueInt(Application::APP_ID, ChangedFigures::SINCE) === 0) {
			$this->config->setValueInt(Application::APP_ID, ChangedFigures::SINCE, time());
		}
	}
}
