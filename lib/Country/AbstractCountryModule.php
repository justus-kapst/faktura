<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Country;

use DateTimeImmutable;
use OCA\Faktura\EInvoice\InvoiceData;

abstract class AbstractCountryModule implements CountryModule {
	/** @return list<VatRate> all rates ever known, including expired ones */
	abstract protected function getAllVatRates(): array;

	public const CATEGORY_REVERSE_CHARGE = 'AE';
	public const CATEGORY_INTRA_COMMUNITY = 'K';
	public const CATEGORY_EXPORT = 'G';

	private const EU = ['AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK'];

	/** Northern Ireland belongs to the EU for goods only, so not here: this is asked for services. */
	public static function isEuCountry(string $code): bool {
		return in_array($code, self::EU, true);
	}

	public function getVatRates(DateTimeImmutable $date): array {
		$rates = array_values(array_filter(
			$this->getAllVatRates(),
			static fn (VatRate $rate): bool => $rate->isValidOn($date),
		));
		// Cross-border cases without domestic VAT, the same in every EU country
		$rates[] = new VatRate('reverse_charge', self::CATEGORY_REVERSE_CHARGE, '0', '0 % Reverse Charge (Steuerschuld beim Kunden)');
		$rates[] = new VatRate('intra_community', self::CATEGORY_INTRA_COMMUNITY, '0', '0 % innergemeinschaftliche Lieferung');
		$rates[] = new VatRate('export', self::CATEGORY_EXPORT, '0', '0 % Ausfuhr (Drittland)');
		return $rates;
	}

	/** Both countries had lower rates for a time from July 2020, still found on old receipts */
	protected const FORMER_RATES = [];

	public function getKnownVatRates(): array {
		return [...array_map(static fn (VatRate $r): string => $r->rate, $this->getAllVatRates()), ...static::FORMER_RATES];
	}

	public function getExemptionNote(string $category, string $language = 'de'): ?string {
		if ($category === 'E') {
			return $this->getSmallBusinessNote($language);
		}
		$notes = $this->exemptionNotes()[$language === 'en' ? 'en' : 'de'];
		return $notes[$category] ?? null;
	}

	/**
	 * Notes for reverse charge, intra-Community supplies and exports.
	 *
	 * @return array{de: array<string, string>, en: array<string, string>}
	 */
	abstract protected function exemptionNotes(): array;

	public function checkInvoice(InvoiceData $invoice): array {
		return [];
	}

	/**
	 * Missing parts of the buyer's name and address. A PO box goes into the
	 * street field; not every country has postal codes.
	 *
	 * @param string $rule when it is required and by which law
	 * @return array<string, string> field => description
	 */
	protected static function missingBuyerAddress(InvoiceData $invoice, string $rule): array {
		$country = (string)($invoice->buyer['country_code'] ?? '');
		$required = ['name' => 'name', 'street' => 'street'];
		if ($country === 'CH' || self::isEuCountry($country)) {
			$required['postal_code'] = 'postal code';
		}
		$required['city'] = 'city';
		$missing = [];
		foreach ($required as $field => $label) {
			if (trim((string)($invoice->buyer[$field] ?? '')) === '') {
				$missing['buyer.' . $field] = 'buyer ' . $label . ' (' . $rule . ')';
			}
		}
		return $missing;
	}

	protected static function date(string $ymd): DateTimeImmutable {
		return new DateTimeImmutable($ymd);
	}

	public function getNoInputTaxCategories(): array {
		return [];
	}
}
