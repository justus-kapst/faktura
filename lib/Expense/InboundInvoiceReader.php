<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Expense;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdDocumentPdfReader;
use Throwable;

/**
 * Reads the structured data of an incoming e-invoice so the expense editor
 * can prefill a draft:
 *
 * - CII XML (ZUGFeRD / Factur-X / XRechnung CII), also embedded in a PDF/A-3
 * - UBL 2.1 Invoice / CreditNote XML (XRechnung UBL, Peppol BIS)
 *
 * Amounts come from the VAT breakdown (BG-23), not from the line items: the
 * breakdown already contains document level allowances and charges and is
 * what the input tax deduction is based on. Nothing here is booked; the
 * user checks the suggestion before saving.
 */
class InboundInvoiceReader {
	public const MAX_BYTES = 20 * 1024 * 1024;

	private const CII = 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100';
	private const RAM = 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100';
	private const UDT = 'urn:un:unece:uncefact:data:standard:UnqualifiedDataType:100';
	private const UBL_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
	private const UBL_CREDIT_NOTE = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';
	private const CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
	private const CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

	/** UNTDID 4461 payment means → Payment::METHODS */
	private const PAYMENT_MEANS = [
		'10' => 'cash', '20' => 'transfer', '30' => 'transfer', '31' => 'transfer', '42' => 'transfer',
		'48' => 'card', '54' => 'card', '55' => 'card', '58' => 'transfer', '59' => 'direct_debit', '49' => 'direct_debit',
	];

	/** UNTDID 1001 codes for credit notes (EN 16931 allows these in BT-3) */
	private const CREDIT_NOTE_TYPES = ['381', '396', '532'];

	/**
	 * VAT categories where the invoice shows no VAT that can be deducted as
	 * input tax. AE (reverse charge) and K/G additionally may make the buyer
	 * liable for the VAT, which the expense module does not book.
	 */
	private const BUYER_LIABLE = ['AE', 'K'];

	/**
	 * @return array{format: string, invoiceNumber: ?string, issueDate: ?string, dueDate: ?string,
	 *     supplierName: ?string, supplierVatId: ?string, supplierCountry: ?string, currency: ?string,
	 *     creditNote: bool, paymentMethod: ?string, total: ?string,
	 *     lines: list<array{amount: string, vatRate: string, category: string, description: string}>,
	 *     warnings: list<string>}|null
	 *     null when the content is not a recognised e-invoice
	 */
	public function read(string $content): ?array {
		if ($content === '' || strlen($content) > self::MAX_BYTES) {
			return null;
		}
		$format = null;
		if (str_starts_with($content, '%PDF')) {
			$content = $this->xmlFromPdf($content);
			if ($content === null) {
				return null;
			}
			$format = 'pdf';
		}
		$doc = $this->load($content);
		if ($doc === null) {
			return null;
		}
		$root = $doc->documentElement;
		$ns = $root?->namespaceURI;
		if ($ns === self::CII && $root?->localName === 'CrossIndustryInvoice') {
			return $this->readCii($doc, $format === 'pdf' ? 'zugferd' : 'cii');
		}
		if (($ns === self::UBL_INVOICE && $root?->localName === 'Invoice') || ($ns === self::UBL_CREDIT_NOTE && $root?->localName === 'CreditNote')) {
			return $this->readUbl($doc, $ns === self::UBL_CREDIT_NOTE);
		}
		return null;
	}

	private function xmlFromPdf(string $content): ?string {
		try {
			$xml = ZugferdDocumentPdfReader::getXmlFromContent($content);
		} catch (Throwable) {
			// No embedded invoice, or a PDF the parser cannot read
			return null;
		}
		return $xml !== '' ? $xml : null;
	}

