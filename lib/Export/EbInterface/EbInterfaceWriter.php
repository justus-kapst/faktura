<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Export\EbInterface;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentTax;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Payment\CashDiscount;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Maps a finalized invoice or credit note to ebInterface 6.1 XML, the
 * Austrian e-invoice standard (AUSTRIAPRO / WKO), accepted e.g. by
 * e-rechnung.gv.at for invoices to the federal government.
 *
 * Only frozen data is used: company and customer come from the snapshots
 * taken at finalization, never from the current master data.
 *
 * Mapping decisions (see docs/ebinterface.md for details and open questions):
 * - credit_note -> DocumentType "CreditMemo" with positive amounts. ebInterface
 *   6.1 section 6.1: a CreditMemo with positive PayableAmount is a credit
 *   (matches our decision to store corrections with positive amounts).
 *   The corrected invoice is referenced with RelatedDocument.
 * - Small business (AT § 6 Abs. 1 Z 27 UStG): TaxCategoryCode "E", 0 %,
 *   the country's small business note as TaxItem comment (documented example).
 * - Reduced rates use TaxCategoryCode "AA" as recommended by ebInterface,
 *   although EN 16931 (and our database) uses "S" for every positive rate.
 * - Quantity and UnitPrice allow only 4 decimals. Unit prices with 5-6
 *   decimals are expressed exactly via UnitPrice/@BaseQuantity (price per
 *   10 or 100 units); quantities with more than 4 decimals are rejected.
 * - Line discounts become a ReductionListLineItem so that
 *   Quantity * UnitPrice / BaseQuantity - Reduction = LineItemAmount.
 *
 * The result is validated against the official XSD before it is returned.
 */
class EbInterfaceWriter {
	public const XML_NAMESPACE = 'http://www.ebinterface.at/schema/6p1/';
	public const VERSION = '6.1';
	public const SCHEMA_FILE = __DIR__ . '/../../../resources/ebinterface/6p1/Invoice.xsd';
	public const GENERATING_SYSTEM = 'Faktura for Nextcloud';

	/** ebInterface: "ATU00000000" if the party has no VAT id (or none is required). */
	public const NO_VAT_ID = 'ATU00000000';

	private DOMDocument $dom;

	/** @var array<string, ?string> frozen exemption note per VAT category */
	private array $exemptionReasons = [];

	/** Order reference of the recipient (InvoiceRecipient/OrderReference/OrderID) */
	private ?string $orderId = null;

	public function __construct(
		private CountryRegistry $countries,
	) {
	}

	/**
	 * @param list<DocumentLine> $lines
	 * @param list<DocumentTax> $taxes
	 * @param ?Document $referenced the corrected invoice (required for credit notes)
	 * @throws EInvoiceException
	 */
	public function write(Document $document, array $lines, array $taxes, ?Document $referenced = null): string {
		$this->assertExportable($document, $lines, $taxes, $referenced);
		$company = self::snapshot($document->getCompanySnapshot(), 'company');
		$customer = self::snapshot($document->getCustomerSnapshot(), 'customer');
		$currency = $document->getCurrency();
		$language = self::language($document);
		$isCreditNote = $document->getType() === 'credit_note';
		$this->orderId = self::str($document->getBuyerReference()) ?? self::str($customer['buyer_reference'] ?? null);
		foreach ($lines as $line) {
			if ($this->orderId === null && self::str($line->getOrderPosition()) !== null) {
				throw new EInvoiceException('order_position', sprintf('Line %d: an order position needs the order reference of the document.', $line->getPosition()));
			}
		}
		$this->exemptionReasons = [];
		foreach ($taxes as $tax) {
			$this->exemptionReasons[$tax->getVatCategory()] ??= $tax->getExemptionReason();
		}

		$this->dom = new DOMDocument('1.0', 'UTF-8');
		$this->dom->formatOutput = true;
		$root = $this->dom->createElementNS(self::XML_NAMESPACE, 'Invoice');
		$this->dom->appendChild($root);
		$root->setAttribute('GeneratingSystem', self::GENERATING_SYSTEM);
		$root->setAttribute('DocumentType', $isCreditNote ? 'CreditMemo' : ($document->getPrepayment() ? 'InvoiceForAdvancePayment' : 'Invoice'));
		$root->setAttribute('InvoiceCurrency', $currency);
		$title = $this->documentTitle($document, $language);
		if ($title !== null) {
			$root->setAttribute('DocumentTitle', $title);
		}
		$root->setAttribute('Language', $language);

		$this->el($root, 'InvoiceNumber', (string)$document->getNumber());
		$this->el($root, 'InvoiceDate', (string)$document->getIssueDate());

		if ($isCreditNote && $referenced !== null) {
			$related = $this->el($root, 'RelatedDocument');
			$this->el($related, 'InvoiceNumber', (string)$referenced->getNumber());
			$this->el($related, 'InvoiceDate', (string)$referenced->getIssueDate());
			$this->el($related, 'DocumentType', 'Invoice');
			$this->el($related, 'Comment', self::correctionComment($referenced, $language));
		}

		$this->delivery($root, $document);
		$this->biller($root, $company, $customer);
		$this->recipient($root, $customer, $document);
		$this->details($root, $document, $lines);
		$this->tax($root, $document, $taxes);

		$gross = Money::ofMinor($document->getGrossTotal(), $currency)->toDecimalString();
		$this->el($root, 'TotalGrossAmount', $gross);
		$this->el($root, 'PayableAmount', $gross);

		if (!$isCreditNote) {
			// For a credit note the biller pays, so the biller's account would be misleading.
			$this->payment($root, $document, $company, json_decode((string)$document->getCustomerSnapshot(), true) ?: []);
		}

		$xml = (string)$this->dom->saveXML();
		self::validate($xml);
		return $xml;
	}

