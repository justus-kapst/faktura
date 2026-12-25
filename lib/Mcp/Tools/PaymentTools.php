<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Db\Payment;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Mcp\ToolResult;
use OCA\Faktura\Service\DunningService;
use OCA\Faktura\Service\IncomeTurnOfYearService;
use OCA\Faktura\Service\PaymentService;

/** Payments and reminders (dunning). */
class PaymentTools implements ToolProvider {
	public function __construct(
		private PaymentService $payments,
		private IncomeTurnOfYearService $turnOfYear,
		private DunningService $dunning,
		private DocumentTools $documents,
	) {
	}

	public function tools(): array {
		$document = ['id' => Schema::int('ID of the invoice or credit note')];
		$reminder = ['dunningId' => Schema::int('ID of the reminder (see list_reminders)')];
		return [
			new Tool('record_payment', 'payments', 'Record payment',
				'Records a payment received for an invoice (or paid out for a credit note). Returns the payment state with the open amount, overpaidAmount when more was paid than due, and paidCharges for reminder fees and interest paid on top (cents). To record money paid back to a customer who paid too much on an invoice, use "refund". More than "openAmount" (see list_payments) is accepted as an overpayment: ask the user first. Ask as well when the date is in the future, more than a year ago or long before the date of the document. A cash payment dated before "cashBookStart" (null: no cash book is kept) gets no entry in the cash book, because the opening balance already takes it into account.',
				Schema::company($document + [
					'amount' => Schema::decimal('Amount in the document currency.'),
					'paidOn' => Schema::date('Payment date'),
					'method' => Schema::string('Payment method, default transfer', Payment::METHODS),
					'reference' => Schema::string('Reference, e.g. bank transaction text'),
					'bankAccountId' => Schema::int('Bank account the money went to (see list_bank_accounts)'),
					'withDiscount' => Schema::bool('The customer took the agreed cash discount (Skonto): the rest, at most the agreed discount, counts as paid'),
					'refund' => Schema::bool('For an invoice: the amount was paid back to the customer, at most overpaidAmount and paidCharges together'),
					'requestId' => Schema::string('Any unique text for this payment. Sending the same requestId again does not record it twice: use it when a call may be repeated (automation, timeouts).'),
				], ['id', 'amount', 'paidOn']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$this->payments->add($u, $companyId, $a->int('id'), $a->input());
					return $this->documents->paymentState($u, $companyId, $a->int('id'));
				}),
			new Tool('set_payment_year', 'payments', 'Set year of a payment',
				'Year in which regularly recurring income (rent received, maintenance contract, hosting) counts in the cash-basis summary that was paid shortly before or after the turn of the year. "turnOfYear.income" of the cash-basis report lists payments with the years to choose from, "asked" for those that look regular: with "byDueDate" (Austria) the year in which it was due counts, otherwise (Germany) the year it is for, if it was also due within these days. Ask the user, do not guess. The VAT return does not change.',
				Schema::company($document + ['paymentId' => Schema::int('ID of the payment (see list_payments)'), 'year' => Schema::int('Year; leave it out to go back to the year of the payment')], ['id', 'paymentId']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$this->turnOfYear->choose($u, $companyId, $a->int('id'), $a->int('paymentId'), $a->optInt('year'));
					return $this->documents->paymentState($u, $companyId, $a->int('id'));
				}, idempotent: true),
			new Tool('set_paid_charges', 'payments', 'Set paid fees and interest',
				'Says how much of the money paid beyond an invoice are reminder fees and default interest (paidCharges in list_payments). They have no VAT, unlike what was paid by mistake (overpaidAmount). By itself Faktura takes what the reminders asked for.',
				Schema::company($document + ['amount' => Schema::decimal('Fees and interest in the document currency, "0" for none. Leave out to go back to what the reminders asked for.')], ['id']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$this->payments->setCharges($u, $companyId, $a->int('id'), $a->input()['amount'] ?? null);
					return $this->documents->paymentState($u, $companyId, $a->int('id'));
				}, idempotent: true),
			new Tool('keep_overpayment', 'payments', 'Keep overpayment',
				'Keeps what was paid too much on an invoice (overpaidAmount), usually a few cents: the invoice is no longer marked as overpaid. Turnover and VAT do not change, and it can still be paid back or set off. If more is paid too much later, the invoice is marked again.',
				Schema::company($document + ['keep' => Schema::bool('false: mark the invoice as overpaid again. Default true')], ['id']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$this->payments->keepOverpaid($u, $companyId, $a->int('id'), ($a->input()['keep'] ?? true) !== false);
					return $this->documents->paymentState($u, $companyId, $a->int('id'));
				}, idempotent: true),
			new Tool('set_off_overpayment', 'payments', 'Set off overpayment',
				'Settles another open invoice of the same customer with what was paid too much on an invoice (overpaidAmount). No money moves: Faktura records a payment with the method "offset" on both invoices. Deleting one of them deletes the other as well. Ask the user first.',
				Schema::company([
					'id' => Schema::int('ID of the overpaid invoice'),
					'targetId' => Schema::int('ID of the open invoice of the same customer (see list_open_items)'),
					'paidOn' => Schema::date('Day of the set-off'),
					'amount' => Schema::decimal('Amount in the document currency. Leave out to set off as much as possible.'),
				], ['id', 'targetId', 'paidOn']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$this->payments->offset($u, $companyId, $a->int('id'), $a->input());
					return $this->documents->paymentState($u, $companyId, $a->int('id'));
				}),
			new Tool('write_off_invoice', 'payments', 'Write off invoice',
				'Writes off what is still open on an invoice because it is uncollectible (insolvency of the customer, failed enforcement, or no payment to be expected for the foreseeable future). A late payment, a mere doubt or an instalment agreement is not enough, and the tax office can ask for proof. With VAT by invoice date turnover and VAT go down on that day, with cash-basis VAT and for small businesses nothing changes. The invoice is then settled ("writtenOff" in list_payments, paymentStatus "paid") and no longer reminded. If the customer pays after all, use record_payment: turnover and VAT come back with the payment. To undo it, delete the entry with the method "write_off" using delete_payment. Ask the user first.',
				Schema::company($document + [
					'writtenOffOn' => Schema::date('Day on which the invoice became uncollectible, e.g. the opening of insolvency proceedings; not in the future'),
					'reason' => Schema::string('Why it will not be paid'),
					'amount' => Schema::decimal('Amount in the document currency. Leave out to write off all that is open.'),
				], ['id', 'writtenOffOn', 'reason']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$this->payments->writeOff($u, $companyId, $a->int('id'), $a->input());
					return $this->documents->paymentState($u, $companyId, $a->int('id'));
				}),
			new Tool('delete_payment', 'payments', 'Delete payment',
				'Deletes a recorded payment, or undoes a write-off. A set-off is deleted on both invoices. Cash payments that are in the cash book cannot be deleted; use reverse_payment.',
				Schema::company($document + ['paymentId' => Schema::int('ID of the payment (see list_payments)')], ['id', 'paymentId']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$this->payments->delete($u, $companyId, $a->int('paymentId'), documentId: $a->int('id'));
					return $this->documents->paymentState($u, $companyId, $a->int('id'));
				}, destructive: true, idempotent: true),
			new Tool('reverse_payment', 'payments', 'Reverse cash payment',
				'Takes back a cash payment that is in the cash book with a second payment of the opposite amount. Both stay visible; this cannot be undone.',
				Schema::company($document + [
					'paymentId' => Schema::int('ID of the payment (see list_payments)'),
					'date' => Schema::date('Date of the reversal, default the payment date, or today if that month is closed. Not before the payment date and not in the future'),
					'reason' => Schema::string('Why it is reversed'),
				], ['id', 'paymentId', 'reason']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$this->payments->reverse($u, $companyId, $a->int('id'), $a->int('paymentId'), $a->optString('date'), $a->string('reason'));
					return $this->documents->paymentState($u, $companyId, $a->int('id'));
				}, destructive: true),
			new Tool('create_reminder', 'payments', 'Issue reminder',
				'Issues the next reminder level (payment reminder, then dunning letters with fees/interest as configured) for an overdue invoice, at most one per invoice and day. It is not sent; use send_reminder.',
				Schema::company($document, ['id']),
				fn (Args $a, string $u) => $this->dunning->create($u, $a->companyId(), $a->int('id'))),
			new Tool('get_reminder_pdf', 'payments', 'Get reminder PDF', 'PDF of a reminder letter.',
				Schema::company($reminder, ['dunningId']),
				function (Args $a, string $u): ToolResult {
					$companyId = $a->companyId();
					$pdf = $this->dunning->pdf($u, $companyId, $a->int('dunningId'));
					return ToolResult::file('faktura://companies/' . $companyId . '/dunnings/' . $a->int('dunningId') . '/' . rawurlencode($pdf['filename']),
						'application/pdf', $pdf['pdf'], ['filename' => $pdf['filename']]);
				}, readOnly: true, idempotent: true),
			new Tool('get_dunning_settings', 'payments', 'Get dunning settings', 'Reminder levels, days, fees, interest and "smallRest": invoices that are mostly paid are not reminded automatically below this open amount (0: every rest is reminded).',
				Schema::company(),
				fn (Args $a, string $u) => $this->dunning->settings($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('send_reminder', 'mail', 'Send reminder by e-mail',
				'Sends a reminder letter with the invoice to the customer. Missing fields are taken from the suggestion. This sends real e-mail: confirm with the user first.',
				Schema::company($reminder + [
					'to' => Schema::string('Recipients, comma separated'),
					'cc' => Schema::string('CC recipients, comma separated'),
					'subject' => Schema::string('Subject'),
					'body' => Schema::string('Text'),
					'copyToCompany' => Schema::bool('Send a copy to the company e-mail address'),
				], ['dunningId']),
				function (Args $a, string $u) {
					$companyId = $a->companyId();
					$suggestion = $this->dunning->mailSuggestion($u, $companyId, $a->int('dunningId'));
					$input = $a->input(['companyId', 'dunningId']) + ['to' => $suggestion['to'], 'cc' => $suggestion['cc'], 'subject' => $suggestion['subject'], 'body' => $suggestion['body']];
					return $this->dunning->send($u, $companyId, $a->int('dunningId'), $input);
				}),
		];
	}
}