	private function load(string $xml): ?DOMDocument {
		$xml = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
		if (!str_starts_with($xml, '<')) {
			return null;
		}
		// No DTDs at all: e-invoices never need one, and refusing them rules
		// out entity expansion attacks regardless of the libxml version
		if (preg_match('/<!DOCTYPE/i', $xml) === 1) {
			return null;
		}
		$doc = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		try {
			$ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
		return $ok ? $doc : null;
	}

	/** @return array<string, mixed> */
	private function readCii(DOMDocument $doc, string $format): array {
		$x = new DOMXPath($doc);
		$x->registerNamespace('rsm', self::CII);
		$x->registerNamespace('ram', self::RAM);
		$x->registerNamespace('udt', self::UDT);

		$seller = '//ram:ApplicableHeaderTradeAgreement/ram:SellerTradeParty';
		$settlement = '//ram:ApplicableHeaderTradeSettlement';
		$currency = $this->text($x, "$settlement/ram:InvoiceCurrencyCode");
		$type = $this->text($x, '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:TypeCode');

		$breakdown = [];
		foreach ($this->nodes($x, "$settlement/ram:ApplicableTradeTax") as $tax) {
			$breakdown[] = [
				'basis' => $this->text($x, 'ram:BasisAmount', $tax),
				'tax' => $this->text($x, 'ram:CalculatedAmount', $tax),
				'category' => $this->text($x, 'ram:CategoryCode', $tax),
				'rate' => $this->text($x, 'ram:RateApplicablePercent', $tax),
			];
		}
		$names = [];
		foreach ($this->nodes($x, '//ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedTradeProduct/ram:Name') as $n) {
			$names[] = trim($n->textContent);
		}
		$sum = "$settlement/ram:SpecifiedTradeSettlementHeaderMonetarySummation";

		return $this->result(
			format: $format,
			number: $this->text($x, '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:ID'),
			issueDate: self::date102($this->text($x, '/rsm:CrossIndustryInvoice/rsm:ExchangedDocument/ram:IssueDateTime/udt:DateTimeString')),
			dueDate: self::date102($this->text($x, "$settlement/ram:SpecifiedTradePaymentTerms/ram:DueDateDateTime/udt:DateTimeString")),
			supplierName: $this->text($x, "$seller/ram:Name"),
			vatId: $this->text($x, "$seller/ram:SpecifiedTaxRegistration/ram:ID[@schemeID='VA']"),
			country: $this->text($x, "$seller/ram:PostalTradeAddress/ram:CountryID"),
			currency: $currency,
			creditNote: in_array($type, self::CREDIT_NOTE_TYPES, true),
			paymentMeans: $this->text($x, "$settlement/ram:SpecifiedTradeSettlementPaymentMeans/ram:TypeCode"),
			total: $this->text($x, "$sum/ram:GrandTotalAmount"),
			breakdown: $breakdown,
			names: $names,
		);
	}

	/** @return array<string, mixed> */
	private function readUbl(DOMDocument $doc, bool $creditNoteRoot): array {
		$x = new DOMXPath($doc);
		$x->registerNamespace('cac', self::CAC);
		$x->registerNamespace('cbc', self::CBC);
		$root = '/*[1]';
		$party = "$root/cac:AccountingSupplierParty/cac:Party";

		$breakdown = [];
		// Only the TaxTotal in document currency carries subtotals (BG-23)
		foreach ($this->nodes($x, "$root/cac:TaxTotal/cac:TaxSubtotal") as $sub) {
			$breakdown[] = [
				'basis' => $this->text($x, 'cbc:TaxableAmount', $sub),
				'tax' => $this->text($x, 'cbc:TaxAmount', $sub),
				'category' => $this->text($x, 'cac:TaxCategory/cbc:ID', $sub),
				'rate' => $this->text($x, 'cac:TaxCategory/cbc:Percent', $sub),
			];
		}
		$names = [];
		foreach ($this->nodes($x, "$root/cac:InvoiceLine/cac:Item/cbc:Name | $root/cac:CreditNoteLine/cac:Item/cbc:Name") as $n) {
			$names[] = trim($n->textContent);
		}
		$type = $this->text($x, "$root/cbc:InvoiceTypeCode") ?? $this->text($x, "$root/cbc:CreditNoteTypeCode");

		return $this->result(
			format: 'ubl',
			number: $this->text($x, "$root/cbc:ID"),
			issueDate: self::isoDate($this->text($x, "$root/cbc:IssueDate")),
			dueDate: self::isoDate($this->text($x, "$root/cbc:DueDate") ?? $this->text($x, "$root/cac:PaymentMeans/cbc:PaymentDueDate")),
			supplierName: $this->text($x, "$party/cac:PartyLegalEntity/cbc:RegistrationName") ?? $this->text($x, "$party/cac:PartyName/cbc:Name"),
			vatId: $this->text($x, "$party/cac:PartyTaxScheme[cac:TaxScheme/cbc:ID='VAT']/cbc:CompanyID"),
			country: $this->text($x, "$party/cac:PostalAddress/cac:Country/cbc:IdentificationCode"),
			currency: $this->text($x, "$root/cbc:DocumentCurrencyCode"),
			creditNote: $creditNoteRoot || in_array($type, self::CREDIT_NOTE_TYPES, true),
			paymentMeans: $this->text($x, "$root/cac:PaymentMeans/cbc:PaymentMeansCode"),
			total: $this->text($x, "$root/cac:LegalMonetaryTotal/cbc:TaxInclusiveAmount"),
			breakdown: $breakdown,
			names: $names,
		);
	}

	/**
	 * @param list<array{basis: ?string, tax: ?string, category: ?string, rate: ?string}> $breakdown
	 * @param list<string> $names
	 * @return array<string, mixed>
	 */
	private function result(string $format, ?string $number, ?string $issueDate, ?string $dueDate, ?string $supplierName,
		?string $vatId, ?string $country, ?string $currency, bool $creditNote, ?string $paymentMeans, ?string $total,
		array $breakdown, array $names): array {
		$warnings = [];
		$sign = $creditNote ? -1 : 1;
		$description = self::describe($names);
		$lines = [];
		$gross = BigDecimal::zero();
		foreach ($breakdown as $b) {
			$basis = self::money($b['basis']);
			if ($basis === null) {
				continue;
			}
			$category = strtoupper((string)$b['category']);
			$rate = self::number($b['rate']) ?? BigDecimal::zero();
			$tax = self::money($b['tax']) ?? BigDecimal::zero();
			if (in_array($category, self::BUYER_LIABLE, true)) {
				$warnings[] = 'reverse_charge';
				$rate = BigDecimal::zero();
				$tax = BigDecimal::zero();
			} elseif ($category === 'G') {
				$rate = BigDecimal::zero();
				$tax = BigDecimal::zero();
			}
			$gross = $gross->plus($basis)->plus($tax);
			if ($sign < 0) {
				$basis = $basis->negated();
			}
			$lines[] = [
				// Net amounts: the editor stores the line with "amounts are net"
				'amount' => (string)$basis->toScale(2, RoundingMode::HALF_UP),
				'vatRate' => self::trimZeros($rate),
				'category' => 'other',
				'description' => $description,
			];
		}
		if ($lines === []) {
			$warnings[] = 'no_breakdown';
		}
		$totalDecimal = self::money($total);
		if ($totalDecimal !== null && $lines !== [] && !$totalDecimal->isEqualTo($gross) && !in_array('reverse_charge', $warnings, true)) {
			$warnings[] = 'total_mismatch';
		}
		if ($currency !== null && strtoupper($currency) !== 'EUR') {
			$warnings[] = 'currency';
		}
		if ($creditNote) {
			$warnings[] = 'credit_note';
		}

		return [
			'format' => $format,
			'invoiceNumber' => self::clip($number, 64),
			'issueDate' => $issueDate,
			'dueDate' => $dueDate,
			'supplierName' => self::clip($supplierName, 255),
			'supplierVatId' => self::clip($vatId !== null ? preg_replace('/\s+/', '', $vatId) : null, 32),
			'supplierCountry' => $country !== null && preg_match('/^[A-Za-z]{2}$/', $country) === 1 ? strtoupper($country) : null,
			'currency' => $currency !== null ? strtoupper(substr($currency, 0, 3)) : null,
			'creditNote' => $creditNote,
			'paymentMethod' => self::PAYMENT_MEANS[(string)$paymentMeans] ?? null,
			'total' => $totalDecimal !== null ? (string)($sign < 0 ? $totalDecimal->negated() : $totalDecimal)->toScale(2, RoundingMode::HALF_UP) : null,
			'lines' => $lines,
			'warnings' => array_values(array_unique($warnings)),
		];
	}

	/** @param list<string> $names */
	private static function describe(array $names): string {
		$names = array_values(array_unique(array_filter($names, fn (string $n) => $n !== '')));
		if ($names === []) {
			return '';
		}
		$text = implode(', ', array_slice($names, 0, 3));
		if (count($names) > 3) {
			$text .= ' …';
		}
		return (string)self::clip($text, 255);
	}

	private function text(DOMXPath $x, string $query, ?DOMElement $context = null): ?string {
		$list = $x->query($query, $context);
		if ($list === false || $list->length === 0) {
			return null;
		}
		$value = trim((string)$list->item(0)?->textContent);
		return $value !== '' ? $value : null;
	}

	/** @return list<DOMElement> */
	private function nodes(DOMXPath $x, string $query): array {
		$out = [];
		$list = $x->query($query);
		if ($list !== false) {
			foreach ($list as $node) {
				if ($node instanceof DOMElement) {
					$out[] = $node;
				}
			}
		}
		return $out;
	}

	private static function number(?string $value): ?BigDecimal {
		if ($value === null || preg_match('/^-?\d{1,15}(\.\d{1,6})?$/', $value) !== 1) {
			return null;
		}
		return BigDecimal::of($value);
	}

	private static function money(?string $value): ?BigDecimal {
		return self::number($value)?->toScale(2, RoundingMode::HALF_UP);
	}

	private static function trimZeros(BigDecimal $value): string {
		$s = (string)$value;
		return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
	}

	/** UNTDID 2379 format 102 (CCYYMMDD) as used by CII */
	private static function date102(?string $value): ?string {
		if ($value === null || preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			return null;
		}
		return self::isoDate("$m[1]-$m[2]-$m[3]");
	}

	private static function isoDate(?string $value): ?string {
		if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || !LocalDate::isPossibleYear($value)) {
			return null;
		}
		return $value;
	}

	private static function clip(?string $value, int $length): ?string {
		return $value !== null ? mb_substr($value, 0, $length) : null;
	}
}
