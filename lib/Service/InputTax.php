<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseMapper;

/**
 * When the input tax of an expense counts. With the service and the invoice,
 * so by receipt date (AT and DE); in Austria, for companies whose own VAT is
 * due when they are paid (Ist-Besteuerung), only once the invoice is paid as
 * well (§ 12 Abs. 1 Z 1 lit. a UStG 1994). That does not apply in years after
 * one with a turnover above EUR 2,000,000; the user enters these years, as
 * Faktura may not know the whole turnover.
 *
 * Used by the VAT return and the booking export, so both contain the same.
 */
class InputTax {
	/** Booked since the payment matters; older expenses keep the receipt date, their returns are filed */
	public const RULE = 1;
	/** Turnover of the previous year, in cents, above which the receipt date decides all the same (UStR 2000 Rz 1819) */
	public const TURNOVER_BY_RECEIPT = 200000000;

	public function __construct(
		private ExpenseMapper $expenses,
		private CountryRegistry $countries,
		private ExpenseParts $parts,
	) {
	}

	/** Whether the company deducts input tax only when it has paid, for receipts of that day. */
	public function needsPayment(Company $company, string $day): bool {
		return !in_array(substr($day, 0, 4), explode(', ', (string)$company->getInputTaxYears()), true)
			&& TaxHistory::cashBasisOn($company, $day) && $this->countries->get($company->getCountryCode())->inputTaxNeedsPayment();
	}

	/**
	 * The method on the receipt date decides. Deducted by receipt date, the
	 * payment does not count again after a change to VAT when paid; what is
	 * unpaid on a change to VAT by invoice date counts on that day (UStR 2000
	 * Rz 2481).
	 *
	 * @return ?string "Y-m-d", null as long as the payment is missing
	 */
	public function day(Company $company, Expense $expense): ?string {
		$received = $expense->taxDate();
		if ($expense->getReversesId() !== null || $expense->getInputTaxRule() === null || !$this->needsPayment($company, $received)) {
			return $received;
		}
		$paid = $expense->getPaidOn() === null ? null : max($received, substr($expense->getPaidOn(), 0, 10));
		// The next change after a day under Ist is one to Soll
		$change = array_values(array_filter(TaxHistory::cashBasisChanges($company), static fn (string $c): bool => $c > $received))[0] ?? null;
		return $paid === null || $change === null ? $paid ?? $change : min($paid, $change);
	}

	/** Whether the input tax counts because the method changed while the expense was unpaid. */
	public function countsByChange(Company $company, Expense $expense): bool {
		$day = $this->day($company, $expense);
		return $expense->getReversesId() === null && $day !== null && $day !== $expense->taxDate()
			&& ($expense->getPaidOn() === null || $day < substr($expense->getPaidOn(), 0, 10));
	}

	/**
	 * Booked expenses whose input tax counts in [from, to).
	 *
	 * @return list<Expense>
	 */
	public function between(Company $company, string $from, string $to): array {
		$companyId = (int)$company->getId();
		$found = $this->expenses->findForInputTax($companyId, $from, $to);
		if (!$this->mayNeedPayment($company)) {
			return $found;
		}
		$found = [...array_filter($found, static fn (Expense $e): bool => $e->getReversesId() !== null), ...$this->expenses->findForInputTaxByPayment($companyId, $from, $to)];
		$found = array_filter($this->byPayment($company, $found), function (Expense $e) use ($company, $from, $to): bool {
			$day = $this->day($company, $e);
			return $day !== null && $day >= $from && $day < $to;
		});
		usort($found, static fn (Expense $a, Expense $b): int => $a->getId() <=> $b->getId());
		return $found;
	}

	/**
	 * Splits what was paid in parts, where the input tax counts by payment:
	 * each part has its share (UStR 2000 Rz 1819).
	 *
	 * @param list<Expense> $expenses
	 * @return list<Expense>
	 */
	private function byPayment(Company $company, array $expenses): array {
		$whole = $split = [];
		foreach ($expenses as $e) {
			if ($e->getReversesId() === null && $e->getInputTaxRule() !== null && $this->needsPayment($company, $e->taxDate())) {
				$split[] = $e;
			} else {
				$whole[] = $e;
			}
		}
		return [...$whole, ...$this->parts->split((int)$company->getId(), $split)];
	}

	/** Whether there is any day on which the company deducts only what is paid. */
	private function mayNeedPayment(Company $company): bool {
		return ($company->getVatCashBasis() || TaxHistory::cashBasisChanges($company) !== [])
			&& $this->countries->get($company->getCountryCode())->inputTaxNeedsPayment();
	}

	/**
	 * Expenses with a receipt date before the day whose input tax does not
	 * count before it, because they were not paid by then.
	 *
	 * @return list<Expense>
	 */
	public function waiting(Company $company, string $to): array {
		if (!$this->mayNeedPayment($company)) {
			return [];
		}
		return array_values(array_filter($this->byPayment($company, $this->expenses->findForInputTaxByPayment((int)$company->getId(), $to, $to)),
			fn (Expense $e): bool => $e->getDeductibleTax() !== 0 && $e->getPaymentMethod() !== \OCA\Faktura\Db\Payment::OFFSET
				&& (($day = $this->day($company, $e)) === null || $day >= $to)));
	}
}
