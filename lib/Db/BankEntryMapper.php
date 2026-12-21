<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<BankEntry>
 */
class BankEntryMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_bank_entries', BankEntry::class);
	}

	/**
	 * Which of the given fingerprints are already known for the company.
	 *
	 * @param list<string> $fingerprints
	 * @return array<string, true>
	 */
	public function existingFingerprints(int $companyId, array $fingerprints): array {
		$known = [];
		foreach (array_chunk($fingerprints, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('fingerprint')
				->from($this->getTableName())
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('fingerprint', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			$result = $qb->executeQuery();
			while (($row = $result->fetch()) !== false) {
				$known[(string)$row['fingerprint']] = true;
			}
			$result->closeCursor();
		}
		return $known;
	}

	/**
	 * Entries with a booking date in the range (inclusive), for the check
	 * for transactions imported before in another format.
	 *
	 * @return list<BankEntry>
	 */
	public function findBookedBetween(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('booking_date', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lte('booking_date', $qb->createNamedParameter($to . ' 23:59:59')))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<BankEntry> newest booking first */
	public function findByStatus(int $companyId, string $status, int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)))
			->orderBy('booking_date', 'DESC')->addOrderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Payer IBANs learned from booked entries, per customer.
	 *
	 * @return array<int, list<string>>
	 */
	public function knownIbansByCustomer(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct(['customer_id', 'counterparty_iban'])
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(BankEntry::STATUS_BOOKED)))
			->andWhere($qb->expr()->isNotNull('customer_id'))
			->andWhere($qb->expr()->isNotNull('counterparty_iban'));
		$result = $qb->executeQuery();
		$map = [];
		while (($row = $result->fetch()) !== false) {
			$map[(int)$row['customer_id']][] = (string)$row['counterparty_iban'];
		}
		$result->closeCursor();
		return $map;
	}

	/**
	 * Which of the given expenses a bank entry is linked to.
	 *
	 * @param list<int> $expenseIds
	 * @return list<int>
	 */
	public function linkedExpenseIds(int $companyId, array $expenseIds): array {
		if ($expenseIds === []) {
			return [];
		}
		$out = [];
		foreach (array_chunk($expenseIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('expense_id')
				->from($this->getTableName())
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('expense_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			while (($row = $result->fetch()) !== false) {
				$out[] = (int)$row['expense_id'];
			}
			$result->closeCursor();
		}
		return $out;
	}

	/** @return list<BankEntry> money out booked on or after the day, oldest first */
	public function findOutgoingSince(int $companyId, string $since, int $limit = 2000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('amount', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('booking_date', $qb->createNamedParameter($since)))
			->orderBy('booking_date', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}
}