	/**
	 * Validates XML against the bundled ebInterface 6.1 XSD.
	 *
	 * @throws EInvoiceException listing all schema errors
	 */
	public static function validate(string $xml): void {
		$dom = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		libxml_clear_errors();
		try {
			// The schema is passed as a string: Nextcloud installs an external
			// entity loader that refuses all files (XXE protection), so
			// schemaValidate(<path>) fails inside a running server. The
			// ebInterface 6.1 XSD has no imports, nothing else is loaded.
			$ok = $dom->loadXML($xml, LIBXML_NONET) && $dom->schemaValidateSource(self::schemaSource(), LIBXML_NONET);
			if (!$ok) {
				$messages = array_map(
					static fn (\LibXMLError $e): string => sprintf('line %d: %s', $e->line, trim($e->message)),
					libxml_get_errors(),
				);
				throw new EInvoiceException('schema', 'The generated ebInterface XML is not valid: ' . implode('; ', $messages));
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	private static function schemaSource(): string {
		static $source = null;
		if ($source === null) {
			$content = file_get_contents(self::SCHEMA_FILE);
			if ($content === false) {
				throw new EInvoiceException('schema', 'The ebInterface schema file is missing.');
			}
			$source = $content;
		}
		return $source;
	}

	/**
	 * @param list<DocumentLine> $lines
	 * @param list<DocumentTax> $taxes
	 */
	private function assertExportable(Document $document, array $lines, array $taxes, ?Document $referenced): void {
		if (!in_array($document->getType(), ['invoice', 'credit_note'], true)) {
			throw new EInvoiceException('type', 'Only invoices and credit notes can be exported to ebInterface.');
		}
		if ($document->getStatus() === 'draft' || $document->getNumber() === null || $document->getIssueDate() === null) {
			throw new EInvoiceException('status', 'Only finalized documents can be exported to ebInterface.');
		}
		if ($lines === []) {
			throw new EInvoiceException('lines', 'The document has no line items.');
		}
		if ($document->getType() === 'credit_note') {
			if ($referenced === null || $referenced->getId() !== $document->getReferencedDocumentId()) {
				throw new EInvoiceException('reference', 'A credit note must be exported together with the invoice it corrects.');
			}
			if ($referenced->getNumber() === null || $referenced->getIssueDate() === null) {
				throw new EInvoiceException('reference', 'The corrected invoice is not finalized.');
			}
		}

		// The XML must say exactly what the finalized document says. A mismatch
		// means inconsistent data; never "fix" amounts silently in an export.
		$lineSum = array_sum(array_map(static fn (DocumentLine $l): int => $l->getNetAmount(), $lines));
		$baseSum = array_sum(array_map(static fn (DocumentTax $t): int => $t->getBaseAmount(), $taxes));
		$taxSum = array_sum(array_map(static fn (DocumentTax $t): int => $t->getTaxAmount(), $taxes));
		if ($lineSum !== $document->getNetTotal()
			|| $baseSum !== $document->getNetTotal()
			|| $taxSum !== $document->getTaxTotal()
			|| $document->getNetTotal() + $document->getTaxTotal() !== $document->getGrossTotal()) {
			throw new EInvoiceException('totals', 'The totals of the document do not match its lines and VAT breakdown.');
		}
		if ($document->getGrossTotal() < 0) {
			throw new EInvoiceException('totals', 'Negative totals cannot be exported.');
		}
	}

	private function delivery(DOMElement $root, Document $document): void {
		$from = self::date($document->getServiceDateFrom());
		$to = self::date($document->getServiceDateTo());
		if ($from === null && $to === null) {
			// Optional in the schema. Whether "date of supply = invoice date"
			// may be implied is a legal question (§ 11 UStG), see docs.
			return;
		}
		$delivery = $this->el($root, 'Delivery');
		if ($from !== null && $to !== null && $from !== $to) {
			$period = $this->el($delivery, 'Period');
			$this->el($period, 'FromDate', $from);
			$this->el($period, 'ToDate', $to);
		} else {
			$this->el($delivery, 'Date', $from ?? $to);
		}
	}

	/**
	 * @param array<string, mixed> $company
	 * @param array<string, mixed> $customer
	 */
	private function biller(DOMElement $root, array $company, array $customer): void {
		$biller = $this->el($root, 'Biller');
		$this->el($biller, 'VATIdentificationNumber', self::vatId($company['vat_id'] ?? null));
		// Codes from the ebInterface appendix "FurtherIdentification"
		foreach (['FN' => 'register_number', 'HG' => 'register_court', 'FASTNR' => 'tax_number'] as $type => $key) {
			$value = self::str($company[$key] ?? null);
			if ($value !== null) {
				$this->el($biller, 'FurtherIdentification', $value, ['IdentificationType' => $type]);
			}
		}
		$this->address($biller, $company, 'company');
		// The supplier number the recipient assigned to us; the federal
		// administration (e-rechnung.gv.at) requires it on every invoice
		$supplier = self::str($customer['supplier_number'] ?? null);
		if ($supplier !== null) {
			$this->el($biller, 'InvoiceRecipientsBillerID', $supplier);
		}
	}

	/** @param array<string, mixed> $customer */
	private function recipient(DOMElement $root, array $customer, Document $document): void {
		$recipient = $this->el($root, 'InvoiceRecipient');
		$this->el($recipient, 'VATIdentificationNumber', self::vatId($customer['vat_id'] ?? null));
		// Public sector (e-rechnung.gv.at): the "Auftragsreferenz" goes into
		// InvoiceRecipient/OrderReference/OrderID.
		if ($this->orderId !== null) {
			$order = $this->el($recipient, 'OrderReference');
			$this->el($order, 'OrderID', $this->orderId);
		}
		$this->address($recipient, $customer, 'customer');
		$contact = self::str($customer['contact_name'] ?? null);
		if ($contact !== null) {
			$this->el($this->el($recipient, 'Contact'), 'Name', $contact);
		}
		$number = self::str($customer['customer_number'] ?? null);
		if ($number !== null) {
			$this->el($recipient, 'BillersInvoiceRecipientID', $number);
		}
	}

	/** @param array<string, mixed> $party */
	private function address(DOMElement $parent, array $party, string $field): void {
		$name = self::str($party['name'] ?? null);
		$zip = self::str($party['postal_code'] ?? null);
		$town = self::str($party['city'] ?? null);
		$country = self::str($party['country_code'] ?? null);
		if ($name === null || $zip === null || $town === null || $country === null) {
			throw new EInvoiceException($field, $field === 'company'
				? 'The address of the company needs name, postal code, city and country.'
				: 'The address of the customer needs name, postal code, city and country.');
		}
		$address = $this->el($parent, 'Address');
		$this->el($address, 'Name', $name);
		$street = self::str($party['street'] ?? null);
		if ($street !== null) {
			$this->el($address, 'Street', $street);
		}
		$this->el($address, 'Town', $town);
		$this->el($address, 'ZIP', $zip);
		$this->el($address, 'Country', self::countryName($country), ['CountryCode' => strtoupper($country)]);
		foreach (['phone' => 'Phone', 'email' => 'Email'] as $key => $element) {
			$value = self::str($party[$key] ?? null);
			if ($value !== null) {
				$this->el($address, $element, $value);
			}
		}
	}

	/** @param list<DocumentLine> $lines */
	private function details(DOMElement $root, Document $document, array $lines): void {
		$details = $this->el($root, 'Details');
		$intro = self::str($document->getIntroText());
		if ($intro !== null) {
			$this->el($details, 'HeaderDescription', $intro);
		}
		$list = $this->el($details, 'ItemList');
		$currency = $document->getCurrency();
		foreach ($lines as $line) {
			$this->lineItem($list, $document, $line, $currency);
		}
		$outro = self::str($document->getOutroText());
		if ($outro !== null) {
			$this->el($details, 'FooterDescription', $outro);
		}
	}

	private function lineItem(DOMElement $list, Document $document, DocumentLine $line, string $currency): void {
		$item = $this->el($list, 'ListLineItem');
		if ($line->getPosition() > 0) {
			$this->el($item, 'PositionNumber', (string)$line->getPosition());
		}
		$this->el($item, 'Description', $line->getName());
		$description = self::str($line->getDescription());
		if ($description !== null) {
			$this->el($item, 'Description', $description);
		}

		$quantity = BigDecimal::ofUnscaledValue($line->getQuantityE6(), ScaledDecimal::SCALE)->strippedOfTrailingZeros();
		if ($quantity->getScale() > 4) {
			throw new EInvoiceException('quantity', sprintf('Line %d: ebInterface allows at most 4 decimals for quantities.', $line->getPosition()));
		}
		$this->el($item, 'Quantity', self::decimal($quantity, 2), ['Unit' => $line->getUnitCode()]);

		// Express prices with 5-6 decimals exactly as price per 10 / 100 units.
		$price = BigDecimal::ofUnscaledValue($line->getUnitPriceE6(), ScaledDecimal::SCALE)->strippedOfTrailingZeros();
		$baseQuantity = 1;
		while ($price->getScale() > 4) {
			$price = $price->multipliedBy(10)->strippedOfTrailingZeros();
			$baseQuantity *= 10;
		}
		$this->el($item, 'UnitPrice', self::decimal($price, 2), $baseQuantity > 1 ? ['BaseQuantity' => (string)$baseQuantity] : []);

		$net = Money::ofMinor($line->getNetAmount(), $currency);
		if ($line->getDiscountPercentE6() !== 0) {
			// LineItemAmount = Quantity * UnitPrice / BaseQuantity - Reduction
			$base = Money::of($quantity->multipliedBy($price)->dividedBy($baseQuantity, 10, RoundingMode::UNNECESSARY), $currency);
			$reduction = $this->el($this->el($item, 'ReductionAndSurchargeListLineItemDetails'), 'ReductionListLineItem');
			$this->el($reduction, 'BaseAmount', $base->toDecimalString());
			$percent = BigDecimal::ofUnscaledValue($line->getDiscountPercentE6(), ScaledDecimal::SCALE)->strippedOfTrailingZeros();
			if ($percent->getScale() <= 2) {
				// Percentage is Decimal2Type; with more decimals only the amount is given
				$this->el($reduction, 'Percentage', self::decimal($percent, 2));
			}
			$this->el($reduction, 'Amount', $base->minus($net)->toDecimalString());
		}

		// Position of the recipient's order (OrderPositionNumber); the
		// OrderID repeats the document's order reference as the schema
		// requires it in InvoiceRecipientsOrderReference
		$orderPosition = self::str($line->getOrderPosition());
		if ($orderPosition !== null) {
			$reference = $this->el($item, 'InvoiceRecipientsOrderReference');
			$this->el($reference, 'OrderID', (string)$this->orderId);
			$this->el($reference, 'OrderPositionNumber', $orderPosition);
		}

		$taxItem = $this->el($item, 'TaxItem');
		$this->el($taxItem, 'TaxableAmount', $net->toDecimalString());
		$rate = self::rate($line->getVatRateE6());
		$this->el($taxItem, 'TaxPercent', $rate, [
			'TaxCategoryCode' => $this->taxCategory($document, $line->getVatCategory(), $line->getVatRateE6(), $line->getVatRateKey()),
		]);
		$comment = $this->taxComment($document, $line->getVatCategory(), null);
		if ($comment !== null) {
			$this->el($taxItem, 'Comment', $comment);
		}
		$this->el($item, 'LineItemAmount', $net->toDecimalString());
	}

	/** @param list<DocumentTax> $taxes */
	private function tax(DOMElement $root, Document $document, array $taxes): void {
		$tax = $this->el($root, 'Tax');
		$currency = $document->getCurrency();
		foreach ($taxes as $row) {
			$item = $this->el($tax, 'TaxItem');
			$this->el($item, 'TaxableAmount', Money::ofMinor($row->getBaseAmount(), $currency)->toDecimalString());
			$this->el($item, 'TaxPercent', self::rate($row->getVatRateE6()), [
				'TaxCategoryCode' => $this->taxCategory($document, $row->getVatCategory(), $row->getVatRateE6(), null),
			]);
			$this->el($item, 'TaxAmount', Money::ofMinor($row->getTaxAmount(), $currency)->toDecimalString());
			$comment = $this->taxComment($document, $row->getVatCategory(), $row->getExemptionReason());
			if ($comment !== null) {
				$this->el($item, 'Comment', $comment);
			}
		}
	}

	/**
	 * @param array<string, mixed> $company
	 * @param array<string, mixed> $customer
	 */
	private function payment(DOMElement $root, Document $document, array $company, array $customer): void {
		$iban = self::str($company['iban'] ?? null);
		$debit = $document->getType() === 'invoice' && is_array($customer['sepa_direct_debit'] ?? null) ? $customer['sepa_direct_debit'] : null;
		if ($debit !== null) {
			$method = $this->el($root, 'PaymentMethod');
			$dd = $this->el($method, 'SEPADirectDebit');
			$this->el($dd, 'Type', ($debit['scheme'] ?? 'CORE') === 'B2B' ? 'B2B' : 'B2C');
			$this->el($dd, 'IBAN', str_replace(' ', '', (string)$debit['debtor_iban']));
			$owner = self::str($debit['debtor_name'] ?? null);
			if ($owner !== null) {
				$this->el($dd, 'BankAccountOwner', mb_substr($owner, 0, 70));
			}
			$this->el($dd, 'CreditorID', (string)$debit['creditor_id']);
			$this->el($dd, 'MandateReference', (string)$debit['mandate_reference']);
			if (is_string($debit['collection_date'] ?? null)) {
				$this->el($dd, 'DebitCollectionDate', $debit['collection_date']);
			}
		} elseif ($iban !== null) {
			$method = $this->el($root, 'PaymentMethod');
			$transfer = $this->el($method, 'UniversalBankTransaction');
			$account = $this->el($transfer, 'BeneficiaryAccount');
			$bankName = self::str($company['bank_name'] ?? null);
			if ($bankName !== null) {
				$this->el($account, 'BankName', mb_substr($bankName, 0, 255));
			}
			$bic = self::str($company['bic'] ?? null);
			if ($bic !== null && preg_match('/^[0-9A-Za-z]{8}([0-9A-Za-z]{3})?$/', $bic)) {
				$this->el($account, 'BIC', $bic);
			}
			$this->el($account, 'IBAN', str_replace(' ', '', $iban));
			$this->el($account, 'BankAccountOwner', mb_substr((string)self::str($company['name'] ?? null), 0, 70));
			$number = (string)$document->getNumber();
			if (strlen($number) <= 35) {
				$this->el($transfer, 'PaymentReference', $number);
			}
		}
		$due = self::date($document->getDueDate());
		if ($due !== null) {
			$conditions = $this->el($root, 'PaymentConditions');
			$this->el($conditions, 'DueDate', $due);
			$until = CashDiscount::until($document);
			if ($until !== null) {
				$discount = $this->el($conditions, 'Discount');
				$this->el($discount, 'PaymentDate', $until);
				$this->el($discount, 'Percentage', number_format((int)$document->getDiscountPercentE6() / 1_000_000, 2, '.', ''));
				$this->el($discount, 'Amount', Money::ofMinor(CashDiscount::amount($document), $document->getCurrency())->toDecimalString());
			}
		}
	}

	/**
	 * Maps the EN 16931 category to the code recommended by ebInterface.
	 * EN 16931 uses "S" for every positive rate; ebInterface recommends "AA"
	 * for reduced rates. Which rates are reduced is decided by the country
	 * module of the document (rate key "standard" = S, anything else = AA).
	 */
	private function taxCategory(Document $document, string $category, int $rateE6, ?string $rateKey): string {
		if ($category !== 'S') {
			return $category;
		}
		if ($rateKey === null && $this->countries->has($document->getCountryCode())) {
			$date = new DateTimeImmutable(self::supplyDate($document));
			foreach ($this->countries->get($document->getCountryCode())->getVatRates($date) as $vatRate) {
				if ($vatRate->category === 'S' && ScaledDecimal::toInt($vatRate->rate) === $rateE6) {
					$rateKey = $vatRate->key;
					break;
				}
			}
		}
		return ($rateKey === null || $rateKey === 'standard') ? 'S' : 'AA';
	}

	/**
	 * The exemption note frozen at finalization (small business, reverse
	 * charge, ...). Documents finalized before notes were frozen fall back to
	 * the country module's current wording.
	 */
	private function taxComment(Document $document, string $category, ?string $exemptionReason): ?string {
		$reason = self::str($exemptionReason) ?? self::str($this->exemptionReasons[$category] ?? null);
		if ($reason !== null || $category === 'S' || !$this->countries->has($document->getCountryCode())) {
			return $reason;
		}
		return $this->countries->get($document->getCountryCode())->getExemptionNote($category, self::language($document));
	}

	private function documentTitle(Document $document, string $language): ?string {
		$title = self::str($document->getTitle());
		if ($title !== null || $document->getType() !== 'credit_note') {
			return $title;
		}
		// Never "Gutschrift": in VAT law that means self-billing
		return $language === 'de' ? 'Rechnungskorrektur' : 'Invoice correction';
	}

	private static function correctionComment(Document $invoice, string $language): string {
		$date = new DateTimeImmutable((string)$invoice->getIssueDate());
		return $language === 'de'
			? sprintf('Korrektur der Rechnung %s vom %s', $invoice->getNumber(), $date->format('d.m.Y'))
			: sprintf('Correction of invoice %s dated %s', $invoice->getNumber(), $date->format('Y-m-d'));
	}

	/** @param array<string, string> $attributes */
	private function el(DOMElement $parent, string $name, ?string $text = null, array $attributes = []): DOMElement {
		$element = $this->dom->createElementNS(self::XML_NAMESPACE, $name);
		if ($text !== null) {
			$element->appendChild($this->dom->createTextNode($text));
		}
		foreach ($attributes as $key => $value) {
			$element->setAttribute($key, $value);
		}
		$parent->appendChild($element);
		return $element;
	}

	/** @return array<string, mixed> */
	private static function snapshot(?string $json, string $field): array {
		$data = $json === null ? null : json_decode($json, true);
		if (!is_array($data)) {
			throw new EInvoiceException($field, $field === 'company'
				? 'The document contains no company data.'
				: 'The document contains no customer data.');
		}
		return $data;
	}

	private static function language(Document $document): string {
		$language = strtolower(substr($document->getLanguage(), 0, 2));
		return preg_match('/^[a-z]{2}$/', $language) ? $language : 'de';
	}

	private static function vatId(mixed $vatId): string {
		$value = self::str($vatId);
		return $value === null ? self::NO_VAT_ID : str_replace(' ', '', $value);
	}

	private static function rate(int $rateE6): string {
		$rate = BigDecimal::ofUnscaledValue($rateE6, ScaledDecimal::SCALE)->strippedOfTrailingZeros();
		if ($rate->getScale() > 2) {
			throw new EInvoiceException('vat', 'ebInterface allows at most 2 decimals for VAT rates.');
		}
		return (string)$rate;
	}

	/** Decimal string with at least $minScale places, e.g. 1 -> "1.00", 0.125 -> "0.125". */
	private static function decimal(BigDecimal $value, int $minScale): string {
		return (string)$value->toScale(max($minScale, $value->getScale()));
	}

	private static function supplyDate(Document $document): string {
		return self::date($document->getServiceDateTo())
			?? self::date($document->getServiceDateFrom())
			?? (string)self::date($document->getIssueDate());
	}

	private static function date(?string $value): ?string {
		return ($value === null || $value === '') ? null : substr($value, 0, 10);
	}

	private static function str(mixed $value): ?string {
		if (!is_string($value)) {
			return null;
		}
		$value = trim($value);
		return $value === '' ? null : $value;
	}

	private static function countryName(string $code): string {
		$code = strtoupper($code);
		if (class_exists(\Locale::class)) {
			$name = \Locale::getDisplayRegion('-' . $code, 'de');
			if ($name !== '' && $name !== $code) {
				return $name;
			}
		}
		return $code;
	}
}
