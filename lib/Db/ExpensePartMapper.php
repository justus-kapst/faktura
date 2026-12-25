<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<ExpensePart>
 */
class ExpensePartMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_expense_parts', ExpensePart::class);
	}

	/** @return list<ExpensePart> of one expense, the oldest payment first */
	public function findByExpense(int $companyId, int $expenseId): array {
		return $this->findByExpenses($companyId, [$expenseId])[$expenseId] ?? [];
	}

	/**
	 * @param list<int> $expenseIds
	 * @return array<int, non-empty-list<ExpensePart>> by expense, the oldest payment first
	 */
	public function findByExpenses(int $companyId, array $expenseIds): array {
		$out = [];
		foreach (array_chunk($expenseIds, 500) as $chunk) {
			$qb = $this->ofCompany($companyId);
			$qb->andWhere($qb->expr()->in('expense_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($this->findEntities($qb) as $part) {
				$out[$part->getExpenseId()][] = $part;
			}
		}
		return $out;
	}

	/** @return list<ExpensePart> paid in [from, to) */
	public function findPaidBetween(int $companyId, string $from, string $to): array {
		$qb = $this->ofCompany($companyId);
		$qb->andWhere($qb->expr()->gte('paid_on', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lt('paid_on', $qb->createNamedParameter($to)));
		return $this->findEntities($qb);
	}

	/** @return list<ExpensePart> recorded after the time and paid until the day */
	public function findRecordedSince(int $companyId, int $since, string $until): array {
		$qb = $this->ofCompany($companyId);
		$qb->andWhere($qb->expr()->gt('created_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('paid_on', $qb->createNamedParameter($until)));
		return $this->findEntities($qb);
	}

	private function ofCompany(int $companyId): IQueryBuilder {
		$qb = $this->db->getQueryBuilder();
		return $qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->orderBy('paid_on', 'ASC')
			->addOrderBy('id', 'ASC');
	}
}
