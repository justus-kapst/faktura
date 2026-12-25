<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\EInvoice\InvoiceLine;
use OCA\Faktura\EInvoice\PeppolId;
use OCA\Faktura\EInvoice\UblXmlBuilder;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Money\LineAmount;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * Content checks. The full Schematron validation (EN 16931, Peppol BIS,
 * XRechnung) runs in CI with the KoSIT validator on the samples written here.
 */
final class UblXmlBuilderTest extends TestCase {
	private UblXmlBuilder $builder;

	protected function setUp(): void {
		$this->builder = new UblXmlBuilder();
	}

	public static function documents(): iterable {
		$leitweg = ['buyerReference' => '04011000-12345-67'];
		foreach ([UblXmlBuilder::PROFILE_PEPPOL => [], UblXmlBuilder::PROFILE_XRECHNUNG => $leitweg] as $profile => $extra) {
			yield "invoice $profile" => [InvoiceFixtures::invoice('invoice', $extra), $profile, 'std'];
			yield "credit note $profile" => [InvoiceFixtures::invoice('credit_note', $extra), $profile, 'std'];
			yield "direct debit $profile" => [self::directDebit($extra), $profile, 'sepa'];
			yield "cash discount $profile" => [InvoiceFixtures::terms('skonto', $extra), $profile, 'skonto'];
			yield "down payment $profile" => [InvoiceFixtures::terms('prepayment', $extra), $profile, 'prepayment'];
			yield "many decimals $profile" => [InvoiceFixtures::manyDecimals($extra), $profile, 'decimals'];
			yield "deducted down payment $profile" => [InvoiceFixtures::withDiscountLine(overrides: $extra), $profile, 'negative-line'];
			foreach (['AE', 'K', 'G'] as $category) {
				// Swiss buyers have no EU VAT ID to derive an endpoint from
				$buyer = $category === 'G' ? ['buyer' => InvoiceFixtures::buyer(['vat_id' => null, 'country_code' => 'CH', 'postal_code' => '8001', 'city' => 'Zürich', 'peppol_id' => '0183:CHE123456789'])] : [];
				yield "$category $profile" => [InvoiceFixtures::crossBorder($category, $extra + $buyer), $profile, strtolower($category)];
			}
		}
		yield 'small business peppol' => [self::smallBusinessWithPeppolIds(), UblXmlBuilder::PROFILE_PEPPOL, 'ku'];
	}

	#[DataProvider('documents')]
	public function testDocumentsAreWellFormedUbl(InvoiceData $data, string $profile, string $variant): void {
		$xml = $this->builder->toXml($data, $profile);
		$doc = $this->parse($xml);
		$this->assertSame($data->type === 'credit_note' ? 'CreditNote' : 'Invoice', $doc->getName());
		$this->assertSame($data->number, $this->value($doc, '/*/cbc:ID'));
		$this->writeSample($profile, $data->type, $variant, $xml);
	}

