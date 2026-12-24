<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Service\PaymentService;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;
use Psr\Log\LoggerInterface;

/**
 * No schema change: credit notes for invoices with a cash discount showed the
 * discount as still to be paid back. Their stored paid total is calculated
 * again, as after any payment, and the invoices are named in the log.
 */
class Version001320Date20261225160000 extends SimpleMigrationStep {
	public function __construct(
		private PaymentService $payments,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param Closure(): \OCP\DB\ISchemaWrapper $schemaClosure
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		foreach ($this->payments->recalculateCorrectedDiscounts() as $companyId => $invoices) {
			$message = 'Faktura: invoices of company ' . $companyId . ' with a cash discount and a credit note. Their figures in reports of past periods can differ from before the update: ' . implode('; ', $invoices);
			$output->info($message);
			// Not everybody sees the output, e.g. with an update in the browser
			$this->logger->warning($message, ['app' => Application::APP_ID]);
		}
	}
}
