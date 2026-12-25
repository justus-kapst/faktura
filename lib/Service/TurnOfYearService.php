<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\ExpensePart;
use OCA\Faktura\Db\ExpensePartMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\TurnOfYear;
use OCA\Faktura\FixedCost\SuggestionFinder;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Regularly recurring expenses paid shortly before or after the turn of the
 * year. In which year they count depends on facts Faktura does not know for
 * sure: in Austria on the day the payment was due, in Germany on the year it is
 * for, if it was due in these days too. So Faktura asks; until there is an
 * answer, the year of the payment counts. Input tax and exports are not affected.
 */
class TurnOfYearService {
	use TTransactional;

	/** Payments to the same supplier this far away show whether they are regular; a year and a bit */
	private const LOOK_AROUND = '400 days';
	/** Usually paid regularly (the examples in EStR 2000 Rz 4630) */
	private const REGULAR_CATEGORIES = ['rent', 'insurance', 'staff', 'interest'];
	/** Written off or counted when bought, whenever they are paid */
	private const ASSET_CATEGORIES = ['depreciation', 'low_value_assets'];

	public function __construct(
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $lines,
		private ExpensePartMapper $parts,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/**
	 * Expenses to ask about in the report of a year, at its beginning and end:
	 * from fixed costs, rent, insurance, wages and interest, suppliers paid
	 * regularly, and those with an answer.
	 *
	 * @return array{days: int, byDueDate: bool, open: int, expenses: list<array{id: int, number: ?string, supplierName: string, gross: int, paidOn: string, paidYear: int, otherYear: int, countYear: ?int, due: ?string, suggestedYear: ?int}>}
	 */
	public function forYear(int $companyId, int $year): array {
		$rules = $this->rules($companyId);
		$found = [];
		foreach ([$year, $year + 1] as $turn) {
			[$from, $to] = TurnOfYear::window($turn, $rules['turnOfYearDays']);
			array_push($found, ...$this->expenses->findPaidForExport($companyId, $from, (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d')));
		}
		$lines = $this->lines->findByExpenses($companyId, array_map(static fn (Expense $e): int => (int)$e->getId(), $found));
		$out = [];
		foreach ($found as $e) {
			$own = $lines[(int)$e->getId()] ?? [];
			$choice = $this->choice($e, $own, $rules);
			if ($choice === null || ($choice['countYear'] === null && !$this->mayRecur($e, $own, $choice, $rules))
				|| $this->expenses->countReversals($companyId, (int)$e->getId()) > 0) {
				continue;
			}
			// The choice is for the last payment; parts paid before count when they were paid
			$before = array_sum(array_map(static fn (ExpensePart $p): int => $p->getAmount(), $this->parts->findByExpense($companyId, (int)$e->getId())));
			$out[] = ['id' => (int)$e->getId(), 'number' => $e->getNumber(), 'supplierName' => $e->getSupplierName(), 'gross' => $e->getGrossTotal() - $before] + $choice;
		}
		usort($out, static fn (array $a, array $b): int => [$a['paidOn'], $a['id']] <=> [$b['paidOn'], $b['id']]);
		return [
			'days' => $rules['turnOfYearDays'], 'byDueDate' => $rules['turnOfYearByDueDate'],
			'open' => count(array_filter($out, static fn (array $r): bool => $r['countYear'] === null)),
			'expenses' => $out,
		];
	}

	/**
	 * The years to choose from for one expense, null if there is no choice.
	 *
	 * @param list<ExpenseLine> $lines
	 * @return ?array{paidOn: string, paidYear: int, otherYear: int, countYear: ?int, due: ?string, suggestedYear: ?int, days: int, byDueDate: bool}
	 */
	public function ofExpense(Expense $e, array $lines): ?array {
		if ($e->getStatus() !== 'booked' || $e->getPaidOn() === null || $this->expenses->countReversals($e->getCompanyId(), (int)$e->getId()) > 0) {
			return null;
		}
		$rules = $this->rules($e->getCompanyId());
		$choice = $this->choice($e, $lines, $rules);
		return $choice === null ? null : $choice + ['days' => $rules['turnOfYearDays'], 'byDueDate' => $rules['turnOfYearByDueDate']];
	}

	/**
	 * The user says in which year the expense counts, or takes the answer back
	 * (null). Not part of the booked content: neither the receipt nor the
	 * payment changes.
	 *
	 * @throws FinalizationException if there is nothing to choose
	 * @throws ValidationException
	 */
	public function choose(string $userId, int $companyId, int $id, ?int $year): void {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($userId, $companyId, $id, $year): void {
			$this->audit->lock($companyId);
			/** @var Expense $expense */
			$expense = $this->expenses->findInCompany($companyId, $id);
			$choice = $this->ofExpense($expense, $this->lines->findByExpense($companyId, $id));
			if ($choice === null) {
				throw new FinalizationException('count_year', 'The year can only be chosen for booked expenses paid shortly before or after the turn of the year.');
			}
			if ($year !== null && !in_array($year, [$choice['paidYear'], $choice['otherYear']], true)) {
				throw new ValidationException(['year' => 'Out of range']);
			}
			$before = $expense->getCountYear();
			if ($before === $year) {
				return;
			}
			$expense->setCountYear($year);
			$expense->setUpdatedAt($this->time->getTime());
			$this->expenses->update($expense);
			$this->audit->record($companyId, $userId, 'expense', $id, 'count_year', ['year' => $year, 'before' => $before]);
		}, $this->db);
	}

	/**
	 * @param list<ExpenseLine> $lines
	 * @param array{turnOfYearDays: int, turnOfYearByDueDate: bool} $rules
	 * @return ?array{paidOn: string, paidYear: int, otherYear: int, countYear: ?int, due: ?string, suggestedYear: ?int}
	 */
	private function choice(Expense $e, array $lines, array $rules): ?array {
		$paidOn = substr((string)$e->getPaidOn(), 0, 10);
		$other = TurnOfYear::otherYear($paidOn, $rules['turnOfYearDays']);
		if ($other === null || $e->getReversesId() !== null
			|| array_filter($lines, static fn (ExpenseLine $l): bool => in_array($l->getCategory(), self::ASSET_CATEGORIES, true)) !== []) {
			return null;
		}
		$paidYear = (int)substr($paidOn, 0, 4);
		$due = $e->getFixedCostDue() ?? $e->getDueOn();
		$due = $due !== null && $due !== '' ? substr($due, 0, 10) : null;
		// Austria: the year of the due day decides, if that is close to the turn of the year too
		$suggested = $rules['turnOfYearByDueDate'] && $due !== null && TurnOfYear::otherYear($due, $rules['turnOfYearDays']) !== null
			&& in_array((int)substr($due, 0, 4), [$paidYear, $other], true) ? (int)substr($due, 0, 4) : null;
		return ['paidOn' => $paidOn, 'paidYear' => $paidYear, 'otherYear' => $other, 'countYear' => $e->getCountYear(), 'due' => $due, 'suggestedYear' => $suggested];
	}

	/**
	 * Whether to ask without being asked to.
	 *
	 * @param list<ExpenseLine> $lines
	 * @param array{paidOn: string, paidYear: int, due: ?string, suggestedYear: ?int} $choice
	 * @param array{turnOfYearDays: int, turnOfYearByDueDate: bool} $rules
	 */
	private function mayRecur(Expense $e, array $lines, array $choice, array $rules): bool {
		// Due at another time of the year: the payment counts when it is made
		if ($choice['due'] !== null && (TurnOfYear::otherYear($choice['due'], $rules['turnOfYearDays']) === null || $choice['suggestedYear'] === $choice['paidYear'])) {
			return false;
		}
		if ($e->getFixedCostDue() !== null) {
			return true;
		}
		if (array_filter($lines, static fn (ExpenseLine $l): bool => in_array($l->getCategory(), self::REGULAR_CATEGORIES, true)) !== []) {
			return true;
		}
		$paidOn = new DateTimeImmutable($choice['paidOn']);
		$others = $this->expenses->findOfSupplier($e->getCompanyId(), $e->getSupplierVatId(), $e->getSupplierName(),
			$paidOn->modify('-' . self::LOOK_AROUND)->format('Y-m-d'), $paidOn->modify('+' . self::LOOK_AROUND)->format('Y-m-d'));
		return SuggestionFinder::find(array_map(static fn (Expense $o): array => [
			'key' => 'supplier', 'name' => $o->getSupplierName(), 'date' => substr((string)$o->getPaidOn(), 0, 10), 'amount' => $o->getGrossTotal(), 'source' => 'expense',
		], $others)) !== [];
	}

	/** @return array{turnOfYearDays: int, turnOfYearByDueDate: bool} */
	private function rules(int $companyId): array {
		$company = $this->companies->find($companyId);
		return $this->countries->get($company->getCountryCode())->getCashBasisRules((bool)$company->getSmallBusiness());
	}
}
