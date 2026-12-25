<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\ArticleService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentPreviewService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\SmallBusinessMonitor;
use OCA\Faktura\Service\VatReturnService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class DocumentServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_payments', 'faktura_documents', 'faktura_articles', 'faktura_expenses',
		'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];

	private DocumentService $documents;
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$this->documents = Server::get(DocumentService::class);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ($this->companyIds as $id) {
			foreach (self::TABLES as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
	}

	/** @return array{0: Company, 1: Customer} */
	private function setUpCompany(bool $smallBusiness = false): array {
		$company = Server::get(CompanyService::class)->create('alice', [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => $smallBusiness ? null : 'ATU12345678',
			'taxNumber' => '12 345/6789', 'smallBusiness' => $smallBusiness,
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		]);
		$this->companyIds[] = $company->getId();
		$customer = Server::get(CustomerService::class)->create('alice', $company->getId(), [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020', 'paymentTermsDays' => '30',
		]);
		return [$company, $customer];
	}

	private function lines(): array {
		return [
			['name' => 'Beratung', 'quantity' => '7,5', 'unitCode' => 'HUR', 'unitPrice' => '95', 'vatRateKey' => 'standard'],
			['name' => 'Fachbuch', 'quantity' => '2', 'unitCode' => 'C62', 'unitPrice' => '39.90', 'vatRateKey' => 'reduced_10', 'discountPercent' => '10'],
		];
	}

	/** A request with only some fields must not empty the draft; an empty list still does. */
	public function testUpdateWithoutLinesKeepsThem(): void {
		[$company, $customer] = $this->setUpCompany();
		$id = $this->documents->create('alice', $company->getId(), ['type' => 'invoice', 'customerId' => $customer->getId(), 'lines' => $this->lines()])->getId();
		$lines = fn (): array => array_map(static fn ($l): array => array_diff_key($l->jsonSerialize(), ['id' => 0]), $this->documents->get('alice', $company->getId(), $id)['lines']);
		$before = $lines();
		$updated = $this->documents->update('alice', $company->getId(), $id, ['customerId' => $customer->getId(), 'title' => 'Dezember']);
		self::assertSame('Dezember', $updated->getTitle());
		self::assertSame(78432, $updated->getNetTotal());
		self::assertSame($before, $lines());
		self::assertSame(0, $this->documents->update('alice', $company->getId(), $id, ['lines' => []])->getNetTotal());
		self::assertSame([], $lines());
	}

	public function testAmountsTooLargeToStoreAreRefused(): void {
		[$company] = $this->setUpCompany();
		try {
			$this->documents->create('alice', $company->getId(), ['type' => 'quote', 'lines' => [['name' => 'A', 'quantity' => '9999999999', 'unitPrice' => '9999999999']]]);
			self::fail('Accepted an amount that cannot be stored');
		} catch (ValidationException $e) {
			self::assertSame(['lines.0.unitPrice' => 'Out of range'], $e->errors);
		}
	}

	/** The lists are added up and used for selections, so nothing may be left out silently. */
	public function testListsAreComplete(): void {
		[$company, $customer] = $this->setUpCompany();
		$id = (int)$company->getId();
		$insert = static function (string $table, int $count, callable $row) use ($id): void {
			for ($i = 1; $i <= $count; $i++) {
				$qb = Server::get(IDBConnection::class)->getQueryBuilder();
				$values = ['company_id' => $id, 'created_at' => $i, 'updated_at' => $i] + $row($i);
				$qb->insert($table)->values(array_map(static fn ($v) => $qb->createNamedParameter($v), $values))->executeStatement();
			}
		};
		$insert('faktura_customers', 201, static fn (int $i): array => ['customer_number' => 'X-' . $i, 'kind' => 'business', 'name' => 'Kunde ' . $i, 'country_code' => 'AT']);
		$insert('faktura_articles', 201, static fn (int $i): array => ['name' => 'Artikel ' . $i, 'unit_code' => 'C62', 'vat_rate_key' => 'standard']);
		$insert('faktura_documents', 201, static fn (int $i): array => ['type' => 'invoice', 'status' => 'draft', 'customer_id' => $customer->getId(), 'currency' => 'EUR', 'country_code' => 'AT', 'language' => 'de']);
		$insert('faktura_expenses', 501, static fn (int $i): array => ['status' => 'draft', 'currency' => 'EUR', 'paid_on' => '2026-05-01']);

		self::assertCount(202, Server::get(CustomerService::class)->search('alice', $id, null, false));
		self::assertCount(201, Server::get(ArticleService::class)->search('alice', $id, null, false));
		self::assertCount(201, $this->documents->search('alice', $id, ['invoice'], null, null));
		self::assertCount(501, Server::get(ExpenseService::class)->search('alice', $id, null, 2026));
	}

	public function testSmallBusinessLimit(): void {
		[$company, $customer] = $this->setUpCompany(smallBusiness: true);
		$monitor = Server::get(SmallBusinessMonitor::class);
		$invoice = fn (string $price) => $this->documents->create('alice', $company->getId(), [
			'type' => 'invoice', 'customerId' => $customer->getId(),
			'lines' => [['name' => 'Projekt', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $price, 'vatRateKey' => 'standard']],
		]);
		self::assertSame('ok', $monitor->status('alice', $company->getId())['level']);
		$this->documents->finalize('alice', $company->getId(), $invoice('50000')->getId());
		$status = $monitor->status('alice', $company->getId());
		self::assertSame(5000000, $status['turnover']);
		self::assertSame('warning', $status['level']);
		// AT: 55,000 + 10 % tolerance = 60,500; 50,000 + 11,000 crosses it
		try {
			$this->documents->finalize('alice', $company->getId(), $invoice('11000')->getId());
			self::fail('Crossed the small business limit');
		} catch (FinalizationException $e) {
			self::assertSame('small_business_limit', $e->reason);
		}
		$this->documents->finalize('alice', $company->getId(), $invoice('10500')->getId());
		self::assertNull($monitor->status('alice', $this->setUpCompany()[0]->getId()));
	}

	/** Runs the finalization and returns the reason it is refused for, null if it is not. */
	private function refusal(Company $company, int $id): ?string {
		try {
			$this->documents->finalize('alice', $company->getId(), $id);
			return null;
		} catch (FinalizationException $e) {
			return $e->reason;
		}
	}

	/** Above the limit last year: VAT from 1 January, but not on what was supplied before (AT UStR Rz 996). */
	public function testSmallBusinessAboveTheLimitOfThePreviousYear(): void {
		[$company, $customer] = $this->setUpCompany(smallBusiness: true);
		$monitor = Server::get(SmallBusinessMonitor::class);
		$year = (int)substr(LocalDate::today(Server::get(ITimeFactory::class)), 0, 4);
		$last = $year - 1;
		$invoice = fn (string $price, array $dates): int => (int)$this->documents->create('alice', $company->getId(), $dates + [
			'type' => 'invoice', 'customerId' => $customer->getId(), 'lines' => [['name' => 'Projekt', 'quantity' => '1', 'unitPrice' => $price]],
		])->getId();
		self::assertNull($this->refusal($company, $invoice('54000', ['issueDate' => $last . '-12-01'])));
		self::assertNull($this->refusal($company, $invoice('100', [])), 'within the limit');
		// Invoiced this year, supplied last year: counts there
		self::assertNull($this->refusal($company, $invoice('2000', ['serviceDateFrom' => $last . '-12-20'])));
		$status = $monitor->status('alice', $company->getId());
		self::assertSame([5600000, 10000, 'exceeded', 'previous'], [$status['previousTurnover'], $status['turnover'], $status['level'], $status['exceeded']]);

		$next = $invoice('100', []);
		self::assertSame(SmallBusinessMonitor::PREVIOUS, $this->refusal($company, $next));
		self::assertNull($this->refusal($company, $invoice('100', ['serviceDateFrom' => $last . '-12-28', 'serviceDateTo' => $last . '-12-31'])), 'supplied before the change');

		// The user knows that some of it does not count
		self::assertSame(['year' => $year, 'reason' => SmallBusinessMonitor::PREVIOUS], $monitor->confirm('alice', $company->getId(), $next));
		self::assertNull($this->refusal($company, $next));
		self::assertSame(['ok', null], [$monitor->status('alice', $company->getId())['level'], $monitor->status('alice', $company->getId())['exceeded']]);
		// Only this limit was confirmed
		self::assertSame(SmallBusinessMonitor::CURRENT, $this->refusal($company, $invoice('61000', [])));
	}

	/** DE § 19 Abs. 2 UStG: what was received counts, not what was invoiced. */
	public function testGermanSmallBusinessTurnoverCountsWhenPaid(): void {
		[$company, $customer] = $this->setUpCompany(smallBusiness: true);
		$companies = Server::get(CompanyService::class);
		$setting = static fn (array $change) => $companies->update('alice', $company->getId(), $change + $companies->get('alice', $company->getId())->jsonSerialize());
		$setting(['countryCode' => 'DE']);
		$monitor = Server::get(SmallBusinessMonitor::class);
		$today = LocalDate::today(Server::get(ITimeFactory::class));
		$last = (int)substr($today, 0, 4) - 1;
		$invoice = fn (string $price, array $dates = []): int => (int)$this->documents->create('alice', $company->getId(), $dates + [
			'type' => 'invoice', 'customerId' => $customer->getId(), 'lines' => [['name' => 'Projekt', 'quantity' => '1', 'unitPrice' => $price]],
		])->getId();
		$pay = static fn (int $id, string $amount, string $day) => Server::get(PaymentService::class)->add('alice', $company->getId(), $id, ['amount' => $amount, 'paidOn' => $day, 'method' => 'transfer']);

		// 25,700 invoiced last year, 23,800 of it paid
		$old = $invoice('25700', ['issueDate' => $last . '-06-01']);
		self::assertNull($this->refusal($company, $old));
		$pay($old, '23800', $last . '-07-01');
		$first = $invoice('60000');
		self::assertNull($this->refusal($company, $first));
		$pay($old, '1900', $today);
		$status = $monitor->status('alice', $company->getId());
		self::assertSame([2380000, 190000, 'ok', true], [$status['previousTurnover'], $status['turnover'], $status['level'], $status['countsWhenPaid']]);

		$second = $invoice('60000');
		self::assertNull($this->refusal($company, $second), 'not paid yet');
		$pay($first, '60000', $today);
		$third = $invoice('40000');
		self::assertSame(SmallBusinessMonitor::WHEN_PAID, $this->refusal($company, $third));
		$monitor->confirm('alice', $company->getId(), $third);
		self::assertNull($this->refusal($company, $third));
		$pay($second, '60000', $today);
		self::assertSame(SmallBusinessMonitor::CURRENT, $this->refusal($company, $invoice('1')));

		// The year the business starts: EUR 25,000
		$setting(['businessStart' => $last . '-03-01']);
		self::assertSame(2500000, $monitor->yearStatus($companies->get('alice', $company->getId()), $last)['limit']);
		self::assertSame(10000000, $monitor->yearStatus($companies->get('alice', $company->getId()), $last + 1)['limit']);
	}

	/** UStAE 19.7 Abs. 1, example: the payment that exceeds the limit and all later ones are taxed */
	public function testGermanPaymentsAboveTheSmallBusinessLimitAreNamed(): void {
		[$company, $customer] = $this->setUpCompany(smallBusiness: true);
		$companies = Server::get(CompanyService::class);
		$setting = static fn (array $change) => $companies->update('alice', $company->getId(), $change + $companies->get('alice', $company->getId())->jsonSerialize());
		$setting(['countryCode' => 'DE']);
		$year = (int)substr(LocalDate::today(Server::get(ITimeFactory::class)), 0, 4) - 1;
		$payments = Server::get(PaymentService::class);
		$ids = [];
		foreach (['80000', '5000', '25000'] as $price) {
			$ids[$price] = (int)$this->documents->create('alice', $company->getId(), ['type' => 'invoice', 'customerId' => $customer->getId(), 'issueDate' => $year . '-04-01',
				'lines' => [['name' => 'Projekt', 'quantity' => '1', 'unitPrice' => $price]]])->getId();
			$this->documents->finalize('alice', $company->getId(), $ids[$price]);
		}
		foreach (['80000' => '05-01', '25000' => '07-15', '5000' => '09-01'] as $price => $day) {
			$payments->add('alice', $company->getId(), $ids[$price], ['amount' => (string)$price, 'paidOn' => $year . '-' . $day, 'method' => 'transfer']);
		}
		$monitor = Server::get(SmallBusinessMonitor::class);
		$named = static fn (string $from, string $to): array => array_map(static fn (array $p): array => [$p['date'], $p['amount']],
			$monitor->untaxedAboveLimit($companies->get('alice', $company->getId()), $from, $to));
		$both = [[$year . '-07-15', 2500000], [$year . '-09-01', 500000]];
		self::assertSame($both, $named($year . '-01-01', ($year + 1) . '-01-01'));
		self::assertSame([$both[1]], $named($year . '-09-01', $year . '-10-01'));
		self::assertSame([], $named($year . '-01-01', $year . '-07-01'));
		$setting(['smallBusiness' => false, 'smallBusinessSince' => $year . '-07-15']);
		self::assertSame($both, $named($year . '-01-01', ($year + 1) . '-01-01'), 'also after the change');
		self::assertCount(2, Server::get(VatReturnService::class)->report('alice', $company->getId(), $year, 'Q3')['untaxed']);
		self::assertSame([], $monitor->untaxedThisYear('alice', $company->getId()));

		// Taken back and paid back
		$credit = (int)$this->documents->derive('alice', $company->getId(), $ids['5000'], 'credit_note')->getId();
		$this->documents->finalize('alice', $company->getId(), $credit);
		$payments->add('alice', $company->getId(), $credit, ['amount' => '5000', 'paidOn' => $year . '-10-01', 'method' => 'transfer']);
		self::assertSame([$both[0]], $named($year . '-01-01', ($year + 1) . '-01-01'));
	}

	public function testAustrianInvoiceAboveTenThousandNeedsBuyerVatId(): void {
		[$company, $customer] = $this->setUpCompany();
		$doc = $this->documents->create('alice', $company->getId(), [
			'type' => 'invoice', 'customerId' => $customer->getId(),
			'lines' => [['name' => 'Projekt', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '9000', 'vatRateKey' => 'standard']],
		]);
		try {
			$this->documents->finalize('alice', $company->getId(), $doc->getId());
			self::fail('Finalized without buyer VAT ID');
		} catch (FinalizationException $e) {
			self::assertSame('missing_data', $e->reason);
			self::assertSame(['buyer.vat_id'], $e->fields);
		}
		Server::get(CustomerService::class)->update('alice', $company->getId(), $customer->getId(), [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020', 'vatId' => 'ATU87654321',
		]);
		self::assertSame('final', $this->documents->finalize('alice', $company->getId(), $doc->getId())->getStatus());
	}

	public function testDraftCalculatesTotalsAndResolvesVatKeys(): void {
		[$company, $customer] = $this->setUpCompany();
		$doc = $this->documents->create('alice', $company->getId(), [
			'type' => 'invoice', 'customerId' => $customer->getId(), 'issueDate' => '2026-12-09', 'lines' => $this->lines(),
		]);
		// 712.50 @20 % + 71.82 @10 %
		self::assertSame(78432, $doc->getNetTotal());
		self::assertSame(14250 + 718, $doc->getTaxTotal());
		self::assertSame('draft', $doc->getStatus());
		self::assertNull($doc->getNumber());

		$lines = $this->documents->get('alice', $company->getId(), $doc->getId())['lines'];
		self::assertSame(['S', 'S'], array_map(static fn ($l) => $l->getVatCategory(), $lines));
		self::assertSame([20_000_000, 10_000_000], array_map(static fn ($l) => $l->getVatRateE6(), $lines));
	}

	public function testLineErrorsAreReportedPerLine(): void {
		[$company] = $this->setUpCompany();
		try {
			$this->documents->create('alice', $company->getId(), ['type' => 'invoice', 'lines' => [
				['name' => 'ok', 'quantity' => '1', 'unitPrice' => '1'],
				['name' => '', 'quantity' => 'x', 'unitPrice' => '1', 'vatRateKey' => 'reduced_7'],
			]]);
			self::fail('expected validation error');
		} catch (ValidationException $e) {
			self::assertSame(['lines.1.name', 'lines.1.quantity', 'lines.1.vatRateKey'], array_keys($e->errors));
		}
		self::assertSame([], $this->documents->search('alice', $company->getId()));
	}

	public function testFinalizedDocumentsAreImmutable(): void {
		[$company, $customer] = $this->setUpCompany();
		$doc = $this->documents->create('alice', $company->getId(), [
			'type' => 'invoice', 'customerId' => $customer->getId(), 'issueDate' => '2026-12-09', 'lines' => $this->lines(),
		]);
		$final = $this->documents->finalize('alice', $company->getId(), $doc->getId());
		self::assertSame('RE-2026-0001', $final->getNumber());
		self::assertSame('2027-01-08', $final->getDueDate(), 'customer payment terms: 30 days');

		foreach ([
			fn () => $this->documents->update('alice', $company->getId(), $doc->getId(), ['lines' => []]),
			fn () => $this->documents->delete('alice', $company->getId(), $doc->getId()),
		] as $change) {
			try {
				$change();
				self::fail('finalized document was changed');
			} catch (FinalizationException $e) {
				self::assertSame('immutable', $e->reason);
			}
		}
	}

	public function testPublicSectorFieldsAreStoredAndFrozen(): void {
		[$company, $customer] = $this->setUpCompany();
		Server::get(CustomerService::class)->update('alice', $company->getId(), $customer->getId(), [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020', 'supplierNumber' => '312345',
		]);
		$lines = $this->lines();
		$lines[0]['orderPosition'] = '10';
		$doc = $this->documents->create('alice', $company->getId(), [
			'type' => 'invoice', 'customerId' => $customer->getId(), 'issueDate' => '2026-12-09',
			'buyerReference' => '4700012345', 'lines' => $lines,
		]);
		$final = $this->documents->finalize('alice', $company->getId(), $doc->getId());

		$snapshot = json_decode((string)$final->getCustomerSnapshot(), true);
		self::assertSame('312345', $snapshot['supplier_number']);
		$stored = $this->documents->get('alice', $company->getId(), $doc->getId())['lines'];
		self::assertSame(['10', null], array_map(static fn ($l) => $l->getOrderPosition(), $stored));
	}

	public function testQuoteGetsNumberWhenSentAndBecomesInvoice(): void {
		[$company, $customer] = $this->setUpCompany();
		$quote = $this->documents->create('alice', $company->getId(), [
			'type' => 'quote', 'customerId' => $customer->getId(), 'title' => 'Website-Relaunch', 'lines' => $this->lines(),
		]);
		$sent = $this->documents->setQuoteStatus('alice', $company->getId(), $quote->getId(), 'sent');
		self::assertMatchesRegularExpression('/^AN-\d{4}-0001$/', (string)$sent->getNumber());

		$invoice = $this->documents->derive('alice', $company->getId(), $quote->getId(), 'invoice');
		self::assertSame('invoice', $invoice->getType());
		self::assertSame($quote->getNetTotal(), $invoice->getNetTotal());
		self::assertSame('Website-Relaunch', $invoice->getTitle());
		self::assertSame('accepted', $this->documents->get('alice', $company->getId(), $quote->getId())['document']->getStatus());

		$this->expectException(FinalizationException::class);
		$this->documents->derive('alice', $company->getId(), $invoice->getId(), 'credit_note');
	}

	public function testCreditNoteFromFinalInvoice(): void {
		[$company, $customer] = $this->setUpCompany();
		$invoice = $this->documents->create('alice', $company->getId(), [
			'type' => 'invoice', 'customerId' => $customer->getId(), 'lines' => $this->lines(),
		]);
		$this->documents->finalize('alice', $company->getId(), $invoice->getId());
		$credit = $this->documents->derive('alice', $company->getId(), $invoice->getId(), 'credit_note');
		self::assertSame($invoice->getId(), $credit->getReferencedDocumentId());
		self::assertSame($invoice->getGrossTotal(), $credit->getGrossTotal());
		self::assertStringStartsWith('RK-', (string)$this->documents->finalize('alice', $company->getId(), $credit->getId())->getNumber());
	}

	public function testSmallBusinessDraftUsesExemptCategoryAndPreviewRenders(): void {
		[$company, $customer] = $this->setUpCompany(smallBusiness: true);
		$doc = $this->documents->create('alice', $company->getId(), [
			'type' => 'invoice', 'customerId' => $customer->getId(), 'lines' => $this->lines(),
		]);
		self::assertSame(0, $doc->getTaxTotal());
		$line = $this->documents->get('alice', $company->getId(), $doc->getId())['lines'][0];
		self::assertSame('E', $line->getVatCategory());

		$preview = Server::get(DocumentPreviewService::class)->pdf('alice', $company->getId(), $doc->getId());
		self::assertStringStartsWith('%PDF-', $preview['pdf']);
		self::assertSame('ENTWURF.pdf', $preview['filename']);
	}

	public function testDraftPreviewShowsTheDueDateItWouldGet(): void {
		[$company, $customer] = $this->setUpCompany();
		$doc = $this->documents->create('alice', $company->getId(), [
			'type' => 'invoice', 'customerId' => $customer->getId(), 'lines' => $this->lines(), 'issueDate' => '2026-12-01',
		]);
		self::assertNull($doc->getDueDate());
		$data = Server::get(InvoiceDataFactory::class)->fromDraft($doc, $company, $customer, 'ENTWURF');
		self::assertSame('2026-12-31', $data->dueDate?->format('Y-m-d'));
	}

	public function testFinalizeIsRefusedWhenMandatoryDataIsMissing(): void {
		[$company, $customer] = $this->setUpCompany();
		Server::get(CompanyService::class)->update('alice', $company->getId(), ['name' => 'Ohne Adresse', 'countryCode' => 'AT', 'vatId' => 'ATU12345678']);
		$doc = $this->documents->create('alice', $company->getId(), ['type' => 'invoice', 'customerId' => $customer->getId(), 'lines' => $this->lines()]);
		try {
			$this->documents->check('alice', $company->getId(), $doc->getId());
			self::fail('check passed without seller address');
		} catch (FinalizationException $e) {
			self::assertSame('missing_data', $e->reason);
		}
		try {
			$this->documents->finalize('alice', $company->getId(), $doc->getId());
			self::fail('finalized without seller address');
		} catch (FinalizationException $e) {
			self::assertSame('missing_data', $e->reason);
			self::assertStringContainsString('seller street', $e->getMessage());
		}
		$stored = $this->documents->get('alice', $company->getId(), $doc->getId())['document'];
		self::assertSame('draft', $stored->getStatus());
		self::assertNull($stored->getNumber());
	}

	public function testReverseChargeNeedsCustomerVatIdAndStoresNote(): void {
		[$company] = $this->setUpCompany();
		$customers = Server::get(CustomerService::class);
		$customer = $customers->create('alice', $company->getId(), [
			'name' => 'Kunde GmbH', 'countryCode' => 'DE', 'street' => 'Marienplatz 1', 'city' => 'München', 'postalCode' => '80331',
		]);
		$doc = $this->documents->create('alice', $company->getId(), [
			'type' => 'invoice', 'customerId' => $customer->getId(), 'issueDate' => '2026-12-09',
			'lines' => [['name' => 'Beratung', 'quantity' => '10', 'unitCode' => 'HUR', 'unitPrice' => '120', 'vatRateKey' => 'reverse_charge']],
		]);
		self::assertSame(0, $doc->getTaxTotal());
		self::assertSame('AE', $this->documents->get('alice', $company->getId(), $doc->getId())['lines'][0]->getVatCategory());

		try {
			$this->documents->finalize('alice', $company->getId(), $doc->getId());
			self::fail('reverse charge finalized without buyer VAT ID');
		} catch (FinalizationException $e) {
			self::assertSame('missing_data', $e->reason);
			self::assertContains('buyer.vat_id', $e->fields);
		}

		$customers->update('alice', $company->getId(), $customer->getId(), [
			'name' => 'Kunde GmbH', 'countryCode' => 'DE', 'street' => 'Marienplatz 1', 'city' => 'München', 'postalCode' => '80331', 'vatId' => 'DE123456789',
		]);
		$final = $this->documents->finalize('alice', $company->getId(), $doc->getId());
		self::assertSame('final', $final->getStatus());
		$taxes = Server::get(\OCA\Faktura\Db\DocumentTaxMapper::class)->findByDocument($company->getId(), $doc->getId());
		self::assertCount(1, $taxes);
		self::assertSame('AE', $taxes[0]->getVatCategory());
		self::assertStringContainsString('Übergang der Steuerschuld', (string)$taxes[0]->getExemptionReason());
	}

	public function testOtherCompaniesDocumentsAreInvisible(): void {
		[$company, $customer] = $this->setUpCompany();
		$doc = $this->documents->create('alice', $company->getId(), ['type' => 'invoice', 'customerId' => $customer->getId()]);
		$this->expectException(\OCA\Faktura\Exception\ForbiddenException::class);
		$this->documents->get('bob', $company->getId(), $doc->getId());
	}

	private function draftInput(int $customerId, array $extra = []): array {
		return $extra + ['type' => 'invoice', 'customerId' => $customerId, 'lines' => $this->lines()];
	}

	private function assertRefused(string $reason, callable $action): void {
		try {
			$action();
			self::fail('Should have been refused with reason ' . $reason);
		} catch (FinalizationException $e) {
			self::assertSame($reason, $e->reason);
		}
	}

	public function testRevisionPreventsLostUpdates(): void {
		[$company, $customer] = $this->setUpCompany();
		$id = $company->getId();
		$doc = $this->documents->create('alice', $id, $this->draftInput($customer->getId()))->getId();
		$revision = fn (): string => \OCA\Faktura\Controller\DocumentController::presentFull($this->documents->get('alice', $id, $doc))['revision'];
		$first = $revision();
		self::assertSame($first, $revision());

		$this->documents->update('alice', $id, $doc, $this->draftInput($customer->getId(), ['title' => 'Neu', 'revision' => $first]));
		$second = $revision();
		self::assertNotSame($first, $second);
		$this->assertRefused('changed', fn () => $this->documents->update('alice', $id, $doc, $this->draftInput($customer->getId(), ['title' => 'Alt', 'revision' => $first])));
		$this->assertRefused('changed', fn () => $this->documents->delete('alice', $id, $doc, $first));
		$this->assertRefused('changed', fn () => $this->documents->finalize('alice', $id, $doc, $first));
		self::assertSame('Neu', $this->documents->get('alice', $id, $doc)['document']->getTitle());

		// Saving the same content again is no change, and without a revision everything works as before
		$this->documents->update('alice', $id, $doc, $this->draftInput($customer->getId(), ['title' => 'Neu']));
		self::assertSame($second, $revision());
		// Also with the old revision: the answer to the first try was lost
		$this->documents->update('alice', $id, $doc, $this->draftInput($customer->getId(), ['title' => 'Neu', 'revision' => $first]));
		self::assertSame($second, $revision());
		self::assertSame('final', $this->documents->finalize('alice', $id, $doc, $second)->getStatus());
	}

	/** What the lists and the editor show is what will be invoiced, also after the setting has changed. */
	public function testDraftsFollowTheSmallBusinessSetting(): void {
		[$company, $customer] = $this->setUpCompany(smallBusiness: true);
		$id = $company->getId();
		$companies = Server::get(CompanyService::class);
		$setting = static fn (bool $small) => $companies->update('alice', $id, ['smallBusiness' => $small, 'vatId' => 'ATU12345678'] + $companies->get('alice', $id)->jsonSerialize());
		$book = Server::get(ArticleService::class)->create('alice', $id, ['name' => 'Fachbuch', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'reduced_10']);
		$input = ['type' => 'invoice', 'customerId' => $customer->getId(), 'lines' => [
			['name' => 'Projekt', 'quantity' => '1', 'unitPrice' => '8000'],
			['name' => 'Fachbuch', 'quantity' => '1', 'unitPrice' => '100', 'articleId' => $book->getId()],
		]];
		$draft = $this->documents->create('alice', $id, $input)->getId();
		$template = $this->documents->create('alice', $id, $input, 'template')->getId();
		$issued = $this->documents->finalize('alice', $id, $this->documents->create('alice', $id, $input)->getId());
		$totals = fn (): array => array_map(fn (int $d): int => $this->documents->get('alice', $id, $d)['document']->getGrossTotal(), [$draft, $template, $issued->getId()]);
		self::assertSame([810000, 810000, 810000], $totals());

		$setting(false);
		self::assertSame([971000, 971000, 810000], $totals(), '20 % and the rate of the article');
		$setting(true);
		self::assertSame([810000, 810000, 810000], $totals());
		$setting(false);
		self::assertSame(['standard', 'reduced_10'], array_map(static fn ($l) => $l->getVatRateKey(), $this->documents->get('alice', $id, $draft)['lines']));
		self::assertSame(971000, $this->documents->finalize('alice', $id, $draft)->getGrossTotal());
	}

	/** Turning the setting off: the day the limit was exceeded, 1 January only if that is right */
	public function testFirstDayWithVat(): void {
		$companies = Server::get(CompanyService::class);
		$monitor = Server::get(SmallBusinessMonitor::class);
		$year = (int)substr(LocalDate::today(Server::get(ITimeFactory::class)), 0, 4);
		$last = $year - 1;
		// Invoices with day of supply, day of payment and net amount => day and reason
		$cases = [
			'nothing issued' => [[], [$year . '-01-01', 'year'], [$year . '-01-01', 'year']],
			'below the limits' => [[[$year . '-01-01', $year . '-01-01', '1000']], [null, 'unknown'], [null, 'unknown']],
			'above the one for the next year' => [[[$last . '-05-01', $last . '-06-01', '30000'], [$last . '-05-02', $last . '-06-02', '26000']], [$year . '-01-01', 'previous'], [$year . '-01-01', 'previous']],
			'exceeded last year' => [[[$last . '-05-01', $last . '-09-01', '60000'], [$last . '-07-01', $last . '-08-01', '1000'], [$last . '-07-20', $last . '-10-01', '45000']], [$last . '-07-01', 'limit'], [$last . '-10-01', 'limit']],
			'exceeded this year' => [[[$year . '-01-01', $year . '-01-01', '101000']], [$year . '-01-01', 'limit'], [$year . '-01-01', 'limit']],
			// Supplied last year, paid this year
			'open at the end of the year' => [[[$last . '-12-01', $year . '-01-01', '101000']], [$last . '-12-01', 'limit'], [$year . '-01-01', 'limit']],
		];
		foreach ($cases as $name => [$invoices, $austria, $germany]) {
			[$company, $customer] = $this->setUpCompany(smallBusiness: true);
			$id = (int)$company->getId();
			$country = static fn (string $code) => $companies->update('alice', $id, ['countryCode' => $code] + $companies->get('alice', $id)->jsonSerialize());
			$country('DE'); // counts what is paid, so all of them can be issued
			$issued = [];
			foreach ($invoices as [$supplied, $paid, $price]) {
				$d = (int)$this->documents->create('alice', $id, ['type' => 'invoice', 'customerId' => $customer->getId(), 'issueDate' => $supplied, 'lines' => [['name' => 'Projekt', 'quantity' => '1', 'unitPrice' => $price]]])->getId();
				$monitor->confirm('alice', $id, $d); // forgotten again below
				$this->documents->finalize('alice', $id, $d);
				$issued[] = [$d, $paid, $price];
			}
			foreach ($issued as [$d, $paid, $price]) {
				Server::get(PaymentService::class)->add('alice', $id, $d, ['amount' => $price, 'paidOn' => $paid, 'method' => 'transfer']);
			}
			$row = $companies->get('alice', $id);
			$row->setSmallBusinessChecked(null);
			Server::get(\OCA\Faktura\Db\CompanyMapper::class)->update($row);
			self::assertSame(['day' => $germany[0], 'reason' => $germany[1], 'countsWhenPaid' => true], $monitor->firstVatDay('alice', $id), 'DE ' . $name);
			$country('AT');
			self::assertSame(['day' => $austria[0], 'reason' => $austria[1], 'countsWhenPaid' => false], $monitor->firstVatDay('alice', $id), 'AT ' . $name);
		}
	}

	/** The day of the supply decides, also for what is invoiced after the change (AT UStR 2000 Rz 996, DE UStAE 19.7) */
	public function testSuppliesBeforeAChangeKeepTheirTax(): void {
		$companies = Server::get(CompanyService::class);
		$year = (int)substr(LocalDate::today(Server::get(ITimeFactory::class)), 0, 4);
		$before = ($year - 1) . '-12-20';
		$cases = [
			'AT to VAT' => ['AT', true, $year . '-01-01', true],
			'AT to small business' => ['AT', false, $year . '-01-01', false],
			'AT above the limit within the year' => ['AT', true, ($year - 1) . '-12-22', true],
			'DE to VAT' => ['DE', true, $year . '-01-01', true],
			'DE to small business' => ['DE', false, $year . '-01-01', false],
			// What is paid after the limit was exceeded is taxed (UStAE 19.7 Abs. 1)
			'DE above the limit within the year' => ['DE', true, ($year - 1) . '-12-22', false],
		];
		foreach ($cases as $name => [$country, $small, $since, $old]) {
			[$company, $customer] = $this->setUpCompany(smallBusiness: $small);
			$id = $company->getId();
			$set = static fn (array $change) => $companies->update('alice', $id, $change + ['vatId' => $country === 'AT' ? 'ATU12345678' : 'DE123456789', 'countryCode' => $country] + $companies->get('alice', $id)->jsonSerialize());
			$set([]);
			$input = fn (array $extra): array => ['lines' => [$this->lines()[0]]] + $this->draftInput($customer->getId(), $extra);
			$create = fn (array $dates, string $status = 'draft', string $type = 'invoice'): int => (int)$this->documents->create('alice', $id, $input($dates + ['type' => $type]), $status)->getId();
			$isSmall = fn (int $d): bool => (bool)$this->documents->get('alice', $id, $d)['document']->getSmallBusiness();
			$drafts = [$create(['issueDate' => $before]), $create(['serviceDateFrom' => $before]), $create(['issueDate' => $before, 'serviceDateFrom' => $year . '-01-02']), $create([]),
				$create(['issueDate' => $before], 'template'), $create(['issueDate' => $before], type: 'quote')];
			self::assertSame(array_fill(0, 6, $small), array_map($isSmall, $drafts), $name);

			$set(['smallBusiness' => !$small, 'smallBusinessSince' => $since]);
			self::assertSame([$old, $old, !$small, !$small, !$small, !$small], array_map($isSmall, $drafts), $name);
			// New ones, also with an invoice date after the change, and what is saved again
			$late = $create(['serviceDateFrom' => $before, 'issueDate' => $year . '-01-08']);
			$this->documents->update('alice', $id, $drafts[0], $input(['issueDate' => $before]));
			self::assertSame([$old, $old], [$isSmall($late), $isSmall($drafts[0])], $name);
			$issued = $this->documents->finalize('alice', $id, $late);
			self::assertSame($old, $issued->getTaxTotal() === 0, $name);
			// The quote becomes an invoice for a supply that was still made before
			$fromQuote = (int)$this->documents->derive('alice', $id, $drafts[5], 'invoice')->getId();
			self::assertSame(!$small, $isSmall($fromQuote), $name);
			$this->documents->update('alice', $id, $fromQuote, $input(['serviceDateFrom' => $before]));
			self::assertSame($old, $isSmall($fromQuote), $name);

			// Only the day is corrected
			$set(['smallBusiness' => !$small, 'smallBusinessSince' => ($year - 1) . '-01-01']);
			self::assertSame(!$small, $isSmall($drafts[0]), $name);
		}
	}

	public function testCreditNoteKeepsTheTaxOfItsInvoice(): void {
		[$company, $customer] = $this->setUpCompany(smallBusiness: true);
		$id = $company->getId();
		$invoice = $this->documents->finalize('alice', $id, $this->documents->create('alice', $id, $this->draftInput($customer->getId()))->getId());
		$draft = $this->documents->create('alice', $id, $this->draftInput($customer->getId()));
		$company->setSmallBusiness(false);
		$company->setVatId('ATU12345678');
		Server::get(\OCA\Faktura\Db\CompanyMapper::class)->update($company);

		$credit = $this->documents->derive('alice', $id, $invoice->getId(), 'credit_note');
		self::assertTrue((bool)$credit->getSmallBusiness());
		self::assertSame($invoice->getGrossTotal(), $credit->getGrossTotal());
		$this->documents->finalize('alice', $id, $credit->getId());

		// An old draft is refused until it is saved again
		$this->assertRefused('tax_status', fn () => $this->documents->finalize('alice', $id, $draft->getId()));
		$saved = $this->documents->update('alice', $id, $draft->getId(), $this->draftInput($customer->getId()));
		self::assertGreaterThan(0, $saved->getTaxTotal());
		self::assertSame('final', $this->documents->finalize('alice', $id, $draft->getId())->getStatus());
	}

	/** Some enter 31.12.9999 for "no end" */
	public function testDueDateAndValidityMayStandForNoEnd(): void {
		[$company, $customer] = $this->setUpCompany();
		foreach (['quote' => ['validUntil' => '9999-12-31'], 'invoice' => ['dueDate' => '9999-12-31']] as $type => $end) {
			$input = $this->draftInput($customer->getId(), ['type' => $type] + $end);
			$draft = $this->documents->create('alice', $company->getId(), $input);
			$this->documents->update('alice', $company->getId(), $draft->getId(), $input);
			$stored = $this->documents->get('alice', $company->getId(), $draft->getId())['document']->jsonSerialize();
			self::assertSame('9999-12-31', substr((string)$stored[array_key_first($end)], 0, 10));
		}
		$this->expectException(ValidationException::class);
		$this->documents->create('alice', $company->getId(), $this->draftInput($customer->getId(), ['dueDate' => '0026-12-31']));
	}

	public function testQuoteOfAnotherYearGetsItsNumber(): void {
		[$company, $customer] = $this->setUpCompany();
		$quote = $this->documents->create('alice', $company->getId(), $this->draftInput($customer->getId(), ['type' => 'quote', 'issueDate' => '2031-01-02']));
		$sent = $this->documents->setQuoteStatus('alice', $company->getId(), $quote->getId(), 'sent');
		self::assertStringContainsString('2031', (string)$sent->getNumber());
	}

	public function testAustrianAuthorityNeedsNoGermanFields(): void {
		[$company] = $this->setUpCompany();
		$public = Server::get(CustomerService::class)->create('alice', $company->getId(), [
			'name' => 'Gemeinde Musterdorf', 'kind' => 'public', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Musterdorf', 'postalCode' => '4020',
		]);
		// No Leitweg-ID, no phone and no IBAN of the company
		$draft = $this->documents->create('alice', $company->getId(), $this->draftInput($public->getId()));
		self::assertSame('final', $this->documents->finalize('alice', $company->getId(), $draft->getId())->getStatus());
	}

	public function testXrechnungNeedsAnIban(): void {
		[$company] = $this->setUpCompany();
		$company->setEmail('office@muster.example');
		$company->setPhone('+43 1 234567');
		Server::get(\OCA\Faktura\Db\CompanyMapper::class)->update($company);
		$public = Server::get(CustomerService::class)->create('alice', $company->getId(), [
			'name' => 'Stadt Berlin', 'kind' => 'public', 'countryCode' => 'DE', 'street' => 'Rathausstraße 15', 'city' => 'Berlin', 'postalCode' => '10115',
			'email' => 'rechnung@berlin.example', 'buyerReference' => '04011000-12345-67',
		]);
		$draft = $this->documents->create('alice', $company->getId(), $this->draftInput($public->getId(), ['buyerReference' => '04011000-12345-67']));
		try {
			$this->documents->finalize('alice', $company->getId(), $draft->getId());
			self::fail('Finalized without IBAN');
		} catch (FinalizationException $e) {
			self::assertSame(['seller.iban'], $e->fields);
		}
		$company->setIban('AT611904300234573201');
		Server::get(\OCA\Faktura\Db\CompanyMapper::class)->update($company);
		self::assertSame('final', $this->documents->finalize('alice', $company->getId(), $draft->getId())->getStatus());
	}

	public function testFinalizingAgainNeedsTheSameDraft(): void {
		[$company, $customer] = $this->setUpCompany();
		$id = $company->getId();
		$doc = $this->documents->create('alice', $id, $this->draftInput($customer->getId()))->getId();
		$revision = fn (): string => \OCA\Faktura\Controller\DocumentController::presentFull($this->documents->get('alice', $id, $doc))['revision'];
		$old = $revision();
		$this->documents->update('alice', $id, $doc, $this->draftInput($customer->getId(), ['title' => 'Neu']));
		$seen = $revision();
		$this->documents->finalize('alice', $id, $doc, $seen);

		$this->assertRefused('changed', fn () => $this->documents->assertFinalizedFrom('alice', $id, $doc, $old));
		// To retry a failed export: the draft, the finalized document, or no revision
		$this->documents->assertFinalizedFrom('alice', $id, $doc, $seen);
		$this->documents->assertFinalizedFrom('alice', $id, $doc, $revision());
		$this->documents->assertFinalizedFrom('alice', $id, $doc, null);
	}

	public function testCreditNoteForAnInvoiceWithVatAfterSwitchingToSmallBusiness(): void {
		[$company, $customer] = $this->setUpCompany();
		$id = $company->getId();
		$invoice = $this->documents->finalize('alice', $id, $this->documents->create('alice', $id, $this->draftInput($customer->getId()))->getId());
		self::assertGreaterThan(0, $invoice->getTaxTotal());
		$company->setSmallBusiness(true);
		Server::get(\OCA\Faktura\Db\CompanyMapper::class)->update($company);

		$credit = $this->documents->derive('alice', $id, $invoice->getId(), 'credit_note');
		$credit = $this->documents->finalize('alice', $id, $credit->getId());
		self::assertSame([false, $invoice->getTaxTotal(), $invoice->getGrossTotal()], [(bool)$credit->getSmallBusiness(), $credit->getTaxTotal(), $credit->getGrossTotal()]);
	}

	public function testGermanInvoiceAbove250EuroNeedsTheAddress(): void {
		$company = Server::get(CompanyService::class)->create('alice', [
			'name' => 'Muster GmbH', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin',
		]);
		$id = $company->getId();
		$this->companyIds[] = $id;
		$customer = Server::get(CustomerService::class)->create('alice', $id, ['name' => 'Beispiel GmbH', 'countryCode' => 'DE'])->getId();
		$invoice = fn (string $price): int => $this->documents->create('alice', $id, $this->draftInput($customer, [
			'lines' => [['name' => 'Projekt', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $price, 'vatRateKey' => 'standard']],
		]))->getId();
		self::assertSame('final', $this->documents->finalize('alice', $id, $invoice('210'))->getStatus());
		$draft = $invoice('211');
		foreach ([fn () => $this->documents->check('alice', $id, $draft), fn () => $this->documents->finalize('alice', $id, $draft)] as $action) {
			try {
				$action();
				self::fail('Accepted without address');
			} catch (FinalizationException $e) {
				self::assertSame(['buyer.street', 'buyer.postal_code', 'buyer.city'], $e->fields);
			}
		}
		Server::get(CustomerService::class)->update('alice', $id, $customer, ['name' => 'Beispiel GmbH', 'countryCode' => 'DE', 'street' => 'Postfach 12 34', 'postalCode' => '11011', 'city' => 'Berlin']);
		self::assertSame('final', $this->documents->finalize('alice', $id, $draft)->getStatus());
	}

	/** Unusual dates are named by the check, so that the user can be asked. Nothing is refused. */
	public function testCheckNamesUnusualDates(): void {
		[$company, $customer] = $this->setUpCompany();
		$id = $company->getId();
		$now = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Vienna'));
		$year = (int)$now->format('Y');
		$day = static fn (int $days): string => $now->modify($days . ' days')->format('Y-m-d');
		$draft = fn (?string $date, string $type = 'invoice'): int => $this->documents->create('alice', $id, $this->draftInput($customer->getId(), ['type' => $type, 'issueDate' => $date]))->getId();
		$kinds = fn (?string $date): array => array_column($this->documents->check('alice', $id, $draft($date))['dateNotes'], 'kind');
		$lastYear = ($year - 1) . '-06-30';

		self::assertSame([], $kinds(null));
		self::assertSame([], $kinds($year . '-01-01'), 'nothing newer was issued');
		self::assertSame(['future'], $kinds($day(1)));
		self::assertSame(['year'], $kinds($lastYear));

		// The numbers start again every year: only the same year counts
		$number = $this->documents->finalize('alice', $id, $draft($lastYear))->getNumber();
		self::assertSame([], $kinds(null));
		self::assertSame(['year'], $kinds($lastYear));
		$early = $draft(($year - 1) . '-01-03');
		self::assertSame([
			['kind' => 'year', 'date' => ($year - 1) . '-01-03'],
			['kind' => 'before', 'date' => ($year - 1) . '-01-03', 'number' => $number, 'issued' => $lastYear],
		], $this->documents->check('alice', $id, $early)['dateNotes']);
		self::assertSame('final', $this->documents->finalize('alice', $id, $early)->getStatus());
		self::assertSame([], $this->documents->check('alice', $id, $draft(($year - 1) . '-01-03', 'quote'))['dateNotes']);

		// Numbers without a year run on over all years
		Server::get(\OCA\Faktura\Service\NumberRangeService::class)->setPattern($id, 'invoice', 'R{NNNN}');
		$this->documents->finalize('alice', $id, $draft($day(1)));
		self::assertSame(['before'], $kinds(null));
		self::assertSame(['year', 'before'], $kinds($lastYear));
	}
}
