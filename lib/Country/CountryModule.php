<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Country;

use DateTimeImmutable;
use OCA\Faktura\EInvoice\InvoiceData;

/**
 * Everything that differs between countries lives behind this interface.
 * The core must never contain country-specific constants.
 *
 * Phase 1 covers VAT and invoicing; mileage, per diems, tax form codes and
 * export formats will be added in later phases.
 */
interface CountryModule {
	/** ISO 3166-1 alpha-2 code, e.g. "AT". */
	public function getCode(): string;

	/**
	 * Domestic VAT rates valid on the given date (date of supply).
	 *
	 * @return list<VatRate>
	 */
	public function getVatRates(DateTimeImmutable $date): array;

	/** Default note printed on invoices of small businesses (no VAT charged). */
	public function getSmallBusinessNote(string $language = 'de'): string;

	/**
	 * Note required on the invoice for a VAT category without tax (BT-120),
	 * e.g. reverse charge. Null for categories that need no note.
	 */
	public function getExemptionNote(string $category, string $language = 'de'): ?string;

	/** Name of the VAT ID on documents, e.g. "UID" (AT) or "USt-IdNr." (DE). */
	public function getVatIdLabel(string $language = 'de'): string;

	/** Minimum retention period for invoices and receipts, in years. */
	public function getRetentionYears(): int;

	/**
	 * Turnover limits of the small business scheme in EUR (decimal strings):
	 * "previous" for the previous calendar year, "current" for the current
	 * one. Above "current" the scheme ends with the turnover that crosses it.
	 * "founding" is the limit of the year the business starts, null: "current".
	 *
	 * @return array{previous: string, current: string, founding: ?string, note: string}
	 */
	public function getSmallBusinessLimits(): array;

	/** Whether the turnover for these limits is what was received in the year, instead of what was supplied. */
	public function countsSmallBusinessTurnoverWhenPaid(): bool;

	/**
	 * Tax form field for each expense category of the cash-basis summary
	 * (AT: Kennzahl of the Beilage E 1a, DE: line label of the Anlage EÜR).
	 *
	 * @return array<string, string> category key => form field
	 */
	public function getExpenseFormFields(): array;

	/**
	 * Tax form fields for what happens to fixed assets, besides the category
	 * "depreciation" of getExpenseFormFields().
	 *
	 * @return array{declining: ?string, bookValue: string, proceeds: string, destroyedIsDepreciation: bool}
	 *                                                                                                       declining: field of its own for declining balance; destroyedIsDepreciation:
	 *                                                                                                       the book value of a destroyed or stolen asset is depreciation, not a disposal
	 */
	public function getAssetFormFields(): array;

	/** Whether Asset\ProfitAllowances (Investitionsfreibetrag, Grundfreibetrag) apply. */
	public function hasProfitAllowances(): bool;

	/** Depreciation of fixed assets: low-value limit, first-year rule, declining-balance periods. */
	public function getDepreciationRules(): \OCA\Faktura\Asset\DepreciationRules;

	/** Input tax of assets when the company changes between small business and VAT. */
	public function getInputTaxCorrection(): \OCA\Faktura\Asset\InputTaxCorrection;

	/**
	 * Expense categories that are only partly deductible for income tax,
	 * e.g. business entertainment (AT 50 %, DE 70 %). The cash-basis summary
	 * counts only this share as expense; the input tax stays deductible.
	 *
	 * @return array<string, array{percent: int, law: string}> category key => deductible share in percent, legal basis
	 */
	public function getLimitedExpenseShares(): array;

	/**
	 * Expense categories whose input tax is usually not deductible, so that
	 * it is only deducted when the user says so (AT: cars).
	 *
	 * @return array<string, string> category key => legal basis
	 */
	public function getNoInputTaxCategories(): array;

