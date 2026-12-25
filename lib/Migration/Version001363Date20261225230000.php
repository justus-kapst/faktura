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

/** Expenses booked before they are paid: due day, time the payment was added, cash discount taken, and how the input tax counts. */
class Version001363Date20261225230000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$table = $schema->getTable('faktura_expenses');
		if ($table->hasColumn('due_on')) {
			return null;
		}
		$table->addColumn('due_on', Types::DATE, ['notnull' => false]);
		$table->addColumn('paid_at', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$table->addColumn('discount_of_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		// null: booked before this version, the input tax always counts by the receipt date
		$table->addColumn('input_tax_rule', Types::INTEGER, ['notnull' => false, 'unsigned' => true]);
		return $schema;
	}
}
