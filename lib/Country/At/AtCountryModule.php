<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Country\At;

use DateTimeImmutable;
use OCA\Faktura\Asset\CarRules;
use OCA\Faktura\Asset\DepreciationRules;
use OCA\Faktura\Asset\InputTaxCorrection;
use OCA\Faktura\Country\AbstractCountryModule;
use OCA\Faktura\Country\VatRate;
use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\Money\Money;

/**
 * Austria.
 *
 * Sources:
 * - § 10 UStG 1994 (20 %, 13 %, 10 %)
 * - BGBl. I Nr. 37/2026: 4.9 % for selected staple foods from 2026-07-01
 *   https://www.usp.gv.at/aktuelles/newsliste/neuer_ustsatz.html
 * - § 6 Abs. 1 Z 27 UStG 1994 (small business exemption)
 * - § 132 BAO (7 year retention)
 *
 * Not modelled yet (see ROADMAP.md): 0 % rate for photovoltaic systems,
 * special rates for Jungholz/Mittelberg.
 */
final class AtCountryModule extends AbstractCountryModule {
	public function getCode(): string {
		return 'AT';
	}

	public function getVatIdLabel(string $language = 'de'): string {
		return $language === 'en' ? 'VAT ID' : 'UID';
	}

	protected const FORMER_RATES = ['5'];

	protected function getAllVatRates(): array {
		return [
			new VatRate('standard', 'S', '20', 'Normalsteuersatz 20 %'),
			new VatRate('reduced_13', 'S', '13', 'Ermäßigter Steuersatz 13 %'),
			new VatRate('reduced_10', 'S', '10', 'Ermäßigter Steuersatz 10 %'),
			new VatRate('reduced_4_9', 'S', '4.9', 'Ermäßigter Steuersatz 4,9 % (Grundnahrungsmittel)', self::date('2026-07-01')),
		];
	}

	public function getSmallBusinessNote(string $language = 'de'): string {
		// Wording is a common practice formula, not prescribed verbatim by law.
		return $language === 'en'
			? 'VAT exempt under the small business scheme pursuant to § 6 (1) no. 27 Austrian VAT Act (UStG).'
			: 'Umsatzsteuerfrei aufgrund der Kleinunternehmerregelung gemäß § 6 Abs. 1 Z 27 UStG.';
	}

	protected function exemptionNotes(): array {
		// § 11 Abs. 1a UStG requires the note on the transfer of tax liability
		// and the VAT IDs of both parties; § 7 / Art. 7 for exempt supplies.
		return [
			'de' => [
				'AE' => 'Übergang der Steuerschuld auf den Leistungsempfänger (Reverse Charge).',
				'K' => 'Steuerfreie innergemeinschaftliche Lieferung.',
				'G' => 'Steuerfreie Ausfuhrlieferung.',
			],
			'en' => [
				'AE' => 'Reverse charge: VAT liability transfers to the recipient.',
				'K' => 'VAT-exempt intra-Community supply.',
				'G' => 'VAT-exempt export supply.',
			],
		];
	}

	/**
	 * § 6 Abs. 1 Z 27 UStG since 2025: EUR 55,000 gross per year. Exceeding it
	 * by at most 10 % is tolerated until the end of that calendar year, supplies
	 * from 1 January on are taxable (UStR 2000 Rz 996).
	 */
	public function getSmallBusinessLimits(): array {
		return ['previous' => '55000', 'current' => '60500', 'founding' => null, 'note' => 'EUR 55,000 gross, current year up to EUR 60,500 (10 % tolerance)'];
	}

	/** The supply counts, not the payment (UStR 2000 Rz 995). */
	public function countsSmallBusinessTurnoverWhenPaid(): bool {
		return false;
	}

