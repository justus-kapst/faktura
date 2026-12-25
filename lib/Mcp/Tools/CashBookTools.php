<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\CashBook\CashTypes;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\ExpenseCategories;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\McpSettings;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Mcp\ToolResult;
use OCA\Faktura\Service\CashBookService;

/** Cash book. Starting the book and closing months is left to a person in the app. */
class CashBookTools implements ToolProvider {
	public function __construct(
		private CashBookService $cashBook,
		private McpSettings $settings,
	) {
	}

	public function tools(): array {
		return [
			new Tool('list_cash_entries', 'cash_book', 'List cash book entries',
				'Entries of the cash book with the balance after each of them, opening and closing balance, totals (also per category) and the current balance ("balance"). Amounts are cents; negative = out of the cash box. Give a month or a period; default is the current month. A month also has its cash counts: "difference" as it was counted, "open" what is still neither booked nor explained by entries made since, "movedAfter" the ids of the entries that moved cash after the count.',
				Schema::company([
					'month' => Schema::string('Month as YYYY-MM'),
					'from' => Schema::date('First day of a period (with until)'),
					'until' => Schema::date('Last day of a period (with from)'),
				]),
				function (Args $a, string $u): array {
					$from = $a->optString('from');
					$until = $a->optString('until');
					if ($from === null && $until === null) {
						return $this->cashBook->month($u, $a->companyId(), $a->optString('month'));
					}
					if ($from === null || $until === null) {
						throw new ValidationException([$from === null ? 'from' : 'until' => 'Required']);
					}
					return $this->cashBook->period($u, $a->companyId(), $from, $until);
				}, readOnly: true, idempotent: true),
			new Tool('create_cash_entry', 'cash_book', 'Create cash book entry',
				'Records cash income without an invoice, a purchase paid in cash, money back for a purchase, a private deposit or withdrawal, or money moved between the bank account and the cash box. Entries are final; mistakes are corrected with correct_cash_entry or reverse_cash_entry. '
				. 'Do not use it for a paid invoice (record_payment with method cash) or an expense that is already recorded: those get into the cash book by themselves.',
				Schema::company([
					'type' => Schema::string('income = cash income without an invoice, expense = purchase paid in cash, refund = money back for a purchase (from the shop, or left over from an employee), private_deposit = own money into the cash box, private_withdrawal = taken out privately, from_bank = fetched from the bank account, to_bank = taken to the bank', [CashTypes::INCOME, CashTypes::EXPENSE, CashTypes::REFUND, ...array_keys(CashTypes::MANUAL)]),
					'amount' => Schema::decimal('Gross amount, always positive; required unless "lines" are given.'),
					'date' => Schema::date('Day the cash moved, default today'),
					'text' => Schema::string('Text; required for income (what was sold, or "Tageseinnahme"), default the name of the type'),
					'vatRate' => Schema::decimal('VAT rate in percent contained in the amount, for income, expense and refund (as on the purchase). Ask when unknown. For income "0" means tax-exempt or without VAT; only the German zero rate (§ 12 Abs. 3 UStG, e.g. photovoltaics) is "zero", reported in Kz 87 instead of Kz 48.'),
					'supplierName' => Schema::string('expense, refund: shop, supplier or employee'),
					'category' => Schema::string('expense, refund: category (for a refund that of the purchase)', array_keys(ExpenseCategories::LABELS)),
					'vehicle' => Schema::string('expense, refund: licence plate of the vehicle the cost belongs to, from list_vehicles. Set it for vehicle costs (fuel, repair, washing); ask when unknown.'),
					'receiptNumber' => Schema::string('Number of the receipt, e.g. of the bank slip'),
					'filePath' => Schema::string('Receipt in the user\'s Nextcloud files, e.g. "Belege/einzahlung.pdf"; a copy is archived'),
					'deductible' => Schema::bool('expense, refund: input tax deductible. Default true, except vehicle costs of Austrian companies'),
					'lines' => self::lines('income, expense, refund: parts with different VAT rates or categories, instead of "amount"'),
					'requestId' => Schema::string('Any unique text for this entry. Sending the same requestId again does not record it twice: use it when a call may be repeated (automation, timeouts).'),
				], ['type']),
				fn (Args $a, string $u) => $this->cashBook->add($u, $a->companyId(), $a->input())),
			new Tool('correct_cash_entry', 'cash_book', 'Correct cash book entry',
				'Reverses an entry made by hand (not a payment or expense) and records the right one in a single step. Give all values of the right entry. Confirm with the user first.',
				Schema::company([
					'id' => Schema::int('ID of the wrong entry (see list_cash_entries)'),
					'reason' => Schema::string('Why it is corrected'),
					'type' => Schema::string('As in create_cash_entry', [CashTypes::INCOME, ...array_keys(CashTypes::MANUAL)]),
					'amount' => Schema::decimal('Gross amount, always positive; required unless "lines" are given.'),
					'date' => Schema::date('Day the cash moved'),
					'text' => Schema::string('Text'),
					'vatRate' => Schema::decimal('VAT rate in percent, for income; "0" and "zero" as in create_cash_entry'),
					'receiptNumber' => Schema::string('Number of the receipt'),
					'lines' => self::lines('income: parts with different VAT rates, instead of "amount"'),
					'filePath' => Schema::string('Receipt, as in create_cash_entry'),
					'requestId' => Schema::string('As in create_cash_entry'),
				], ['id', 'reason', 'type', 'date']),
				fn (Args $a, string $u) => $this->cashBook->correct($u, $a->companyId(), $a->int('id'), $a->input()), destructive: true),
			new Tool('reverse_cash_entry', 'cash_book', 'Reverse cash book entry',
				'Reverses an entry with a second one of the opposite amount; both stay in the book. An entry that comes from a payment or an expense reverses that payment or expense too; the admin has to allow the tool group "Payments and reminders" or "Expenses" for that. This cannot be undone: confirm with the user first.',
				Schema::company([
					'id' => Schema::int('ID of the entry (see list_cash_entries)'),
					'reason' => Schema::string('Why it is reversed'),
					'date' => Schema::date('Date of the reversal, default the date of the entry, or today if its month is closed. Not before the date of the entry (of an expense not before its receipt date either) and not in the future'),
				], ['id', 'reason']),
				function (Args $a, string $u): array {
					$this->requireGroupOfOrigin($u, $a->companyId(), $a->int('id'));
					return $this->cashBook->reverse($u, $a->companyId(), $a->int('id'), $a->optString('date'), $a->string('reason'));
				}, destructive: true),
			new Tool('record_cash_count', 'cash_book', 'Record cash count',
				'Records what was counted in the cash box and the difference to the cash book. The difference is only booked with bookAs.',
				Schema::company([
					'counted' => Schema::decimal('Counted amount; not needed with denominations.'),
					'denominations' => ['type' => 'object', 'description' => 'Number of notes and coins by their value in cents, e.g. {"5000": 2, "200": 7}'],
					'expected' => Schema::decimal('Balance the difference was shown for; refused if the book has changed since.'),
					'date' => Schema::date('Day of the count (end of the day), default today'),
					'bookAs' => Schema::string('none = only record it (default), difference = cash surplus or shortage, income = the surplus is the takings of the day', ['none', CashTypes::DIFFERENCE, CashTypes::INCOME]),
					'vatRate' => Schema::decimal('VAT rate in percent of the takings, with bookAs income; "0" and "zero" as in create_cash_entry'),
					'note' => Schema::string('Note, e.g. the reason of a difference'),
					'requestId' => Schema::string('As in create_cash_entry'),
				]),
				fn (Args $a, string $u) => $this->cashBook->count($u, $a->companyId(), $a->input())),
			new Tool('get_cash_book_pdf', 'cash_book', 'Get cash book PDF',
				'Cash book of a month as PDF: final for a closed month, otherwise marked as preliminary.',
				Schema::company(['month' => Schema::string('Month as YYYY-MM')], ['month']),
				function (Args $a, string $u): ToolResult {
					$companyId = $a->companyId();
					$pdf = $this->cashBook->pdf($u, $companyId, $a->string('month'));
					return ToolResult::file('faktura://companies/' . $companyId . '/cash-book/' . rawurlencode($pdf['filename']),
						'application/pdf', $pdf['content'], ['filename' => $pdf['filename']]);
				}, readOnly: true, idempotent: true),
			new Tool('get_cash_day_report', 'cash_book', 'Get daily cash report',
				'Daily cash report (Kassenbericht) as PDF: takings of the day worked out backwards from the counted cash. Cash moved after the count (e.g. taken to the bank) is shown separately.',
				Schema::company(['date' => Schema::date('Day')], ['date']),
				function (Args $a, string $u): ToolResult {
					$companyId = $a->companyId();
					$pdf = $this->cashBook->dayPdf($u, $companyId, $a->string('date'));
					return ToolResult::file('faktura://companies/' . $companyId . '/cash-book/' . rawurlencode($pdf['filename']),
						'application/pdf', $pdf['content'], ['filename' => $pdf['filename']]);
				}, readOnly: true, idempotent: true),
			new Tool('export_cash_book', 'cash_book', 'Export cash book',
				'All data of the entries of a period as CSV (German headings), for the tax advisor or a tax audit.',
				Schema::company(['from' => Schema::date('First day'), 'until' => Schema::date('Last day')], ['from', 'until']),
				function (Args $a, string $u): ToolResult {
					$companyId = $a->companyId();
					$csv = $this->cashBook->csv($u, $companyId, $a->string('from'), $a->string('until'));
					return ToolResult::textFile('faktura://companies/' . $companyId . '/cash-book/' . rawurlencode($csv['filename']),
						'text/csv', $csv['content'], ['filename' => $csv['filename']]);
				}, readOnly: true, idempotent: true),
		];
	}

	/** Payments and expenses may only be reversed if the admin has switched on their own tool group. */
	private function requireGroupOfOrigin(string $userId, int $companyId, int $id): void {
		$group = ['payment' => 'payments', 'expense' => 'expenses'][$this->cashBook->origin($userId, $companyId, $id) ?? ''] ?? null;
		if ($group !== null && !$this->settings->isGroupEnabled($group)) {
			throw new ValidationException(['id' => sprintf('This entry comes from a payment or an expense. Reverse it in the app, or ask an administrator to enable the tool group "%s".', McpSettings::GROUPS[$group][0])]);
		}
	}

	/** @return array<string, mixed> */
	private static function lines(string $description): array {
		return Schema::array(Schema::object([
			'amount' => Schema::decimal('Gross amount, always positive.'),
			'vatRate' => Schema::decimal('As above'),
			'category' => Schema::string('expense, refund: default the category above', array_keys(ExpenseCategories::LABELS)),
			'vehicle' => Schema::string('expense, refund: default the vehicle above'),
			'deductible' => Schema::bool('expense, refund: default the value above'),
		], ['amount']), $description);
	}
}
