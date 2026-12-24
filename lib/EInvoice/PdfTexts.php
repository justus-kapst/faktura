<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\EInvoice;

/**
 * Fixed texts printed on documents, in the document's language (not the
 * user's UI language, which Nextcloud's l10n would use).
 *
 * Credit notes are never called "Gutschrift": in AT and DE that term means a
 * self-billed invoice (§ 11 Abs. 7 UStG AT, § 14 Abs. 2 S. 2 UStG DE).
 */
final class PdfTexts {
	private const TEXTS = [
		'de' => [
			'invoice' => 'Rechnung',
			'credit_note' => 'Rechnungskorrektur',
			'quote' => 'Angebot',
			'order_confirmation' => 'Auftragsbestätigung',
			'delivery_note' => 'Lieferschein',
			'prepayment' => 'Anzahlungsrechnung',
			'draft' => 'ENTWURF',
			'number' => 'Nummer',
			'issue_date' => 'Datum',
			'service_date' => 'Leistungsdatum',
			'service_period' => 'Leistungszeitraum',
			'due_date' => 'Fällig am',
			'valid_until' => 'Gültig bis',
			'customer_number' => 'Kundennummer',
			'buyer_reference' => 'Ihre Referenz',
			'corrects' => 'Korrektur zu Rechnung %s vom %s',
			'pos' => 'Pos.',
			'description' => 'Bezeichnung',
			'quantity' => 'Menge',
			'unit_price' => 'Einzelpreis',
			'discount' => 'Rabatt',
			'vat' => 'USt',
			'amount' => 'Betrag',
			'net_total' => 'Summe netto',
			'vat_on' => 'USt %s auf %s',
			'gross_total' => 'Gesamtbetrag',
			'credit_total' => 'Korrekturbetrag',
			'payment' => 'Bitte überweisen Sie den Betrag bis %s auf das unten angeführte Konto. Verwendungszweck: %s',
			'cash_discount' => 'Bei Zahlung bis %1$s können Sie %2$s Skonto (%3$s) abziehen und %4$s überweisen.',
			'payment_no_account' => 'Bitte überweisen Sie den Betrag bis %s. Verwendungszweck: %s',
			'direct_debit' => 'Den Betrag von %1$s ziehen wir am %2$s per SEPA-Lastschrift von Ihrem Konto %3$s ein. Mandatsreferenz: %4$s, Gläubiger-ID: %5$s. Bitte sorgen Sie für ausreichende Deckung.',
			'direct_debit_on_due' => 'Den Betrag von %1$s ziehen wir bei Fälligkeit per SEPA-Lastschrift von Ihrem Konto %3$s ein. Mandatsreferenz: %4$s, Gläubiger-ID: %5$s. Bitte sorgen Sie für ausreichende Deckung.',
			'credit_payment' => 'Der Betrag wird Ihnen gutgeschrieben bzw. mit offenen Forderungen verrechnet.',
			'vat_id' => 'UID',
			'tax_number' => 'Steuernummer',
			'buyer_vat_id' => 'UID des Leistungsempfängers',
			'page' => 'Seite',
			'payment_heading' => 'Zahlung',
			'pay_amount' => 'Betrag',
			'pay_by' => 'Fällig bis',
			'payee' => 'Empfänger',
			'reference' => 'Verwendungszweck',
			'scan_to_pay' => 'Mit Banking-App scannen',
			'bank' => 'Bankverbindung',
		],
		'en' => [
			'invoice' => 'Invoice',
			'credit_note' => 'Credit note',
			'quote' => 'Quote',
			'order_confirmation' => 'Order confirmation',
			'delivery_note' => 'Delivery note',
			'prepayment' => 'Down payment invoice',
			'draft' => 'DRAFT',
			'number' => 'Number',
			'issue_date' => 'Date',
			'service_date' => 'Date of supply',
			'service_period' => 'Service period',
			'due_date' => 'Due date',
			'valid_until' => 'Valid until',
			'customer_number' => 'Customer no.',
			'buyer_reference' => 'Your reference',
			'corrects' => 'Corrects invoice %s of %s',
			'pos' => 'No.',
			'description' => 'Description',
			'quantity' => 'Qty',
			'unit_price' => 'Unit price',
			'discount' => 'Discount',
			'vat' => 'VAT',
			'amount' => 'Amount',
			'net_total' => 'Net total',
			'vat_on' => 'VAT %s on %s',
			'gross_total' => 'Total',
			'credit_total' => 'Credit total',
			'payment' => 'Please transfer the amount by %s to the account below, quoting: %s',
			'cash_discount' => 'If you pay by %1$s, you may deduct %2$s cash discount (%3$s) and transfer %4$s.',
			'payment_no_account' => 'Please pay the amount by %s, quoting: %s',
			'direct_debit' => 'We will collect the amount of %1$s by SEPA direct debit from your account %3$s on %2$s. Mandate reference: %4$s, creditor ID: %5$s. Please ensure sufficient funds.',
			'direct_debit_on_due' => 'We will collect the amount of %1$s by SEPA direct debit from your account %3$s when due. Mandate reference: %4$s, creditor ID: %5$s. Please ensure sufficient funds.',
			'credit_payment' => 'The amount will be refunded or offset against open items.',
			'vat_id' => 'VAT ID',
			'tax_number' => 'Tax number',
			'buyer_vat_id' => 'Customer VAT ID',
			'page' => 'Page',
			'payment_heading' => 'Payment',
			'pay_amount' => 'Amount',
			'pay_by' => 'Due by',
			'payee' => 'Payee',
			'reference' => 'Reference',
			'scan_to_pay' => 'Scan with your banking app',
			'bank' => 'Bank details',
		],
	];

