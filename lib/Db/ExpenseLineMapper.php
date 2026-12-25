<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<ExpenseLine>
 */
class ExpenseLineMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_expense_lines', ExpenseLine::class);
	}

	/** @return list<ExpenseLine> */
	public function findByExpense(int $companyId, int $expenseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('expense_id', $qb->createNamedParameter($expenseId, IQueryBuilder::PARAM_INT)))
			->orderBy('position', 'ASC');
		return $this->findEntities($qb);
	}

	public function usesVehicle(int $companyId, string $plate): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('vehicle', $qb->createNamedParameter($plate)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	public function deleteByExpense(int $companyId, int $expenseId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('expense_id', $qb->createNamedParameter($expenseId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * @param list<int> $expenseIds
	 * @return array<int, list<ExpenseLine>> by expense id
	 */
	public function findByExpenses(int $companyId, array $expenseIds): array {
		$out = [];
		foreach (array_chunk($expenseIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from($this->getTableName())
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('expense_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('expense_id', 'ASC')->addOrderBy('position', 'ASC');
			foreach ($this->findEntities($qb) as $line) {
				$out[$line->getExpenseId()][] = $line;
			}
		}
		return $out;
	}

	/**
	 * The lines of the cash discounts taken when paying: a discount has the
	 * lines of its expense in the same order.
	 *
	 * @return array<int, ExpenseLine> by the id of the line they lower
	 */
	public function findDiscounts(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('d.*')
			->selectAlias('l.id', 'lowers_id')
			->from('faktura_expenses', 'e')
			->innerJoin('e', $this->getTableName(), 'd', $qb->expr()->eq('d.expense_id', 'e.id'))
			->innerJoin('e', $this->getTableName(), 'l', $qb->expr()->andX(
				$qb->expr()->eq('l.expense_id', 'e.discount_of_id'),
				$qb->expr()->eq('l.position', 'd.position'),
			))
			->where($qb->expr()->eq('e.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$lowers = (int)$row['lowers_id'];
			unset($row['lowers_id']);
			$out[$lowers] = $this->mapRowToEntity($row);
		}
		$result->closeCursor();
		return $out;
	}
}
