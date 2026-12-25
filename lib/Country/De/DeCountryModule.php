<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Country\De;

use DateTimeImmutable;
use OCA\Faktura\Asset\DepreciationRules;
use OCA\Faktura\Asset\InputTaxCorrection;
use OCA\Faktura\Country\AbstractCountryModule;
use OCA\Faktura\Country\VatRate;
use OCA\Faktura\EInvoice\InvoiceData;

/**
 * Germany.
 *
 * Sources:
 * - § 12 UStG (19 %, 7 %)
 * - § 19 UStG as amended by JStG 2024 (small business exemption since 2025),
 *   § 34a UStDV, BMF-Schreiben vom 18.03.2025
 * - § 147 AO / § 14b UStG (retention; 8 years for booking vouchers since
 *   BEG IV, 10 years for books and records — we use the longer period)
 */
final class DeCountryModule extends AbstractCountryModule {
	public function getCode(): string {
		return 'DE';
	}

	public function getVatIdLabel(string $language = 'de'): string {
		return $language === 'en' ? 'VAT ID' : 'USt-IdNr.';
	}

	protected const FORMER_RATES = ['16', '5'];

	protected function getAllVatRates(): array {
		return [
			new VatRate('standard', 'S', '19', 'Regelsteuersatz 19 %'),
			new VatRate('reduced_7', 'S', '7', 'Ermäßigter Steuersatz 7 %'),
		];
	}

	/**
	 * § 19 UStG since 2025: previous year at most EUR 25,000, current year at
	 * most EUR 100,000; the turnover that crosses 100,000 is already taxable.
	 * In the year the business starts EUR 25,000 is the limit (UStAE 19.1 Abs. 3).
	 */
	public function getSmallBusinessLimits(): array {
		return ['previous' => '25000', 'current' => '100000', 'founding' => '25000', 'note' => 'previous year EUR 25,000, current year EUR 100,000'];
	}
	/** § 19 Abs. 2 UStG: the turnover "nach vereinnahmten Entgelten", down payments included (UStAE 19.2 Abs. 1). */
	public function countsSmallBusinessTurnoverWhenPaid(): bool {
		return true;
	}

	/**
	 * Labels of the Anlage EÜR; the line numbers change every year and are
	 * not mapped yet (docs/phase2-expenses.md).
	 */
	public function getVatReturnForm(): array {
		// UStVA 2026. Review every year (field numbers rarely change).
		return [
			'form' => 'UStVA',
			'fields' => [
				'81' => 'Kz 81 Steuerpflichtige Umsätze 19 %',
				'86' => 'Kz 86 Steuerpflichtige Umsätze 7 %',
				'87' => 'Kz 87 Steuerpflichtige Umsätze 0 % (§ 12 Abs. 3 UStG)',
				'41' => 'Kz 41 Innergemeinschaftliche Lieferungen an Abnehmer mit USt-IdNr.',
				'43' => 'Kz 43 Weitere steuerfreie Umsätze mit Vorsteuerabzug (z. B. Ausfuhrlieferungen)',
				'48' => 'Kz 48 Steuerfreie Umsätze ohne Vorsteuerabzug (z. B. § 4 Nr. 8 bis 29 UStG)',
				'21' => 'Kz 21 Nicht steuerbare sonstige Leistungen (EU, § 18b UStG)',
				'45' => 'Kz 45 Übrige nicht steuerbare Umsätze (Leistungsort nicht im Inland)',
				'60' => 'Kz 60 Steuerpflichtige Umsätze, für die der Leistungsempfänger die Steuer schuldet (§ 13b UStG)',
				'66' => 'Kz 66 Vorsteuerbeträge aus Rechnungen von anderen Unternehmern',
				'64' => 'Kz 64 Berichtigung des Vorsteuerabzugs (§ 15a UStG; + zusätzlich abziehbar, − zurückzuzahlen)',
				'83' => 'Kz 83 Umsatzsteuer-Vorauszahlung (+) / Überschuss (−)',
				'50' => 'Kz 50 Ergänzende Angabe: Minderung der Bemessungsgrundlage durch uneinbringliche Forderungen (oben schon abgezogen)',
			],
			// Guide to the UStVA 2026, line 51: only what became uncollectible, in addition to the fields above
			'writeOffField' => '50',
			'totalField' => null,
			// The UStVA accepts negative tax bases
			'correctionField' => null,
			// § 18b UStG: by the invoice, not by the payment
			'invoiceDateFields' => ['41', '21'],
			'inputTaxField' => '66',
			'inputTaxCorrectionField' => '64',
			'payableField' => '83',
		];
	}