	/** Singular labels, used when the quantity is exactly 1. */
	private const UNITS_ONE = [
		'de' => ['DAY' => 'Tag', 'MON' => 'Monat', 'ANN' => 'Jahr', 'WEE' => 'Woche'],
		'en' => ['DAY' => 'day', 'MON' => 'month', 'ANN' => 'year', 'WEE' => 'week'],
	];

	/** UN/ECE Recommendation 20 unit codes with printable labels. */
	private const UNITS = [
		'de' => ['C62' => 'Stk.', 'H87' => 'Stk.', 'HUR' => 'Std.', 'DAY' => 'Tage', 'MON' => 'Monate', 'ANN' => 'Jahre', 'MIN' => 'Min.', 'KGM' => 'kg', 'MTR' => 'm', 'LTR' => 'l', 'KMT' => 'km', 'LS' => 'pauschal', 'WEE' => 'Wochen'],
		'en' => ['C62' => 'pcs', 'H87' => 'pcs', 'HUR' => 'h', 'DAY' => 'days', 'MON' => 'months', 'ANN' => 'years', 'MIN' => 'min', 'KGM' => 'kg', 'MTR' => 'm', 'LTR' => 'l', 'KMT' => 'km', 'LS' => 'lump sum', 'WEE' => 'weeks'],
	];

	private const COUNTRIES = [
		'de' => ['AT' => 'Österreich', 'DE' => 'Deutschland', 'CH' => 'Schweiz', 'LI' => 'Liechtenstein', 'IT' => 'Italien', 'FR' => 'Frankreich', 'NL' => 'Niederlande', 'BE' => 'Belgien', 'LU' => 'Luxemburg', 'CZ' => 'Tschechien', 'SK' => 'Slowakei', 'HU' => 'Ungarn', 'SI' => 'Slowenien', 'PL' => 'Polen', 'DK' => 'Dänemark', 'SE' => 'Schweden', 'ES' => 'Spanien', 'GB' => 'Vereinigtes Königreich', 'US' => 'USA'],
		'en' => ['AT' => 'Austria', 'DE' => 'Germany', 'CH' => 'Switzerland', 'LI' => 'Liechtenstein', 'IT' => 'Italy', 'FR' => 'France', 'NL' => 'Netherlands', 'BE' => 'Belgium', 'LU' => 'Luxembourg', 'CZ' => 'Czechia', 'SK' => 'Slovakia', 'HU' => 'Hungary', 'SI' => 'Slovenia', 'PL' => 'Poland', 'DK' => 'Denmark', 'SE' => 'Sweden', 'ES' => 'Spain', 'GB' => 'United Kingdom', 'US' => 'USA'],
	];

	/** Country name for the address block; falls back to the ISO code. */
	public static function country(string $code, string $language): string {
		return self::COUNTRIES[$language][$code] ?? $code;
	}

	/** @return array<string, string> */
	public static function texts(string $language): array {
		return self::TEXTS[$language] ?? self::TEXTS['de'];
	}

	/** @param ?string $quantity decimal string; a quantity of exactly 1 uses the singular */
	public static function unit(string $code, string $language, ?string $quantity = null): string {
		if ($quantity !== null && is_numeric($quantity) && (float)$quantity === 1.0) {
			$one = self::UNITS_ONE[$language][$code] ?? null;
			if ($one !== null) {
				return $one;
			}
		}
		return self::UNITS[$language][$code] ?? self::UNITS['de'][$code] ?? $code;
	}

	/** @return list<string> unit codes the UI offers */
	public static function unitCodes(): array {
		// H87 (piece) is still printed for old data, C62 (one) is offered
		return array_values(array_diff(array_keys(self::UNITS['de']), ['H87']));
	}

	/** @return array<string, string> code => label, as offered in forms */
	public static function units(string $language): array {
		return array_intersect_key(self::UNITS[$language] ?? self::UNITS['de'], array_flip(self::unitCodes()));
	}

	/** @return list<string> */
	public static function languages(): array {
		return array_keys(self::TEXTS);
	}
}
