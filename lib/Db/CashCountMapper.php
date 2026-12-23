<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<CashCount>
 */
class CashCountMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_cash_counts', CashCount::class);
	}

	/**
	 * @param string $from first day
	 * @param string $to day after the last day
	 * @return list<CashCount>
	 */
	public function findBetween(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('counted_on', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lt('counted_on', $qb->createNamedParameter($to)))
			->orderBy('counted_on', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** The count made by a request, if it got through before. */
	public function findByRequest(int $companyId, string $requestId): ?CashCount {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('request_key', $qb->createNamedParameter($requestId)));
		return $this->findEntities($qb)[0] ?? null;
	}
}
