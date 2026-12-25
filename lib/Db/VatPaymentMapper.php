<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<VatPayment>
 */
class VatPaymentMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_vat_payments', VatPayment::class);
	}

	/** @return list<VatPayment> that count in the cash-basis summary of the year */
	public function findCountedIn(int $companyId, int $year): array {
		return $this->findByYear($companyId, $year, ['count_year']);
	}

	/** @return list<VatPayment> for a return of the year or counted in the year */
	public function findConcerning(int $companyId, int $year): array {
		return $this->findByYear($companyId, $year, ['count_year', 'vat_year']);
	}

	/**
	 * @param non-empty-list<string> $columns
	 * @return list<VatPayment>
	 */
	private function findByYear(int $companyId, int $year, array $columns): array {
		$qb = $this->db->getQueryBuilder();
		$value = $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT);
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(...array_map(static fn (string $c) => $qb->expr()->eq($c, $value), $columns)))
			->orderBy('paid_on', 'ASC')
			->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
}
