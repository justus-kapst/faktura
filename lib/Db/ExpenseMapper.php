<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<Expense>
 */
class ExpenseMapper extends CompanyScopedMapper {
	/** A draft saved this long after its creation was saved by a person */
	public const CHECKED_AFTER_SECONDS = 5;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_expenses', Expense::class);
	}

	/** @return list<Expense> newest first */
	public function search(int $companyId, ?string $status, ?int $year, ?int $limit = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		if ($status !== null) {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		if ($year !== null) {
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->andX(
					$qb->expr()->gte('paid_on', $qb->createNamedParameter(sprintf('%04d-01-01', $year))),
					$qb->expr()->lt('paid_on', $qb->createNamedParameter(sprintf('%04d-01-01', $year + 1))),
				),
				$qb->expr()->isNull('paid_on'),
			));
		}
		$qb->orderBy('id', 'DESC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Expenses a debit over this amount may have paid: not in cash, no
	 * reversal, and paid (or dated, if the payment is still open) in the period.
	 *
	 * @return list<Expense> newest first
	 */
	public function findByGross(int $companyId, int $gross, string $from, string $to, int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$e = $qb->expr();
		$between = static fn (string $column) => $e->andX($e->gte($column, $qb->createNamedParameter($from)), $e->lte($column, $qb->createNamedParameter($to . ' 23:59:59')));
		$qb->select('*')
			->from($this->getTableName())
			->where($e->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($e->eq('gross_total', $qb->createNamedParameter($gross, IQueryBuilder::PARAM_INT)))
			->andWhere($e->isNull('reverses_id'))
			->andWhere($e->orX($e->isNull('payment_method'), $e->neq('payment_method', $qb->createNamedParameter('cash'))))
			->andWhere($e->orX(
				$between('paid_on'),
				$e->andX($e->isNull('paid_on'), $e->orX($e->isNull('receipt_date'), $between('receipt_date'))),
			))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Booked expenses without payment that a debit may have paid, in full or
	 * less a cash discount.
	 *
	 * @param int $most highest total, cents
	 * @return list<Expense> the closest amount first
	 */
	public function findUnpaidBetween(int $companyId, int $gross, int $most): array {
		$found = array_values(array_filter($this->findUnpaid($companyId), static fn (Expense $e): bool => $e->getGrossTotal() >= $gross && $e->getGrossTotal() <= $most));
		usort($found, static fn (Expense $a, Expense $b): int => $a->getGrossTotal() <=> $b->getGrossTotal());
		return $found;
	}

	/** @return list<Expense> booked expenses that count in the year: paid in it, unless another year was chosen */
	public function findBookedPaidIn(int $companyId, int $year): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('booked')))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('count_year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)),
				$qb->expr()->andX(
					$qb->expr()->isNull('count_year'),
					$qb->expr()->gte('paid_on', $qb->createNamedParameter(sprintf('%04d-01-01', $year))),
					$qb->expr()->lt('paid_on', $qb->createNamedParameter(sprintf('%04d-01-01', $year + 1))),
				),
			))
			->orderBy('paid_on', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Booked expenses of a supplier (VAT ID or exact name) paid in the period,
	 * without reversals.
	 *
	 * @return list<Expense>
	 */
	public function findOfSupplier(int $companyId, ?string $vatId, string $name, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$e = $qb->expr();
		$supplier = [$e->eq('supplier_name', $qb->createNamedParameter($name))];
		if ($vatId !== null && $vatId !== '') {
			$supplier[] = $e->eq('supplier_vat_id', $qb->createNamedParameter($vatId));
		}
		$qb->select('*')
			->from($this->getTableName())
			->where($e->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($e->eq('status', $qb->createNamedParameter('booked')))
			->andWhere($e->isNull('reverses_id'))
			->andWhere($e->gte('paid_on', $qb->createNamedParameter($from)))
			->andWhere($e->lt('paid_on', $qb->createNamedParameter($to)))
			->andWhere($e->orX(...$supplier));
		return $this->findEntities($qb);
	}

	/** @return list<Expense> all drafts, they are few */
	public function findDrafts(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('draft')));
		return $this->findEntities($qb);
	}

	/**
	 * Booked expenses whose input tax falls into [from, to): originals by
	 * receipt date, reversals by their date, see Expense::taxDate(). Used by the VAT return and the
	 * booking export, so both contain the same.
	 *
	 * @return list<Expense>
	 */
	public function findForInputTax(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$e = $qb->expr();
		$qb->select('*')
			->from($this->getTableName())
			->where($e->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($e->eq('status', $qb->createNamedParameter('booked')))
			->andWhere($e->orX(
				$e->andX($e->isNull('reverses_id'), $e->gte('receipt_date', $qb->createNamedParameter($from)), $e->lt('receipt_date', $qb->createNamedParameter($to))),
				$e->andX(
					$e->isNotNull('reverses_id'),
					$e->orX($e->gte('paid_on', $qb->createNamedParameter($from)), $e->gte('receipt_date', $qb->createNamedParameter($from))),
					$e->lt('paid_on', $qb->createNamedParameter($to)),
					$e->orX($e->isNull('receipt_date'), $e->lt('receipt_date', $qb->createNamedParameter($to))),
				),
			))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Booked expenses, without reversals, whose receipt date or payment may
	 * put their input tax into [from, to). See InputTax::between().
	 *
	 * @return list<Expense>
	 */
	public function findForInputTaxByPayment(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$e = $qb->expr();
		$qb->select('*')
			->from($this->getTableName())
			->where($e->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($e->eq('status', $qb->createNamedParameter('booked')))
			->andWhere($e->isNull('reverses_id'))
			->andWhere($e->lt('receipt_date', $qb->createNamedParameter($to)))
			->andWhere($e->orX(
				$e->gte('receipt_date', $qb->createNamedParameter($from)),
				$e->gte('paid_on', $qb->createNamedParameter($from)),
				$e->isNull('paid_on'),
			))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<Expense> booked expenses that are not paid yet, the first due first */
	public function findUnpaid(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('booked')))
			->andWhere($qb->expr()->isNull('paid_on'));
		$found = $this->findEntities($qb);
		$day = static fn (Expense $e): string => substr((string)($e->getDueOn() ?? $e->getReceiptDate()), 0, 10);
		usort($found, static fn (Expense $a, Expense $b): int => [$day($a), $a->getId()] <=> [$day($b), $b->getId()]);
		return $found;
	}

	/** The cash discount taken when the expense was paid, null if there is none. */
	public function findDiscountOf(int $companyId, int $expenseId): ?Expense {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('discount_of_id', $qb->createNamedParameter($expenseId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		return $this->findEntities($qb)[0] ?? null;
	}

	/**
	 * Booked expenses and reversals paid in the period, for the bookings of
	 * the money.
	 *
	 * @return list<Expense>
	 */
	public function findPaidForExport(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$e = $qb->expr();
		$qb->select('*')
			->from($this->getTableName())
			->where($e->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($e->eq('status', $qb->createNamedParameter('booked')))
			->andWhere($e->gte('paid_on', $qb->createNamedParameter($from)))
			->andWhere($e->lt('paid_on', $qb->createNamedParameter($to)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Booked expenses paid in cash in [from, to), reversals included, for
	 * the start of a cash book.
	 *
	 * @return list<Expense>
	 */
	public function findCashBetween(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('booked')))
			->andWhere($qb->expr()->eq('payment_method', $qb->createNamedParameter('cash')))
			->andWhere($qb->expr()->gte('paid_on', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lt('paid_on', $qb->createNamedParameter($to)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findReversalOf(int $companyId, int $expenseId): ?Expense {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('reverses_id', $qb->createNamedParameter($expenseId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		return $this->findEntities($qb)[0] ?? null;
	}

	public function countReversals(int $companyId, int $expenseId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('reverses_id', $qb->createNamedParameter($expenseId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$n = (int)$result->fetchOne();
		$result->closeCursor();
		return $n;
	}

	/**
	 * Which of the given files already are the source of an expense.
	 *
	 * @param list<int> $fileIds
	 * @return list<int>
	 */
	public function findUsedSourceFiles(int $companyId, array $fileIds): array {
		$used = [];
		foreach (array_chunk($fileIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('source_file_id')
				->from($this->getTableName())
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('source_file_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$result = $qb->executeQuery();
			while (($id = $result->fetchOne()) !== false) {
				$used[] = (int)$id;
			}
			$result->closeCursor();
		}
		return $used;
	}

	/** Id of the expense made from this file of the user, null if there is none. */
	public function findBySourceFile(int $companyId, int $fileId): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('source_file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$id = $result->fetchOne();
		$result->closeCursor();
		return $id !== false ? (int)$id : null;
	}

	/** Whether an expense with this supplier receipt number exists (same VAT ID or name). */
	/**
	 * The newest expense of a supplier that a person has checked: booked,
	 * or a draft saved again after it was created (CHECKED_AFTER_SECONDS). Reversals are left out.
	 * Matched by VAT ID, or by the exact name when there is no VAT ID.
	 */
	public function findLatestChecked(int $companyId, ?string $supplierVatId, ?string $supplierName): ?Expense {
		$qb = $this->db->getQueryBuilder();
		$e = $qb->expr();
		if ($supplierVatId !== null && $supplierVatId !== '') {
			$supplier = $e->eq('supplier_vat_id', $qb->createNamedParameter($supplierVatId));
		} elseif ($supplierName !== null && trim($supplierName) !== '') {
			$supplier = $e->eq('supplier_name', $qb->createNamedParameter($supplierName));
		} else {
			return null;
		}
		$qb->select('*')
			->from($this->getTableName())
			->where($e->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($supplier)
			->andWhere($e->isNull('reverses_id'))
			->andWhere($e->orX($e->isNull('payment_method'), $e->neq('payment_method', $qb->createNamedParameter(Payment::DISCOUNT))))
			->andWhere($e->orX(
				$e->eq('status', $qb->createNamedParameter('booked')),
				// Saved again later; created_at and updated_at of a new draft may differ by a second
				$e->gt('updated_at', $qb->createFunction('created_at + ' . self::CHECKED_AFTER_SECONDS)),
			))
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		$found = $this->findEntities($qb);
		return $found[0] ?? null;
	}

	public function existsReceipt(int $companyId, string $receiptNumber, ?string $supplierVatId, ?string $supplierName, ?int $exceptId = null): bool {
		$qb = $this->db->getQueryBuilder();
		$e = $qb->expr();
		$supplier = [];
		if ($supplierVatId !== null && $supplierVatId !== '') {
			$supplier[] = $e->eq('supplier_vat_id', $qb->createNamedParameter($supplierVatId));
		}
		if ($supplierName !== null && $supplierName !== '') {
			$supplier[] = $e->eq('supplier_name', $qb->createNamedParameter($supplierName));
		}
		if ($supplier === []) {
			return false;
		}
		$reversed = $this->db->getQueryBuilder();
		$reversed->select('reverses_id')
			->from($this->getTableName())
			->where($e->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($e->isNotNull('reverses_id'));
		$qb->select('id')
			->from($this->getTableName())
			->where($e->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($e->eq('receipt_number', $qb->createNamedParameter($receiptNumber)))
			->andWhere($e->isNull('reverses_id'))
			// A reversed expense no longer counts: its receipt may be booked again
			->andWhere($e->notIn('id', $qb->createFunction($reversed->getSQL())))
			->andWhere($e->orX(...$supplier))
			->setMaxResults(1);
		if ($exceptId !== null) {
			$qb->andWhere($e->neq('id', $qb->createNamedParameter($exceptId, IQueryBuilder::PARAM_INT)));
		}
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/**
	 * Expenses created from a fixed cost, oldest period first.
	 *
	 * @return list<Expense>
	 */
	public function findByFixedCost(int $companyId, int $fixedCostId, ?string $status = null, int $limit = 200): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('fixed_cost_id', $qb->createNamedParameter($fixedCostId, IQueryBuilder::PARAM_INT)));
		if ($status !== null) {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		// The newest ones, oldest first
		$qb->orderBy('fixed_cost_due', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults($limit);
		return array_reverse($this->findEntities($qb));
	}

	/**
	 * Fixed-cost drafts whose receipt is in and whose due day has come,
	 * across all companies. Used only by the background job.
	 *
	 * @return list<Expense>
	 */
	public function findReadyFixedCostDrafts(string $today, ?int $companyId = null, int $limit = 200): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter('draft')))
			->andWhere($qb->expr()->eq('fixed_cost_state', $qb->createNamedParameter('ready')))
			->andWhere($qb->expr()->isNotNull('paid_on'))
			->andWhere($qb->expr()->lte('paid_on', $qb->createNamedParameter($today)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		if ($companyId !== null) {
			$qb->andWhere($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	/** @return list<Expense> drafts created from fixed costs, oldest period first */
	public function findFixedCostDrafts(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('draft')))
			->andWhere($qb->expr()->isNotNull('fixed_cost_id'))
			->orderBy('fixed_cost_due', 'ASC')->addOrderBy('id', 'ASC')
			->setMaxResults(500);
		return $this->findEntities($qb);
	}
}
