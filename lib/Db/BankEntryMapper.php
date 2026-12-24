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
	 * Which of the given fingerprints are already known for the company,
	 * and the own bank account of the stored entry (0: unknown).
	 *
	 * @param list<string> $fingerprints
	 * @return array<string, int>
	 */
	public function existingFingerprints(int $companyId, array $fingerprints): array {
		$known = [];
		foreach (array_chunk($fingerprints, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('fingerprint', 'bank_account_id')
				->from($this->getTableName())
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('fingerprint', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			$result = $qb->executeQuery();
			while (($row = $result->fetch()) !== false) {
				$known[(string)$row['fingerprint']] = (int)$row['bank_account_id'];
			}
			$result->closeCursor();
		}
		return $known;
	}

	/** Whether a booked entry has this fingerprint (its payments are undone there). */
	public function isBooked(int $companyId, string $fingerprint): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('fingerprint', $qb->createNamedParameter($fingerprint)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(BankEntry::STATUS_BOOKED)));
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/** Back to "To assign" */
	public function reopenBooked(int $companyId, string $fingerprint): void {
		$qb = $this->db->getQueryBuilder();
		$null = $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL);
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter(BankEntry::STATUS_OPEN))
			->set('customer_id', $null)
			->set('resolved_by', $null)
			->set('resolved_at', $null)
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('fingerprint', $qb->createNamedParameter($fingerprint)))
			->executeStatement();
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

	/**
	 * Open entries come (nearly) all: they wait for the user, and reminders
	 * wait for them.
	 *
	 * @return list<BankEntry> newest booking first
	 */
	public function findByStatus(int $companyId, string $status): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)))
			->orderBy('booking_date', 'DESC')->addOrderBy('id', 'DESC')
			->setMaxResults($status === BankEntry::STATUS_OPEN ? 5000 : 500);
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

	/** @return list<BankEntry> entries assigned to an expense */
	public function findByExpense(int $companyId, int $expenseId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('expense_id', $qb->createNamedParameter($expenseId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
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