	public function testInvoiceContent(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::invoice()));

		$this->assertSame('urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0', $this->value($xml, '/*/cbc:CustomizationID'));
		$this->assertSame('380', $this->value($xml, '/*/cbc:InvoiceTypeCode'));
		$this->assertSame('2026-12-23', $this->value($xml, '/*/cbc:DueDate'));
		// Endpoints derived from the VAT IDs (AT 9915, DE 9930)
		$this->assertSame('9915:ATU12345678', $this->endpoint($xml, 'AccountingSupplierParty'));
		$this->assertSame('9930:DE123456789', $this->endpoint($xml, 'AccountingCustomerParty'));
		$this->assertSame('AT611904300234573201', $this->value($xml, '//cac:PayeeFinancialAccount/cbc:ID'));
		$this->assertSame('1650.00', $this->value($xml, '//cac:LegalMonetaryTotal/cbc:TaxExclusiveAmount'));
		$this->assertSame('1980.00', $this->value($xml, '//cac:LegalMonetaryTotal/cbc:PayableAmount'));
		$this->assertSame('330.00', $this->value($xml, '/*/cac:TaxTotal/cbc:TaxAmount'));
		$this->assertSame('2026-11-01', $this->value($xml, '/*/cac:InvoicePeriod/cbc:StartDate'));
		$this->assertSame('8', $this->value($xml, '//cac:InvoiceLine[1]/cbc:InvoicedQuantity'));
		$this->assertSame('HUR', (string)$xml->xpath('//cac:InvoiceLine[1]/cbc:InvoicedQuantity')[0]['unitCode']);
	}

	public function testDownPaymentInvoiceIsAPrepaymentInvoiceExceptInXrechnung(): void {
		$data = InvoiceFixtures::terms('prepayment', ['buyerReference' => '04011000-12345-67']);
		$this->assertSame('386', $this->value($this->parse($this->builder->toXml($data)), '/*/cbc:InvoiceTypeCode'));
		$this->assertSame('380', $this->value($this->parse($this->builder->toXml($data, UblXmlBuilder::PROFILE_XRECHNUNG)), '/*/cbc:InvoiceTypeCode'));
	}

	public function testStoredPeppolIdWinsOverVatId(): void {
		$data = InvoiceFixtures::invoice('invoice', ['buyer' => InvoiceFixtures::buyer(['peppol_id' => '0088:4035811991021'])]);
		$xml = $this->parse($this->builder->toXml($data));
		$this->assertSame('0088:4035811991021', $this->endpoint($xml, 'AccountingCustomerParty'));
	}

	public function testDiscountedLineHasNetPriceAndPriceAllowance(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::invoice()));
		$this->assertSame('90', $this->value($xml, '//cac:InvoiceLine[2]/cac:Price/cbc:PriceAmount'));
		$this->assertSame('10', $this->value($xml, '//cac:InvoiceLine[2]/cac:Price/cac:AllowanceCharge/cbc:Amount'));
		$this->assertSame('100', $this->value($xml, '//cac:InvoiceLine[2]/cac:Price/cac:AllowanceCharge/cbc:BaseAmount'));
	}

	public function testDiscountedPriceIsExactForLargeQuantities(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::manyDecimals()));
		$this->assertSame('0.0121875', $this->value($xml, '//cac:InvoiceLine[6]/cac:Price/cbc:PriceAmount'));
	}

	/** With 8 places the price would be 0.01026500, and 1,000 times that 10.27 */
	public function testDiscountedPriceTimesQuantityIsTheAmountOfTheLine(): void {
		$line = new InvoiceLine(1, 'Etiketten', null, '1000', 'C62', '0.011698', '12.25', 'S', '20', LineAmount::net('1000', '0.011698', '12.25'));
		$this->assertSame('0.010264995', $line->netUnitPrice());
		$this->assertSame('10.26', $line->netAmount->toDecimalString());
		$this->assertSame('10.26', (string)BigDecimal::of($line->quantity)->multipliedBy($line->netUnitPrice())->toScale(2, RoundingMode::HALF_UP));
	}

	public function testNegativePriceBecomesNegativeQuantity(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::withDiscountLine()));
		$line = '//cac:InvoiceLine[2]';
		$this->assertSame(25.0, (float)$this->value($xml, $line . '/cac:Price/cbc:PriceAmount'));
		$this->assertSame(-2.0, (float)$this->value($xml, $line . '/cbc:InvoicedQuantity'));
		$this->assertSame('-50.00', $this->value($xml, $line . '/cbc:LineExtensionAmount'));
	}

	public function testCreditNoteReferencesInvoice(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::invoice('credit_note')));
		$this->assertSame('CreditNote', $xml->getName());
		$this->assertSame('381', $this->value($xml, '/*/cbc:CreditNoteTypeCode'));
		$this->assertSame('RE-2026-0001', $this->value($xml, '//cac:BillingReference/cac:InvoiceDocumentReference/cbc:ID'));
		$this->assertSame('8', $this->value($xml, '//cac:CreditNoteLine[1]/cbc:CreditedQuantity'));
		$this->assertSame('1980.00', $this->value($xml, '//cac:LegalMonetaryTotal/cbc:PayableAmount'));
	}

	public function testDirectDebit(): void {
		$xml = $this->parse($this->builder->toXml(self::directDebit()));
		$this->assertSame('59', $this->value($xml, '//cac:PaymentMeans/cbc:PaymentMeansCode'));
		$this->assertSame('K-1001-1', $this->value($xml, '//cac:PaymentMandate/cbc:ID'));
		$this->assertSame('DE89370400440532013000', $this->value($xml, '//cac:PaymentMandate/cac:PayerFinancialAccount/cbc:ID'));
		$this->assertSame('DE98ZZZ09999999999', $this->value($xml, '//cac:AccountingSupplierParty//cac:PartyIdentification/cbc:ID[@schemeID="SEPA"]'));
	}

	public function testCrossBorderCategoryCarriesReasonAndCode(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::crossBorder('K')));
		$this->assertSame('VATEX-EU-IC', $this->value($xml, '//cac:TaxSubtotal/cac:TaxCategory/cbc:TaxExemptionReasonCode'));
		$this->assertSame('DE', $this->value($xml, '//cac:Delivery/cac:DeliveryLocation/cac:Address/cac:Country/cbc:IdentificationCode'));
	}

	public function testSmallBusinessUsesTaxNumberAndExemption(): void {
		$xml = $this->parse($this->builder->toXml(self::smallBusinessWithPeppolIds()));
		$this->assertSame('12 345/6789', $this->value($xml, '//cac:AccountingSupplierParty//cac:PartyTaxScheme[cac:TaxScheme/cbc:ID="TAX"]/cbc:CompanyID'));
		$this->assertSame('E', $this->value($xml, '//cac:TaxSubtotal/cac:TaxCategory/cbc:ID'));
		$this->assertStringContainsString('Kleinunternehmer', $this->value($xml, '//cac:TaxSubtotal/cac:TaxCategory/cbc:TaxExemptionReason'));
	}

	public function testPeppolNeedsAnEndpointForBothParties(): void {
		try {
			$this->builder->toXml(InvoiceFixtures::smallBusiness());
			$this->fail('Expected an exception');
		} catch (EInvoiceException $e) {
			$this->assertSame(['seller.peppol_id', 'buyer.peppol_id'], $e->fields);
		}
	}

	public function testXrechnungFallsBackToEmailEndpoint(): void {
		$data = InvoiceFixtures::invoice('invoice', ['buyerReference' => '04011000-12345-67', 'buyer' => InvoiceFixtures::buyer(['vat_id' => null])]);
		$xml = $this->parse($this->builder->toXml($data, UblXmlBuilder::PROFILE_XRECHNUNG));
		$this->assertSame('EM:buchhaltung@kunde.example', $this->endpoint($xml, 'AccountingCustomerParty'));
		$this->assertSame('urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0', $this->value($xml, '/*/cbc:CustomizationID'));
	}

	public function testXrechnungRequiresLeitwegId(): void {
		$this->expectException(EInvoiceException::class);
		$this->builder->toXml(InvoiceFixtures::invoice(), UblXmlBuilder::PROFILE_XRECHNUNG);
	}

	public function testPeppolIdParsing(): void {
		$this->assertSame('9915:ATU12345678', (string)PeppolId::parse(' 9915:ATU12345678 '));
		$this->assertNull(PeppolId::parse('ATU12345678'));
		$this->assertNull(PeppolId::parse('99:x'));
		$this->assertSame('9930:DE123456789', (string)PeppolId::fromVatId('de 123456789'));
		$this->assertNull(PeppolId::fromVatId('CHE-123.456.789'));
	}

	private static function directDebit(array $overrides = []): InvoiceData {
		return InvoiceFixtures::invoice('invoice', $overrides + ['buyer' => InvoiceFixtures::buyer(['sepa_direct_debit' => ['mandate_reference' => 'K-1001-1', 'debtor_iban' => 'DE89370400440532013000', 'debtor_name' => 'Kunde GmbH', 'scheme' => 'CORE', 'creditor_id' => 'DE98ZZZ09999999999', 'collection_date' => '2026-12-23']])]);
	}

	private static function smallBusinessWithPeppolIds(): InvoiceData {
		$d = InvoiceFixtures::smallBusiness();
		$args = get_object_vars($d);
		$args['seller'] += ['peppol_id' => '9915:ATU99999996'];
		$args['buyer'] += ['peppol_id' => '9915:ATU88888884'];
		return new InvoiceData(...$args);
	}

	private function parse(string $xml): SimpleXMLElement {
		$doc = new SimpleXMLElement($xml);
		$doc->registerXPathNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
		$doc->registerXPathNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
		return $doc;
	}

	private function value(SimpleXMLElement $xml, string $path): string {
		$nodes = $xml->xpath($path);
		return $nodes === [] || $nodes === false ? '' : trim((string)$nodes[0]);
	}

	private function endpoint(SimpleXMLElement $xml, string $party): string {
		$node = $xml->xpath("//cac:$party/cac:Party/cbc:EndpointID")[0];
		return $node['schemeID'] . ':' . trim((string)$node);
	}

	/**
	 * Keeps the generated XML in build/ for the KoSIT validator: XRechnung
	 * next to the CII samples, Peppol BIS in build/samples/peppol/.
	 */
	private function writeSample(string $profile, string $type, string $variant, string $xml): void {
		$dir = dirname(__DIR__, 3) . '/build/samples' . ($profile === UblXmlBuilder::PROFILE_PEPPOL ? '/peppol' : '');
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}
		@file_put_contents(sprintf('%s/ubl-%s-%s-%s.xml', $dir, $profile, $type, $variant), $xml);
	}
}
