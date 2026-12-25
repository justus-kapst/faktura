<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\ExpensePart;
use OCA\Faktura\Db\ExpensePartMapper;
use OCA\Faktura\Expense\ExpenseCalculator;

/**
 * Splits an expense paid in parts into one expense per payment, each with its
 * share of every line. The reports count these like any other expense, on the
 * day of their payment. The last one is what the parts left open; it has no
 * payment day as long as that is not paid. Nothing of this is stored.
 */
class ExpenseParts {
	public function __construct(
		private ExpensePartMapper $parts,
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $lines,
		private CompanyMapper $companies,
	) {
	}

	/**
	 * Booked expenses, or their parts, that count in the year for the
	 * cash-basis summary, by day of payment.
	 *
	 * @return list<Expense>
	 */
	public function countingIn(int $companyId, int $year): array {
		$whole = $this->expenses->findBookedPaidIn($companyId, $year);
		$ids = array_map(static fn (Expense $e): int => (int)$e->getId(), $whole);
		$others = array_values(array_unique(array_map(static fn (ExpensePart $p): int => $p->getExpenseId(),
			$this->parts->findPaidBetween($companyId, $year . '-01-01', ($year + 1) . '-01-01'))));
		$others = array_map(fn (int $id): Expense => $this->expenses->findInCompany($companyId, $id), array_diff($others, $ids));
		$counting = array_flip($ids);
		// The year chosen for a payment around the turn of the year is that of the last one
		$found = array_filter($this->split($companyId, [...$whole, ...$others]), static fn (Expense $e): bool => $e->isPart
			? (int)substr((string)$e->getPaidOn(), 0, 4) === $year
			: isset($counting[(int)$e->getId()]));
		usort($found, static fn (Expense $a, Expense $b): int => [$a->getPaidOn(), $a->getId()] <=> [$b->getPaidOn(), $b->getId()]);
		return $found;
	}

	/**
	 * Booked expenses and reversals, or their parts, paid in [from, to).
	 *
	 * @return list<Expense>
	 */
	public function paidBetween(int $companyId, string $from, string $to): array {
		$found = $this->expenses->findPaidForExport($companyId, $from, $to);
		$ids = array_flip(array_map(static fn (Expense $e): int => (int)$e->getId(), $found));
		foreach ($this->parts->findPaidBetween($companyId, $from, $to) as $part) {
			if (!isset($ids[$part->getExpenseId()])) {
				$ids[$part->getExpenseId()] = true;
				$found[] = $this->expenses->findInCompany($companyId, $part->getExpenseId());
			}
		}
		return array_values(array_filter($this->split($companyId, $found),
			static fn (Expense $e): bool => $e->getPaidOn() !== null && substr($e->getPaidOn(), 0, 10) >= $from && substr($e->getPaidOn(), 0, 10) < $to));
	}

	/**
	 * Expenses without part payments stay as they are.
	 *
	 * @param list<Expense> $expenses
	 * @return list<Expense> those of parts have their lines in $lines
	 */
	public function split(int $companyId, array $expenses): array {
		$parts = $this->parts->findByExpenses($companyId, array_map(static fn (Expense $e): int => (int)$e->getId(), $expenses));
		if ($parts === []) {
			return $expenses;
		}
		$lines = $this->lines->findByExpenses($companyId, array_keys($parts));
		$smallBusiness = (bool)$this->companies->find($companyId)->getSmallBusiness();
		$out = [];
		foreach ($expenses as $expense) {
			$id = (int)$expense->getId();
			array_push($out, ...(isset($parts[$id]) ? self::splitOne($expense, $lines[$id] ?? [], $parts[$id], $smallBusiness) : [$expense]));
		}
		return $out;
	}

	/**
	 * Lines of expenses, for those of split() their share.
	 *
	 * @param list<Expense> $expenses
	 * @return callable(Expense): list<ExpenseLine>
	 */
	public function linesOf(int $companyId, array $expenses): callable {
		$whole = array_filter($expenses, static fn (Expense $e): bool => $e->lines === null);
		$lines = $this->lines->findByExpenses($companyId, array_values(array_map(static fn (Expense $e): int => (int)$e->getId(), $whole)));
		return static fn (Expense $e): array => $e->lines ?? $lines[(int)$e->getId()] ?? [];
	}

	/**
	 * @param list<ExpenseLine> $lines
	 * @param non-empty-list<ExpensePart> $parts
	 * @return non-empty-list<Expense>
	 */
	public static function splitOne(Expense $expense, array $lines, array $parts, bool $smallBusiness): array {
		$gross = $expense->getGrossTotal();
		$withoutInputTax = ExpenseCalculator::withoutInputTax($expense, $lines, $smallBusiness);
		$covered = 0;
		$given = array_fill(0, count($lines), ['net' => 0, 'tax' => 0]);
		$out = [];
		foreach ([...$parts, null] as $part) {
			// Rounded up to here, so that the shares add up to the expense
			$covered = $part === null ? $gross : $covered + $part->getAmount();
			$share = clone $expense;
			$share->lines = [];
			$net = $tax = $deductible = 0;
			foreach ($lines as $i => $line) {
				$copy = clone $line;
				$sum = self::shareOf($line->getNet() + $line->getTax(), $covered, $gross);
				$netUntil = self::shareOf($line->getNet(), $covered, $gross);
				$copy->setNet($netUntil - $given[$i]['net']);
				$copy->setTax($sum - $netUntil - $given[$i]['tax']);
				$given[$i] = ['net' => $netUntil, 'tax' => $sum - $netUntil];
				$share->lines[] = $copy;
				$net += $copy->getNet();
				$tax += $copy->getTax();
				$deductible += ExpenseCalculator::deductibleTax($copy->getTax(), (bool)$copy->getDeductible(), $copy->getPrivatePercentE6(), $withoutInputTax);
			}
			$share->setNetTotal($net);
			$share->setTaxTotal($tax);
			$share->setGrossTotal($net + $tax);
			$share->setDeductibleTax($deductible);
			if ($part !== null) {
				$share->isPart = true;
				$share->setPaidOn($part->getPaidOn());
				$share->setPaymentMethod($part->getMethod());
				$share->setPaidAt($part->getCreatedAt());
				$share->setCountYear(null);
			}
			$out[] = $share;
		}
		return $out;
	}

	private static function shareOf(int $amount, int $covered, int $gross): int {
		return $covered === $gross ? $amount : (int)round($amount * $covered / $gross);
	}
}
