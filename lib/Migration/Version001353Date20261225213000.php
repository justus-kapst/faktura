<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Service\DocumentService;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** No schema change: drafts and recurring invoices from before a change of "Small business" show their real totals. */
class Version001353Date20261225213000 extends SimpleMigrationStep {
	public function __construct(
		private CompanyMapper $companies,
		private DocumentService $documents,
	) {
	}

	/**
	 * @param Closure(): \OCP\DB\ISchemaWrapper $schemaClosure
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach ($this->companies->findAllIds() as $companyId) {
			$this->documents->followTaxSetting($companyId);
		}
	}
}
