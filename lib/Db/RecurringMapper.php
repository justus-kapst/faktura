<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<Recurring>
 */
class RecurringMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_recurring', Recurring::class);
	}

	/**
	 * Active profiles due on or before the given day, across all companies.
	 * Used only by the background job.
	 *
	 * @return list<Recurring>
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

	/**
	 * Schedules with an invoice that was created before the given time and is
	 * still not completed (marked with "?", see RecurringService::errors()).
	 *
	 * @return list<Recurring>
	 */
	public function findUncompleted(int $before, ?int $companyId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->like('last_error', $qb->createNamedParameter('[%?%] %')))
			->andWhere($qb->expr()->lt('last_run_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		if ($companyId !== null) {
			$qb->andWhere($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	public function findByTemplate(int $companyId, int $templateId): ?Recurring {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('template_id', $qb->createNamedParameter($templateId, IQueryBuilder::PARAM_INT)));
		$all = $this->findEntities($qb);
		return $all[0] ?? null;
	}
}
