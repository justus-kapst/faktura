<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use DOMDocument;
use DOMElement;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;

/**
 * Maps InvoiceData to an OASIS UBL 2.1 Invoice or CreditNote (EN 16931).
 *
 * Two flavours:
 * - Peppol BIS Billing 3.0, the format of the Peppol network
 * - XRechnung 3 in UBL syntax, for German public sector buyers that prefer
 *   UBL over CII
 *
 * Both need an electronic address (BT-34, BT-49) for seller and buyer. Peppol
 * requires a Peppol participant ID; it is taken from the stored "peppol_id"
 * or derived from the VAT ID. XRechnung also accepts the e-mail address.
 *
 * Element order follows the UBL 2.1 schema, which is strict about it.
 */
final class UblXmlBuilder {
	public const PROFILE_PEPPOL = 'peppol';
	public const PROFILE_XRECHNUNG = 'xrechnung';

	private const NS_INVOICE = 'urn:oasis:names:specification:ubl:schema:xsd:Invoice-2';
	private const NS_CREDIT_NOTE = 'urn:oasis:names:specification:ubl:schema:xsd:CreditNote-2';
	private const NS_CAC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2';
	private const NS_CBC = 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2';

	private const CUSTOMIZATION = [
		self::PROFILE_PEPPOL => 'urn:cen.eu:en16931:2017#compliant#urn:fdc:peppol.eu:2017:poacc:billing:3.0',
		self::PROFILE_XRECHNUNG => 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0',
	];
	private const PROCESS = 'urn:fdc:peppol.eu:2017:poacc:billing:01:1.0';

	/** CEF VATEX codes (BT-121) for the cross-border categories. */
	private const EXEMPTION_CODES = ['AE' => 'VATEX-EU-AE', 'K' => 'VATEX-EU-IC', 'G' => 'VATEX-EU-G'];

	private DOMDocument $dom;
	private string $currency;

	public function toXml(InvoiceData $d, string $profile = self::PROFILE_PEPPOL): string {
		if (!isset(self::CUSTOMIZATION[$profile])) {
			throw new \InvalidArgumentException('Unknown UBL profile ' . $profile);
		}
		$xrechnung = $profile === self::PROFILE_XRECHNUNG;
		[$sellerEndpoint, $buyerEndpoint] = $this->checkRequirements($d, $xrechnung);
		$creditNote = $d->type === 'credit_note';
		$this->currency = $d->currency;

		$this->dom = new DOMDocument('1.0', 'UTF-8');
		$this->dom->formatOutput = true;
		$root = $this->dom->createElementNS($creditNote ? self::NS_CREDIT_NOTE : self::NS_INVOICE, $creditNote ? 'CreditNote' : 'Invoice');
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cac', self::NS_CAC);
		$root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:cbc', self::NS_CBC);
		$this->dom->appendChild($root);

		$this->cbc($root, 'CustomizationID', self::CUSTOMIZATION[$profile]);
		$this->cbc($root, 'ProfileID', self::PROCESS);
		$this->cbc($root, 'ID', $d->number);
		$this->cbc($root, 'IssueDate', $d->issueDate->format('Y-m-d'));
		if (!$creditNote && $d->dueDate !== null) {
			$this->cbc($root, 'DueDate', $d->dueDate->format('Y-m-d'));
		}
		$this->cbc($root, $creditNote ? 'CreditNoteTypeCode' : 'InvoiceTypeCode', $d->typeCode());

		// Peppol allows a single document note (PEPPOL-EN16931-R002)
		$notes = [];
		foreach ([$d->introText, $d->outroText, $d->smallBusiness ? $d->smallBusinessNote : null] as $text) {
			if (($text = self::str($text)) !== null) {
				$notes[] = $text;
			}
		}
		if ($notes !== []) {
			$this->cbc($root, 'Note', implode("\n\n", $notes));
		}
		$this->cbc($root, 'DocumentCurrencyCode', $d->currency);
		if (($ref = self::buyerReference($d)) !== null) {
			$this->cbc($root, 'BuyerReference', $ref);
		}

		// Delivery date (BT-72) or invoicing period (BG-14)
		$period = $d->serviceDateFrom !== null && $d->serviceDateTo !== null && $d->serviceDateFrom != $d->serviceDateTo;
		if ($period) {
			$p = $this->cac($root, 'InvoicePeriod');
			$this->cbc($p, 'StartDate', $d->serviceDateFrom->format('Y-m-d'));
			$this->cbc($p, 'EndDate', $d->serviceDateTo->format('Y-m-d'));
		}

		// Reference to the corrected invoice (BG-3)
		if ($d->referencedNumber !== null) {
			$ref = $this->cac($this->cac($root, 'BillingReference'), 'InvoiceDocumentReference');
			$this->cbc($ref, 'ID', $d->referencedNumber);
			if ($d->referencedIssueDate !== null) {
				$this->cbc($ref, 'IssueDate', $d->referencedIssueDate->format('Y-m-d'));
			}
		}

		$debit = $d->type === 'invoice' && is_array($d->buyer['sepa_direct_debit'] ?? null) ? $d->buyer['sepa_direct_debit'] : null;
		$this->seller($root, $d->seller, $sellerEndpoint, $debit);
		$this->buyer($root, $d->buyer, $buyerEndpoint);
		$this->delivery($root, $d, $period);
		$this->payment($root, $d, $debit);
		$this->taxTotal($root, $d);

		$totals = $this->cac($root, 'LegalMonetaryTotal');
		$this->amount($totals, 'LineExtensionAmount', $d->netTotal);
		$this->amount($totals, 'TaxExclusiveAmount', $d->netTotal);
		$this->amount($totals, 'TaxInclusiveAmount', $d->grossTotal);
		$this->amount($totals, 'PayableAmount', $d->grossTotal);

		foreach ($d->lines as $line) {
			$this->line($root, $line->withPositivePrice(), $creditNote);
		}

		return (string)$this->dom->saveXML();
	}

