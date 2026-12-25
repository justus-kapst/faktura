<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Backup;

use OCA\Faktura\Db;

/**
 * Tables in a backup, in an order that a restore can insert them (master
 * data before the rows that point to it). Every table of the app belongs
 * here, except those in NOT_DATA; BackupTablesTest fails when a migration
 * adds one that is missing.
 */
final class BackupTables {
	/** table => entity class (for the column types) */
	public const TABLES = [
		'faktura_companies' => Db\Company::class,
		'faktura_company_users' => Db\CompanyUser::class,
		'faktura_number_ranges' => Db\NumberRange::class,
		'faktura_customers' => Db\Customer::class,
		'faktura_articles' => Db\Article::class,
		'faktura_vehicles' => Db\Vehicle::class,
		'faktura_bank_accounts' => Db\BankAccount::class,
		'faktura_creditors' => Db\Creditor::class,
		'faktura_documents' => Db\Document::class,
		'faktura_document_lines' => Db\DocumentLine::class,
		'faktura_document_taxes' => Db\DocumentTax::class,
		'faktura_recurring' => Db\Recurring::class,
		'faktura_payments' => Db\Payment::class,
		'faktura_dunnings' => Db\Dunning::class,
		'faktura_sepa_mandates' => Db\SepaMandate::class,
		'faktura_sepa_runs' => Db\SepaRun::class,
		'faktura_sepa_run_items' => Db\SepaRunItem::class,
		// before the expenses: fixed_cost_id
		'faktura_fixed_costs' => Db\FixedCost::class,
		'faktura_expenses' => Db\Expense::class,
		'faktura_expense_lines' => Db\ExpenseLine::class,
		// after the expenses: fee_expense_id of return debits
		'faktura_bank_imports' => Db\BankImport::class,
		'faktura_bank_entries' => Db\BankEntry::class,
		// after the expenses and the bank transactions that paid them
		'faktura_expense_parts' => Db\ExpensePart::class,
		'faktura_assets' => Db\Asset::class,
		'faktura_vat_payments' => Db\VatPayment::class,
		// after the documents, payments and expenses they were made from
		'faktura_cash_books' => Db\CashBook::class,
		'faktura_cash_entries' => Db\CashEntry::class,
		'faktura_cash_counts' => Db\CashCount::class,
		'faktura_cash_closings' => Db\CashClosing::class,
		// after the bank accounts: they are named in the accounts JSON
		'faktura_bank_connections' => Db\BankConnection::class,
		'faktura_inbox_sources' => Db\InboxSource::class,
		'faktura_inbox_items' => Db\InboxItem::class,
		'faktura_audit_log' => Db\AuditLogEntry::class,
	];

	/** Locks of work that is running right now */
	public const NOT_DATA = ['faktura_locks'];

	/**
	 * Passwords, encrypted with the secret of this Nextcloud. Useless
	 * anywhere else and not something to spread in backup copies: they are
	 * left empty and have to be entered again after a restore.
	 */
	public const REDACTED = [
		'faktura_companies' => ['mail_secret', 'bank_sync_secret'],
		'faktura_bank_connections' => ['session_id', 'auth_state'],
		'faktura_inbox_sources' => ['secret'],
	];

	/** Columns holding Nextcloud file ids; the files go into the backup. */
	public const FILE_COLUMNS = [
		'faktura_documents' => ['pdf_file_id', 'xml_file_id'],
		'faktura_dunnings' => ['pdf_file_id'],
		'faktura_fixed_costs' => ['contract_file_id'],
		'faktura_expenses' => ['file_id', 'source_file_id'],
		'faktura_cash_entries' => ['file_id'],
		'faktura_cash_closings' => ['pdf_file_id'],
	];

