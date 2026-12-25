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

/** Part payments of expenses booked before they were paid. */
class Version001364Date20261225234500 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('faktura_expense_parts')) {
			return null;
		}
		$id = ['notnull' => true, 'unsigned' => true];
		$t = $schema->createTable('faktura_expense_parts');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true] + $id);
		$t->addColumn('company_id', Types::BIGINT, $id);
		$t->addColumn('expense_id', Types::BIGINT, $id);
		$t->addColumn('paid_on', Types::STRING, ['notnull' => true, 'length' => 10]);
		$t->addColumn('method', Types::STRING, ['notnull' => true, 'length' => 16]);
		$t->addColumn('amount', Types::BIGINT, ['notnull' => true, 'default' => 0]);
		$t->addColumn('bank_entry_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
		$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
		$t->addColumn('created_at', Types::BIGINT, $id);
		$t->setPrimaryKey(['id']);
		$t->addIndex(['company_id', 'expense_id'], 'faktura_exp_part_exp');
		$t->addIndex(['company_id', 'paid_on'], 'faktura_exp_part_paid');
		return $schema;
	}
}