	public function getVatAnnualForm(int $year): array {
		// USt 2 A of 2025, 2026 and 2027 (Kz 650: line only checked for 2025). The numbers are not those of the UStVA; the lines move. Review every year.
		$lines = match (true) {
			$year === 2025 => ['81' => '22', '86' => '25', '87' => '28', '41' => '38', '43' => '41', '236' => '48', '60' => '70', '21' => '74', '45' => '75', '66' => '79', '64' => '100 und 102', '359' => '100 und 102', '83' => '118', '50' => '78'],
			$year === 2026, $year === 2027 => ['81' => '24', '86' => '27', '87' => '30', '41' => '42', '43' => '45', '236' => '53', '60' => '76', '21' => '80', '45' => '81', '66' => '85', '64' => '106 und 108', '359' => '106 und 108', '83' => '124'],
			default => [],
		};
		$fields = [
			'81' => 'Kz 177 Steuerpflichtige Umsätze 19 %',
			'86' => 'Kz 275 Steuerpflichtige Umsätze 7 %',
			'87' => 'Kz 157 Steuerpflichtige Umsätze 0 % (§ 12 Abs. 3 UStG)',
			'41' => 'Kz 741 Innergemeinschaftliche Lieferungen an Abnehmer mit USt-IdNr.',
			// Field 43 also takes other exempt supplies (Kz 237), but Faktura only puts exports there
			'43' => 'Kz 752 Ausfuhrlieferungen',
			// Several fields, depending on the paragraph of the exemption
			'48' => 'Kz 286, 287 oder 240 Steuerfreie Umsätze ohne Vorsteuerabzug (je nach Befreiung)',
			'236' => 'Kz 236 Steuerfreie Umsätze der Kleinunternehmer (§ 19 UStG)',
			'21' => 'Kz 721 Nicht steuerbare sonstige Leistungen (EU, § 18b UStG)',
			'45' => 'Kz 205 Übrige nicht steuerbare Umsätze (Leistungsort nicht im Inland)',
			'60' => 'Kz 209 Steuerpflichtige Umsätze, für die der Leistungsempfänger die Steuer schuldet (§ 13b UStG)',
			'66' => 'Kz 320 Vorsteuerbeträge aus Rechnungen von anderen Unternehmern',
			'64' => 'Kz 357 Berichtigung des Vorsteuerabzugs (§ 15a UStG): nachträglich abziehbar',
			'359' => 'Kz 359 Berichtigung des Vorsteuerabzugs (§ 15a UStG): zurückzuzahlen',
			'83' => 'Kz 816 Verbleibende Umsatzsteuer (+) / Überschuss (−)',
			'50' => 'Kz 650 Ergänzende Angabe: Minderung der Bemessungsgrundlage durch uneinbringliche Forderungen (oben schon abgezogen)',
		];
		foreach ($lines as $key => $line) {
			$fields[$key] = (str_contains($line, ' ') ? 'Zeilen ' : 'Zeile ') . $line . ', ' . $fields[$key];
		}
		return [
			'form' => 'USt 2 A',
			'fields' => $fields,
			'smallBusinessField' => '236',
			'earlierYearsField' => null,
			'inputTaxRepaidField' => '359',
		] + $this->getVatReturnForm();
	}

	public function getVatReturnField(string $category, int $rateE6, string $buyerCountry): ?string {
		return match ($category) {
			'S' => match ($rateE6) {
				19_000_000 => '81',
				7_000_000 => '86',
				default => null,
			},
			// Zero rate for photovoltaics, not to be mixed up with exempt income
			'Z' => '87',
			'K' => '41',
			'G' => '43',
			'AE' => match (true) {
				$buyerCountry === 'DE' => '60',
				self::isEuCountry($buyerCountry) => '21',
				default => '45',
			},
			'E' => '48',
			default => null,
		};
	}

	public function getDownPaymentTiming(string $category, string $buyerCountry): string {
		return match (true) {
			// Fields 41 and 21: § 18b S. 2 and 3 UStG; guide to the UStVA 2026, lines 19 and 35: the total when performed
			$category === 'K' => 'final',
			// Field 43: same guide, line 22, "Anzahlungen zu steuerfreien Umsätzen". Line 23 (field 48) says the same,
			// but the only exempt invoices (E) are those of small businesses, which do not belong there
			$category === 'G' => 'final',
			// Field 45: the general part of the guide asks for down payments only for taxable turnover
			$category === 'AE' && $buyerCountry !== 'DE' => 'final',
			// § 13 Abs. 1 Nr. 1 lit. a S. 4 UStG, for field 60 § 13b Abs. 4 S. 2 UStG
			default => 'payment',
		};
	}

