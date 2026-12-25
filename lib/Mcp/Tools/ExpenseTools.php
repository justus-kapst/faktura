<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Db\Payment;
use OCA\Faktura\Expense\ExpenseCategories;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Service\ExpenseImportService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\TurnOfYearService;

/** Expenses (incoming receipts) of the cash-basis bookkeeping. */
class ExpenseTools implements ToolProvider {
	public function __construct(
		private ExpenseService $expenses,
		private ExpenseImportService $imports,
		private TurnOfYearService $turnOfYear,
	) {
	}

	public function tools(): array {
		$id = Schema::company(['id' => Schema::int('ID of the expense')], ['id']);
		return [
			new Tool('list_expenses', 'read', 'List expenses',
				'Expenses (incoming receipts) of a company. Amounts are integer cents.',
				Schema::company([
					'status' => Schema::string('Only this status', ['draft', 'booked']),
					'year' => Schema::int('Only this year'),
				]),
				fn (Args $a, string $u) => $this->expenses->search($u, $a->companyId(), $a->optString('status'), $a->optInt('year')),
				readOnly: true, idempotent: true),
			new Tool('get_expense', 'read', 'Get expense', 'An expense with its lines.', $id,
				fn (Args $a, string $u) => $this->expenses->get($u, $a->companyId(), $a->int('id')),
				readOnly: true, idempotent: true),
			new Tool('list_unpaid_expenses', 'read', 'List unpaid expenses',
				'Booked supplier invoices that are not paid yet, the first due first. "open" is what is still to pay, less than "grossTotal" after part payments. "dueOn" may be missing. Amounts are integer cents.', Schema::company(),
				fn (Args $a, string $u) => $this->expenses->unpaid($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('list_expense_categories', 'read', 'List expense categories',
				'Categories for expense lines with the tax form field they go to.', Schema::company(),
				fn (Args $a, string $u) => $this->expenses->categories($u, $a->companyId()),
				readOnly: true, idempotent: true),

			new Tool('create_expense', 'expenses', 'Create expense',
				'Creates an expense as draft. Book it with book_expense.', self::schema(true),
				fn (Args $a, string $u) => $this->expenses->get($u, $a->companyId(), (int)$this->expenses->create($u, $a->companyId(), $a->input())->getId())),
			new Tool('update_expense', 'expenses', 'Update expense',
				'Changes a draft expense. Only the given fields change; "lines", if given, replaces all lines.', self::schema(false),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$id = $a->int('id');
					$stored = $this->expenses->get($u, $companyId, $id);
					$current = $stored['expense']->jsonSerialize();
					foreach (['receiptDate', 'paidOn', 'dueOn'] as $date) {
						$current[$date] = $current[$date] !== null ? substr((string)$current[$date], 0, 10) : null;
					}
					$this->expenses->update($u, $companyId, $id, array_merge($current, $a->input(), [
						// Do not write back old values over a change made meanwhile
						'revision' => $a->optString('revision') ?? $stored['revision'],
					]));
					return $this->expenses->get($u, $companyId, $id);
				}, idempotent: true),
			new Tool('book_expense', 'expenses', 'Book expense',
				'Books a draft expense (assigns the number, archives the receipt, makes it immutable). Ask the user first when the receipt or payment date is in the future or more than a year ago. An invoice that is not paid yet can be booked with "unpaid"; add the payment later with pay_expense. Paid in cash before "cashBookStart" (see get_expense), it gets no entry in the cash book: the opening balance already takes it into account.',
				Schema::company(['id' => Schema::int('ID of the expense'), 'revision' => Schema::string('"revision" of get_expense: books only if the draft was not changed since'), 'unpaid' => Schema::bool('true: book it without a payment date, because it is not paid yet')], ['id']),
				function (Args $a, string $u): array {
					$this->expenses->book($u, $a->companyId(), $a->int('id'), revision: $a->optString('revision'), unpaid: $a->bool('unpaid'));
					return $this->expenses->get($u, $a->companyId(), $a->int('id'));
				}, destructive: true),
			new Tool('pay_expense', 'expenses', 'Record the payment of an expense',
				'Adds the payment to a booked expense that was booked unpaid ("payable" of get_expense). If a debit on the bank account paid it, assign the bank transaction instead.',
				Schema::company([
					'id' => Schema::int('ID of the booked expense'),
					'paidOn' => Schema::date('Payment date, not in the future'),
					'paymentMethod' => Schema::string('Payment method, default transfer', Payment::METHODS),
					'amount' => Schema::decimal('Amount paid, default all that is open. Less is a part payment and the rest stays open, unless "discount" is true. A part payment is not possible in cash'),
					'discount' => Schema::bool('true: the rest is a cash discount the supplier granted; it also lowers the cost of a fixed asset. Ask the user'),
				], ['id', 'paidOn']),
				function (Args $a, string $u): array {
					$this->expenses->pay($u, $a->companyId(), $a->int('id'), $a->input());
					return $this->expenses->get($u, $a->companyId(), $a->int('id'));
				}, destructive: true),
			new Tool('undo_expense_payment', 'expenses', 'Take back the payment of an expense',
				'Removes the last payment if it was added by mistake with pay_expense ("unpayable" of get_expense). What it paid is open again; a cash discount is reversed.', $id,
				function (Args $a, string $u): array {
					$this->expenses->unpay($u, $a->companyId(), $a->int('id'));
					return $this->expenses->get($u, $a->companyId(), $a->int('id'));
				}, destructive: true),
			new Tool('reverse_expense', 'expenses', 'Reverse expense',
				'Reverses a booked expense with a counter-entry.',
				Schema::company(['id' => Schema::int('ID of the booked expense'), 'date' => Schema::date('Date of the reversal, default today; for a cash expense in the cash book the first possible day while its month is open. Not before the receipt date or the payment date ("reversibleFrom" of get_expense) and not in the future. The VAT return counts the reversal on this day, or on the receipt date if that is still to come'), 'reason' => Schema::string('Why it is reversed; required for a cash expense that is in the cash book')], ['id']),
				fn (Args $a, string $u) => $this->expenses->get($u, $a->companyId(), (int)$this->expenses->reverse($u, $a->companyId(), $a->int('id'), $a->optString('date'), $a->optString('reason'))->getId()),
				destructive: true),
			new Tool('set_expense_year', 'expenses', 'Set year of an expense',
				'Year in which a booked, regularly recurring expense (rent, insurance, wages) counts that was paid shortly before or after the turn of the year. "turnOfYear" of get_expense and of the cash-basis report has the years to choose from and what decides: with "byDueDate" (Austria) the year in which it was due, otherwise (Germany) the year it is for, if it was also due within these days. Ask the user, do not guess. The VAT return does not change.',
				Schema::company(['id' => Schema::int('ID of the booked expense'), 'year' => Schema::int('Year; leave it out to go back to the year of the payment')], ['id']),
				function (Args $a, string $u): array {
					$this->turnOfYear->choose($u, $a->companyId(), $a->int('id'), $a->optInt('year'));
					return $this->expenses->get($u, $a->companyId(), $a->int('id'));
				}, idempotent: true),
			new Tool('delete_expense', 'expenses', 'Delete expense', 'Deletes a draft expense.',
				Schema::company(['id' => Schema::int('ID of the expense'), 'revision' => Schema::string('"revision" of get_expense: deletes only if the draft was not changed since')], ['id']),
				function (Args $a, string $u): array {
					$this->expenses->delete($u, $a->companyId(), $a->int('id'), $a->optString('revision'));
					return ['deleted' => true];
				}, destructive: true, idempotent: true),
			new Tool('calculate_travel_allowance', 'expenses', 'Calculate travel allowance',
				'Mileage allowance and per diem for a business trip, as expense lines to use in create_expense.',
				Schema::company([
					'start' => Schema::string('Start, e.g. 2026-12-01T08:00'),
					'end' => Schema::string('End, e.g. 2026-12-01T18:30'),
					'km' => Schema::int('Kilometres driven with a private car'),
					'route' => Schema::string('Route'),
					'purpose' => Schema::string('Purpose of the trip'),
				], ['start', 'end']),
				fn (Args $a, string $u) => $this->expenses->travelAllowance($u, $a->companyId(), $a->string('start'), $a->string('end'),
					$a->optInt('km') ?? 0, trim((string)$a->optString('route')), trim((string)$a->optString('purpose'))),
				readOnly: true, idempotent: true),
			new Tool('import_receipts', 'expenses', 'Import receipts from Files',
				'Creates draft expenses from receipt files in the user\'s Nextcloud Files (PDF, image, e-invoice XML). E-invoices are read automatically.',
				Schema::company(['paths' => Schema::array(Schema::string('Path'), 'Paths in Nextcloud Files, e.g. /Belege/rechnung.pdf')], ['paths']),
				fn (Args $a, string $u) => $this->imports->importPaths($u, $a->companyId(), array_values(array_filter($a->array('paths'), 'is_string')))),
		];
	}

	/** @return array<string, mixed> */
	private static function schema(bool $create): array {
		$line = Schema::object([
			'category' => Schema::string('Category', array_keys(ExpenseCategories::LABELS)),
			'description' => Schema::string('Description'),
			'amount' => Schema::decimal('Amount (gross or net, see amountsAreGross).'),
			'vatRate' => Schema::decimal('VAT rate in percent, e.g. "20".'),
			'deductible' => Schema::bool('Input tax deductible. Default true, except vehicle costs of Austrian companies: there only for exceptions such as trucks, "Fiskal-LKW" and electric cars, ask the user.'),
			'privatePercent' => Schema::decimal('Private share in percent.'),
			'vehicle' => Schema::string('Licence plate of the vehicle the cost belongs to, from list_vehicles. Set it for vehicle costs (fuel, repair, washing); ask when unknown.'),
		], ['category', 'amount']);
		$properties = [
			'supplierName' => Schema::string('Supplier; needed for booking'),
			'supplierVatId' => Schema::string('Supplier VAT ID'),
			'supplierCountry' => Schema::string('Supplier country (ISO code)'),
			'receiptNumber' => Schema::string('Number of the receipt'),
			'receiptDate' => Schema::date('Receipt date'),
			'paidOn' => Schema::date('Payment date (counts for the cash-basis report)'),
			'dueOn' => Schema::date('Last day to pay, for an invoice that is not paid yet'),
			'paymentMethod' => Schema::string('Payment method', Payment::METHODS),
			'note' => Schema::string('Note'),
			'amountsAreGross' => Schema::bool('Line amounts include VAT, default true'),
			'filePath' => Schema::string('Receipt file in Nextcloud Files'),
			'lines' => Schema::array($line, $create ? 'Lines' : 'Lines; replaces all existing lines'),
		];
		return $create
			? Schema::company($properties, ['lines'])
			: Schema::company(['id' => Schema::int('ID of the draft expense'), 'revision' => Schema::string('"revision" of get_expense: changes only if the draft was not changed since')] + $properties, ['id']);
	}
}
