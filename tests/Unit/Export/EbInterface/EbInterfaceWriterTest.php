<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Export\EbInterface;

use DOMDocument;
use DOMXPath;
use OCA\Faktura\Country\At\AtCountryModule;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Country\De\DeCountryModule;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentTax;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Export\EbInterface\EbInterfaceExporter;
use OCA\Faktura\Export\EbInterface\EbInterfaceWriter;
use OCA\Faktura\Money\LineAmount;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Money\VatBreakdown;
use OCA\Faktura\Service\CanonicalJson;
use PHPUnit\Framework\TestCase;

final class EbInterfaceWriterTest extends TestCase {
	private EbInterfaceWriter $writer;

	protected function setUp(): void {
		$this->writer = new EbInterfaceWriter(new CountryRegistry([new AtCountryModule(), new DeCountryModule()]));
	}

	public function testStandardInvoiceIsSchemaValidAndMapsCoreFields(): void {
		[$doc, $lines, $taxes] = self::document([
			['Beratung', '10', 'HUR', '95', '0', 'S', '20', 'standard'],
			['Fachbuch', '1', 'C62', '49.90', '0', 'S', '10', 'reduced_10'],
		]);
		$doc->setServiceDateFrom('2026-11-01');
		$doc->setServiceDateTo('2026-11-30');
		$doc->setDueDate('2026-12-23');
		$doc->setBuyerReference('4500012345');

		$x = self::xpath($this->writer->write($doc, $lines, $taxes));

		self::assertSame('Invoice', $x->evaluate('string(/eb:Invoice/@DocumentType)'));
		self::assertSame('EUR', $x->evaluate('string(/eb:Invoice/@InvoiceCurrency)'));
		self::assertSame('de', $x->evaluate('string(/eb:Invoice/@Language)'));
		self::assertSame('RE-2026-0001', $x->evaluate('string(/eb:Invoice/eb:InvoiceNumber)'));
		self::assertSame('2026-12-09', $x->evaluate('string(/eb:Invoice/eb:InvoiceDate)'));
		self::assertSame('2026-11-01', $x->evaluate('string(//eb:Delivery/eb:Period/eb:FromDate)'));
		self::assertSame('2026-11-30', $x->evaluate('string(//eb:Delivery/eb:Period/eb:ToDate)'));

		self::assertSame('ATU12345678', $x->evaluate('string(//eb:Biller/eb:VATIdentificationNumber)'));
		self::assertSame('123456a', $x->evaluate('string(//eb:Biller/eb:FurtherIdentification[@IdentificationType="FN"])'));
		self::assertSame('AT', $x->evaluate('string(//eb:Biller/eb:Address/eb:Country/@CountryCode)'));
		self::assertSame('4500012345', $x->evaluate('string(//eb:InvoiceRecipient/eb:OrderReference/eb:OrderID)'));
		self::assertSame('K-0001', $x->evaluate('string(//eb:InvoiceRecipient/eb:BillersInvoiceRecipientID)'));

		// Reduced rates use "AA" as recommended by ebInterface
		self::assertSame(['S', 'AA'], self::values($x, '//eb:Tax/eb:TaxItem/eb:TaxPercent/@TaxCategoryCode'));
		self::assertSame(['950.00', '49.90'], self::values($x, '//eb:Tax/eb:TaxItem/eb:TaxableAmount'));
		self::assertSame(['190.00', '4.99'], self::values($x, '//eb:Tax/eb:TaxItem/eb:TaxAmount'));
		self::assertSame('1194.89', $x->evaluate('string(//eb:TotalGrossAmount)'));
		self::assertSame('1194.89', $x->evaluate('string(//eb:PayableAmount)'));

		self::assertSame('AT611904300234573201', $x->evaluate('string(//eb:BeneficiaryAccount/eb:IBAN)'));
		self::assertSame('RE-2026-0001', $x->evaluate('string(//eb:PaymentReference)'));
		self::assertSame('2026-12-23', $x->evaluate('string(//eb:PaymentConditions/eb:DueDate)'));
	}