	public function correctsVatWhenRefunded(): bool {
		// UStAE 17.1 Abs. 2 S. 3 (13 Nov 2026), BFH V R 56/06 and XI R 5/23. §§ 18a and 18b UStG
		// refer to § 17 UStG for supplies and services to other EU countries.
		return true;
	}

	public function taxesOpenInvoicesOnChange(): bool {
		// § 20 S. 3 UStG, UStAE 13.6 Abs. 3
		return false;
	}

	public function getTravelAllowance(DateTimeImmutable $start, DateTimeImmutable $end): array {
		// § 9 Abs. 4a EStG: EUR 14 for more than 8 h on one day and for the day of
		// arrival and departure, EUR 28 per full day of absence. Mileage EUR 0.30/km
		// (§ 9 Abs. 1 Nr. 4a EStG). Rates to be reviewed every year.
		$days = (int)$start->setTime(0, 0)->diff($end->setTime(0, 0))->days;
		if ($days === 0) {
			$hours = ($end->getTimestamp() - $start->getTimestamp()) / 3600;
			$perDiem = $hours > 8 ? 1400 : 0;
		} else {
			$perDiem = 2 * 1400 + ($days - 1) * 2800;
		}
		return [
			'kmRateCents' => 30,
			'perDiemCents' => $perDiem,
			'note' => 'Verpflegungsmehraufwand: EUR 14 bei mehr als 8 Stunden und für An- und Abreisetag, EUR 28 je vollem Tag; Kürzung bei gestellten Mahlzeiten nicht berücksichtigt. Kilometerpauschale nur für Fahrzeuge im Privatvermögen.',
		];
	}

	public function getCashBasisRules(bool $smallBusiness): array {
		// Anlage EÜR uses the gross method; line numbers change every year,
		// so only labels are given. Review with a tax advisor.
		return [
			'incomeField' => $smallBusiness
				? 'Betriebseinnahmen als umsatzsteuerlicher Kleinunternehmer'
				: 'Umsatzsteuerpflichtige Betriebseinnahmen',
			'vatMethod' => $smallBusiness ? 'net' : 'gross',
			'vatIncomeField' => $smallBusiness ? '' : 'Vereinnahmte Umsatzsteuer',
			'inputTaxField' => $smallBusiness ? '' : 'Gezahlte Vorsteuerbeträge',
			'taxFreeField' => $smallBusiness ? '' : 'Umsatzsteuerfreie und nicht umsatzsteuerbare Betriebseinnahmen',
			// Paid after the change to VAT, or before it in the same year
			'smallBusinessField' => $smallBusiness ? '' : 'Betriebseinnahmen als umsatzsteuerlicher Kleinunternehmer',
			// Small businesses too: they owe VAT as recipients (§ 13b UStG)
			'vatPaidField' => 'An das Finanzamt gezahlte und ggf. verrechnete Umsatzsteuer (Kz 186)',
			'vatRefundField' => 'Vom Finanzamt erstattete und ggf. verrechnete Umsatzsteuer (Kz 141)',
			'vatNetted' => false,
			'vatTenDays' => true,
			// § 11 Abs. 2 S. 2 EStG, H 11 EStH; due and paid in these days (BFH X R 2/21)
			'turnOfYearDays' => 10,
			'turnOfYearByDueDate' => false,
		];
	}

	/** § 15 Abs. 1 S. 1 Nr. 1 UStG: service and invoice are enough, also with taxation on payment */
	public function inputTaxNeedsPayment(): bool {
		return false;
	}

	public function getExpenseFormFields(): array {
		return [
			'goods' => 'Waren, Rohstoffe und Hilfsstoffe',
			'subcontractors' => 'Bezogene Fremdleistungen',
			'staff' => 'Ausgaben für eigenes Personal',
			'depreciation' => 'AfA',
			'low_value_assets' => 'Geringwertige Wirtschaftsgüter',
			'maintenance' => 'Instandhaltung / Erhaltungsaufwand',
			'travel' => 'Reisekosten / Fahrtkosten',
			'vehicle' => 'Kfz-Kosten',
			'rent' => 'Miete / Pacht / Leasing',
			'commissions_licences' => 'Übrige unbeschränkt abziehbare Betriebsausgaben',
			'advertising' => 'Werbekosten',
			'entertainment' => 'Bewirtungsaufwendungen',
			'interest' => 'Schuldzinsen',
			'social_insurance' => 'Keine Betriebsausgabe (Sonderausgaben)',
			'office' => 'Arbeitsmittel / laufende EDV-Kosten',
			'telecom' => 'Telekommunikation',
			'insurance' => 'Versicherungen und Beiträge',
			'fees' => 'Gebühren und Beiträge',
			'other' => 'Übrige unbeschränkt abziehbare Betriebsausgaben',
		];
	}

