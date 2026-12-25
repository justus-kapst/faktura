<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * What was paid beyond an invoice: the surplus, and how much of the money the
 * user counts as reminder fees and default interest.
 *
 * Before Version001320, which calculates invoices again and stores the surplus.
 */
class Version001300Date20261225190000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_documents');
		if ($table->hasColumn('overpaid')) {
			return null;
		}
		$table->addColumn('overpaid', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('paid_charges', Types::BIGINT, ['notnull' => false]);
		return $schema;
	}
}