	public function testPublicSectorSupplierNumberAndOrderPositions(): void {
		[$doc, $lines, $taxes] = self::document([
			['Beratung', '10', 'HUR', '95', '0', 'S', '20', 'standard'],
			['Fachbuch', '1', 'C62', '49.90', '0', 'S', '10', 'reduced_10'],
		], supplierNumber: '312345');
		$doc->setBuyerReference('4700012345');
		$lines[0]->setOrderPosition('10');
		$lines[1]->setOrderPosition('20');

		// write() validates against the official XSD, so element order is checked too
		$x = self::xpath($this->writer->write($doc, $lines, $taxes));

		self::assertSame('312345', $x->evaluate('string(//eb:Biller/eb:InvoiceRecipientsBillerID)'));
		self::assertSame('4700012345', $x->evaluate('string(//eb:InvoiceRecipient/eb:OrderReference/eb:OrderID)'));
		self::assertSame(['4700012345', '4700012345'], self::values($x, '//eb:ListLineItem/eb:InvoiceRecipientsOrderReference/eb:OrderID'));
		self::assertSame(['10', '20'], self::values($x, '//eb:ListLineItem/eb:InvoiceRecipientsOrderReference/eb:OrderPositionNumber'));
	}

	public function testWithoutPublicSectorFieldsNothingIsWritten(): void {
		[$doc, $lines, $taxes] = self::document([['Beratung', '1', 'HUR', '95', '0', 'S', '20', 'standard']]);

		$x = self::xpath($this->writer->write($doc, $lines, $taxes));

		self::assertSame(0.0, $x->evaluate('count(//eb:InvoiceRecipientsBillerID)'));
		self::assertSame(0.0, $x->evaluate('count(//eb:InvoiceRecipientsOrderReference)'));
	}

	public function testOrderPositionWithoutOrderReferenceIsRejected(): void {
		[$doc, $lines, $taxes] = self::document([['Beratung', '1', 'HUR', '95', '0', 'S', '20', 'standard']]);
		$lines[0]->setOrderPosition('10');

		$this->expectException(EInvoiceException::class);
		$this->writer->write($doc, $lines, $taxes);
	}

	public function testDirectDebitReplacesBankTransfer(): void {
		[$doc, $lines, $taxes] = self::document([['Wartung', '1', 'C62', '100', '0', 'S', '20', 'standard']]);
		$doc->setDueDate('2026-12-23');
		$customer = json_decode((string)$doc->getCustomerSnapshot(), true);
		$customer['sepa_direct_debit'] = ['mandate_reference' => 'K-1001-1', 'debtor_iban' => 'DE89370400440532013000', 'debtor_name' => 'Kunde GmbH', 'scheme' => 'CORE', 'creditor_id' => 'DE98ZZZ09999999999', 'collection_date' => '2026-12-23'];
		$doc->setCustomerSnapshot(CanonicalJson::encode($customer));

		$x = self::xpath($this->writer->write($doc, $lines, $taxes));

		self::assertSame(0, $x->query('//eb:UniversalBankTransaction')->length);
		self::assertSame('B2C', $x->evaluate('string(//eb:SEPADirectDebit/eb:Type)'));
		self::assertSame('DE89370400440532013000', $x->evaluate('string(//eb:SEPADirectDebit/eb:IBAN)'));
		self::assertSame('DE98ZZZ09999999999', $x->evaluate('string(//eb:SEPADirectDebit/eb:CreditorID)'));
		self::assertSame('K-1001-1', $x->evaluate('string(//eb:SEPADirectDebit/eb:MandateReference)'));
		self::assertSame('2026-12-23', $x->evaluate('string(//eb:SEPADirectDebit/eb:DebitCollectionDate)'));
	}

