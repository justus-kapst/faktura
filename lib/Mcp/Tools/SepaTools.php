<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Db\SepaMandate;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Mcp\ToolResult;
use OCA\Faktura\Service\DirectDebitService;
use OCA\Faktura\Service\SepaMandateService;

/** SEPA mandates and direct debit runs. */
class SepaTools implements ToolProvider {
	public function __construct(
		private SepaMandateService $mandates,
		private DirectDebitService $directDebits,
	) {
	}

	public function tools(): array {
		$mandate = [
			'customerId' => Schema::int('Customer'),
			'debtorName' => Schema::string('Account holder; empty = name of the customer'),
			'debtorIban' => Schema::string('IBAN of the debtor'),
			'debtorBic' => Schema::string('BIC (optional)'),
			'mandateReference' => Schema::string('Mandate reference; empty = generated'),
			'mandateType' => Schema::string('Recurring or one-off', [SepaMandate::TYPE_RECURRING, SepaMandate::TYPE_ONE_OFF]),
			'scheme' => Schema::string('CORE (consumers and businesses) or B2B', [SepaMandate::SCHEME_CORE, SepaMandate::SCHEME_B2B]),
			'signedOn' => Schema::date('Date of signature'),
		];
		$mandateId = Schema::company(['id' => Schema::int('ID of the mandate')], ['id']);
		$runId = Schema::company(['id' => Schema::int('ID of the direct debit run')], ['id']);
		return [
			new Tool('list_sepa_mandates', 'sepa', 'List SEPA mandates', 'SEPA direct debit mandates, with whether they are usable.',
				Schema::company(['customerId' => Schema::int('Only of this customer')]),
				fn (Args $a, string $u) => $this->mandates->list($u, $a->companyId(), $a->optInt('customerId')),
				readOnly: true, idempotent: true),
			new Tool('create_sepa_mandate', 'sepa', 'Create SEPA mandate', 'Records a signed SEPA mandate of a customer.',
				Schema::company($mandate, ['customerId', 'debtorIban', 'signedOn']),
				fn (Args $a, string $u) => $this->mandates->toJson($this->mandates->create($u, $a->companyId(), $a->input()))),
			new Tool('update_sepa_mandate', 'sepa', 'Update SEPA mandate',
				'Changes a mandate; only the given fields change. IBAN/reference changes are sent to the bank with the next collection.',
				Schema::company(['id' => Schema::int('ID of the mandate')] + $mandate, ['id']),
				function (Args $a, string $u): array {
					$companyId = $a->companyId();
					$current = [];
					foreach ($this->mandates->list($u, $companyId) as $m) {
						if (($m['id'] ?? null) === $a->int('id')) {
							$current = $m;
						}
					}
					return $this->mandates->toJson($this->mandates->update($u, $companyId, $a->int('id'), array_merge($current, $a->input())));
				}, idempotent: true),
			new Tool('revoke_sepa_mandate', 'sepa', 'Revoke SEPA mandate', 'Marks a mandate as revoked; it can no longer be used.', $mandateId,
				fn (Args $a, string $u) => $this->mandates->toJson($this->mandates->revoke($u, $a->companyId(), $a->int('id'))),
				destructive: true, idempotent: true),
			new Tool('delete_sepa_mandate', 'sepa', 'Delete SEPA mandate', 'Deletes a mandate that was never used.', $mandateId,
				function (Args $a, string $u): array {
					$this->mandates->delete($u, $a->companyId(), $a->int('id'));
					return ['deleted' => true];
				}, destructive: true, idempotent: true),
			new Tool('list_direct_debit_candidates', 'sepa', 'List invoices to collect',
				'Open invoices that can be collected by direct debit on a collection date.',
				Schema::company(['collectionDate' => Schema::date('Planned collection date')]),
				fn (Args $a, string $u) => $this->directDebits->candidates($u, $a->companyId(), $a->optString('collectionDate')),
				readOnly: true, idempotent: true),
			new Tool('list_direct_debit_runs', 'sepa', 'List direct debit runs', 'The latest 50 direct debit files.', Schema::company(),
				fn (Args $a, string $u) => $this->directDebits->runs($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('create_direct_debit_run', 'sepa', 'Create direct debit run',
				'Creates a SEPA direct debit file (pain.008) for the given invoices. Upload the file to the bank yourself (get_direct_debit_xml).',
				Schema::company([
					'documentIds' => Schema::array(Schema::int('Invoice ID'), 'Invoices to collect'),
					'collectionDate' => Schema::date('Collection date (bank business day, at least one day ahead)'),
					'bankAccountId' => Schema::int('Creditor bank account'),
					'painVersion' => Schema::string('pain.008 version, default the newest'),
				], ['documentIds', 'collectionDate']),
				fn (Args $a, string $u) => $this->directDebits->create($u, $a->companyId(), $a->input())),
			new Tool('get_direct_debit_xml', 'sepa', 'Get direct debit file', 'The pain.008 XML of a run.', $runId,
				function (Args $a, string $u): ToolResult {
					$companyId = $a->companyId();
					$file = $this->directDebits->xml($u, $companyId, $a->int('id'));
					return ToolResult::textFile('faktura://companies/' . $companyId . '/sepa-runs/' . $a->int('id') . '/' . rawurlencode($file['filename']),
						'application/xml', $file['xml'], ['filename' => $file['filename']]);
				}, readOnly: true, idempotent: true),
			new Tool('cancel_direct_debit_run', 'sepa', 'Cancel direct debit run', 'Cancels a run that was not sent to the bank.', $runId,
				fn (Args $a, string $u) => $this->directDebits->cancel($u, $a->companyId(), $a->int('id')),
				destructive: true, idempotent: true),
			new Tool('mark_direct_debit_run_paid', 'sepa', 'Book direct debit run as paid',
				'Books the collected amounts of a run as payments: all invoices whose collection date has come. If some are collected later, call it again then.',
				Schema::company(['id' => Schema::int('ID of the direct debit run'), 'paidOn' => Schema::date('Payment date, not in the future; default the collection date of each invoice')], ['id']),
				fn (Args $a, string $u) => $this->directDebits->markPaid($u, $a->companyId(), $a->int('id'), $a->input())),
		];
	}
}
