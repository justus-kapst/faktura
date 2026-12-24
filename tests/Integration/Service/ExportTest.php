<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Export\EbInterface\EbInterfaceExporter;
use OCA\Faktura\Export\EbInterface\EbInterfaceWriter;
use OCA\Faktura\Export\Ubl\UblExporter;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentFinalizer;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdDocumentPdfReader;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class ExportTest extends TestCase {
	private const USER = 'faktura-export-test';
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents',
		'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log'];

	private DocumentExportService $export;
	private DocumentFinalizer $finalizer;
	private IDBConnection $db;
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Faktura-Test-' . bin2hex(random_bytes(8)));
		}
		$this->export = Server::get(DocumentExportService::class);
		$this->finalizer = Server::get(DocumentFinalizer::class);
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
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($userFolder->nodeExists('FakturaTest')) {
			$userFolder->get('FakturaTest')->delete();
		}
	}

	private function finalizedInvoice(bool $smallBusiness = false, string $kind = 'business', ?string $buyerPeppolId = null): Document {
		$c = new Company();
		$c->setName('Muster IT e.U.');
		$c->setCountryCode('AT');
		$c->setStreet('Hauptstraße 1');
		$c->setPostalCode('1010');
		$c->setCity('Wien');
		$c->setEmail('office@muster.example');
		$c->setPhone('+43 1 234567');
		$c->setCurrency('EUR');
		$smallBusiness ? $c->setTaxNumber('12 345/6789') : $c->setVatId('ATU12345678');
		$c->setSmallBusiness($smallBusiness);
		$c->setArchiveUserId(self::USER);
		$c->setIban('AT611904300234573201');
		$c->setReceiptsFolder('FakturaTest');
		$c->setCreatedAt(time());
		$c->setUpdatedAt(time());
		$c = Server::get(CompanyMapper::class)->insert($c);
		$this->companyIds[] = $c->getId();

		$cu = new Customer();
		$cu->setCompanyId($c->getId());
		$cu->setCustomerNumber('K-1');
		$cu->setKind($kind);
		$cu->setName('Beispiel GmbH');
		$cu->setStreet('Ring 5');
		$cu->setPostalCode('80331');
		$cu->setCity('München');
		$cu->setCountryCode('DE');
		$cu->setEmail('rechnung@beispiel.example');
		$cu->setBuyerReference($kind === 'public' ? '04011000-12345-67' : null);
		$cu->setPeppolId($buyerPeppolId);
		$cu->setCreatedAt(time());
		$cu->setUpdatedAt(time());
		$cu = Server::get(CustomerMapper::class)->insert($cu);

		$d = new Document();
		$d->setCompanyId($c->getId());
		$d->setType('invoice');
		$d->setStatus('draft');
		$d->setCustomerId($cu->getId());
		$d->setIssueDate('2026-12-09');
		$d->setServiceDateFrom('2026-12-01');
		$d->setServiceDateTo('2026-12-01');
		$d->setDueDate('2026-12-23');
		$d->setCurrency('EUR');
		$d->setCountryCode('AT');
		$d->setLanguage('de');
		$d->setSmallBusiness($smallBusiness);
		$d->setCreatedAt(time());
		$d->setUpdatedAt(time());
		$d = Server::get(DocumentMapper::class)->insert($d);

		$l = new DocumentLine();
		$l->setCompanyId($c->getId());
		$l->setDocumentId($d->getId());
		$l->setPosition(1);
		$l->setName('Beratung');
		$l->setQuantityE6(ScaledDecimal::toInt('7.5'));
		$l->setUnitCode('HUR');
		$l->setUnitPriceE6(ScaledDecimal::toInt('95'));
		$l->setVatCategory($smallBusiness ? 'E' : 'S');
		$l->setVatRateE6(ScaledDecimal::toInt($smallBusiness ? '0' : '20'));
		Server::get(DocumentLineMapper::class)->insert($l);

		return $this->finalizer->finalize($c->getId(), $d->getId(), self::USER);
	}

	public function testExportStoresPdfAndXmlAndLinksThem(): void {
		$doc = $this->finalizedInvoice();
		$files = $this->export->export($doc->getCompanyId(), $doc->getId(), self::USER);

		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		self::assertSame('/FakturaTest/Rechnungen/2026/RE-2026-0001.pdf', $userFolder->getRelativePath($files['pdf']->getPath()));
		self::assertSame('RE-2026-0001.xml', $files['xml']->getName());

		$pdf = $files['pdf']->getContent();
		self::assertSame($files['xml']->getContent(), ZugferdDocumentPdfReader::getXmlFromContent($pdf));
		self::assertStringContainsString('<ram:GrandTotalAmount>855.00</ram:GrandTotalAmount>', $files['xml']->getContent());

		$stored = Server::get(DocumentMapper::class)->findInCompany($doc->getCompanyId(), $doc->getId());
		self::assertSame($files['pdf']->getId(), $stored->getPdfFileId());
		self::assertSame($files['xml']->getId(), $stored->getXmlFileId());

		$entries = Server::get(AuditLogEntryMapper::class)->findByEntity($doc->getCompanyId(), 'document', $doc->getId());
		self::assertSame(['finalize', 'export'], array_map(static fn ($e) => $e->getAction(), $entries));
		self::assertSame(hash('sha256', $pdf), json_decode($entries[1]->getPayload(), true)['pdf_sha256']);
		self::assertNull(Server::get(AuditLogService::class)->verify($doc->getCompanyId()));
	}

	public function testExportIsIdempotent(): void {
		$doc = $this->finalizedInvoice();
		$first = $this->export->export($doc->getCompanyId(), $doc->getId(), self::USER);
		$second = $this->export->export($doc->getCompanyId(), $doc->getId(), self::USER);
		self::assertSame($first['pdf']->getId(), $second['pdf']->getId());
		self::assertCount(2, Server::get(AuditLogEntryMapper::class)->findByEntity($doc->getCompanyId(), 'document', $doc->getId()));
	}

	public function testSmallBusinessExemptionIsFrozenAndPrinted(): void {
		$doc = $this->finalizedInvoice(smallBusiness: true);
		$taxes = Server::get(DocumentTaxMapper::class)->findByDocument($doc->getCompanyId(), $doc->getId());
		self::assertStringContainsString('Kleinunternehmerregelung', (string)$taxes[0]->getExemptionReason());

		$files = $this->export->export($doc->getCompanyId(), $doc->getId(), self::USER);
		self::assertStringContainsString('<ram:ExemptionReason>Umsatzsteuerfrei aufgrund der Kleinunternehmerregelung', $files['xml']->getContent());
	}

	public function testPublicBuyerGetsXrechnungFile(): void {
		$doc = $this->finalizedInvoice(kind: 'public');
		$files = $this->export->export($doc->getCompanyId(), $doc->getId(), self::USER);
		self::assertSame('RE-2026-0001-xrechnung.xml', $files['xml']->getName());
		self::assertStringContainsString('04011000-12345-67', $files['xml']->getContent());
	}

	public function testDraftCannotBeExported(): void {
		$doc = $this->finalizedInvoice();
		$draft = new Document();
		$draft->setCompanyId($doc->getCompanyId());
		$draft->setType('invoice');
		$draft->setStatus('draft');
		$draft->setCurrency('EUR');
		$draft->setCountryCode('AT');
		$draft->setLanguage('de');
		$draft->setCreatedAt(time());
		$draft->setUpdatedAt(time());
		$draft = Server::get(DocumentMapper::class)->insert($draft);

		$this->expectException(EInvoiceException::class);
		$this->export->export($doc->getCompanyId(), $draft->getId(), self::USER);
	}

	public function testEbInterfaceExportOfFinalizedInvoice(): void {
		$doc = $this->finalizedInvoice();
		// Autowired by the DI container; the writer validates against the XSD
		$xml = Server::get(EbInterfaceExporter::class)->export($doc->getCompanyId(), $doc->getId());

		$x = self::ebXpath($xml);
		self::assertSame('Invoice', $x->evaluate('string(/eb:Invoice/@DocumentType)'));
		self::assertSame('RE-2026-0001', $x->evaluate('string(/eb:Invoice/eb:InvoiceNumber)'));
		self::assertSame('2026-12-01', $x->evaluate('string(//eb:Delivery/eb:Date)'));
		self::assertSame('S', $x->evaluate('string(//eb:Tax/eb:TaxItem/eb:TaxPercent/@TaxCategoryCode)'));
		self::assertSame('855.00', $x->evaluate('string(//eb:PayableAmount)'));
		self::assertSame('ATU00000000', $x->evaluate('string(//eb:InvoiceRecipient/eb:VATIdentificationNumber)'));
	}

	public function testEbInterfaceExportOfSmallBusinessInvoiceUsesFrozenNote(): void {
		$doc = $this->finalizedInvoice(smallBusiness: true);
		$xml = Server::get(EbInterfaceExporter::class)->export($doc->getCompanyId(), $doc->getId());

		$x = self::ebXpath($xml);
		self::assertSame('E', $x->evaluate('string(//eb:Tax/eb:TaxItem/eb:TaxPercent/@TaxCategoryCode)'));
		$frozen = Server::get(DocumentTaxMapper::class)->findByDocument($doc->getCompanyId(), $doc->getId())[0]->getExemptionReason();
		self::assertNotEmpty($frozen);
		self::assertSame($frozen, $x->evaluate('string(//eb:Tax/eb:TaxItem/eb:Comment)'));
		self::assertSame('712.50', $x->evaluate('string(//eb:PayableAmount)'));
	}

	public function testPeppolUblExportUsesFrozenPeppolId(): void {
		$doc = $this->finalizedInvoice(buyerPeppolId: '0088:4035811991021');
		$xml = Server::get(UblExporter::class)->export($doc->getCompanyId(), $doc->getId());

		$dom = new \DOMDocument();
		$dom->loadXML($xml);
		$x = new \DOMXPath($dom);
		$x->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
		$x->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
		self::assertSame('RE-2026-0001', $x->evaluate('string(/*/cbc:ID)'));
		self::assertSame('4035811991021', $x->evaluate('string(//cac:AccountingCustomerParty/cac:Party/cbc:EndpointID)'));
		self::assertSame('0088', $x->evaluate('string(//cac:AccountingCustomerParty/cac:Party/cbc:EndpointID/@schemeID)'));
		self::assertSame('9915', $x->evaluate('string(//cac:AccountingSupplierParty/cac:Party/cbc:EndpointID/@schemeID)'));
		self::assertSame('855.00', $x->evaluate('string(//cac:LegalMonetaryTotal/cbc:PayableAmount)'));
	}

	public function testPeppolUblExportNamesMissingBuyerId(): void {
		$doc = $this->finalizedInvoice();
		try {
			Server::get(UblExporter::class)->export($doc->getCompanyId(), $doc->getId());
			self::fail('Expected an exception');
		} catch (EInvoiceException $e) {
			self::assertSame(['buyer.peppol_id'], $e->fields);
		}
	}

	private static function ebXpath(string $xml): \DOMXPath {
		$dom = new \DOMDocument();
		$dom->loadXML($xml);
		$x = new \DOMXPath($dom);
		$x->registerNamespace('eb', EbInterfaceWriter::XML_NAMESPACE);
		return $x;
	}

	/** Nextcloud remembers until the end of a request where a file is, also when it was deleted since */
	private static function nextRequest(): void {
		Server::get(\OCP\Files\Config\IUserMountCache::class)->clear();
	}

	private function changeFile(int $fileId, string $content): void {
		$file = Server::get(IRootFolder::class)->getUserFolder(self::USER)->getFirstNodeById($fileId);
		self::assertInstanceOf(\OCP\Files\File::class, $file);
		$file->putContent($content);
	}

	public function testOnlyTheMissingFileIsCreatedAgain(): void {
		$doc = $this->finalizedInvoice();
		$files = $this->export->export($doc->getCompanyId(), $doc->getId(), self::USER);
		$pdfId = $files['pdf']->getId();
		$xmlId = $files['xml']->getId();
		$files['xml']->delete();
		self::nextRequest();

		$again = $this->export->exportUnchanged($doc->getCompanyId(), $doc->getId(), self::USER);
		self::assertSame($pdfId, $again['pdf']->getId());
		self::assertNotSame($xmlId, $again['xml']->getId());
		self::assertNull(Server::get(AuditLogService::class)->verify($doc->getCompanyId()));
	}

	public function testChangedFilesAreNotSent(): void {
		$doc = $this->finalizedInvoice();
		$files = $this->export->exportUnchanged($doc->getCompanyId(), $doc->getId(), self::USER);
		$original = $files['pdf']->getContent();
		$this->changeFile($files['pdf']->getId(), 'changed');
		try {
			$this->export->exportUnchanged($doc->getCompanyId(), $doc->getId(), self::USER);
			self::fail('Changed file accepted');
		} catch (EInvoiceException $e) {
			self::assertSame('file_changed', $e->reason);
		}
		$this->changeFile($files['pdf']->getId(), $original);
		$this->export->exportUnchanged($doc->getCompanyId(), $doc->getId(), self::USER);
		// Deleting the changed file is the other way out
		$this->changeFile($files['pdf']->getId(), 'changed');
		Server::get(IRootFolder::class)->getUserFolder(self::USER)->getFirstNodeById($files['pdf']->getId())?->delete();
		self::nextRequest();
		self::assertStringStartsWith('%PDF', $this->export->exportUnchanged($doc->getCompanyId(), $doc->getId(), self::USER)['pdf']->getContent());
	}
}