	/**
	 * Fails early with a message the user can act on, instead of producing an
	 * XML that a validator rejects later.
	 *
	 * @return array{0: array{string, string}, 1: array{string, string}} endpoints (scheme, id) of seller and buyer
	 */
	private function checkRequirements(InvoiceData $d, bool $xrechnung): array {
		$missing = [];
		if (self::str($d->seller['vat_id'] ?? null) === null && self::str($d->seller['tax_number'] ?? null) === null) {
			$missing['seller.vat_id'] = 'seller VAT ID or tax number';
		}
		foreach (['name', 'street', 'postal_code', 'city', 'country_code'] as $field) {
			if (self::str($d->seller[$field] ?? null) === null) {
				$missing['seller.' . $field] = 'seller ' . $field;
			}
		}
		foreach ($xrechnung ? ['name', 'postal_code', 'city', 'country_code'] : ['name', 'country_code'] as $field) {
			if (self::str($d->buyer[$field] ?? null) === null) {
				$missing['buyer.' . $field] = 'buyer ' . $field;
			}
		}
		$categories = array_map(static fn (array $t): string => $t['category'], $d->taxes);
		if (array_intersect($categories, ['AE', 'K']) !== []) {
			if (self::str($d->seller['vat_id'] ?? null) === null) {
				$missing['seller.vat_id'] = 'seller VAT ID (reverse charge / intra-Community supply)';
			}
			if (self::str($d->buyer['vat_id'] ?? null) === null) {
				$missing['buyer.vat_id'] = 'buyer VAT ID (reverse charge / intra-Community supply)';
			}
		}
		if ($xrechnung) {
			if (self::str($d->buyerReference) === null) {
				$missing['document.buyer_reference'] = 'buyer reference / Leitweg-ID (BT-10)';
			}
			if (self::str($d->seller['email'] ?? null) === null) {
				$missing['seller.email'] = 'seller e-mail (BT-34, BT-43)';
			}
			if (self::str($d->seller['phone'] ?? null) === null) {
				$missing['seller.phone'] = 'seller phone (BT-42)';
			}
			if (self::str($d->buyer['email'] ?? null) === null && PeppolId::parse($d->buyer['peppol_id'] ?? null) === null) {
				$missing['buyer.email'] = 'buyer e-mail or Peppol ID (BT-49)';
			}
		}

		$seller = self::endpoint($d->seller, $xrechnung);
		$buyer = self::endpoint($d->buyer, $xrechnung);
		if ($seller === null && !isset($missing['seller.email'])) {
			$missing['seller.peppol_id'] = 'seller Peppol ID (BT-34)';
		}
		if ($buyer === null && !isset($missing['buyer.email'])) {
			$missing['buyer.peppol_id'] = 'buyer Peppol ID (BT-49)';
		}
		if ($missing !== [] || $seller === null || $buyer === null) {
			throw new EInvoiceException('missing_data', 'Missing data for the e-invoice: ' . implode(', ', $missing), array_keys($missing));
		}
		return [$seller, $buyer];
	}