	/** Kennzahlen of the Beilage E 1a (BMF Ausfüllhilfe E 2, 2025). */
	public function getVatReturnForm(): array {
		// U 30 (2026). Review when the form changes (KZ 124 from 07/2026).
		return [
			'form' => 'U 30',
			'fields' => [
				'000' => 'KZ 000 Gesamtbetrag der Bemessungsgrundlagen für Lieferungen und sonstige Leistungen',
				'011' => 'KZ 011 Ausfuhrlieferungen',
				'017' => 'KZ 017 Innergemeinschaftliche Lieferungen',
				'021' => 'KZ 021 Umsätze, für die die Steuerschuld auf den Leistungsempfänger übergeht',
				'020' => 'KZ 020 Übrige steuerfreie Umsätze ohne Vorsteuerabzug',
				'016' => 'KZ 016 Kleinunternehmer (§ 6 Abs. 1 Z 27 UStG)',
				'022' => 'KZ 022 Normalsteuersatz 20 %',
				'029' => 'KZ 029 Ermäßigter Steuersatz 10 %',
				'006' => 'KZ 006 Ermäßigter Steuersatz 13 %',
				'124' => 'KZ 124 Ermäßigter Steuersatz 4,9 %',
				'090' => 'KZ 090 Sonstige Berichtigungen (Minderungen über den Umsatz des Steuersatzes hinaus)',
				'060' => 'KZ 060 Gesamtbetrag der Vorsteuern',
				'063' => 'KZ 063 Berichtigung der Vorsteuer gemäß § 12 Abs. 10 und 11 UStG (+ zusätzlich abziehbar, − zurückzuzahlen)',
				'095' => 'KZ 095 Vorauszahlung (+) / Überschuss (−)',
			],
			'totalField' => '000',
			// Tax bases cannot be negative (BMF: Entgeltsänderungen in der Umsatzsteuervoranmeldung)
			'correctionField' => '090',
			// Art. 21 Abs. 11 UStG, UStR 2000 Rz 4226: by the invoice, not by the payment
			'invoiceDateFields' => ['017'],
			'inputTaxField' => '060',
			'inputTaxCorrectionField' => '063',
			'payableField' => '095',
			'smallBusinessField' => '016',
		];
	}

	public function getVatAnnualForm(int $year): array {
		// U 1 (2026): the KZ of the U 30 have the same number and meaning. Review every year.
		$form = $this->getVatReturnForm();
		$fields = $form['fields'];
		$fields['090'] = 'KZ 090 Sonstige Berichtigungen (Minderungen für frühere Jahre oder über den Umsatz des Steuersatzes hinaus)';
		$fields['095'] = 'KZ 095 Zahllast (+) / Gutschrift (−)';
		return [
			'form' => 'U 1',
			'fields' => $fields,
			// Guide U 1a: only reductions for the year itself lower the tax base
			'earlierYearsField' => '090',
		] + $form;
	}

	public function getVatReturnField(string $category, int $rateE6, string $buyerCountry): ?string {
		return match ($category) {
			'S' => match ($rateE6) {
				20_000_000 => '022',
				10_000_000 => '029',
				13_000_000 => '006',
				4_900_000 => '124',
				default => null,
			},
			'K' => '017',
			'G' => '011',
			// Domestic reverse charge (e.g. construction); EU services are not in the U 30
			'AE' => $buyerCountry === 'AT' ? '021' : null,
			'E' => '020',
			default => null,
		};
	}

	public function getDownPaymentTiming(string $category, string $buyerCountry): string {
		return match (true) {
			// Art. 21 Abs. 7 and 11 UStG: with the invoice for the supply. The rule for down payments
			// (Art. 65 of the VAT Directive) does not apply to supplies to other EU countries (Art. 67)
			$category === 'K' => 'final',
			// Exports (KZ 011): U 1a no. 1 has received down payments in KZ 000, together with exempt turnover,
			// which speaks for the month of the payment, but does not name exports
			$category === 'G' => 'ask',
			// Not in the U 30, and in the EC sales list only when performed (BMF 10.3.2010, SZK-010219/0059-USt/2010)
			$category === 'AE' && $buyerCountry !== 'AT' => 'final',
			// § 19 Abs. 2 Z 1 lit. a UStG; domestic reverse charge (KZ 021) "einschließlich Anzahlungen" (U 1a, no. 3)
			default => 'payment',
		};
	}

	public function correctsVatWhenRefunded(): bool {
		// § 16 Abs. 1 UStG names the period in which the consideration changed. Neither the law nor the
		// UStR (2386, 2388) say that a credit note for a paid invoice has to wait for the refund.
		return false;
	}

	public function taxesOpenInvoicesOnChange(): bool {
		// § 17 Abs. 4 UStG, last sentence
		return true;
	}