	/**
	 * Cash-basis income: form field of the operating income and how VAT is
	 * treated ("net": VAT is neither income nor expense, AT net method;
	 * "gross": received VAT is income and paid input tax is an expense, DE EÜR).
	 *
	 * @return array{incomeField: string, vatMethod: 'net'|'gross', vatIncomeField: string, inputTaxField: string, taxFreeField: string, smallBusinessField: string, vatPaidField: string, vatRefundField: string, vatNetted: bool, vatTenDays: bool, turnOfYearDays: int, turnOfYearByDueDate: bool} taxFreeField: own field for income without VAT, empty = none; smallBusinessField: own field for income from the time as a small business in a year that also has other income, empty = none; vatPaidField, vatRefundField: VAT paid to and refunded by the tax office, empty = does not count; vatNetted: only the balance of the year is entered; vatTenDays: a payment by 10 January may count in the year before; turnOfYearDays: how far from 1 January a recurring payment may count in the other year; turnOfYearByDueDate: the year in which it was due decides, otherwise the year it is for
	 */
	public function getCashBasisRules(bool $smallBusiness): array;

	/** Whether a company whose own VAT is due on payment deducts input tax only once it has paid, too. */
	public function inputTaxNeedsPayment(): bool;

	/** @return list<string> domestic VAT rates in percent, today's and recent former ones */
	public function getKnownVatRates(): array;

	/**
	 * Advance VAT return form (AT: U 30, DE: UStVA): fields in form order
	 * and the special fields. Labels carry the field number. The
	 * invoiceDateFields follow the invoice date also with cash basis. The
	 * writeOffField repeats what uncollectible invoices took off the fields.
	 * The inputTaxCorrectionField takes corrections of input tax of earlier
	 * years, less than zero if it is paid back.
	 *
	 * @return array{form: string, fields: array<string, string>, totalField: ?string, correctionField: ?string, invoiceDateFields: list<string>, inputTaxField: string, inputTaxCorrectionField: string, payableField: string, writeOffField?: string}
	 */
	public function getVatReturnForm(): array;

	/**
	 * VAT return for the whole year (AT: U 1, DE: USt 2 A), in the shape and
	 * with the field keys of getVatReturnForm(); only the labels carry the
	 * numbers of the annual form. In addition:
	 * - smallBusinessField: exempt turnover of a small business
	 * - earlierYearsField: VAT of reductions (credit notes, cash discounts) of
	 *   what was taxed in earlier years; null if they lower the turnover
	 * - inputTaxRepaidField: own field for corrections of input tax that are paid back
	 *
	 * @return array{form: string, fields: array<string, string>, totalField: ?string, correctionField: ?string, invoiceDateFields: list<string>, inputTaxField: string, inputTaxCorrectionField: string, payableField: string, smallBusinessField: string, earlierYearsField: ?string, inputTaxRepaidField?: string, writeOffField?: string}
	 */
	public function getVatAnnualForm(int $year): array;

	/**
	 * Field of the VAT return a document tax line belongs to, or null when
	 * it is not reported there (e.g. EU services, only in the EC sales list).
	 */
	public function getVatReturnField(string $category, int $rateE6, string $buyerCountry): ?string;

	/**
	 * When a down payment is reported in the VAT return: "payment" (when it is
	 * paid), "final" (in full with the final invoice) or "ask" (the official
	 * sources do not name the case: when it is paid, unless the user chooses
	 * another month).
	 *
	 * @return 'payment'|'final'|'ask'
	 */
	public function getDownPaymentTiming(string $category, string $buyerCountry): string;

	/**
	 * Whether a credit note for an invoice that was already paid lowers turnover
	 * and VAT only when the money is paid back, for everything that is reported
	 * by the invoice. What was still open is lowered with the credit note.
	 */
	public function correctsVatWhenRefunded(): bool;

	/**
	 * Whether invoices that are still unpaid when the company changes from VAT
	 * on payments received to VAT on invoices issued are taxed in the first
	 * period after the change. Otherwise they are still taxed when paid.
	 */
	public function taxesOpenInvoicesOnChange(): bool;

	/**
	 * Flat travel allowances for business trips of the owner, valid on the
	 * trip date: mileage per km by car and the per diem for the absence.
	 *
	 * @return array{kmRateCents: int, perDiemCents: int, note: string}
	 *                                                                  perDiemCents is the computed allowance for the whole trip
	 */
	public function getTravelAllowance(DateTimeImmutable $start, DateTimeImmutable $end): array;

	/**
	 * Country-specific mandatory data checked before an invoice is finalized.
	 *
	 * @return array<string, string> missing field key => description
	 */
	public function checkInvoice(InvoiceData $invoice): array;
}