	public function testSmallBusinessAustria(): void {
		[$doc, $lines, $taxes] = self::document([
			['Webdesign', '1', 'LS', '1200', '0', 'E', '0', null],
		], smallBusiness: true, companyVatId: null);

		$x = self::xpath($this->writer->write($doc, $lines, $taxes));

		// No VAT id: ebInterface requires the placeholder ATU00000000
		self::assertSame('ATU00000000', $x->evaluate('string(//eb:Biller/eb:VATIdentificationNumber)'));
		self::assertSame('E', $x->evaluate('string(//eb:Tax/eb:TaxItem/eb:TaxPercent/@TaxCategoryCode)'));
		self::assertSame('0', $x->evaluate('string(//eb:Tax/eb:TaxItem/eb:TaxPercent)'));
		self::assertSame('0.00', $x->evaluate('string(//eb:Tax/eb:TaxItem/eb:TaxAmount)'));
		$note = (new AtCountryModule())->getSmallBusinessNote('de');
		self::assertSame($note, $x->evaluate('string(//eb:Tax/eb:TaxItem/eb:Comment)'));
		self::assertSame($note, $x->evaluate('string(//eb:ListLineItem/eb:TaxItem/eb:Comment)'));
		self::assertSame('1200.00', $x->evaluate('string(//eb:PayableAmount)'));
	}

	public function testFrozenExemptionNoteIsUsedForLinesAndTaxItems(): void {
		[$doc, $lines, $taxes] = self::document([['Beratung', '1', 'C62', '500', '0', 'AE', '0', null]]);
		$taxes[0]->setExemptionReason('Übergang der Steuerschuld (eingefroren)');

		$x = self::xpath($this->writer->write($doc, $lines, $taxes));

		self::assertSame('AE', $x->evaluate('string(//eb:Tax/eb:TaxItem/eb:TaxPercent/@TaxCategoryCode)'));
		self::assertSame('Übergang der Steuerschuld (eingefroren)', $x->evaluate('string(//eb:Tax/eb:TaxItem/eb:Comment)'));
		self::assertSame('Übergang der Steuerschuld (eingefroren)', $x->evaluate('string(//eb:ListLineItem/eb:TaxItem/eb:Comment)'));
	}

	public function testCreditNoteIsCreditMemoWithPositiveAmountsAndReference(): void {
		[$invoice] = self::document([['Beratung', '10', 'HUR', '95', '0', 'S', '20', 'standard']]);
		$invoice->setId(7);
		$invoice->setIssueDate('2026-11-15');
		[$credit, $lines, $taxes] = self::document([['Beratung (Korrektur)', '2', 'HUR', '95', '0', 'S', '20', 'standard']], type: 'credit_note');
		$credit->setNumber('RK-2026-0001');
		$credit->setReferencedDocumentId(7);

		$x = self::xpath($this->writer->write($credit, $lines, $taxes, $invoice));

		self::assertSame('CreditMemo', $x->evaluate('string(/eb:Invoice/@DocumentType)'));
		self::assertSame('Rechnungskorrektur', $x->evaluate('string(/eb:Invoice/@DocumentTitle)'));
		self::assertSame('RE-2026-0001', $x->evaluate('string(//eb:RelatedDocument/eb:InvoiceNumber)'));
		self::assertSame('2026-11-15', $x->evaluate('string(//eb:RelatedDocument/eb:InvoiceDate)'));
		self::assertSame('Invoice', $x->evaluate('string(//eb:RelatedDocument/eb:DocumentType)'));
		self::assertSame('Korrektur der Rechnung RE-2026-0001 vom 15.11.2026', $x->evaluate('string(//eb:RelatedDocument/eb:Comment)'));
		self::assertSame(0.0, $x->evaluate('count(//eb:CancelledOriginalDocument)'));
		// Positive amounts: for CreditMemo a positive PayableAmount means a credit
		self::assertSame('228.00', $x->evaluate('string(//eb:PayableAmount)'));
		self::assertSame('190.00', $x->evaluate('string(//eb:ListLineItem/eb:LineItemAmount)'));
		// The biller's bank account is not a payment instruction for a credit
		self::assertSame(0.0, $x->evaluate('count(//eb:PaymentMethod)'));
	}