	public function getTravelAllowance(DateTimeImmutable $start, DateTimeImmutable $end): array {
		// § 26 Z 4 EStG (via § 4 Abs. 5): EUR 30 per 24 h since 2025 (26.40 before),
		// above 3 h 1/12 per started hour. Kilometergeld EUR 0.50 since 2025 (0.42 before).
		// Rates to be reviewed every year.
		$since2025 = $start >= new DateTimeImmutable('2025-01-01');
		$day = $since2025 ? 3000 : 2640;
		$seconds = max(0, $end->getTimestamp() - $start->getTimestamp());
		$fullDays = intdiv($seconds, 86400);
		$restHours = (int)ceil(($seconds % 86400) / 3600);
		$perDiem = $fullDays * $day;
		if ($restHours > 3) {
			$perDiem += $restHours >= 12 ? $day : intdiv($day * $restHours, 12);
		}
		return [
			'kmRateCents' => $since2025 ? 50 : 42,
			'perDiemCents' => $perDiem,
			'note' => 'Tagesgeld: EUR ' . ($since2025 ? '30,00' : '26,40') . ' je 24 Stunden, ab mehr als 3 Stunden 1/12 je angefangener Stunde. Kilometergeld nur, wenn das Fahrzeug nicht im Betriebsvermögen ist.',
		];
	}

	public function getCashBasisRules(bool $smallBusiness): array {
		// Net method (Nettomethode): VAT is passed through; review with a tax advisor.
		return [
			'incomeField' => '9040 Erlöse (Waren- und Leistungserlöse)',
			'vatMethod' => 'net',
			'vatIncomeField' => '',
			'inputTaxField' => '',
			'taxFreeField' => '',
			'smallBusinessField' => '',
			// Small businesses have to use the gross method (guide E 2, no. 18.3 and 18.4): VAT they owe
			// as recipients is an expense when paid (EStR 2000 Rz 745), only the balance is entered
			'vatPaidField' => $smallBusiness ? '9230 Übrige Betriebsausgaben' : '',
			'vatRefundField' => $smallBusiness ? '9090 Übrige Betriebseinnahmen' : '',
			'vatNetted' => true,
			// Due and paid in January: counts in the new year (EStR 2000 Rz 4632)
			'vatTenDays' => false,
			// § 19 Abs. 1 and 2 EStG, EStR 2000 Rz 4629 to 4632
			'turnOfYearDays' => 15,
			'turnOfYearByDueDate' => true,
		];
	}

	/** § 12 Abs. 1 Z 1 lit. a UStG 1994, UStR 2000 Rz 1819 */
	public function inputTaxNeedsPayment(): bool {
		return true;
	}

	public function getExpenseFormFields(): array {
		return [
			'goods' => '9100 Waren, Rohstoffe, Hilfsstoffe',
			'subcontractors' => '9110 Beigestelltes Personal und Fremdleistungen',
			'staff' => '9120 Personalaufwand',
			'depreciation' => '9130 Abschreibungen auf das Anlagevermögen',
			'low_value_assets' => '9130 Abschreibungen auf das Anlagevermögen (GWG)',
			'maintenance' => '9150 Instandhaltungen für Gebäude',
			'travel' => '9160 Reise- und Fahrtspesen inkl. Kilometergeld und Diäten',
			'vehicle' => '9170 Kfz-Kosten',
			'rent' => '9180 Miet- und Pachtaufwand, Leasing',
			'commissions_licences' => '9190 Provisionen an Dritte, Lizenzgebühren',
			'advertising' => '9200 Werbe- und Repräsentationsaufwendungen',
			'entertainment' => '9200 Werbe- und Repräsentationsaufwendungen (Bewirtung)',
			'interest' => '9220 Zinsen und ähnliche Aufwendungen',
			'social_insurance' => '9225 Eigene Pflichtversicherungsbeiträge',
			'office' => '9230 Übrige Betriebsausgaben',
			'telecom' => '9230 Übrige Betriebsausgaben',
			'insurance' => '9230 Übrige Betriebsausgaben',
			'fees' => '9230 Übrige Betriebsausgaben',
			'other' => '9230 Übrige Betriebsausgaben',
		];
	}

	public function hasProfitAllowances(): bool {
		return true;
	}

	/** Guide E 2 to the Beilage E 1a, notes 20, 29 and 40 */
	public function getAssetFormFields(): array {
		return [
			'declining' => '9134 Degressive Absetzung für Abnutzung (§ 7 Abs. 1a)',
			'bookValue' => '9210 Buchwert abgegangener Anlagen',
			'proceeds' => '9060 Anlagenerträge, Entnahmewerte von Anlagevermögen',
			'destroyedIsDepreciation' => true,
		];
	}

