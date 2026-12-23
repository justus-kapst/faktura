<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<Customer>
 */
class CustomerMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_customers', Customer::class);
	}

	/**
	 * Case-insensitive search over the given columns, archived rows last.
	 *
	 * @return list<Customer>
	 */
	public function search(int $companyId, ?string $query, bool $includeArchived): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		if (!$includeArchived) {
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('archived'),
				$qb->expr()->eq('archived', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)),
			));
		}
		if ($query !== null && trim($query) !== '') {
			$like = $qb->createNamedParameter('%' . $this->db->escapeLikeParameter(mb_strtolower(trim($query))) . '%');
			$or = [];
			foreach (['name', 'customer_number', 'contact_name', 'email', 'city'] as $column) {
				$or[] = $qb->expr()->iLike($column, $like);
			}
			$qb->andWhere($qb->expr()->orX(...$or));
		}
		$qb->orderBy('archived', 'ASC')->addOrderBy('name', 'ASC');
		return $this->findEntities($qb);
	}
}
