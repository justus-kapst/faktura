<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentMailService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\DocumentSettingsService;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Number ranges, default terms and texts, and what new documents make of them. */
final class DocumentSettingsServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_customers',
		'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];

	private DocumentSettingsService $settings;
	private DocumentService $documents;
	private int $id;
	private int $customer;
	private string $year;

	protected function setUp(): void {
		$this->settings = Server::get(DocumentSettingsService::class);
		$this->documents = Server::get(DocumentService::class);
		$this->year = date('Y');
		$this->id = Server::get(CompanyService::class)->create('alice', [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
		$this->customer = $this->customer('Beispiel GmbH')->getId();
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->id)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->id)))->executeStatement();
	}

	private function customer(string $name): \OCA\Faktura\Db\Customer {
		return Server::get(CustomerService::class)->create('alice', $this->id, [
			'name' => $name, 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020', 'email' => 'kunde@example.com',
		]);
	}

	/** @param array<string, mixed> $data */
	private function create(string $type, array $data = []): \OCA\Faktura\Db\Document {
		return $this->documents->create('alice', $this->id, $data + [
			'type' => $type, 'customerId' => $this->customer,
			'lines' => [['name' => 'Beratung', 'quantity' => '2', 'unitCode' => 'HUR', 'unitPrice' => '95', 'vatRateKey' => 'standard']],
		]);
	}

	private function issue(string $type = 'invoice'): string {
		return (string)$this->documents->finalize('alice', $this->id, $this->create($type)->getId())->getNumber();
	}

	/** @param array<string, array{0: string, 1?: int|string}> $ranges type => [pattern, next] */
	private function save(array $ranges = [], array $data = []): array {
		$rows = [];
		foreach ($ranges as $type => $range) {
			$rows[] = ['type' => $type, 'pattern' => $range[0], 'next' => $range[1] ?? null];
		}
		return $this->settings->update('alice', $this->id, $data + ['numberRanges' => $rows]);
	}

	/** @param array<string, array{0: string, 1?: int|string}> $ranges */
	private function refused(array $ranges): array {
		try {
			$this->save($ranges);
		} catch (ValidationException $e) {
			return $e->errors;
		}
		self::fail('Accepted');
	}

	private function range(string $type): array {
		return array_column($this->settings->get('alice', $this->id)['numberRanges'], null, 'type')[$type];
	}

	public function testStartNumberIsSetBeforeTheFirstInvoice(): void {
		self::assertSame("RE-$this->year-0001", $this->range('invoice')['preview']);
		$this->save(['invoice' => ['R{YY}/{NNN}', 118]]);
		// A slip can be corrected as long as nothing was issued
		$this->save(['invoice' => ['R{YY}/{NNN}', 57]]);
		$yy = substr($this->year, 2);
		self::assertSame("R$yy/057", $this->issue());
		self::assertSame("R$yy/058", $this->issue());

		self::assertSame(['numberRanges.invoice.next'], array_keys($this->refused(['invoice' => ['R{YY}/{NNN}', 60]])));
		self::assertSame(['numberRanges.invoice.next'], array_keys($this->refused(['invoice' => ['R{YY}/{NNN}', 1]])));
		// The pattern may change, the count goes on
		$this->save(['invoice' => ['RG-{YYYY}-{NNNN}']]);
		self::assertSame("RG-$this->year-0059", $this->issue());
	}

	public function testNothingIsSavedIfOneRangeIsWrong(): void {
		$errors = $this->refused(['quote' => ['Q-{NNNN}', 5], 'invoice' => ['RE-{YYYY}'], 'credit_note' => ['<{N}>']]);
		self::assertSame(['numberRanges.invoice.pattern', 'numberRanges.credit_note.pattern'], array_keys($errors));
		self::assertSame("AN-$this->year-0001", $this->range('quote')['preview']);
	}

	public function testInvoicesAndCorrectionsNeedDifferentPatterns(): void {
		$errors = $this->refused(['invoice' => ['RE-{YYYY}-{NNNN}'], 'credit_note' => ['re-{YYYY}-{NN}']]);
		self::assertSame(['numberRanges.credit_note.pattern'], array_keys($errors));
	}

	public function testAChangedPatternDoesNotRepeatNumbers(): void {
		self::assertSame("RE-$this->year-0001", $this->issue());
		// Without a year the count is another one and would start again at 1
		self::assertSame(['numberRanges.invoice.next'], array_keys($this->refused(['invoice' => ["RE-$this->year-{NNNN}"]])));
		$this->save(['invoice' => ["RE-$this->year-{NNNN}", 2]]);
		self::assertSame("RE-$this->year-0002", $this->issue());
	}

	public function testCustomerNumbersMaySkipButNotGoBack(): void {
		$this->save(['customer' => ['K-{NNNNN}', 100]]);
		self::assertSame('K-00100', $this->customer('Zwei GmbH')->getCustomerNumber());
		self::assertSame(['numberRanges.customer.next'], array_keys($this->refused(['customer' => ['K-{NNNNN}', 50]])));
	}

	public function testPaymentTermsOfTheCompany(): void {
		$this->save([], ['paymentTermsDays' => '10']);
		$invoice = $this->documents->finalize('alice', $this->id, $this->create('invoice', ['issueDate' => '2026-03-01'])->getId());
		self::assertSame('2026-03-11', substr((string)$invoice->getDueDate(), 0, 10));
	}

	public function testNewInvoicesOfferTheCashDiscountOfTheCompany(): void {
		$this->save([], ['discountPercent' => '2.5', 'discountDays' => '7']);
		self::assertSame(['2.5', 7], [$this->settings->get('alice', $this->id)['discountPercent'], $this->settings->get('alice', $this->id)['discountDays']]);
		$terms = static fn (\OCA\Faktura\Db\Document $d): array => [$d->getDiscountPercentE6(), $d->getDiscountDays()];
		self::assertSame([2_500_000, 7], $terms($this->create('invoice')));
		self::assertSame([null, null], $terms($this->create('invoice', ['discountPercent' => null])));
		self::assertSame([null, null], $terms($quote = $this->create('quote')));
		self::assertSame([2_500_000, 7], $terms($this->documents->derive('alice', $this->id, $quote->getId(), 'invoice')));

		foreach ([['discountPercent' => '3'], ['discountPercent' => '100', 'discountDays' => '7']] as $wrong) {
			try {
				$this->save([], $wrong);
				self::fail('Accepted');
			} catch (ValidationException) {
			}
		}
		$this->save([], ['discountPercent' => '0', 'discountDays' => '7']);
		self::assertSame([null, null], $terms($this->create('invoice')));
	}

	public function testQuotesAreValidForTheDefaultTime(): void {
		$open = $this->documents->setQuoteStatus('alice', $this->id, $this->create('quote', ['issueDate' => '2026-03-01'])->getId(), 'sent');
		self::assertNull($open->getValidUntil());
		$this->save([], ['quoteValidDays' => '30']);
		$quote = $this->documents->setQuoteStatus('alice', $this->id, $this->create('quote', ['issueDate' => '2026-03-01'])->getId(), 'sent');
		self::assertSame('2026-03-31', $quote->getValidUntil());
		$own = $this->documents->setQuoteStatus('alice', $this->id, $this->create('quote', ['issueDate' => '2026-03-01', 'validUntil' => '2026-03-05'])->getId(), 'sent');
		self::assertSame('2026-03-05', $own->getValidUntil());
		$this->expectException(ValidationException::class);
		$this->create('quote', ['issueDate' => '2026-03-01', 'validUntil' => '2026-02-28']);
	}

	public function testDefaultTexts(): void {
		$this->save([], ['texts' => ['invoiceIntro' => 'Danke für Ihren Auftrag.', 'quoteIntro' => 'Danke für Ihre Anfrage.', 'quoteOutro' => 'Wir freuen uns auf Sie.', 'invoiceMail' => 'Hallo {customer}, {number} über {amount}']]);
		self::assertSame('Danke für Ihren Auftrag.', $this->create('invoice')->getIntroText());
		self::assertNull($this->create('invoice', ['language' => 'en'])->getIntroText());
		self::assertNull($this->create('invoice', ['introText' => ''])->getIntroText());

		// The invoice of a quote thanks for the order, own texts stay
		$quote = $this->create('quote', ['outroText' => 'Lieferung im Mai.']);
		self::assertSame('Danke für Ihre Anfrage.', $quote->getIntroText());
		$invoice = $this->documents->derive('alice', $this->id, $quote->getId(), 'invoice');
		self::assertSame(['Danke für Ihren Auftrag.', 'Lieferung im Mai.'], [$invoice->getIntroText(), $invoice->getOutroText()]);

		$final = $this->documents->finalize('alice', $this->id, $invoice->getId());
		self::assertSame('Hallo Beispiel GmbH, ' . $final->getNumber() . ' über 228,00 €', Server::get(DocumentMailService::class)->suggestion('alice', $this->id, $final->getId())['body']);
	}

	public function testCopyLeavesDatesAndPaymentsBehind(): void {
		$invoice = $this->documents->finalize('alice', $this->id, $this->create('invoice', ['title' => 'Wartung', 'serviceDateFrom' => '2026-01-01', 'serviceDateTo' => '2026-01-31', 'dueDate' => '2026-02-15'])->getId());
		$copy = $this->documents->copy('alice', $this->id, $invoice->getId());
		self::assertSame(['invoice', 'draft', null, 'Wartung', $this->customer, $invoice->getGrossTotal()], [$copy->getType(), $copy->getStatus(), $copy->getNumber(), $copy->getTitle(), $copy->getCustomerId(), $copy->getGrossTotal()]);
		self::assertSame([null, null, null, null], [$copy->getIssueDate(), $copy->getServiceDateFrom(), $copy->getServiceDateTo(), $copy->getDueDate()]);
		$credit = $this->documents->derive('alice', $this->id, $invoice->getId(), 'credit_note');
		$this->expectException(\OCA\Faktura\Exception\FinalizationException::class);
		$this->documents->copy('alice', $this->id, $credit->getId());
	}

	public function testOnlyOwnersChangeTheSettings(): void {
		$this->expectException(\OCA\Faktura\Exception\ForbiddenException::class);
		$this->settings->update('bob', $this->id, []);
	}
}
