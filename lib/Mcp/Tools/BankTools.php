<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Service\BankAccountService;
use OCA\Faktura\Service\BankImportService;

/** Bank accounts, statement import and matching of transactions. */
class BankTools implements ToolProvider {
	public function __construct(
		private BankImportService $bank,
		private BankAccountService $accounts,
	) {
	}

	public function tools(): array {
		$entry = Schema::company(['id' => Schema::int('ID of the bank transaction')], ['id']);
		$account = [
			'name' => Schema::string('Name of the account'),
			'iban' => Schema::string('IBAN'),
			'bic' => Schema::string('BIC'),
			'ledgerAccount' => Schema::string('Ledger account for accounting exports'),
			'archived' => Schema::bool('Archived'),
		];
		$file = [
			'filename' => Schema::string('File name; the extension helps to detect the format (.csv, .xml for CAMT)'),
			'content' => Schema::string('Content of the bank statement file (CSV or CAMT.052/053/054 XML; MT940 is not supported)'),
			'bankAccountId' => Schema::int('Bank account of the statement'),
			'mapping' => ['type' => 'object', 'description' => 'CSV only, when the import asks for it: column mapping {columns: {bookingDate: 0, amount: 3, remittance: 5, counterpartyName: 2, …} (0-based column index or header name), delimiter, hasHeader, dateFormat (PHP, e.g. d.m.Y), decimalSeparator, thousandsSeparator}. The error of a first try contains the first rows and bank presets.'],
			'saveMapping' => Schema::bool('Remember the mapping for the bank account'),
		];
		return [
			new Tool('list_bank_accounts', 'bank', 'List bank accounts', 'Bank accounts of the company.', Schema::company(),
				fn (Args $a, string $u) => $this->accounts->list($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('create_bank_account', 'bank', 'Create bank account', 'Adds a bank account.',
				Schema::company($account, ['name']),
				fn (Args $a, string $u) => $this->accounts->create($u, $a->companyId(), $a->input())),
			new Tool('update_bank_account', 'bank', 'Update bank account', 'Changes a bank account; only the given fields change.',
				Schema::company(['id' => Schema::int('ID of the bank account')] + $account, ['id']),
				function (Args $a, string $u) {
					$companyId = $a->companyId();
					$current = [];
					foreach ($this->accounts->list($u, $companyId) as $existing) {
						$data = $existing instanceof \JsonSerializable ? $existing->jsonSerialize() : (array)$existing;
						if (($data['id'] ?? null) === $a->int('id')) {
							$current = $data;
						}
					}
					return $this->accounts->update($u, $companyId, $a->int('id'), array_merge($current, $a->input()));
				}, idempotent: true),
			new Tool('list_bank_transactions', 'bank', 'List bank transactions',
				'Imported bank transactions, the newest 500. Open ones come with suggested matching invoices; "returnOf" names the invoices of a return debit (book_bank_return_debit). "settled" names documents in the text that have nothing left to pay: the payment is recorded already, or the customer has paid twice. Then ask the user before booking it on another document.',
				Schema::company(['status' => Schema::string('Status, default open', ['open', 'booked', 'ignored'])]),
				fn (Args $a, string $u) => array_slice($this->bank->entries($u, $a->companyId(), $a->optString('status') ?? 'open'), 0, 500),
				readOnly: true, idempotent: true),
			new Tool('list_bank_imports', 'bank', 'List bank imports', 'History of imported statement files.', Schema::company(),
				fn (Args $a, string $u) => $this->bank->history($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('preview_bank_import', 'bank', 'Preview bank import',
				'Dry run of a statement import: which transactions would be imported. Nothing is stored.',
				Schema::company($file, ['filename', 'content']),
				fn (Args $a, string $u) => $this->bank->preview($u, $a->companyId(), $a->string('content'), $this->mapping($a), $a->optInt('bankAccountId')),
				readOnly: true, idempotent: true),
			new Tool('import_bank_statement', 'bank', 'Import bank statement',
				'Imports a bank statement (CSV, CAMT). Clearly matching payments, return debits and fixed costs are booked right away; the rest stays open with suggestions (list_bank_transactions). Transactions imported before are skipped; possible duplicates are left out and listed in "possibleDuplicates".',
				Schema::company($file + ['skip' => Schema::array(Schema::int('index from preview_bank_import'), 'Transactions not to import. When given, possible duplicates that are not in the list are imported; [] imports all of them.')], ['filename', 'content']),
				fn (Args $a, string $u) => $this->bank->import($u, $a->companyId(), $a->string('filename'), $a->string('content'), $this->mapping($a), $a->bool('saveMapping'), $a->optInt('bankAccountId'), $a->has('skip') ? array_map('intval', array_values($a->array('skip'))) : null)),
			new Tool('book_bank_transaction', 'bank', 'Book bank transaction',
				'Books a bank transaction as payment on one or more invoices (incoming money) or credit notes (outgoing money).',
				Schema::company(['id' => Schema::int('ID of the bank transaction'), 'allocations' => Schema::array(Schema::object([
					'documentId' => Schema::int('Invoice or credit note'),
					'amount' => Schema::decimal('Amount booked on this document.'),
					'withDiscount' => Schema::bool('As in record_payment'),
				], ['documentId', 'amount']), 'Split of the transaction')], ['id', 'allocations']),
				fn (Args $a, string $u) => $this->bank->confirm($u, $a->companyId(), $a->int('id'), array_values($a->array('allocations')))),
			new Tool('book_bank_return_debit', 'bank', 'Book return debit',
				'Books an open outgoing transaction as the return of the SEPA direct debit in its "returnOf": the invoices are open again, a fee becomes a draft expense.', $entry,
				fn (Args $a, string $u) => $this->bank->bookReturnDebit($u, $a->companyId(), $a->int('id'))),
			new Tool('ignore_bank_transaction', 'bank', 'Ignore bank transaction', 'Marks a transaction as not relevant for invoices.', $entry,
				fn (Args $a, string $u) => $this->bank->ignore($u, $a->companyId(), $a->int('id')), idempotent: true),
			new Tool('reopen_bank_transaction', 'bank', 'Reopen bank transaction', 'Undoes booking or ignoring a transaction (deletes the payments it created).', $entry,
				fn (Args $a, string $u) => $this->bank->reopen($u, $a->companyId(), $a->int('id')), destructive: true, idempotent: true),
		];
	}

	/** @return array<string, mixed>|null */
	private function mapping(Args $a): ?array {
		return $a->has('mapping') ? $a->array('mapping') : null;
	}
}
