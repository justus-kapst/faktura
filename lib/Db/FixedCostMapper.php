<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<FixedCost>
 */
class FixedCostMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_fixed_costs', FixedCost::class);
	}

	/** @return list<FixedCost> active ones of a company */
	public function findActive(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('active', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Active fixed costs whose next period is due on or before the given
	 * day, across all companies. Used only by the background job.
	 *
	 * @return list<FixedCost>
	 */
	public function findDue(string $today, ?int $companyId = null, int $limit = 100): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('active', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->andWhere($qb->expr()->isNotNull('next_date'))
			->andWhere($qb->expr()->lte('next_date', $qb->createNamedParameter($today)))
			->andWhere($qb->expr()->orX($qb->expr()->isNull('end_date'), $qb->expr()->lte('next_date', 'end_date')))
			->orderBy('next_date', 'ASC')
			->setMaxResults($limit);
		if ($companyId !== null) {
			$qb->andWhere($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	/** @return list<FixedCost> active ones with a contract end, across companies (background job) */
	public function findWithContract(?int $companyId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('active', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->andWhere($qb->expr()->isNotNull('contract_end'))
			->orderBy('id', 'ASC')
			->setMaxResults(5000);
		if ($companyId !== null) {
			$qb->andWhere($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * Fixed-cost drafts without receipt due before the day, counted per
	 * company and user of the fixed cost (background job).
	 *
	 * @return list<array{0: int, 1: string, 2: int}> company id, user id, count
	 */
	public function findWithMissingReceipts(string $dueBefore, ?int $companyId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('e.company_id', 'f.run_as')
			->selectAlias($qb->func()->count('e.id'), 'missing')
			->from('faktura_expenses', 'e')
			->innerJoin('e', $this->getTableName(), 'f', $qb->expr()->andX(
				$qb->expr()->eq('f.id', 'e.fixed_cost_id'),
				$qb->expr()->eq('f.company_id', 'e.company_id'),
			))
			->where($qb->expr()->eq('e.status', $qb->createNamedParameter('draft')))
			->andWhere($qb->expr()->isNull('e.file_id'))
			->andWhere($qb->expr()->lt('e.fixed_cost_due', $qb->createNamedParameter($dueBefore)))
			->groupBy('e.company_id', 'f.run_as');
		if ($companyId !== null) {
			$qb->andWhere($qb->expr()->eq('e.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		}
		$out = [];
		$result = $qb->executeQuery();
		while (($row = $result->fetch()) !== false) {
			$out[] = [(int)$row['company_id'], (string)$row['run_as'], (int)$row['missing']];
		}
		$result->closeCursor();
		return $out;
	}
}