	public function getSmallBusinessNote(string $language = 'de'): string {
		// Since 2025 small business turnover is tax-exempt; the invoice must
		// refer to the exemption. Wording is a common formula, not verbatim law.
		return $language === 'en'
			? 'No VAT is charged as a small business pursuant to § 19 German VAT Act (UStG).'
			: 'Gemäß § 19 UStG wird keine Umsatzsteuer berechnet (Steuerbefreiung für Kleinunternehmer).';
	}

	protected function exemptionNotes(): array {
		// § 14a Abs. 5 UStG prescribes "Steuerschuldnerschaft des Leistungsempfängers";
		// § 14a Abs. 3 UStG the VAT IDs for intra-Community supplies.
		return [
			'de' => [
				'AE' => 'Steuerschuldnerschaft des Leistungsempfängers.',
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

	public function hasProfitAllowances(): bool {
		return false;
	}

	/** Anlage EÜR 2026: lines 19 and 39 */
	public function getAssetFormFields(): array {
		return [
			'declining' => null,
			'bookValue' => 'Restbuchwerte der ausgeschiedenen Anlagegüter',
			'proceeds' => 'Veräußerung oder Entnahme von Anlagevermögen',
			'destroyedIsDepreciation' => false,
		];
	}

	/**
	 * Low-value assets up to EUR 800 net (§ 6 Abs. 2 EStG), first year by
	 * months (§ 7 Abs. 1 Satz 4 EStG). Declining balance (§ 7 Abs. 2 EStG)
	 * only for movable assets acquired in the periods the law allowed it:
	 * 2020–2022 (2.5 times linear, max 25 %), April–December 2024 (2 times,
	 * max 20 %) and July 2025 – December 2027 (3 times, max 30 %).
	 * The pool for assets of EUR 250–1,000 (Sammelposten) is not modelled.
	 */
	public function getInputTaxCorrection(): InputTaxCorrection {
		return new DeInputTaxCorrection();
	}

	public function getDepreciationRules(): DepreciationRules {
		return new DepreciationRules(
			80000,
			DepreciationRules::FIRST_YEAR_MONTHS,
			[
				['from' => '2020-01-01', 'to' => '2022-12-31', 'maxPercent' => 25, 'maxFactor' => 2.5, 'law' => '§ 7 Abs. 2 EStG'],
				['from' => '2024-04-01', 'to' => '2024-12-31', 'maxPercent' => 20, 'maxFactor' => 2.0, 'law' => '§ 7 Abs. 2 EStG'],
				['from' => '2025-07-01', 'to' => '2027-12-31', 'maxPercent' => 30, 'maxFactor' => 3.0, 'law' => '§ 7 Abs. 2 EStG'],
			],
			'§ 6 Abs. 2 EStG',
			'§ 7 Abs. 1 EStG',
			// Without the VAT even if it cannot be deducted (R 9b Abs. 2 EStR)
			true,
			electric: ['from' => '2025-07-01', 'to' => '2027-12-31', 'law' => '§ 7 Abs. 2a EStG'],
		);
	}

	/**
	 * Business entertainment for a business reason: 70 % deductible
	 * (§ 4 Abs. 5 Satz 1 Nr. 2 EStG), the input tax in full. Entertaining
	 * only employees (e.g. a company party) is fully deductible: choose
	 * another category for that.
	 */
	public function getLimitedExpenseShares(): array {
		return [
			'entertainment' => ['percent' => 70, 'law' => '§ 4 Abs. 5 Satz 1 Nr. 2 EStG'],
			// Own health and pension insurance is no business expense, but belongs into the income tax return
			'social_insurance' => ['percent' => 0, 'law' => 'Sonderausgaben, § 10 EStG'],
		];
	}

	/**
	 * § 14 Abs. 4 Nr. 1 UStG: name and full address of the recipient, except
	 * on invoices up to EUR 250 gross (§ 33 UStDV). Corrections refer to
	 * the invoice and are not held up.
	 */
	public function checkInvoice(InvoiceData $invoice): array {
		if ($invoice->type !== 'invoice' || $invoice->grossTotal->getMinor() <= 25000) {
			return [];
		}
		return self::missingBuyerAddress($invoice, 'required above EUR 250 gross, § 14 Abs. 4 UStG');
	}

	public function getRetentionYears(): int {
		return 10;
	}
}