	public function testCreditNoteWithoutReferencedInvoiceIsRejected(): void {
		[$credit, $lines, $taxes] = self::document([['X', '1', 'C62', '10', '0', 'S', '20', 'standard']], type: 'credit_note');
		$credit->setReferencedDocumentId(7);
		$this->expectExceptionObject(new EInvoiceException('reference', 'A credit note must be exported together with the invoice it corrects.'));
		$this->writer->write($credit, $lines, $taxes);
	}

	public function testDraftIsRejected(): void {
		[$doc, $lines, $taxes] = self::document([['X', '1', 'C62', '10', '0', 'S', '20', 'standard']]);
		$doc->setStatus('draft');
		$doc->setNumber(null);
		$this->expectException(EInvoiceException::class);
		$this->writer->write($doc, $lines, $taxes);
	}

	public function testUnitPriceWithSixDecimalsUsesBaseQuantity(): void {
		// 1500 x 0.012345 = 18.5175 -> 18.52
		[$doc, $lines, $taxes] = self::document([['SMS', '1500', 'C62', '0.012345', '0', 'S', '20', 'standard']]);

		$x = self::xpath($this->writer->write($doc, $lines, $taxes));

		self::assertSame('1.2345', $x->evaluate('string(//eb:ListLineItem/eb:UnitPrice)'));
		self::assertSame('100', $x->evaluate('string(//eb:ListLineItem/eb:UnitPrice/@BaseQuantity)'));
		self::assertSame('1500.00', $x->evaluate('string(//eb:ListLineItem/eb:Quantity)'));
		self::assertSame('18.52', $x->evaluate('string(//eb:ListLineItem/eb:LineItemAmount)'));
	}

	public function testQuantityWithMoreThanFourDecimalsIsRejected(): void {
		[$doc, $lines, $taxes] = self::document([['Strom', '1.23456', 'KWH', '0.30', '0', 'S', '20', 'standard']]);
		$this->expectException(EInvoiceException::class);
		$this->expectExceptionMessage('at most 4 decimals');
		$this->writer->write($doc, $lines, $taxes);
	}

	public function testLineDiscountBecomesReduction(): void {
		// 3 x 33.33 = 99.99, 10 % discount -> 89.991 -> 89.99
		[$doc, $lines, $taxes] = self::document([['Lizenz', '3', 'C62', '33.33', '10', 'S', '20', 'standard']]);

		$x = self::xpath($this->writer->write($doc, $lines, $taxes));

		$r = '//eb:ListLineItem/eb:ReductionAndSurchargeListLineItemDetails/eb:ReductionListLineItem';
		self::assertSame('99.99', $x->evaluate("string($r/eb:BaseAmount)"));
		self::assertSame('10.00', $x->evaluate("string($r/eb:Percentage)"));
		self::assertSame('10.00', $x->evaluate("string($r/eb:Amount)"));
		self::assertSame('89.99', $x->evaluate('string(//eb:ListLineItem/eb:LineItemAmount)'));
	}

	public function testInconsistentTotalsAreRejected(): void {
		[$doc, $lines, $taxes] = self::document([['X', '1', 'C62', '10', '0', 'S', '20', 'standard']]);
		$doc->setGrossTotal($doc->getGrossTotal() + 1);
		$this->expectExceptionObject(new EInvoiceException('totals', 'The totals of the document do not match its lines and VAT breakdown.'));
		$this->writer->write($doc, $lines, $taxes);
	}

