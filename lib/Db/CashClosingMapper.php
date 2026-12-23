<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<CashClosing>
 */
class CashClosingMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_cash_closings', CashClosing::class);
	}

	/** @return array<string, CashClosing> by month, oldest first */
	public function findByMonth(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->orderBy('month', 'ASC');
		$closings = [];
		foreach ($this->findEntities($qb) as $closing) {
			$closings[$closing->getMonth()] = $closing;
		}
		return $closings;
	}

	public function findLast(int $companyId): ?CashClosing {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->orderBy('month', 'DESC')
			->setMaxResults(1);
		return $this->findEntities($qb)[0] ?? null;
	}
}