	/**
	 * Buyer reference (BT-10). Peppol needs it or an order reference
	 * (PEPPOL-EN16931-R003); when the customer gave none, the contact person
	 * or our customer number helps the buyer route the invoice internally.
	 * XRechnung requires the real Leitweg-ID, checked in checkRequirements().
	 */
	private static function buyerReference(InvoiceData $d): ?string {
		return self::str($d->buyerReference)
			?? self::str($d->buyer['contact_name'] ?? null)
			?? self::str($d->buyer['customer_number'] ?? null)
			?? self::str($d->buyer['name'] ?? null);
	}

	/**
	 * Electronic address: stored Peppol ID, else one derived from the VAT ID,
	 * else (XRechnung only) the e-mail address.
	 *
	 * @param array<string, mixed> $party
	 * @return ?array{string, string}
	 */
	private static function endpoint(array $party, bool $allowEmail): ?array {
		$id = PeppolId::parse($party['peppol_id'] ?? null) ?? PeppolId::fromVatId($party['vat_id'] ?? null);
		if ($id !== null) {
			return [$id->scheme, $id->id];
		}
		$email = self::str($party['email'] ?? null);
		return $allowEmail && $email !== null ? ['EM', $email] : null;
	}

	/**
	 * @param array<string, mixed> $s
	 * @param array{string, string} $endpoint
	 * @param ?array<string, mixed> $debit
	 */
	private function seller(DOMElement $root, array $s, array $endpoint, ?array $debit): void {
		$party = $this->cac($this->cac($root, 'AccountingSupplierParty'), 'Party');
		$this->cbc($party, 'EndpointID', $endpoint[1], ['schemeID' => $endpoint[0]]);
		// BR-CO-26: without VAT ID or register number the tax number doubles
		// as seller identifier (BT-29), as in the CII export
		$vat = self::str($s['vat_id'] ?? null);
		$register = self::str($s['register_number'] ?? null);
		$taxNo = self::str($s['tax_number'] ?? null);
		if ($vat === null && $register === null && $taxNo !== null) {
			$this->cbc($this->cac($party, 'PartyIdentification'), 'ID', $taxNo);
		}
		if ($debit !== null) {
			// SEPA creditor identifier (BT-90)
			$this->cbc($this->cac($party, 'PartyIdentification'), 'ID', (string)$debit['creditor_id'], ['schemeID' => 'SEPA']);
		}
		$this->address($party, 'PostalAddress', $s);
		if ($vat !== null) {
			$this->taxScheme($party, self::compact($vat), 'VAT');
		}
		if ($taxNo !== null) {
			// Seller tax registration identifier (BT-32)
			$this->taxScheme($party, $taxNo, 'TAX');
		}
		$legal = $this->cac($party, 'PartyLegalEntity');
		$this->cbc($legal, 'RegistrationName', (string)$s['name']);
		if ($register !== null) {
			$this->cbc($legal, 'CompanyID', $register);
		}
		$email = self::str($s['email'] ?? null);
		$phone = self::str($s['phone'] ?? null);
		if ($email !== null || $phone !== null) {
			$contact = $this->cac($party, 'Contact');
			$this->cbc($contact, 'Name', (string)$s['name']);
			if ($phone !== null) {
				$this->cbc($contact, 'Telephone', $phone);
			}
			if ($email !== null) {
				$this->cbc($contact, 'ElectronicMail', $email);
			}
		}
	}

	/**
	 * @param array<string, mixed> $b
	 * @param array{string, string} $endpoint
	 */
	private function buyer(DOMElement $root, array $b, array $endpoint): void {
		$party = $this->cac($this->cac($root, 'AccountingCustomerParty'), 'Party');
		$this->cbc($party, 'EndpointID', $endpoint[1], ['schemeID' => $endpoint[0]]);
		if (($number = self::str($b['customer_number'] ?? null)) !== null) {
			$this->cbc($this->cac($party, 'PartyIdentification'), 'ID', $number);
		}
		$this->address($party, 'PostalAddress', $b);
		if (($vat = self::str($b['vat_id'] ?? null)) !== null) {
			$this->taxScheme($party, self::compact($vat), 'VAT');
		}
		$this->cbc($this->cac($party, 'PartyLegalEntity'), 'RegistrationName', (string)$b['name']);
		$contactName = self::str($b['contact_name'] ?? null);
		$email = self::str($b['email'] ?? null);
		if ($contactName !== null || $email !== null) {
			$contact = $this->cac($party, 'Contact');
			if ($contactName !== null) {
				$this->cbc($contact, 'Name', $contactName);
			}
			if ($email !== null) {
				$this->cbc($contact, 'ElectronicMail', $email);
			}
		}
	}

