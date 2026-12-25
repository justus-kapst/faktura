<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

use DateTimeImmutable;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdDocumentBuilder;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdProfiles;
use OCA\Faktura\Vendor\horstoeko\zugferd\ZugferdSettings;

/**
 * Maps InvoiceData to a UN/CEFACT CII document (EN 16931) with horstoeko.
 *
 * Two flavours:
 * - ZUGFeRD / Factur-X profile EN 16931 (embedded in the PDF/A-3)
 * - XRechnung 3 (CII syntax), required by German public sector buyers
 *
 * horstoeko's API takes floats. Amounts are converted from exact decimals
 * only here, at the very last step; all values have at most 2 (amounts) or
 * 10 (quantities, prices) decimals, which floats represent closely enough for
 * horstoeko to print them back exactly. It rounds everything to 2 decimals
 * unless told otherwise, see printAllDecimals().
 */
final class CiiXmlBuilder {
	public const PROFILE_ZUGFERD = 'zugferd';
	public const PROFILE_XRECHNUNG = 'xrechnung';

	/** CEF VATEX codes (BT-121) for the cross-border categories. */
	private const EXEMPTION_CODES = ['AE' => 'VATEX-EU-AE', 'K' => 'VATEX-EU-IC', 'G' => 'VATEX-EU-G'];

	/** Payment means code 58 = SEPA credit transfer, 30 = credit transfer (non-SEPA). */
	private const PAYMENT_SEPA = '58';

	public function build(InvoiceData $d, string $profile = self::PROFILE_ZUGFERD): ZugferdDocumentBuilder {
		$xrechnung = $profile === self::PROFILE_XRECHNUNG;
		$this->checkRequirements($d, $xrechnung);

		self::printAllDecimals($d->lines);
		$doc = ZugferdDocumentBuilder::createNew($xrechnung ? ZugferdProfiles::PROFILE_XRECHNUNG_3 : ZugferdProfiles::PROFILE_EN16931);
		$doc->setDocumentInformation($d->number, $d->typeCode($xrechnung), $d->issueDate, $d->currency, null, $d->language);

		// Free text notes (BT-22)
		foreach ([$d->introText, $d->outroText] as $text) {
			if ($text !== null && trim($text) !== '') {
				$doc->addDocumentNote(trim($text));
			}
		}
		if ($d->smallBusiness && $d->smallBusinessNote !== null) {
			$doc->addDocumentNote($d->smallBusinessNote, null, 'REG');
		}

		$this->seller($doc, $d->seller, $xrechnung);
		$this->buyer($doc, $d->buyer, $xrechnung);
		if (in_array('K', array_map(static fn (array $t): string => $t['category'], $d->taxes), true)) {
			// BR-IC-12: intra-Community supplies need the deliver-to country (BT-80);
			// without a separate delivery address the goods go to the buyer
			$b = $d->buyer;
			$doc->setDocumentShipTo((string)$b['name']);
			$doc->setDocumentShipToAddress(self::str($b['street'] ?? null), null, null, self::str($b['postal_code'] ?? null), self::str($b['city'] ?? null), (string)$b['country_code']);
		}
		if ($d->buyerReference !== null && $d->buyerReference !== '') {
			$doc->setDocumentBuyerReference($d->buyerReference);
		} elseif ($xrechnung) {
			// BT-10 is mandatory in XRechnung; checked in checkRequirements()
		}

		// Delivery date (BT-72) or invoicing period (BG-14)
		if ($d->serviceDateFrom !== null && $d->serviceDateTo !== null && $d->serviceDateFrom != $d->serviceDateTo) {
			$doc->setDocumentBillingPeriod($d->serviceDateFrom, $d->serviceDateTo, null);
		} else {
			$doc->setDocumentSupplyChainEvent($d->serviceDateFrom ?? $d->issueDate);
		}

		// Reference to the corrected invoice (BG-3)
		if ($d->referencedNumber !== null) {
			$doc->setDocumentInvoiceReferencedDocument($d->referencedNumber, null, $d->referencedIssueDate);
		}

		// Payment: SEPA direct debit (code 59, BT-89/90/91) or credit transfer (58)
		$debit = $d->type === 'invoice' && is_array($d->buyer['sepa_direct_debit'] ?? null) ? $d->buyer['sepa_direct_debit'] : null;
		$iban = self::str($d->seller['iban'] ?? null);
		if ($debit !== null) {
			$doc->addDocumentPaymentMeanToDirectDebit(self::compact((string)$debit['debtor_iban']), (string)$debit['creditor_id']);
		} elseif ($iban !== null) {
			$doc->addDocumentPaymentMeanToCreditTransfer(
				self::compact($iban),
				self::str($d->seller['name'] ?? null),
				null,
				self::str($d->seller['bic'] ?? null),
				$d->type === 'invoice' ? $d->number : null,
			);
		}
		$termsText = PaymentTerms::text($d, $xrechnung);
		if ($termsText !== null || $d->dueDate !== null || $debit !== null) {
			$doc->addDocumentPaymentTerm($termsText, $d->dueDate, $debit !== null ? (string)$debit['mandate_reference'] : null);
		}

		// VAT breakdown (BG-23)
		foreach ($d->taxes as $tax) {
			$exemption = null;
			if ($tax['category'] !== 'S') {
				// BR-E-10 and friends: every exemption needs a reason (BT-120)
				$exemption = self::str($tax['exemption'] ?? null) ?? self::str($d->smallBusinessNote)
					?? throw new EInvoiceException('missing_data', sprintf('Missing VAT exemption reason for category "%s".', $tax['category']));
			}
			$doc->addDocumentTax($tax['category'], 'VAT', self::amount($tax['base']), self::amount($tax['tax']), (float)$tax['rate'], $exemption, self::EXEMPTION_CODES[$tax['category']] ?? null);
		}

		// Lines (BG-25)
		foreach ($d->lines as $line) {
			$line = $line->withPositivePrice();
			$doc->addNewPosition((string)$line->position)
				->setDocumentPositionProductDetails($line->name, $line->description)
				->setDocumentPositionNetPrice((float)$line->netUnitPrice())
				->setDocumentPositionQuantity((float)$line->quantity, $line->unitCode)
				->addDocumentPositionTax($line->vatCategory, 'VAT', (float)$line->vatRate)
				->setDocumentPositionLineSummation(self::amount($line->netAmount));
			if (BigDecimal::of($line->discountPercent)->isPositive()) {
				// BR/PEPPOL-R046: net price = gross price - allowance
				$allowance = BigDecimal::of($line->unitPrice)->minus($line->netUnitPrice());
				$doc->setDocumentPositionGrossPrice((float)$line->unitPrice)
					->addDocumentPositionGrossPriceAllowanceCharge((float)(string)$allowance, false);
			}
		}

		$gross = self::amount($d->grossTotal);
		$doc->setDocumentSummation($gross, $gross, self::amount($d->netTotal), 0.0, 0.0, self::amount($d->netTotal), self::amount($d->taxTotal));
		return $doc;
	}

