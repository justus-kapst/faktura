<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\DocumentFinalizer;
use OCA\Faktura\Service\NumberRangeService;
use OCA\Faktura\Service\PaymentService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class FinalizationTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments',
		'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log'];

	private DocumentFinalizer $finalizer;
	private DocumentMapper $documents;
	private DocumentLineMapper $lines;
	private AuditLogService $audit;
	private IDBConnection $db;
	private int $now = 0;
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$this->finalizer = Server::get(DocumentFinalizer::class);
		$this->documents = Server::get(DocumentMapper::class);
		$this->lines = Server::get(DocumentLineMapper::class);
		$this->audit = Server::get(AuditLogService::class);
		$this->db = Server::get(IDBConnection::class);
	}

	protected function tearDown(): void {
		foreach ($this->companyIds as $id) {
			foreach (self::TABLES as $table) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
	}

	/** @return array{0: Company, 1: Customer} */
	private function companyWithCustomer(bool $smallBusiness = false): array {
		$c = new Company();
		$c->setName('Muster IT e.U.');
		$c->setCountryCode('AT');
		$c->setCurrency('EUR');
		$c->setVatId('ATU12345678');
		$c->setSmallBusiness($smallBusiness);
		$c->setCreatedAt(time());
		$c->setUpdatedAt(time());
		$c = Server::get(CompanyMapper::class)->insert($c);
		$this->companyIds[] = $c->getId();

		$cu = new Customer();
		$cu->setCompanyId($c->getId());
		$cu->setCustomerNumber('K-1');
		$cu->setKind('business');
		$cu->setName('Beispiel GmbH');
		$cu->setCountryCode('AT');
		$cu->setCreatedAt(time());
		$cu->setUpdatedAt(time());
		return [$c, Server::get(CustomerMapper::class)->insert($cu)];
	}

	/**
	 * @param list<array{string, string, string, string}> $lines [quantity, unit price, category, rate]
	 */
	private function draft(Company $company, ?Customer $customer, array $lines, string $issueDate = '2026-12-09', string $type = 'invoice', ?int $ref = null): Document {
		$d = new Document();
		$d->setCompanyId($company->getId());
		$d->setType($type);
		$d->setStatus('draft');
		$d->setCustomerId($customer?->getId());
		$d->setReferencedDocumentId($ref);
		$d->setIssueDate($issueDate !== '' ? $issueDate : null);
		$d->setCurrency('EUR');
		$d->setCountryCode('AT');
		$d->setLanguage('de');
		$d->setSmallBusiness($company->getSmallBusiness());
		$d->setCreatedAt(time());
		$d->setUpdatedAt(time());
		$d = $this->documents->insert($d);
		foreach ($lines as $i => [$qty, $price, $category, $rate]) {
			$l = new DocumentLine();
			$l->setCompanyId($company->getId());
			$l->setDocumentId($d->getId());
			$l->setPosition($i + 1);
			$l->setName('Position ' . ($i + 1));
			$l->setQuantityE6(ScaledDecimal::toInt($qty));
			$l->setUnitCode('H87');
			$l->setUnitPriceE6(ScaledDecimal::toInt($price));
			$l->setVatCategory($category);
			$l->setVatRateE6(ScaledDecimal::toInt($rate));
			$this->lines->insert($l);
		}
		return $d;
	}

	private function assertFinalizationFails(string $reason, Company $company, Document $doc): void {
		try {
			$this->finalizer->finalize($company->getId(), $doc->getId(), 'test');
			self::fail('Finalization should have failed with reason ' . $reason);
		} catch (FinalizationException $e) {
			self::assertSame($reason, $e->reason);
		}
	}

	/** The server runs in UTC: 23:30 there on 31 December is already the new year here. */
	public function testNewYearBeginsAtLocalMidnight(): void {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(function (): int {
			return $this->now;
		});
		$finalizer = clone Server::get(DocumentFinalizer::class);
		(new \ReflectionProperty(DocumentFinalizer::class, 'time'))->setValue($finalizer, $time);
		[$company, $customer] = $this->companyWithCustomer();
		foreach (['2026-12-31T22:30:00Z' => '2026-12-31', '2026-12-31T23:30:00Z' => '2027-01-01'] as $now => $day) {
			$this->now = (int)strtotime($now);
			$doc = $this->draft($company, $customer, [['1', '100', 'S', '20']], '');
			$final = $finalizer->finalize($company->getId(), $doc->getId(), 'test');
			self::assertSame($day, substr((string)$final->getIssueDate(), 0, 10));
			self::assertStringContainsString(substr($day, 0, 4), (string)$final->getNumber());
		}
	}

	public function testFinalizeAssignsNumberTotalsSnapshotsHashAndAudit(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$doc = $this->draft($company, $customer, [
			['0.5', '0.13', 'S', '19'], ['2.5', '0.13', 'S', '19'], ['7.5', '95', 'S', '20'], ['2', '39.90', 'S', '10'],
		]);

		$final = $this->finalizer->finalize($company->getId(), $doc->getId(), 'alice');

		self::assertSame('RE-2026-0001', $final->getNumber());
		self::assertSame('final', $final->getStatus());
		self::assertSame('alice', $final->getFinalizedBy());
		// 19 %: 0.07 + 0.33 = 0.40 -> 0.076 -> 0.08; 20 %: 712.50 -> 142.50; 10 %: 79.80 -> 7.98
		self::assertSame(79270, $final->getNetTotal());
		self::assertSame(15056, $final->getTaxTotal());
		self::assertSame(94326, $final->getGrossTotal());
		self::assertSame(64, strlen((string)$final->getContentHash()));
		self::assertSame('Beispiel GmbH', json_decode((string)$final->getCustomerSnapshot(), true)['name']);
		self::assertSame('ATU12345678', json_decode((string)$final->getCompanySnapshot(), true)['vat_id']);
		self::assertCount(3, Server::get(DocumentTaxMapper::class)->findByDocument($company->getId(), $doc->getId()));

		$entries = Server::get(\OCA\Faktura\Db\AuditLogEntryMapper::class)->findByEntity($company->getId(), 'document', $doc->getId());
		self::assertCount(1, $entries);
		self::assertSame('finalize', $entries[0]->getAction());
		self::assertNull($this->audit->verify($company->getId()));
	}

	public function testNumbersAreGaplessAcrossFailuresAndYears(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$line = [['1', '100', 'S', '20']];

		self::assertSame('RE-2026-0001', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line)->getId(), 'u')->getNumber());

		// Failing finalizations must not consume a number
		$this->assertFinalizationFails('lines', $company, $this->draft($company, $customer, []));
		$this->assertFinalizationFails('customer', $company, $this->draft($company, null, $line));
		$this->assertFinalizationFails('vat', $company, $this->draft($company, $customer, [['1', '100', 'S', '0']]));

		self::assertSame('RE-2026-0002', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line)->getId(), 'u')->getNumber());
		self::assertSame('RE-2027-0001', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line, '2027-01-02')->getId(), 'u')->getNumber());

		// Another company has its own ranges
		[$other, $otherCustomer] = $this->companyWithCustomer();
		self::assertSame('RE-2026-0001', $this->finalizer->finalize($other->getId(), $this->draft($other, $otherCustomer, $line)->getId(), 'u')->getNumber());
	}

	public function testCannotFinalizeTwice(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$doc = $this->draft($company, $customer, [['1', '100', 'S', '20']]);
		$this->finalizer->finalize($company->getId(), $doc->getId(), 'u');
		$this->assertFinalizationFails('status', $company, $doc);
	}

	public function testCreditNoteNeedsFinalizedInvoiceAndHasOwnRange(): void {
		[$company, $customer] = $this->companyWithCustomer();
		// Credit notes carry positive amounts; type 381 implies the sign
		$line = [['1', '100', 'S', '20']];
		$this->assertFinalizationFails('reference', $company, $this->draft($company, $customer, $line, type: 'credit_note'));

		$draftInvoice = $this->draft($company, $customer, [['1', '100', 'S', '20']]);
		$this->assertFinalizationFails('reference', $company, $this->draft($company, $customer, $line, type: 'credit_note', ref: $draftInvoice->getId()));

		$invoice = $this->finalizer->finalize($company->getId(), $draftInvoice->getId(), 'u');
		$credit = $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line, type: 'credit_note', ref: $invoice->getId())->getId(), 'u');
		self::assertSame('RK-2026-0001', $credit->getNumber());
		self::assertSame(12000, $credit->getGrossTotal());

		$this->assertFinalizationFails('total', $company, $this->draft($company, $customer, [['-1', '100', 'S', '20']], type: 'credit_note', ref: $invoice->getId()));
		$this->assertFinalizationFails('total', $company, $this->draft($company, $customer, [['-1', '100', 'S', '20']]));
	}

	public function testSmallBusinessMustNotChargeVat(): void {
		[$company, $customer] = $this->companyWithCustomer(smallBusiness: true);
		$this->assertFinalizationFails('vat', $company, $this->draft($company, $customer, [['1', '100', 'S', '20']]));
		$final = $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, [['1', '100', 'E', '0']])->getId(), 'u');
		self::assertSame(0, $final->getTaxTotal());
		self::assertSame(10000, $final->getGrossTotal());
	}

	public function testCustomPatternWithoutYearCountsContinuously(): void {
		[$company, $customer] = $this->companyWithCustomer();
		Server::get(NumberRangeService::class)->setPattern($company->getId(), 'invoice', 'R{NNNNN}');
		$line = [['1', '1', 'S', '20']];
		self::assertSame('R00001', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line, '2026-12-31')->getId(), 'u')->getNumber());
		self::assertSame('R00002', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line, '2027-01-01')->getId(), 'u')->getNumber());
	}

	public function testAuditChainDetectsTampering(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$line = [['1', '100', 'S', '20']];
		for ($i = 0; $i < 3; $i++) {
			$this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line)->getId(), 'u');
		}
		self::assertNull($this->audit->verify($company->getId()));

		$entries = Server::get(\OCA\Faktura\Db\AuditLogEntryMapper::class)->findAllInCompany($company->getId());
		$qb = $this->db->getQueryBuilder();
		$qb->update('faktura_audit_log')
			->set('payload', $qb->createNamedParameter('{"gross_total":1}'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($entries[1]->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		self::assertSame($entries[1]->getId(), $this->audit->verify($company->getId()));

		// Deleting an entry is detected at its successor
		$qb = $this->db->getQueryBuilder();
		$qb->delete('faktura_audit_log')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($entries[0]->getId(), IQueryBuilder::PARAM_INT)))
			->executeStatement();
		self::assertSame($entries[1]->getId(), $this->audit->verify($company->getId()));
	}

	public function testConcurrentFinalizationsGetDistinctGaplessNumbers(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$ids = [];
		for ($i = 0; $i < 8; $i++) {
			$ids[] = $this->draft($company, $customer, [['1', '10', 'S', '20']])->getId();
		}
		$script = __DIR__ . '/../Fixtures/finalize.php';
		$procs = [];
		foreach ($ids as $id) {
			$procs[] = proc_open([PHP_BINARY, $script, (string)$company->getId(), (string)$id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			$outputs[] = $pipes;
		}
		$numbers = [];
		$failures = [];
		foreach ($procs as $i => $proc) {
			$out = trim(stream_get_contents($outputs[$i][1]));
			$err = stream_get_contents($outputs[$i][2]);
			if (proc_close($proc) === 0) {
				$numbers[] = $out;
			} else {
				$failures[] = $err;
			}
		}
		$isSqlite = $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE;
		if (!$isSqlite) {
			self::assertSame([], $failures, 'Concurrent finalization failed');
		}
		// SQLite cannot write concurrently ("database is locked"); such requests
		// fail cleanly and roll back. Nextcloud does not support SQLite for
		// multi-user production use. Either way the numbers must stay gapless.
		foreach ($failures as $err) {
			self::assertStringContainsString('database is locked', $err);
		}
		sort($numbers);
		self::assertNotEmpty($numbers);
		self::assertSame(array_map(static fn (int $n) => sprintf('RE-2026-%04d', $n), range(1, count($numbers))), $numbers);
		self::assertNull($this->audit->verify($company->getId()));
	}

	/**
	 * Finalizes a document in another process while $change is under way here.
	 *
	 * @param callable(): void $change runs in a transaction that is committed when the other process waits
	 * @return array{0: int, 1: string} exit code, output
	 */
	private function finalizeDuring(Company $company, Document $doc, callable $change, string ...$args): array {
		if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			$this->markTestSkipped('SQLite has no concurrent writers');
		}
		$this->db->beginTransaction();
		try {
			$change();
			$proc = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/finalize.php', (string)$company->getId(), (string)$doc->getId(), ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			sleep(3);
			self::assertTrue(proc_get_status($proc)['running'], 'The other process did not wait');
		} finally {
			$this->db->commit();
		}
		$output = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
		return [proc_close($proc), $output];
	}

	public function testSameDraftIsFinalizedOnlyOnce(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$line = [['1', '100', 'S', '20']];
		// The number range exists already
		$this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line)->getId(), 'u');
		$doc = $this->draft($company, $customer, $line);
		[$code, $output] = $this->finalizeDuring($company, $doc, function () use ($company, $doc): void {
			$this->finalizer->finalize($company->getId(), $doc->getId(), 'u');
		});
		self::assertSame(1, $code, $output);
		self::assertSame('RE-2026-0002', $this->documents->findInCompany($company->getId(), $doc->getId())->getNumber());
		self::assertCount(1, Server::get(DocumentTaxMapper::class)->findByDocument($company->getId(), $doc->getId()));
		self::assertSame('RE-2026-0003', $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $line)->getId(), 'u')->getNumber());
	}

	public function testManyRequestsForTheSameDraftGiveOneNumber(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$id = $this->draft($company, $customer, [['1', '100', 'S', '20']])->getId();
		$procs = [];
		$pipes = [];
		for ($i = 0; $i < 6; $i++) {
			$procs[$i] = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/finalize.php', (string)$company->getId(), (string)$id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
		}
		$numbers = [];
		foreach ($procs as $i => $proc) {
			$out = trim(stream_get_contents($pipes[$i][1]));
			stream_get_contents($pipes[$i][2]);
			if (proc_close($proc) === 0) {
				$numbers[] = $out;
			}
		}
		self::assertSame(['RE-2026-0001'], $numbers);
		self::assertCount(1, Server::get(DocumentTaxMapper::class)->findByDocument($company->getId(), $id));
	}

	public function testFinalizationSeesAChangeMadeMeanwhile(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$doc = $this->draft($company, $customer, [['1', '100', 'S', '20']]);
		$seen = DocumentFinalizer::revision($this->documents->findInCompany($company->getId(), $doc->getId()), $this->lines->findByDocument($company->getId(), $doc->getId()));
		[$code, $output] = $this->finalizeDuring($company, $doc, function () use ($company, $doc): void {
			$this->audit->lock($company->getId());
			$line = $this->lines->findByDocument($company->getId(), $doc->getId())[0];
			$line->setUnitPriceE6(ScaledDecimal::toInt('200'));
			$this->lines->update($line);
		}, $seen);
		self::assertSame(1, $code, $output);
		self::assertStringContainsString('changed in the meantime', $output);
		self::assertSame('draft', $this->documents->findInCompany($company->getId(), $doc->getId())->getStatus());
	}

	public function testCreditNotesAreLimitedToTheInvoice(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$id = $company->getId();
		$invoice = $this->finalizer->finalize($id, $this->draft($company, $customer, [['1', '100', 'S', '20']])->getId(), 'u');
		$credit = fn (string $price, ?Customer $to = null): Document => $this->draft($company, $to ?? $customer, [['1', $price, 'S', '20']], type: 'credit_note', ref: $invoice->getId());

		$this->assertFinalizationFails('over_credit', $company, $credit('100.01'));
		$new = new Customer();
		foreach (['CompanyId' => $id, 'CustomerNumber' => 'K-2', 'Kind' => 'business', 'Name' => 'Andere GmbH', 'CountryCode' => 'AT', 'CreatedAt' => time(), 'UpdatedAt' => time()] as $field => $value) {
			$new->{'set' . $field}($value);
		}
		$this->assertFinalizationFails('reference', $company, $credit('10', Server::get(CustomerMapper::class)->insert($new)));

		$this->finalizer->finalize($id, $credit('60')->getId(), 'u');
		// The invoice is settled in the same step
		self::assertSame(7200, $this->documents->findInCompany($id, $invoice->getId())->getPaidTotal());
		$this->assertFinalizationFails('over_credit', $company, $credit('41'));
		$this->finalizer->finalize($id, $credit('40')->getId(), 'u');
		self::assertSame('paid', $this->documents->findInCompany($id, $invoice->getId())->getPaymentStatus());
	}

	/** One cent per line is no rounding if the lines have nothing to round */
	public function testManyLinesDoNotAllowMoreCredit(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$lines = array_fill(0, 40, ['1', '1', 'S', '19']);
		$invoice = $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, $lines)->getId(), 'u');
		$credit = function (array $lines) use (&$invoice, $company, $customer): Document {
			return $this->draft($company, $customer, $lines, type: 'credit_note', ref: $invoice->getId());
		};
		$this->finalizer->finalize($company->getId(), $credit(array_slice($lines, 1))->getId(), 'u');
		$this->assertFinalizationFails('over_credit', $company, $credit([['1', '1.02', 'S', '19']]));
		$this->finalizer->finalize($company->getId(), $credit([$lines[0]])->getId(), 'u');
		$this->assertFinalizationFails('over_credit', $company, $credit([['1', '0.30', 'S', '19']]));
		$this->assertFinalizationFails('over_credit', $company, $credit([['1', '0.01', 'S', '19']]));

		// 0.40 net on the invoice, 0.596 before rounding
		$invoice = $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, array_fill(0, 40, ['1', '0.0149', 'S', '19']))->getId(), 'u');
		$this->assertFinalizationFails('over_credit', $company, $credit([['1', '0.59', 'S', '19']]));
	}

	public function testDraftWithAnotherTaxSettingIsRefused(): void {
		[$company, $customer] = $this->companyWithCustomer(smallBusiness: true);
		$old = $this->draft($company, $customer, [['1', '100', 'E', '0']]);
		$invoice = $this->finalizer->finalize($company->getId(), $this->draft($company, $customer, [['1', '100', 'E', '0']])->getId(), 'u');
		$credit = $this->draft($company, $customer, [['1', '100', 'E', '0']], type: 'credit_note', ref: $invoice->getId());
		$company->setSmallBusiness(false);
		Server::get(CompanyMapper::class)->update($company);
		$this->assertFinalizationFails('tax_status', $company, $old);
		// A correction follows the invoice, not the present setting
		self::assertSame(10000, $this->finalizer->finalize($company->getId(), $credit->getId(), 'u')->getGrossTotal());
	}

	public function testNothingToPayIsPaid(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$doc = $this->draft($company, $customer, [['1', '100', 'S', '20'], ['-1', '100', 'S', '20']]);
		self::assertSame('paid', $this->finalizer->finalize($company->getId(), $doc->getId(), 'u')->getPaymentStatus());
	}

	public function testCorrectionInPartsMayDifferByRounding(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$id = $company->getId();
		$payments = Server::get(PaymentService::class);
		$line = ['1', '10.03', 'S', '20'];
		foreach ([false, true] as $paid) {
			$invoice = $this->finalizer->finalize($id, $this->draft($company, $customer, [$line, $line, $line])->getId(), 'u');
			self::assertSame(3611, $invoice->getGrossTotal());
			if ($paid) {
				$payments->record($id, $invoice->getId(), 3611, '2026-12-10', 'transfer', null, null, 'u');
			}
			$paidBack = 0;
			$credits = [];
			for ($i = 0; $i < 3; $i++) {
				$credits[] = $credit = $this->finalizer->finalize($id, $this->draft($company, $customer, [$line], type: 'credit_note', ref: $invoice->getId())->getId(), 'u');
				self::assertSame(1204, $credit->getGrossTotal());
				if ($paid && PaymentService::openAmount($credit) > 0) {
					$paidBack += PaymentService::openAmount($credit);
					$payments->record($id, $credit->getId(), PaymentService::openAmount($credit), '2026-12-11', 'transfer', null, null, 'u');
				}
			}
			self::assertSame($paid ? 3611 : 0, $paidBack, 'never more than was received');
			foreach ([$invoice, ...$credits] as $d) {
				self::assertSame('paid', $this->documents->findInCompany($id, $d->getId())->getPaymentStatus());
			}
			$this->assertFinalizationFails('over_credit', $company, $this->draft($company, $customer, [['1', '0.05', 'S', '20']], type: 'credit_note', ref: $invoice->getId()));
		}
	}

	public function testConcurrentCreditNotesDoNotExceedTheInvoice(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$id = $company->getId();
		$line = [['1', '100', 'S', '20']];
		$invoice = $this->finalizer->finalize($id, $this->draft($company, $customer, $line)->getId(), 'u');
		$first = $this->draft($company, $customer, $line, type: 'credit_note', ref: $invoice->getId());
		$second = $this->draft($company, $customer, $line, type: 'credit_note', ref: $invoice->getId());
		Server::get(NumberRangeService::class)->prepare($id, 'credit_note', new \DateTimeImmutable('2026-12-09'));
		[$code, $output] = $this->finalizeDuring($company, $second, function () use ($id, $first): void {
			$this->finalizer->finalize($id, $first->getId(), 'u');
		});
		self::assertSame(1, $code, $output);
		self::assertStringContainsString('exceed the total', $output);
		self::assertSame(12000, $this->documents->findInCompany($id, $invoice->getId())->getPaidTotal());
	}

	public function testIssueDateIsTheLocalDay(): void {
		[$company, $customer] = $this->companyWithCustomer();
		$doc = $this->draft($company, $customer, [['1', '100', 'S', '20']]);
		$doc->setIssueDate(null);
		$this->documents->update($doc);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn((new \DateTimeImmutable('2027-01-01 00:30', new \DateTimeZone('Europe/Vienna')))->getTimestamp());
		$property = new \ReflectionProperty(DocumentFinalizer::class, 'time');
		$before = $property->getValue($this->finalizer);
		$property->setValue($this->finalizer, $time);
		try {
			$final = $this->finalizer->finalize($company->getId(), $doc->getId(), 'u');
		} finally {
			$property->setValue($this->finalizer, $before);
		}
		self::assertSame(['2027-01-01', 'RE-2027-0001'], [$final->getIssueDate(), $final->getNumber()]);
	}
}