	private function delivery(DOMElement $root, InvoiceData $d, bool $period): void {
		$categories = array_map(static fn (array $t): string => $t['category'], $d->taxes);
		$intraCommunity = in_array('K', $categories, true);
		if ($period && !$intraCommunity) {
			return;
		}
		$delivery = $this->cac($root, 'Delivery');
		if (!$period) {
			$this->cbc($delivery, 'ActualDeliveryDate', ($d->serviceDateFrom ?? $d->issueDate)->format('Y-m-d'));
		}
		if ($intraCommunity) {
			// BR-IC-12: deliver-to country (BT-80); without a separate
			// delivery address the goods go to the buyer
			$this->address($this->cac($delivery, 'DeliveryLocation'), 'Address', $d->buyer);
			$this->cbc($this->cac($this->cac($delivery, 'DeliveryParty'), 'PartyName'), 'Name', (string)$d->buyer['name']);
		}
	}

	/** @param ?array<string, mixed> $debit */
	private function payment(DOMElement $root, InvoiceData $d, ?array $debit): void {
		$iban = self::str($d->seller['iban'] ?? null);
		if ($debit !== null) {
			$means = $this->cac($root, 'PaymentMeans');
			$this->cbc($means, 'PaymentMeansCode', '59');
			$this->cbc($means, 'PaymentID', $d->number);
			$mandate = $this->cac($means, 'PaymentMandate');
			$this->cbc($mandate, 'ID', (string)$debit['mandate_reference']);
			$this->cbc($this->cac($mandate, 'PayerFinancialAccount'), 'ID', self::compact((string)$debit['debtor_iban']));
		} elseif ($iban !== null) {
			$means = $this->cac($root, 'PaymentMeans');
			$this->cbc($means, 'PaymentMeansCode', '58');
			if ($d->type === 'invoice') {
				$this->cbc($means, 'PaymentID', $d->number);
			}
			$account = $this->cac($means, 'PayeeFinancialAccount');
			$this->cbc($account, 'ID', self::compact($iban));
			if (($name = self::str($d->seller['name'] ?? null)) !== null) {
				$this->cbc($account, 'Name', $name);
			}
			if (($bic = self::str($d->seller['bic'] ?? null)) !== null) {
				$this->cbc($this->cac($account, 'FinancialInstitutionBranch'), 'ID', self::compact($bic));
			}
		}
		$terms = $this->paymentTermsText($d, $debit !== null);
		if ($terms !== null) {
			$this->cbc($this->cac($root, 'PaymentTerms'), 'Note', $terms);
		}
	}

	private function taxTotal(DOMElement $root, InvoiceData $d): void {
		$total = $this->cac($root, 'TaxTotal');
		$this->amount($total, 'TaxAmount', $d->taxTotal);
		foreach ($d->taxes as $tax) {
			$sub = $this->cac($total, 'TaxSubtotal');
			$this->amount($sub, 'TaxableAmount', $tax['base']);
			$this->amount($sub, 'TaxAmount', $tax['tax']);
			$category = $this->cac($sub, 'TaxCategory');
			$this->cbc($category, 'ID', $tax['category']);
			$this->cbc($category, 'Percent', self::decimal($tax['rate']));
			if ($tax['category'] !== 'S') {
				// BR-E-10 and friends: every exemption needs a reason (BT-120)
				$reason = self::str($tax['exemption'] ?? null) ?? self::str($d->smallBusinessNote)
					?? throw new EInvoiceException('missing_data', 'Missing VAT exemption reason for category ' . $tax['category']);
				if (isset(self::EXEMPTION_CODES[$tax['category']])) {
					$this->cbc($category, 'TaxExemptionReasonCode', self::EXEMPTION_CODES[$tax['category']]);
				}
				$this->cbc($category, 'TaxExemptionReason', $reason);
			}
			$this->cbc($this->cac($category, 'TaxScheme'), 'ID', 'VAT');
		}
	}

