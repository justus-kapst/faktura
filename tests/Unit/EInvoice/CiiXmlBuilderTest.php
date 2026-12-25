<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\EInvoice;

use OCA\Faktura\EInvoice\CiiXmlBuilder;
use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdXsdValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

final class CiiXmlBuilderTest extends TestCase {
	private CiiXmlBuilder $builder;

	protected function setUp(): void {
		$this->builder = new CiiXmlBuilder();
	}

	public static function documents(): iterable {
		yield 'invoice zugferd' => [InvoiceFixtures::invoice(), CiiXmlBuilder::PROFILE_ZUGFERD];
		yield 'credit note zugferd' => [InvoiceFixtures::invoice('credit_note'), CiiXmlBuilder::PROFILE_ZUGFERD];
		yield 'small business zugferd' => [InvoiceFixtures::smallBusiness(), CiiXmlBuilder::PROFILE_ZUGFERD];
		yield 'reverse charge zugferd' => [InvoiceFixtures::crossBorder('AE'), CiiXmlBuilder::PROFILE_ZUGFERD];
		yield 'intra-community zugferd' => [InvoiceFixtures::crossBorder('K'), CiiXmlBuilder::PROFILE_ZUGFERD];
		yield 'export zugferd' => [InvoiceFixtures::crossBorder('G'), CiiXmlBuilder::PROFILE_ZUGFERD];
		yield 'direct debit zugferd' => [self::directDebit(), CiiXmlBuilder::PROFILE_ZUGFERD];
		yield 'direct debit xrechnung' => [self::directDebit(['buyerReference' => '04011000-12345-67']), CiiXmlBuilder::PROFILE_XRECHNUNG];
		foreach (['skonto', 'prepayment'] as $terms) {
			yield "$terms zugferd" => [InvoiceFixtures::terms($terms), CiiXmlBuilder::PROFILE_ZUGFERD];
			yield "$terms xrechnung" => [InvoiceFixtures::terms($terms, ['buyerReference' => '04011000-12345-67']), CiiXmlBuilder::PROFILE_XRECHNUNG];
		}
		yield 'many decimals zugferd' => [InvoiceFixtures::manyDecimals(), CiiXmlBuilder::PROFILE_ZUGFERD];
		yield 'many decimals xrechnung' => [InvoiceFixtures::manyDecimals(['buyerReference' => '04011000-12345-67']), CiiXmlBuilder::PROFILE_XRECHNUNG];
		yield 'invoice xrechnung' => [InvoiceFixtures::invoice('invoice', ['buyerReference' => '04011000-12345-67']), CiiXmlBuilder::PROFILE_XRECHNUNG];
	}

	#[DataProvider('documents')]
	public function testOutputIsSchemaValid(InvoiceData $data, string $profile): void {
		$doc = $this->builder->build($data, $profile);
		$validator = (new ZugferdXsdValidator($doc))->validate();
		$this->assertSame([], $validator->validationErrors());
		$this->writeSample($data, $profile, $doc->getContent());
	}

