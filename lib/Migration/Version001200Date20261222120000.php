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
 * Cash book: start and opening balance, entries, cash counts, closed months;
 * faktura_payments.reverses_id for reversed cash payments.
 */
class Version001200Date20261222120000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$id = ['notnull' => true, 'unsigned' => true];
		$ref = ['notnull' => false, 'unsigned' => true];
		$money = ['notnull' => true, 'default' => 0];

		if (!$schema->hasTable('faktura_cash_books')) {
			$t = $schema->createTable('faktura_cash_books');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true] + $id);
			$t->addColumn('company_id', Types::BIGINT, $id);
			$t->addColumn('start_date', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('opening_balance', Types::BIGINT, $money);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, $id);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id'], 'faktura_cashb_company');
		}
		if (!$schema->hasTable('faktura_cash_entries')) {
			$t = $schema->createTable('faktura_cash_entries');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true] + $id);
			$t->addColumn('company_id', Types::BIGINT, $id);
			$t->addColumn('number', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('entry_date', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('amount', Types::BIGINT, $money);
			$t->addColumn('text', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('receipt_number', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('taxes', Types::TEXT, ['notnull' => false]);
			$t->addColumn('file_sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('reason', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('request_key', Types::STRING, ['notnull' => false, 'length' => 64]);
			foreach (['document_id', 'payment_id', 'expense_id', 'reverses_id', 'file_id'] as $column) {
				$t->addColumn($column, Types::BIGINT, $ref);
			}
			$t->addColumn('content_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, $id);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'number'], 'faktura_cashe_number');
			$t->addIndex(['company_id', 'entry_date'], 'faktura_cashe_date');
			// An entry can be reversed once; a payment or expense has one entry
			$t->addUniqueIndex(['reverses_id'], 'faktura_cashe_reverses');
			$t->addUniqueIndex(['payment_id'], 'faktura_cashe_payment');
			$t->addUniqueIndex(['expense_id'], 'faktura_cashe_expense');
			$t->addUniqueIndex(['company_id', 'request_key'], 'faktura_cashe_request');
		}
		if (!$schema->hasTable('faktura_cash_counts')) {
			$t = $schema->createTable('faktura_cash_counts');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true] + $id);
			$t->addColumn('company_id', Types::BIGINT, $id);
			$t->addColumn('counted_on', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('counted', Types::BIGINT, $money);
			$t->addColumn('expected', Types::BIGINT, $money);
			$t->addColumn('difference', Types::BIGINT, $money);
			$t->addColumn('denominations', Types::TEXT, ['notnull' => false]);
			$t->addColumn('note', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('entry_id', Types::BIGINT, $ref);
			$t->addColumn('request_key', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, $id);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id', 'counted_on'], 'faktura_cashc_date');
			$t->addUniqueIndex(['company_id', 'request_key'], 'faktura_cashc_request');
		}
		if (!$schema->hasTable('faktura_cash_closings')) {
			$t = $schema->createTable('faktura_cash_closings');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true] + $id);
			$t->addColumn('company_id', Types::BIGINT, $id);
			$t->addColumn('month', Types::STRING, ['notnull' => true, 'length' => 7]);
			foreach (['opening_balance', 'income', 'expenses', 'closing_balance', 'entry_count'] as $column) {
				$t->addColumn($column, Types::BIGINT, $money);
			}
			$t->addColumn('content_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('prev_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('pdf_file_id', Types::BIGINT, $ref);
			$t->addColumn('pdf_sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, $id);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['company_id', 'month'], 'faktura_cashm_month');
		}

		$payments = $schema->getTable('faktura_payments');
		if (!$payments->hasColumn('reverses_id')) {
			$payments->addColumn('reverses_id', Types::BIGINT, $ref);
		}
		return $schema;
	}
}