	private function line(DOMElement $root, InvoiceLine $line, bool $creditNote): void {
		$el = $this->cac($root, $creditNote ? 'CreditNoteLine' : 'InvoiceLine');
		$this->cbc($el, 'ID', (string)$line->position);
		$this->cbc($el, $creditNote ? 'CreditedQuantity' : 'InvoicedQuantity', self::decimal($line->quantity), ['unitCode' => $line->unitCode]);
		$this->amount($el, 'LineExtensionAmount', $line->netAmount);
		$item = $this->cac($el, 'Item');
		if (($description = self::str($line->description)) !== null) {
			$this->cbc($item, 'Description', $description);
		}
		$this->cbc($item, 'Name', $line->name);
		$tax = $this->cac($item, 'ClassifiedTaxCategory');
		$this->cbc($tax, 'ID', $line->vatCategory);
		$this->cbc($tax, 'Percent', self::decimal($line->vatRate));
		$this->cbc($this->cac($tax, 'TaxScheme'), 'ID', 'VAT');

		$price = $this->cac($el, 'Price');
		$net = $line->netUnitPrice();
		$this->cbc($price, 'PriceAmount', self::decimal($net), ['currencyID' => $this->currency]);
		if (BigDecimal::of($line->discountPercent)->isPositive()) {
			// PEPPOL-EN16931-R046: net price = gross price - price discount
			$allowance = $this->cac($price, 'AllowanceCharge');
			$this->cbc($allowance, 'ChargeIndicator', 'false');
			$this->cbc($allowance, 'Amount', self::decimal((string)BigDecimal::of($line->unitPrice)->minus($net)), ['currencyID' => $this->currency]);
			$this->cbc($allowance, 'BaseAmount', self::decimal($line->unitPrice), ['currencyID' => $this->currency]);
		}
	}

	/** @param array<string, mixed> $a */
	private function address(DOMElement $parent, string $name, array $a): void {
		$address = $this->cac($parent, $name);
		if (($street = self::str($a['street'] ?? null)) !== null) {
			$this->cbc($address, 'StreetName', $street);
		}
		if (($city = self::str($a['city'] ?? null)) !== null) {
			$this->cbc($address, 'CityName', $city);
		}
		if (($zip = self::str($a['postal_code'] ?? null)) !== null) {
			$this->cbc($address, 'PostalZone', $zip);
		}
		$this->cbc($this->cac($address, 'Country'), 'IdentificationCode', strtoupper((string)$a['country_code']));
	}

	private function taxScheme(DOMElement $party, string $companyId, string $scheme): void {
		$taxScheme = $this->cac($party, 'PartyTaxScheme');
		$this->cbc($taxScheme, 'CompanyID', $companyId);
		$this->cbc($this->cac($taxScheme, 'TaxScheme'), 'ID', $scheme);
	}

	private function paymentTermsText(InvoiceData $d, bool $directDebit): ?string {
		if ($d->type !== 'invoice' || $d->dueDate === null) {
			return null;
		}
		$days = (int)$d->issueDate->diff($d->dueDate)->format('%r%a');
		if ($directDebit) {
			return $d->language === 'en'
				? sprintf('Collected by SEPA direct debit when due (%s).', $d->dueDate->format('Y-m-d'))
				: sprintf('Einzug per SEPA-Lastschrift bei Fälligkeit (%s).', $d->dueDate->format('d.m.Y'));
		}
		return $d->language === 'en'
			? sprintf('Payable within %d days without deduction (due %s).', $days, $d->dueDate->format('Y-m-d'))
			: sprintf('Zahlbar innerhalb von %d Tagen ohne Abzug (fällig am %s).', $days, $d->dueDate->format('d.m.Y'));
	}

	private function cac(DOMElement $parent, string $name): DOMElement {
		$el = $this->dom->createElementNS(self::NS_CAC, 'cac:' . $name);
		$parent->appendChild($el);
		return $el;
	}

	/** @param array<string, string> $attributes */
	private function cbc(DOMElement $parent, string $name, string $value, array $attributes = []): DOMElement {
		$el = $this->dom->createElementNS(self::NS_CBC, 'cbc:' . $name);
		$el->appendChild($this->dom->createTextNode($value));
		foreach ($attributes as $key => $attr) {
			$el->setAttribute($key, $attr);
		}
		$parent->appendChild($el);
		return $el;
	}

	private function amount(DOMElement $parent, string $name, Money $money): void {
		$this->cbc($parent, $name, $money->toDecimalString(), ['currencyID' => $this->currency]);
	}

	private static function decimal(string $value): string {
		return (string)BigDecimal::of($value)->strippedOfTrailingZeros();
	}

	private static function str(mixed $value): ?string {
		if ($value === null) {
			return null;
		}
		$value = trim((string)$value);
		return $value === '' ? null : $value;
	}

	private static function compact(string $value): string {
		return strtoupper(str_replace(' ', '', $value));
	}
}
