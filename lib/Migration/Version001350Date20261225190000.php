<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCA\Faktura\Service\PaymentService;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** No schema change: stores the surplus of the invoices that were paid too much. */
class Version001350Date20261225190000 extends SimpleMigrationStep {
	public function __construct(
		private PaymentService $payments,
	) {
	}

	/**
	 * @param Closure(): \OCP\DB\ISchemaWrapper $schemaClosure
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$this->payments->recalculateOverpaid();
	}
}