	/**
	 * Columns pointing to a row of another table (besides company_id), for
	 * the restore, which gives every row a new id. Referenced tables come
	 * earlier in TABLES, except for references within the same table
	 * (corrected invoice, reversed expense), which are set afterwards.
	 * BackupTablesTest checks that every *_id column is either listed here
	 * or in NOT_REFERENCES.
	 */
	public const REFERENCES = [
		'faktura_documents' => ['customer_id' => 'faktura_customers', 'referenced_document_id' => 'faktura_documents', 'source_document_id' => 'faktura_documents'],
		'faktura_document_lines' => ['document_id' => 'faktura_documents', 'article_id' => 'faktura_articles', 'deducts_document_id' => 'faktura_documents'],
		'faktura_document_taxes' => ['document_id' => 'faktura_documents'],
		'faktura_recurring' => ['template_id' => 'faktura_documents', 'last_document_id' => 'faktura_documents'],
		'faktura_payments' => ['document_id' => 'faktura_documents', 'bank_account_id' => 'faktura_bank_accounts', 'reverses_id' => 'faktura_payments', 'discount_of' => 'faktura_payments', 'offset_of' => 'faktura_payments'],
		'faktura_dunnings' => ['document_id' => 'faktura_documents'],
		'faktura_sepa_mandates' => ['customer_id' => 'faktura_customers'],
		'faktura_sepa_runs' => ['bank_account_id' => 'faktura_bank_accounts'],
		'faktura_sepa_run_items' => ['run_id' => 'faktura_sepa_runs', 'document_id' => 'faktura_documents', 'mandate_id' => 'faktura_sepa_mandates'],
		'faktura_bank_imports' => ['bank_account_id' => 'faktura_bank_accounts'],
		'faktura_bank_entries' => ['import_id' => 'faktura_bank_imports', 'bank_account_id' => 'faktura_bank_accounts', 'customer_id' => 'faktura_customers', 'fee_expense_id' => 'faktura_expenses', 'expense_id' => 'faktura_expenses'],
		'faktura_expenses' => ['reverses_id' => 'faktura_expenses', 'discount_of_id' => 'faktura_expenses', 'fixed_cost_id' => 'faktura_fixed_costs'],
		'faktura_expense_lines' => ['expense_id' => 'faktura_expenses'],
		'faktura_expense_parts' => ['expense_id' => 'faktura_expenses', 'bank_entry_id' => 'faktura_bank_entries'],
		'faktura_inbox_items' => ['source_id' => 'faktura_inbox_sources', 'expense_id' => 'faktura_expenses'],
		'faktura_assets' => ['expense_id' => 'faktura_expenses', 'expense_line_id' => 'faktura_expense_lines'],
		'faktura_cash_entries' => ['document_id' => 'faktura_documents', 'payment_id' => 'faktura_payments', 'expense_id' => 'faktura_expenses', 'reverses_id' => 'faktura_cash_entries'],
		'faktura_cash_counts' => ['entry_id' => 'faktura_cash_entries'],
	];

	/** *_id columns that are not row references (identifiers, user ids, file ids). */
	public const NOT_REFERENCES = [
		'id', 'company_id', 'user_id', 'archive_user_id', 'vat_id', 'peppol_id', 'supplier_vat_id', 'sepa_creditor_id',
		'end_to_end_id', 'message_id', 'session_id', 'amended_from_creditor_id', 'entity_id', 'orig_company_id', 'orig_entity_id',
		'pdf_file_id', 'xml_file_id', 'file_id', 'source_file_id', 'contract_file_id',
	];

	/** Audit log entity_type => table, to point restored entries to the new rows. */
	public const AUDIT_ENTITIES = [
		'company' => 'faktura_companies',
		'article' => 'faktura_articles',
		'vehicle' => 'faktura_vehicles',
		'bank_account' => 'faktura_bank_accounts',
		'creditor' => 'faktura_creditors',
		'customer' => 'faktura_customers',
		'document' => 'faktura_documents',
		'dunning' => 'faktura_dunnings',
		'expense' => 'faktura_expenses',
		'payment' => 'faktura_payments',
		'recurring' => 'faktura_recurring',
		'fixed_cost' => 'faktura_fixed_costs',
		'sepa_mandate' => 'faktura_sepa_mandates',
		'sepa_run' => 'faktura_sepa_runs',
		'inbox_source' => 'faktura_inbox_sources',
		'asset' => 'faktura_assets',
		'vat_payment' => 'faktura_vat_payments',
		'cash_book' => 'faktura_cash_books',
		'cash_entry' => 'faktura_cash_entries',
		'cash_count' => 'faktura_cash_counts',
		'cash_closing' => 'faktura_cash_closings',
		'bank_connection' => 'faktura_bank_connections',
	];

	/** Short name used for the files in the archive: faktura_documents -> documents */
	public static function shortName(string $table): string {
		return substr($table, strlen('faktura_'));
	}
}
