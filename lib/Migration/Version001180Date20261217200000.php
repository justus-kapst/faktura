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
 * Fixed costs (docs/fixed-costs.md):
 * - faktura_fixed_costs: template and schedule of a recurring expense
 * - faktura_expenses.fixed_cost_id / fixed_cost_due / fixed_cost_state:
 *   the period a draft was created for and whether its receipt is in
 * - faktura_bank_entries.expense_id: a debit assigned to an expense
 */
class Version001180Date20261217200000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		if (!$schema->hasTable('faktura_fixed_costs')) {
			$t = $schema->createTable('faktura_fixed_costs');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'unsigned' => true]);
			$t->addColumn('company_id', Types::BIGINT, ['unsigned' => true]);
			$t->addColumn('name', Types::STRING, ['length' => 255]);
			$t->addColumn('supplier_name', Types::STRING, ['length' => 255]);
			$t->addColumn('supplier_vat_id', Types::STRING, ['length' => 32, 'notnull' => false]);
			$t->addColumn('supplier_country', Types::STRING, ['length' => 2, 'notnull' => false]);
			// texts that identify the supplier on receipts, mails and bank debits
			$t->addColumn('match_text', Types::STRING, ['length' => 500, 'notnull' => false]);
			$t->addColumn('counterparty_iban', Types::STRING, ['length' => 34, 'notnull' => false]);
			// mail | portal | paper
			$t->addColumn('receipt_via', Types::STRING, ['length' => 16, 'default' => 'mail']);
			$t->addColumn('portal_url', Types::STRING, ['length' => 1000, 'notnull' => false]);
			$t->addColumn('frequency', Types::STRING, ['length' => 16]);
			$t->addColumn('start_date', Types::DATE);
			$t->addColumn('next_date', Types::DATE, ['notnull' => false]);
			$t->addColumn('end_date', Types::DATE, ['notnull' => false]);
			$t->addColumn('payment_method', Types::STRING, ['length' => 16, 'notnull' => false]);
			// JSON list of expense lines: category, description, amount, vatRate, privatePercent, deductible
			$t->addColumn('line_items', Types::TEXT, ['notnull' => false]);
			// the receipt's amount is taken as it is (single line), e.g. phone bills with extra usage
			$t->addColumn('variable_amount', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
			$t->addColumn('amounts_are_gross', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$t->addColumn('gross_total', Types::BIGINT, ['default' => 0]);
			// contract: end of the current term, notice period, automatic renewal
			$t->addColumn('contract_end', Types::DATE, ['notnull' => false]);
			$t->addColumn('notice_value', Types::INTEGER, ['notnull' => false]);
			// days | weeks | months
			$t->addColumn('notice_unit', Types::STRING, ['length' => 8, 'notnull' => false]);
			$t->addColumn('renewal_months', Types::INTEGER, ['notnull' => false]);
			// last cancel-by day a reminder was sent for, and how early (30 or 7 days)
			$t->addColumn('notice_reminded', Types::STRING, ['length' => 16, 'notnull' => false]);
			$t->addColumn('note', Types::STRING, ['length' => 4000, 'notnull' => false]);
			$t->addColumn('active', Types::BOOLEAN, ['notnull' => false, 'default' => true]);
			$t->addColumn('run_as', Types::STRING, ['length' => 64]);
			$t->addColumn('last_run_at', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$t->addColumn('last_error', Types::STRING, ['length' => 1000, 'notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->addColumn('updated_at', Types::BIGINT, ['unsigned' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['company_id'], 'faktura_fc_company');
			$t->addIndex(['active', 'next_date'], 'faktura_fc_due');
			$changed = true;
		}
		$expenses = $schema->getTable('faktura_expenses');
		if (!$expenses->hasColumn('fixed_cost_id')) {
			$expenses->addColumn('fixed_cost_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$expenses->addColumn('fixed_cost_due', Types::DATE, ['notnull' => false]);
			// missing | ready | review (only meaningful for drafts)
			$expenses->addColumn('fixed_cost_state', Types::STRING, ['length' => 16, 'notnull' => false]);
			$expenses->addIndex(['company_id', 'fixed_cost_id'], 'faktura_exp_fc');
			$changed = true;
		}
		$entries = $schema->getTable('faktura_bank_entries');
		if (!$entries->hasColumn('expense_id')) {
			$entries->addColumn('expense_id', Types::BIGINT, ['unsigned' => true, 'notnull' => false]);
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