	public function testMissingRecipientAddressIsRejected(): void {
		[$doc, $lines, $taxes] = self::document([['X', '1', 'C62', '10', '0', 'S', '20', 'standard']]);
		$customer = json_decode((string)$doc->getCustomerSnapshot(), true);
		$customer['city'] = null;
		$doc->setCustomerSnapshot(CanonicalJson::encode($customer));
		$this->expectException(EInvoiceException::class);
		$this->expectExceptionMessage('address of the customer');
		$this->writer->write($doc, $lines, $taxes);
	}

	public function testSpecialCharactersAreEscaped(): void {
		[$doc, $lines, $taxes] = self::document([['Planung & <Umsetzung> "Phase 1"', '1', 'C62', '10', '0', 'S', '20', 'standard']]);
		$x = self::xpath($this->writer->write($doc, $lines, $taxes));
		self::assertSame('Planung & <Umsetzung> "Phase 1"', $x->evaluate('string(//eb:ListLineItem/eb:Description)'));
	}

	public function testCashDiscountDownPaymentAndItsDeductionAreSchemaValid(): void {
		[$doc, $lines, $taxes] = self::document([['Montage', '1', 'C62', '1000', '0', 'S', '20', 'standard'], ['Abzüglich Anzahlung', '1', 'C62', '-300', '0', 'S', '20', 'standard']]);
		$doc->setDueDate('2026-12-23');
		$doc->setDiscountPercentE6(3_000_000);
		$doc->setDiscountDays(7);
		$x = self::xpath($this->writer->write($doc, $lines, $taxes));
		self::assertSame('840.00', $x->evaluate('string(//eb:PayableAmount)'));
		self::assertSame(['2026-12-16', '3.00', '25.20'], array_map(static fn (string $e): string => $x->evaluate("string(//eb:PaymentConditions/eb:Discount/eb:$e)"), ['PaymentDate', 'Percentage', 'Amount']));

		[$doc, $lines, $taxes] = self::document([['Anzahlung 30 %', '1', 'C62', '300', '0', 'S', '20', 'standard']]);
		$doc->setPrepayment(true);
		$x = self::xpath($this->writer->write($doc, $lines, $taxes));
		self::assertSame('InvoiceForAdvancePayment', $x->evaluate('string(/eb:Invoice/@DocumentType)'));
	}

	public function testValidateRejectsInvalidXml(): void {
		$this->expectException(EInvoiceException::class);
		$this->expectExceptionMessage('not valid');
		EbInterfaceWriter::validate('<Invoice xmlns="' . EbInterfaceWriter::XML_NAMESPACE . '"/>');
	}

	public function testValidationWorksWhenExternalEntitiesAreBlocked(): void {
		// Nextcloud blocks all external entities (XXE protection) at runtime
		[$doc, $lines, $taxes] = self::document([['X', '1', 'C62', '10', '0', 'S', '20', 'standard']]);
		$previous = libxml_get_external_entity_loader();
		libxml_set_external_entity_loader(static fn () => null);
		try {
			self::assertStringContainsString('<PayableAmount>12.00</PayableAmount>', $this->writer->write($doc, $lines, $taxes));
		} finally {
			libxml_set_external_entity_loader($previous);
		}
	}

	public function testFileName(): void {
		self::assertSame('RE-2026_0001.ebinterface.xml', EbInterfaceExporter::fileName('RE-2026/0001'));
	}