	/**
	 * Low-value assets up to EUR 1,000 (§ 13 EStG, since 2023), half-year rule
	 * (§ 7 Abs. 2 EStG), declining balance up to 30 % for assets acquired
	 * since 1 July 2020 (§ 7 Abs. 1a EStG; not for used assets and cars with
	 * CO2 emissions, nor for buildings and most intangible assets, which is the
	 * user's choice). Cars: at least 8 years (§ 8 Abs. 6 Z 1 EStG), at most
	 * EUR 40,000 including VAT and NoVA (PKW-Angemessenheitsverordnung); if the
	 * VAT of an electric car is deducted, EUR 33,333.33.
	 */
	public function getInputTaxCorrection(): InputTaxCorrection {
		return new AtInputTaxCorrection();
	}

	public function getDepreciationRules(): DepreciationRules {
		return new DepreciationRules(
			100000,
			DepreciationRules::FIRST_YEAR_HALF,
			[['from' => '2020-07-01', 'to' => null, 'maxPercent' => 30, 'maxFactor' => null, 'law' => '§ 7 Abs. 1a EStG']],
			'§ 13 EStG',
			'§ 7 Abs. 1 EStG',
			cars: new CarRules(8, 4000000, 3333333, '§ 8 Abs. 6 EStG', '§ 20 Abs. 1 Z 2 lit. b EStG'),
			decliningNewOnly: true,
			// Only business assets when used for more than half in the business (EStR 2000 Rz 479, 2477)
			privatePropertyFrom: 50,
		);
	}

	/**
	 * Entertainment of business partners with mainly advertising purpose:
	 * half deductible (§ 20 Abs. 1 Z 3 EStG). Pure representation is not
	 * deductible at all, entertainment as part of the service fully (choose
	 * another category or a private share for those).
	 */
	public function getLimitedExpenseShares(): array {
		return ['entertainment' => ['percent' => 50, 'law' => '§ 20 Abs. 1 Z 3 EStG']];
	}

	/**
	 * Purchase, rent and operation of passenger cars, station wagons and
	 * motorcycles count as not made for the business (§ 12 Abs. 2 Z 2 lit. b
	 * UStG). Exceptions, e.g. trucks and "Fiskal-LKW" (BMF list), driving
	 * schools, and vehicles without CO2 emissions (Z 2a), are for the user to tick.
	 */
	public function getNoInputTaxCategories(): array {
		return ['vehicle' => '§ 12 Abs. 2 Z 2 lit. b UStG'];
	}

	public function getRetentionYears(): int {
		return 7;
	}

	/**
	 * Two rules for business customers and public bodies, not for consumers.
	 *
	 * - § 11 Abs. 1 UStG: name and address of the recipient, except on invoices
	 *   up to EUR 400 gross (§ 11 Abs. 6). Small businesses may issue such
	 *   simplified invoices whatever the amount. Corrections refer to the
	 *   invoice and are not held up.
	 *   https://www.usp.gv.at/themen/steuern-finanzen/umsatzsteuer-ueberblick/weitere-informationen-zur-umsatzsteuer/vorsteuerabzug-und-rechnung/kleinbetragsrechnungen.html
	 * - § 11 Abs. 1 Z 2 UStG: above EUR 10,000 gross, an invoice for a domestic
	 *   supply to a business must show the buyer's VAT ID (UID). Domestic means
	 *   Austrian VAT is charged (category S).
	 *
	 * Invoices in other currencies are not checked (no exchange rate yet).
	 */
	public function checkInvoice(InvoiceData $invoice): array {
		if (($invoice->buyer['kind'] ?? 'business') === 'consumer' || $invoice->currency !== 'EUR') {
			return [];
		}
		$missing = [];
		if ($invoice->type === 'invoice' && !$invoice->smallBusiness && $invoice->grossTotal->getMinor() > 40000) {
			$missing = self::missingBuyerAddress($invoice, 'required above EUR 400 gross, § 11 Abs. 1 UStG');
		}
		$domestic = in_array('S', array_map(static fn (array $t): string => $t['category'], $invoice->taxes), true);
		if ($domestic && $invoice->grossTotal->compareTo(Money::of('10000', 'EUR')) > 0
			&& trim((string)($invoice->buyer['vat_id'] ?? '')) === '') {
			$missing['buyer.vat_id'] = 'buyer VAT ID (required above EUR 10,000 gross, § 11 Abs. 1 Z 2 UStG)';
		}
		return $missing;
	}
}
