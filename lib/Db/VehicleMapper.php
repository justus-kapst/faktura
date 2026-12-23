<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<Vehicle>
 */
class VehicleMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_vehicles', Vehicle::class);
	}

	/**
	 * Case-insensitive search over plate and name, archived rows last.
	 *
	 * @return list<Vehicle>
	 */
	public function search(int $companyId, ?string $query, bool $includeArchived, int $limit = 500): array {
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
			$qb->andWhere($qb->expr()->orX($qb->expr()->iLike('plate', $like), $qb->expr()->iLike('name', $like)));
		}
		$qb->orderBy('archived', 'ASC')->addOrderBy('plate', 'ASC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findByKey(int $companyId, string $key): ?Vehicle {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('plate_key', $qb->createNamedParameter($key)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