	/**
	 * Builds a consistent finalized document like DocumentFinalizer would.
	 * Each row: name, quantity, unit, unit price, discount %, VAT category, rate, rate key.
	 *
	 * @param list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string, 7: ?string}> $rows
	 * @return array{0: Document, 1: list<DocumentLine>, 2: list<DocumentTax>}
	 */
	private static function document(array $rows, string $type = 'invoice', bool $smallBusiness = false, ?string $companyVatId = 'ATU12345678', ?string $supplierNumber = null): array {
		$doc = new Document();
		$doc->setId(1);
		$doc->setCompanyId(1);
		$doc->setType($type);
		$doc->setStatus('final');
		$doc->setNumber('RE-2026-0001');
		$doc->setIssueDate('2026-12-09');
		$doc->setCurrency('EUR');
		$doc->setCountryCode('AT');
		$doc->setLanguage('de');
		$doc->setSmallBusiness($smallBusiness);
		$doc->setCompanySnapshot(CanonicalJson::encode([
			'name' => 'Muster IT e.U.', 'legal_form' => 'e.U.', 'country_code' => 'AT',
			'street' => 'Hauptplatz 1', 'postal_code' => '8010', 'city' => 'Graz',
			'email' => 'office@example.at', 'phone' => null, 'website' => null,
			'vat_id' => $companyVatId, 'tax_number' => '68 123/4567',
			'register_number' => '123456a', 'register_court' => 'Landesgericht für ZRS Graz',
			'small_business' => $smallBusiness,
			'iban' => 'AT61 1904 3002 3457 3201', 'bic' => 'BKAUATWW', 'bank_name' => 'Musterbank',
		]));
		$doc->setCustomerSnapshot(CanonicalJson::encode([
			'id' => 3, 'customer_number' => 'K-0001', 'kind' => 'b2b',
			'name' => 'Kunde GmbH', 'contact_name' => 'Erika Muster',
			'street' => 'Ringstraße 5', 'postal_code' => '1010', 'city' => 'Wien',
			'country_code' => 'AT', 'email' => null, 'vat_id' => 'ATU87654321', 'buyer_reference' => null,
		] + ($supplierNumber === null ? [] : ['supplier_number' => $supplierNumber])));

		$vat = new VatBreakdown('EUR');
		$lines = [];
		foreach ($rows as $i => [$name, $quantity, $unit, $price, $discount, $category, $rate, $rateKey]) {
			$net = LineAmount::net($quantity, $price, $discount, 'EUR');
			$line = new DocumentLine();
			$line->setCompanyId(1);
			$line->setDocumentId(1);
			$line->setPosition($i + 1);
			$line->setName($name);
			$line->setQuantityE6(ScaledDecimal::toInt($quantity));
			$line->setUnitCode($unit);
			$line->setUnitPriceE6(ScaledDecimal::toInt($price));
			$line->setDiscountPercentE6(ScaledDecimal::toInt($discount));
			$line->setVatCategory($category);
			$line->setVatRateE6(ScaledDecimal::toInt($rate));
			$line->setVatRateKey($rateKey);
			$line->setNetAmount($net->getMinor());
			$lines[] = $line;
			$vat->addLine($category, $rate, $net);
		}
		$taxes = [];
		foreach ($vat->getGroups() as $group) {
			$tax = new DocumentTax();
			$tax->setVatCategory($group['category']);
			$tax->setVatRateE6(ScaledDecimal::toInt($group['rate']));
			$tax->setBaseAmount($group['base']->getMinor());
			$tax->setTaxAmount($group['tax']->getMinor());
			$taxes[] = $tax;
		}
		$doc->setNetTotal($vat->getNetTotal()->getMinor());
		$doc->setTaxTotal($vat->getTaxTotal()->getMinor());
		$doc->setGrossTotal($vat->getGrossTotal()->getMinor());
		return [$doc, $lines, $taxes];
	}

	private static function xpath(string $xml): DOMXPath {
		$dom = new DOMDocument();
		$dom->loadXML($xml);
		$x = new DOMXPath($dom);
		$x->registerNamespace('eb', EbInterfaceWriter::XML_NAMESPACE);
		return $x;
	}

	/** @return list<string> */
	private static function values(DOMXPath $x, string $query): array {
		$values = [];
		foreach ($x->query($query) as $node) {
			$values[] = $node->nodeValue;
		}
		return $values;
	}
}