	/**
	 * Quantities and unit prices with as many decimals as this invoice needs:
	 * 0.125 h would be sent as 0.13 h, a price of 0.004 as 0.00.
	 *
	 * @param list<InvoiceLine> $lines
	 */
	private static function printAllDecimals(array $lines): void {
		$quantity = $price = 2;
		foreach ($lines as $line) {
			$quantity = max($quantity, self::decimals($line->quantity));
			$price = max($price, self::decimals($line->unitPrice), self::decimals($line->netUnitPrice()));
		}
		ZugferdSettings::setQuantityDecimals($quantity);
		ZugferdSettings::setUnitAmountDecimals($price);
		// The discount per unit (BT-147): gross price - discount = net price
		ZugferdSettings::addSpecialDecimalPlacesMap('/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedLineTradeAgreement/ram:GrossPriceProductTradePrice/ram:AppliedTradeAllowanceCharge/ram:ActualAmount', $price);
	}

	private static function decimals(string $value): int {
		return BigDecimal::of($value)->strippedOfTrailingZeros()->getScale();
	}

	public function toXml(InvoiceData $d, string $profile = self::PROFILE_ZUGFERD): string {
		return $this->build($d, $profile)->getContent();
	}

	/**
	 * Fails early with a message the user can act on, instead of producing an
	 * XML that a validator rejects later.
	 */
	private function checkRequirements(InvoiceData $d, bool $xrechnung): void {
		$missing = [];
		if (self::str($d->seller['vat_id'] ?? null) === null && self::str($d->seller['tax_number'] ?? null) === null) {
			$missing['seller.vat_id'] = 'seller VAT ID or tax number';
		}
		// Seller address: required on every invoice (§ 11 UStG AT, § 14 UStG DE)
		foreach (['name', 'street', 'postal_code', 'city', 'country_code'] as $field) {
			if (self::str($d->seller[$field] ?? null) === null) {
				$missing['seller.' . $field] = 'seller ' . $field;
			}
		}
		// Buyer: EN 16931 needs name and country; XRechnung also city and postcode (BR-DE-8, BR-DE-9)
		foreach ($xrechnung ? ['name', 'postal_code', 'city', 'country_code'] : ['name', 'country_code'] as $field) {
			if (self::str($d->buyer[$field] ?? null) === null) {
				$missing['buyer.' . $field] = 'buyer ' . $field;
			}
		}
		// Reverse charge and intra-Community supplies need both VAT IDs
		// (BR-AE-02/03, BR-IC-02/03; § 11 Abs. 1a UStG AT, § 14a UStG DE)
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
			if (self::str($d->buyer['email'] ?? null) === null) {
				$missing['buyer.email'] = 'buyer e-mail (BT-49)';
			}
		}
		if ($missing !== []) {
			throw new EInvoiceException('missing_data', 'Missing data for the e-invoice: ' . implode(', ', $missing), array_keys($missing));
		}
	}

	/** @param array<string, mixed> $s */
	private function seller(ZugferdDocumentBuilder $doc, array $s, bool $xrechnung): void {
		// BR-CO-26 needs BT-29, BT-30 or BT-31. Small businesses often have no
		// VAT ID; then the tax number doubles as seller identifier (BT-29).
		$sellerId = self::str($s['vat_id'] ?? null) === null && self::str($s['register_number'] ?? null) === null
			? self::str($s['tax_number'] ?? null)
			: null;
		$doc->setDocumentSeller((string)$s['name'], $sellerId);
		$doc->setDocumentSellerAddress(self::str($s['street'] ?? null), null, null, self::str($s['postal_code'] ?? null), self::str($s['city'] ?? null), (string)$s['country_code']);
		if (($vat = self::str($s['vat_id'] ?? null)) !== null) {
			$doc->addDocumentSellerTaxRegistration('VA', self::compact($vat));
		}
		if (($taxNo = self::str($s['tax_number'] ?? null)) !== null) {
			$doc->addDocumentSellerTaxRegistration('FC', $taxNo);
		}
		if (($reg = self::str($s['register_number'] ?? null)) !== null) {
			$doc->setDocumentSellerLegalOrganisation($reg, null, (string)$s['name']);
		}
		$email = self::str($s['email'] ?? null);
		if ($email !== null || self::str($s['phone'] ?? null) !== null) {
			$doc->setDocumentSellerContact((string)$s['name'], null, self::str($s['phone'] ?? null), null, $email);
		}
		if ($email !== null) {
			$doc->setDocumentSellerCommunication('EM', $email);
		}
	}

	/** @param array<string, mixed> $b */
	private function buyer(ZugferdDocumentBuilder $doc, array $b, bool $xrechnung): void {
		$doc->setDocumentBuyer((string)$b['name'], self::str($b['customer_number'] ?? null));
		$doc->setDocumentBuyerAddress(self::str($b['street'] ?? null), null, null, self::str($b['postal_code'] ?? null), self::str($b['city'] ?? null), (string)$b['country_code']);
		if (($vat = self::str($b['vat_id'] ?? null)) !== null) {
			$doc->addDocumentBuyerTaxRegistration('VA', self::compact($vat));
		}
		if (($contact = self::str($b['contact_name'] ?? null)) !== null) {
			$doc->setDocumentBuyerContact($contact, null, null, null, self::str($b['email'] ?? null));
		}
		if (($email = self::str($b['email'] ?? null)) !== null) {
			$doc->setDocumentBuyerCommunication('EM', $email);
		}
	}

	private static function amount(Money $m): float {
		return (float)$m->toDecimalString();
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

	/** Parses "Y-m-d" (or longer DB date strings) into a date. */
	public static function date(?string $value): ?DateTimeImmutable {
		return $value === null || $value === '' ? null : new DateTimeImmutable(substr($value, 0, 10));
	}
}