	public function testInvoiceContent(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::invoice()));

		$this->assertSame('RE-2026-0001', $this->value($xml, '//rsm:ExchangedDocument/ram:ID'));
		$this->assertSame('380', $this->value($xml, '//rsm:ExchangedDocument/ram:TypeCode'));
		$this->assertSame('20261209', $this->value($xml, '//rsm:ExchangedDocument/ram:IssueDateTime/udt:DateTimeString'));
		$this->assertSame('ATU12345678', $this->value($xml, '//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID'));
		$this->assertSame('AT611904300234573201', $this->value($xml, '//ram:PayeePartyCreditorFinancialAccount/ram:IBANID'));
		$this->assertSame('1650.00', $this->value($xml, '//ram:TaxBasisTotalAmount'));
		$this->assertSame('330.00', $this->value($xml, '//ram:TaxTotalAmount'));
		$this->assertSame('1980.00', $this->value($xml, '//ram:GrandTotalAmount'));
		$this->assertSame('20261223', $this->value($xml, '//ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString'));
		// Billing period instead of a single delivery date
		$this->assertSame('20261101', $this->value($xml, '//ram:BillingSpecifiedPeriod/ram:StartDateTime/udt:DateTimeString'));
	}

	private static function directDebit(array $overrides = []): InvoiceData {
		return InvoiceFixtures::invoice('invoice', $overrides + ['buyer' => InvoiceFixtures::buyer(['sepa_direct_debit' => ['mandate_reference' => 'K-1001-1', 'debtor_iban' => 'DE89370400440532013000', 'debtor_name' => 'Kunde GmbH', 'scheme' => 'CORE', 'creditor_id' => 'DE98ZZZ09999999999', 'collection_date' => '2026-12-23']])]);
	}

	public function testDirectDebitPaymentMeans(): void {
		$xml = $this->parse($this->builder->toXml(self::directDebit()));

		$this->assertSame('59', $this->value($xml, '//ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode'));
		$this->assertSame('DE89370400440532013000', $this->value($xml, '//ram:PayerPartyDebtorFinancialAccount/ram:IBANID'));
		$this->assertSame('DE98ZZZ09999999999', $this->value($xml, '//ram:ApplicableHeaderTradeSettlement/ram:CreditorReferenceID'));
		$this->assertSame('K-1001-1', $this->value($xml, '//ram:SpecifiedTradePaymentTerms/ram:DirectDebitMandateID'));
		$this->assertSame('', $this->value($xml, '//ram:PayeePartyCreditorFinancialAccount/ram:IBANID'));
	}

	public function testDiscountedLineHasGrossAndNetPrice(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::invoice()));
		$line = '//ram:IncludedSupplyChainTradeLineItem[ram:AssociatedDocumentLineDocument/ram:LineID="2"]';
		$this->assertSame('100.00', $this->value($xml, $line . '//ram:GrossPriceProductTradePrice/ram:ChargeAmount'));
		$this->assertSame('90.00', $this->value($xml, $line . '//ram:NetPriceProductTradePrice/ram:ChargeAmount'));
		$this->assertSame('450.00', $this->value($xml, $line . '//ram:LineTotalAmount'));
	}

	public function testQuantitiesAndPricesKeepAllDecimals(): void {
		$data = InvoiceFixtures::manyDecimals();
		$xml = $this->parse($this->builder->toXml($data));
		foreach ($data->lines as $line) {
			$path = '//ram:IncludedSupplyChainTradeLineItem[' . $line->position . ']';
			$quantity = $this->value($xml, $path . '//ram:BilledQuantity');
			$net = $this->value($xml, $path . '//ram:NetPriceProductTradePrice/ram:ChargeAmount');
			$this->assertTrue(BigDecimal::of($line->quantity)->isEqualTo($quantity), $quantity);
			$this->assertTrue(BigDecimal::of($line->netUnitPrice())->isEqualTo($net), $net);
			// What the recipient calculates is the amount of the line
			$this->assertSame($line->netAmount->toDecimalString(), (string)BigDecimal::of($quantity)->multipliedBy($net)->toScale(2, RoundingMode::HALF_UP));
		}
		$price = '//ram:IncludedSupplyChainTradeLineItem[4]//ram:GrossPriceProductTradePrice';
		$this->assertSame('0.0550000', $this->value($xml, $price . '/ram:ChargeAmount'));
		$this->assertSame('0.0013750', $this->value($xml, $price . '/ram:AppliedTradeAllowanceCharge/ram:ActualAmount'));
		$this->assertSame('1342.87', $this->value($xml, '//ram:TaxBasisTotalAmount'));
	}

	public function testNegativePriceBecomesNegativeQuantity(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::withDiscountLine()));
		$line = '//ram:IncludedSupplyChainTradeLineItem[2]';
		$this->assertSame('25.00', $this->value($xml, $line . '//ram:NetPriceProductTradePrice/ram:ChargeAmount'));
		$this->assertSame(-2.0, (float)$this->value($xml, $line . '//ram:BilledQuantity'));
		$this->assertSame('-50.00', $this->value($xml, $line . '//ram:LineTotalAmount'));
	}

	public function testCreditNoteReferencesInvoiceWithPositiveAmounts(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::invoice('credit_note')));
		$this->assertSame('381', $this->value($xml, '//rsm:ExchangedDocument/ram:TypeCode'));
		$this->assertSame('RE-2026-0001', $this->value($xml, '//ram:InvoiceReferencedDocument/ram:IssuerAssignedID'));
		$this->assertSame('1980.00', $this->value($xml, '//ram:GrandTotalAmount'));
		$this->assertSame('', $this->value($xml, '//ram:SpecifiedTradePaymentTerms/ram:Description'));
	}

	public function testSmallBusinessUsesExemptCategoryWithReason(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::smallBusiness()));
		$this->assertSame('E', $this->value($xml, '//ram:ApplicableTradeTax/ram:CategoryCode'));
		$this->assertStringContainsString('Kleinunternehmerregelung', $this->value($xml, '//ram:ApplicableTradeTax/ram:ExemptionReason'));
		$this->assertSame('FC', (string)$xml->xpath('//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID/@schemeID')[0]);
		// BR-CO-26: without VAT ID the tax number serves as seller identifier
		$this->assertSame('12 345/6789', $this->value($xml, '//ram:SellerTradeParty/ram:ID'));
		$this->assertSame('20261205', $this->value($xml, '//ram:ActualDeliverySupplyChainEvent/ram:OccurrenceDateTime/udt:DateTimeString'));
	}

	public static function crossBorderCodes(): iterable {
		yield 'reverse charge' => ['AE', 'VATEX-EU-AE'];
		yield 'intra-community' => ['K', 'VATEX-EU-IC'];
		yield 'export' => ['G', 'VATEX-EU-G'];
	}

	#[DataProvider('crossBorderCodes')]
	public function testCrossBorderCategoriesCarryReasonAndVatexCode(string $category, string $code): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::crossBorder($category)));
		$this->assertSame($category, $this->value($xml, '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax/ram:CategoryCode'));
		$this->assertSame($code, $this->value($xml, '//ram:ApplicableTradeTax/ram:ExemptionReasonCode'));
		$this->assertNotSame('', $this->value($xml, '//ram:ApplicableTradeTax/ram:ExemptionReason'));
		$this->assertSame(0.0, (float)$this->value($xml, '//ram:TaxTotalAmount'));
	}

	public function testIntraCommunitySupplyHasDeliverToCountry(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::crossBorder('K')));
		$this->assertSame('DE', $this->value($xml, '//ram:ShipToTradeParty/ram:PostalTradeAddress/ram:CountryID'));
	}

	public function testReverseChargeRequiresBothVatIds(): void {
		$data = InvoiceFixtures::crossBorder('AE', ['buyer' => InvoiceFixtures::buyer(['vat_id' => null])]);
		try {
			$this->builder->build($data);
			$this->fail('expected exception');
		} catch (EInvoiceException $e) {
			$this->assertSame('missing_data', $e->reason);
			$this->assertContains('buyer.vat_id', $e->fields);
		}
		$data = InvoiceFixtures::crossBorder('K', ['seller' => InvoiceFixtures::seller(['vat_id' => null, 'tax_number' => '12 345/6789'])]);
		try {
			$this->builder->build($data);
			$this->fail('expected exception');
		} catch (EInvoiceException $e) {
			$this->assertContains('seller.vat_id', $e->fields);
		}
	}

	public function testXrechnungRequiresLeitwegId(): void {
		$this->expectException(EInvoiceException::class);
		$this->expectExceptionMessage('BT-10');
		$this->builder->build(InvoiceFixtures::invoice(), CiiXmlBuilder::PROFILE_XRECHNUNG);
	}

	public function testMissingSellerTaxIdIsRejected(): void {
		try {
			$this->builder->build(InvoiceFixtures::invoice('invoice', ['seller' => InvoiceFixtures::seller(['vat_id' => null])]));
			$this->fail('expected exception');
		} catch (EInvoiceException $e) {
			$this->assertSame('missing_data', $e->reason);
			$this->assertStringContainsString('VAT ID or tax number', $e->getMessage());
		}
	}

	public function testXrechnungGuideline(): void {
		$xml = $this->parse($this->builder->toXml(InvoiceFixtures::invoice('invoice', ['buyerReference' => '04011000-12345-67']), CiiXmlBuilder::PROFILE_XRECHNUNG));
		$this->assertStringContainsString('xrechnung_3', $this->value($xml, '//ram:GuidelineSpecifiedDocumentContextParameter/ram:ID'));
		$this->assertSame('04011000-12345-67', $this->value($xml, '//ram:BuyerReference'));
	}

	private function parse(string $xml): SimpleXMLElement {
		$doc = new SimpleXMLElement($xml);
		$doc->registerXPathNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
		$doc->registerXPathNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
		$doc->registerXPathNamespace('udt', 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100');
		return $doc;
	}

	private function value(SimpleXMLElement $xml, string $path): string {
		$nodes = $xml->xpath($path);
		return $nodes === [] || $nodes === false ? '' : trim((string)$nodes[0]);
	}

	/** Keeps the last generated XML in build/ for manual validation (Mustang/KoSIT). */
	private function writeSample(InvoiceData $data, string $profile, string $xml): void {
		$dir = dirname(__DIR__, 3) . '/build/samples';
		if (!is_dir($dir)) {
			@mkdir($dir, 0777, true);
		}
		$variant = $data->lines[0]->quantity === '0.125' ? 'decimals' : ($data->cashDiscount !== null ? 'skonto' : ($data->prepayment ? 'prepayment' : null));
		@file_put_contents(sprintf('%s/%s-%s-%s.xml', $dir, $profile, $data->type, $variant ?? ($data->smallBusiness ? 'ku' : strtolower($data->taxes[0]['category'] === 'S' ? 'std' : $data->taxes[0]['category']))), $xml);
	}
}
