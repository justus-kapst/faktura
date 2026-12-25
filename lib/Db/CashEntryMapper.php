<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCA\Faktura\CashBook\CashTypes;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<CashEntry>
 */
class CashEntryMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_cash_entries', CashEntry::class);
	}

	/**
	 * Entries in book order: by day, within a day in the order recorded.
	 *
	 * @param string $from first day
	 * @param ?string $to day after the last day, null = no end
	 * @return list<CashEntry>
	 */
	public function findBetween(int $companyId, string $from, ?string $to = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('entry_date', $qb->createNamedParameter($from)))
			->orderBy('entry_date', 'ASC')->addOrderBy('id', 'ASC');
		if ($to !== null) {
			$qb->andWhere($qb->expr()->lt('entry_date', $qb->createNamedParameter($to)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * Entries dated on or before the day that were recorded at that time or later.
	 *
	 * @return list<CashEntry> in the order recorded
	 */
	public function findRecordedSince(int $companyId, string $date, int $time): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('entry_date', $qb->createNamedParameter($date)))
			->andWhere($qb->expr()->gte('created_at', $qb->createNamedParameter($time, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** Sum of all entries before the day, in cents. */
	public function sumBefore(int $companyId, string $date): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('amount'))
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('entry_date', $qb->createNamedParameter($date)));
		$result = $qb->executeQuery();
		$sum = (int)$result->fetchOne();
		$result->closeCursor();
		return $sum;
	}

	/**
	 * Entries that count as income or expense on their own: cash income
	 * without an invoice and differences of cash counts, reversals included.
	 *
	 * @param string $to day after the last day
	 * @return list<CashEntry>
	 */
	public function findProfitAndLoss(int $companyId, string $from, string $to): array {
		return array_values(array_filter($this->findBetween($companyId, $from, $to),
			static fn (CashEntry $e): bool => in_array($e->getType(), [CashTypes::INCOME, CashTypes::DIFFERENCE], true)));
	}

	/** Cash income without an invoice in the year, gross in cents. */
	public function sumIncomeForYear(int $companyId, int $year): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('amount'))
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(CashTypes::INCOME)))
			->andWhere($qb->expr()->gte('entry_date', $qb->createNamedParameter(sprintf('%04d-01-01', $year))))
			->andWhere($qb->expr()->lt('entry_date', $qb->createNamedParameter(sprintf('%04d-01-01', $year + 1))));
		$result = $qb->executeQuery();
		$sum = (int)$result->fetchOne();
		$result->closeCursor();
		return $sum;
	}

	public function countAll(int $companyId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$n = (int)$result->fetchOne();
		$result->closeCursor();
		return $n;
	}

	public function findByPayment(int $companyId, int $paymentId): ?CashEntry {
		return $this->findOneBy($companyId, 'payment_id', $paymentId);
	}

	public function findByExpense(int $companyId, int $expenseId): ?CashEntry {
		return $this->findOneBy($companyId, 'expense_id', $expenseId);
	}

	/** The entry that reverses the given one. */
	public function findReversalOf(int $companyId, int $entryId): ?CashEntry {
		return $this->findOneBy($companyId, 'reverses_id', $entryId);
	}

	/** @return list<int> payments of a document that are in the cash book */
	public function paymentIdsOfDocument(int $companyId, int $documentId): array {
		return $this->ids($companyId, 'payment_id', 'document_id', $documentId);
	}

	/** @return list<int> entries that have been reversed */
	public function reversedIds(int $companyId): array {
		return $this->ids($companyId, 'reverses_id');
	}

	/** @return array<int, string> number per entry id */
	public function numbers(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('id', 'number')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$numbers = [];
		while ($row = $result->fetch()) {
			$numbers[(int)$row['id']] = (string)$row['number'];
		}
		$result->closeCursor();
		return $numbers;
	}

	/** @return list<int> */
	private function ids(int $companyId, string $column, ?string $where = null, int $value = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select($column)
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull($column));
		if ($where !== null) {
			$qb->andWhere($qb->expr()->eq($where, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT)));
		}
		$result = $qb->executeQuery();
		$ids = array_map('intval', $result->fetchAll(\PDO::FETCH_COLUMN));
		$result->closeCursor();
		return $ids;
	}

	private function findOneBy(int $companyId, string $column, int $value): ?CashEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** The entry made by a request, if it got through before. */
	public function findByRequest(int $companyId, string $requestId): ?CashEntry {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('request_key', $qb->createNamedParameter($requestId)));
		return $this->findEntities($qb)[0] ?? null;
	}
}
