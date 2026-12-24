<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\SepaMandate;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\ArticleService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class MasterDataTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_articles',
		'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];

	private CompanyService $companies;
	private CustomerService $customers;
	private ArticleService $articles;
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$this->companies = Server::get(CompanyService::class);
		$this->customers = Server::get(CustomerService::class);
		$this->articles = Server::get(ArticleService::class);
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

	private function company(string $user = 'alice', array $overrides = []): Company {
		$company = $this->companies->create($user, $overrides + [
			'name' => 'Muster IT e.U.', 'countryCode' => 'at', 'vatId' => 'atu 1234 5678',
			'iban' => 'AT61 1904 3002 3457 3201', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		]);
		$this->companyIds[] = $company->getId();
		return $company;
	}

	public function testImportOfCustomersReportsWhatIsLeftOut(): void {
		$id = $this->company()->getId();
		$this->customers->create('alice', $id, ['name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'postalCode' => '4020', 'street' => 'Ring 1']);
		$rows = [
			['name' => 'Neu AG', 'countryCode' => 'AT', 'customerNumber' => 'K-00002'],
			['name' => 'beispiel gmbh', 'countryCode' => 'AT', 'postalCode' => '4020', 'street' => 'Ring 1'],
			['name' => 'Falsch', 'countryCode' => 'AT', 'email' => 'keine'],
			['name' => 'Neu AG 2', 'countryCode' => 'DE', 'customerNumber' => 'k-00002'],
			['name' => 'Ohne Nummer', 'countryCode' => 'DE'],
			'x',
		];
		$check = $this->customers->import('alice', $id, $rows, true);
		$status = ['new', 'exists', 'error', 'exists', 'new', 'error'];
		self::assertSame($status, array_column($check['rows'], 'status'));
		self::assertSame(['email'], array_keys($check['rows'][2]['errors']));
		self::assertSame(0, $check['created']);
		self::assertCount(1, $this->customers->search('alice', $id));

		$done = $this->customers->import('alice', $id, $rows);
		self::assertSame(2, $done['created']);
		self::assertSame($status, array_column($done['rows'], 'status'));
		$numbers = array_map(static fn ($c) => $c->getCustomerNumber(), $this->customers->search('alice', $id));
		sort($numbers);
		// The running number goes past the one that came with the file
		self::assertSame(['K-00001', 'K-00002', 'K-00003'], $numbers);

		// The same file again adds nothing
		self::assertSame(0, $this->customers->import('alice', $id, $rows)['created']);
	}

	public function testImportOfArticles(): void {
		$id = $this->company()->getId();
		$rows = [
			['name' => 'Montage', 'unitPrice' => '85.50', 'unitCode' => 'HUR', 'articleNumber' => 'A1'],
			['name' => 'Montage', 'unitPrice' => '95', 'articleNumber' => 'A2'],
			['name' => 'Kabel', 'unitPrice' => 'viel'],
		];
		$done = $this->articles->import('alice', $id, $rows);
		self::assertSame(['new', 'new', 'error'], array_column($done['rows'], 'status'));
		self::assertSame(['unitPrice'], array_keys($done['rows'][2]['errors']));
		self::assertCount(2, $this->articles->search('alice', $id));
		$this->expectException(ValidationException::class);
		$this->articles->import('alice', $id, []);
	}

	public function testCreateCompanyNormalisesAndMakesCreatorOwner(): void {
		$company = $this->company();
		self::assertSame('AT', $company->getCountryCode());
		self::assertSame('ATU12345678', $company->getVatId());
		self::assertSame('AT611904300234573201', $company->getIban());
		self::assertSame('EUR', $company->getCurrency());

		$mine = $this->companies->listForUser('alice');
		self::assertContains($company->getId(), array_map(static fn ($m) => $m['company']->getId(), $mine));
		self::assertSame('owner', array_values(array_filter($mine, static fn ($m) => $m['company']->getId() === $company->getId()))[0]['role']);
	}

	public function testCompanyValidationCollectsAllErrors(): void {
		try {
			$this->companies->create('alice', ['countryCode' => 'FR', 'iban' => 'AT00 1234', 'email' => 'x']);
			self::fail('expected validation error');
		} catch (ValidationException $e) {
			self::assertSame(['countryCode', 'email', 'iban', 'name'], array_keys($e->errors) === [] ? [] : self::sorted(array_keys($e->errors)));
		}
	}

	public function testSmallBusinessCanShowVatReturn(): void {
		$company = $this->company();
		self::assertFalse((bool)$company->getShowVatReturn());
		$input = [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
			'smallBusiness' => true, 'showVatReturn' => true,
		];
		$this->companies->update('alice', $company->getId(), $input);
		$json = Server::get(CompanyMapper::class)->find($company->getId())->jsonSerialize();
		self::assertTrue($json['smallBusiness']);
		self::assertTrue($json['showVatReturn']);
	}

	public function testCashBookIsPreselectedAndCanBeTurnedOff(): void {
		$input = ['name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien'];
		$id = $this->company()->getId();
		$stored = static fn (): bool => (bool)Server::get(CompanyMapper::class)->find($id)->getCashBook();
		self::assertTrue($stored());
		$this->companies->update('alice', $id, ['cashBook' => false] + $input);
		self::assertFalse($stored());
		// A client that does not know the option leaves it as it is
		$this->companies->update('alice', $id, ['phone' => '1'] + $input);
		self::assertFalse($stored());
		$this->companies->update('alice', $id, ['cashBook' => true] + $input);
		self::assertTrue($stored());
	}

	public function testOtherUsersCannotSeeOrChangeCompany(): void {
		$company = $this->company();
		$this->expectException(ForbiddenException::class);
		$this->companies->update('mallory', $company->getId(), ['name' => 'Hacked', 'countryCode' => 'AT']);
	}

	public function testCompanyUpdateIsAuditedWithChanges(): void {
		$company = $this->company();
		$this->companies->update('alice', $company->getId(), [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'iban' => 'DE89 3704 0044 0532 0130 00', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		]);
		$entries = Server::get(AuditLogEntryMapper::class)->findByEntity($company->getId(), 'company', $company->getId());
		self::assertSame(['create', 'update'], array_map(static fn ($e) => $e->getAction(), $entries));
		self::assertSame(['iban' => ['AT611904300234573201', 'DE89370400440532013000']], json_decode($entries[1]->getPayload(), true)['changes']);
		self::assertNull(Server::get(AuditLogService::class)->verify($company->getId()));
	}

	public function testCustomersGetSequentialNumbersAndAreSearchable(): void {
		$company = $this->company();
		$a = $this->customers->create('alice', $company->getId(), ['name' => 'Beispiel GmbH', 'countryCode' => 'DE', 'city' => 'München']);
		$b = $this->customers->create('alice', $company->getId(), ['name' => 'Amt der Stadt', 'kind' => 'public', 'countryCode' => 'DE', 'buyerReference' => '04011000-1']);
		$c = $this->customers->create('alice', $company->getId(), ['name' => 'Eigene Nummer', 'customerNumber' => '9000', 'countryCode' => 'AT']);
		self::assertSame(['K-00001', 'K-00002', '9000'], [$a->getCustomerNumber(), $b->getCustomerNumber(), $c->getCustomerNumber()]);

		self::assertSame(['Beispiel GmbH'], array_map(static fn ($x) => $x->getName(), $this->customers->search('alice', $company->getId(), 'münch')));
		self::assertCount(3, $this->customers->search('alice', $company->getId()));

		try {
			$this->customers->create('alice', $company->getId(), ['name' => 'Doppelt', 'customerNumber' => '9000', 'countryCode' => 'AT']);
			self::fail('duplicate number accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('customerNumber', $e->errors);
		}
	}

	public function testCustomerOfOtherCompanyIsNotFound(): void {
		$mine = $this->company();
		$other = $this->company('bob');
		$customer = $this->customers->create('bob', $other->getId(), ['name' => 'Fremd', 'countryCode' => 'AT']);
		$this->expectException(DoesNotExistException::class);
		$this->customers->get('alice', $mine->getId(), $customer->getId());
	}

	/** The mandate is the evidence for collected money; it must not lose its debtor. */
	public function testCustomerWithMandateIsArchivedNotDeleted(): void {
		$company = $this->company();
		$customer = $this->customers->create('alice', $company->getId(), ['name' => 'Mit Mandat', 'countryCode' => 'AT']);
		$mandate = new SepaMandate();
		$mandate->setCompanyId($company->getId());
		$mandate->setCustomerId($customer->getId());
		$mandate->setMandateReference('M-1');
		$mandate->setDebtorName('Mit Mandat');
		$mandate->setDebtorIban('AT611904300234573201');
		$mandate->setSignedOn('2026-12-01');
		$mandate->setCreatedAt(time());
		$mandate->setUpdatedAt(time());
		$mandates = Server::get(SepaMandateMapper::class);
		$mandate = $mandates->insert($mandate);
		try {
			self::assertFalse($this->customers->delete('alice', $company->getId(), $customer->getId()));
		} finally {
			$mandates->delete($mandate);
		}
		self::assertTrue($this->customers->delete('alice', $company->getId(), $customer->getId()));
	}

	public function testCustomerWithDocumentsIsArchivedNotDeleted(): void {
		$company = $this->company();
		$used = $this->customers->create('alice', $company->getId(), ['name' => 'Benutzt', 'countryCode' => 'AT']);
		$unused = $this->customers->create('alice', $company->getId(), ['name' => 'Unbenutzt', 'countryCode' => 'AT']);

		$doc = new Document();
		$doc->setCompanyId($company->getId());
		$doc->setType('invoice');
		$doc->setStatus('draft');
		$doc->setCustomerId($used->getId());
		$doc->setCurrency('EUR');
		$doc->setCountryCode('AT');
		$doc->setLanguage('de');
		$doc->setCreatedAt(time());
		$doc->setUpdatedAt(time());
		Server::get(DocumentMapper::class)->insert($doc);

		self::assertFalse($this->customers->delete('alice', $company->getId(), $used->getId()));
		self::assertTrue($this->customers->delete('alice', $company->getId(), $unused->getId()));
		self::assertSame([], $this->customers->search('alice', $company->getId()));
		self::assertSame(['Benutzt'], array_map(static fn ($x) => $x->getName(), $this->customers->search('alice', $company->getId(), null, true)));
	}

	public function testArticlesUseCountryVatRateKeys(): void {
		$company = $this->company();
		$keys = array_map(static fn ($r) => $r->key, $this->articles->vatRates('alice', $company->getId()));
		self::assertContains('standard', $keys);

		$article = $this->articles->create('alice', $company->getId(), [
			'name' => 'Beratung', 'unitCode' => 'HUR', 'unitPrice' => '95,50', 'vatRateKey' => 'standard',
		]);
		self::assertSame(95_500_000, $article->getUnitPriceE6());

		try {
			$this->articles->create('alice', $company->getId(), ['name' => 'X', 'unitCode' => 'XYZ', 'unitPrice' => 1.5, 'vatRateKey' => 'reduced_7']);
			self::fail('expected validation error');
		} catch (ValidationException $e) {
			self::assertSame(['unitCode', 'unitPrice', 'vatRateKey'], self::sorted(array_keys($e->errors)));
		}

		$this->articles->delete('alice', $company->getId(), $article->getId());
		self::assertSame([], $this->articles->search('alice', $company->getId()));
	}

	/** @param list<string> $list */
	private static function sorted(array $list): array {
		sort($list);
		return $list;
	}
}
