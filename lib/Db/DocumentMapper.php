<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<Document>
 */
class DocumentMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_documents', Document::class);
	}

	public function countByCustomer(int $companyId, int $customerId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('customer_id', $qb->createNamedParameter($customerId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$count = (int)$result->fetchOne();
		$result->closeCursor();
		return $count;
	}

	/** Whether a document of any company has this file as its PDF or e-invoice. */
	public function hasFile(int $fileId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->orX(
				$qb->expr()->eq('pdf_file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('xml_file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)),
			))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/**
	 * Newest first. $query matches the number, title and customer snapshot
	 * (drafts have no snapshot yet; the service filters those by name).
	 *
	 * @param list<string> $types
	 * @return list<Document>
	 */
	public function search(int $companyId, array $types, ?string $status, ?int $customerId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		if ($types !== []) {
			$qb->andWhere($qb->expr()->in('type', $qb->createNamedParameter($types, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		if ($status !== null) {
			$qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		}
		if ($customerId !== null) {
			$qb->andWhere($qb->expr()->eq('customer_id', $qb->createNamedParameter($customerId, IQueryBuilder::PARAM_INT)));
		}
		$qb->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * @param non-empty-list<int> $sourceIds
	 * @return list<Document> documents made from one of the given ones
	 */
	public function findMadeFrom(int $companyId, array $sourceIds): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('source_document_id', $qb->createNamedParameter($sourceIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<Document> down payment invoices issued before the given day, or reported before it */
	public function findDownPayments(int $companyId, string $before): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('invoice')))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->eq('prepayment', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->lt('issue_date', $qb->createNamedParameter($before)),
				$qb->expr()->lt('vat_month', $qb->createNamedParameter(substr($before, 0, 7))),
			))
			->orderBy('issue_date', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<int> down payment invoices with a chosen month of the VAT return */
	public function findIdsWithVatMonth(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('vat_month'));
		$result = $qb->executeQuery();
		$ids = array_map(static fn (array $row): int => (int)$row['id'], $result->fetchAll());
		$result->closeCursor();
		return $ids;
	}

	/**
	 * Finalized credit notes that correct the given invoice.
	 *
	 * @return list<Document>
	 */
	public function findCorrections(int $companyId, int $invoiceId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('referenced_document_id', $qb->createNamedParameter($invoiceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('credit_note')))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			// As in DocumentTaxMapper::findSettlements(): the last one takes a cash discount back
			->orderBy('issue_date', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Invoices with a cash discount and a finalized credit note.
	 *
	 * @param ?int $companyId null: of all companies
	 * @return list<array{company_id: int, id: int}>
	 */
	public function findCorrectedWithDiscount(?int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct(['p.company_id', 'p.document_id'])
			->from('faktura_payments', 'p')
			->innerJoin('p', $this->getTableName(), 'c', $qb->expr()->andX(
				$qb->expr()->eq('c.company_id', 'p.company_id'),
				$qb->expr()->eq('c.referenced_document_id', 'p.document_id'),
			))
			->where($qb->expr()->eq('p.method', $qb->createNamedParameter(Payment::DISCOUNT)))
			->andWhere($qb->expr()->eq('c.type', $qb->createNamedParameter('credit_note')))
			->andWhere($qb->expr()->eq('c.status', $qb->createNamedParameter('final')));
		if ($companyId !== null) {
			$qb->andWhere($qb->expr()->eq('p.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		}
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = ['company_id' => (int)$row['company_id'], 'id' => (int)$row['document_id']];
		}
		$result->closeCursor();
		return $rows;
	}

	/** @return list<array{company_id: int, id: int}> invoices with more payments and cash discounts than their total */
	public function findPaidBeyond(?int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('d.company_id', 'd.id')
			->from($this->getTableName(), 'd')
			->innerJoin('d', 'faktura_payments', 'p', $qb->expr()->andX(
				$qb->expr()->eq('p.company_id', 'd.company_id'),
				$qb->expr()->eq('p.document_id', 'd.id'),
			))
			->where($qb->expr()->eq('d.type', $qb->createNamedParameter('invoice')))
			->andWhere($qb->expr()->eq('d.status', $qb->createNamedParameter('final')))
			->groupBy('d.company_id', 'd.id', 'd.gross_total')
			->having($qb->expr()->gt($qb->func()->sum('p.amount'), 'd.gross_total'));
		if ($companyId !== null) {
			$qb->andWhere($qb->expr()->eq('d.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
		}
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = ['company_id' => (int)$row['company_id'], 'id' => (int)$row['id']];
		}
		$result->closeCursor();
		return $rows;
	}

	/** @return list<Document> invoices on which the customer has paid too much */
	public function findOverpaid(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('invoice')))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->gt('overpaid', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('issue_date', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Finalized invoices not fully paid whose due date is before the given day.
	 *
	 * @return list<Document>
	 */
	public function findOverdue(int $companyId, string $before): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('invoice')))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->neq('payment_status', $qb->createNamedParameter('paid')))
			->andWhere($qb->expr()->isNotNull('due_date'))
			->andWhere($qb->expr()->lt('due_date', $qb->createNamedParameter($before)))
			->orderBy('due_date', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Net sum of finalized invoices minus finalized credit notes for supplies
	 * made in the given year, in cents. Without a date of supply on the
	 * document, its own date counts.
	 */
	public function sumSuppliedInYear(int $companyId, int $year): int {
		return array_sum($this->sumSuppliedByDay($companyId, $year));
	}

	/** @return array<string, int> net amount by day of the supply (Y-m-d) in cents, ascending, see sumSuppliedInYear() */
	public function sumSuppliedByDay(int $companyId, int $year): array {
		$qb = $this->db->getQueryBuilder();
		$supplied = $qb->createFunction('COALESCE(' . $qb->getColumnName('service_date_to') . ', ' . $qb->getColumnName('service_date_from') . ', ' . $qb->getColumnName('issue_date') . ')');
		$qb->select('type', 'net_total')
			->selectAlias($supplied, 'supplied')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->in('type', $qb->createNamedParameter(['invoice', 'credit_note'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gte($supplied, $qb->createNamedParameter(sprintf('%04d-01-01', $year))))
			->andWhere($qb->expr()->lt($supplied, $qb->createNamedParameter(sprintf('%04d-01-01', $year + 1))));
		$result = $qb->executeQuery();
		$days = [];
		while ($row = $result->fetch()) {
			$day = substr((string)$row['supplied'], 0, 10);
			$days[$day] = ($days[$day] ?? 0) + ($row['type'] === 'credit_note' ? -1 : 1) * (int)$row['net_total'];
		}
		$result->closeCursor();
		ksort($days);
		return $days;
	}

	/**
	 * Day of the supply of each issued invoice, or of the invoice if that is
	 * earlier or no other day is known.
	 *
	 * @return array<int, string> by document id, Y-m-d
	 */
	public function findSupplyDays(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'issue_date', 'service_date_from', 'service_date_to')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('invoice')));
		$result = $qb->executeQuery();
		$days = [];
		while ($row = $result->fetch()) {
			$issued = substr((string)$row['issue_date'], 0, 10);
			$days[(int)$row['id']] = min($issued, substr((string)($row['service_date_to'] ?? $row['service_date_from'] ?? $issued), 0, 10));
		}
		$result->closeCursor();
		return $days;
	}

	/** The issued document of a type with the latest date, of one year or of all. */
	public function findLatestIssued(int $companyId, string $type, ?int $year): ?Document {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->orderBy('issue_date', 'DESC')->addOrderBy('id', 'DESC')
			->setMaxResults(1);
		if ($year !== null) {
			$qb->andWhere($qb->expr()->gte('issue_date', $qb->createNamedParameter(sprintf('%04d-01-01', $year))))
				->andWhere($qb->expr()->lt('issue_date', $qb->createNamedParameter(sprintf('%04d-01-01', $year + 1))));
		}
		return $this->findEntities($qb)[0] ?? null;
	}

	/**
	 * Finalized invoices and credit notes not fully paid (candidates for
	 * matching bank transactions).
	 *
	 * @return list<Document>
	 */
	public function findUnpaid(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('type', $qb->createNamedParameter(['invoice', 'credit_note'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->neq('payment_status', $qb->createNamedParameter('paid')))
			->orderBy('issue_date', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Invoices with nothing left to pay because the rest was written off: the
	 * customer may still pay.
	 *
	 * @return list<Document>
	 */
	public function findWrittenOff(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->eq('payment_status', $qb->createNamedParameter('paid')))
			->andWhere($qb->expr()->gt('written_off', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('issue_date', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Issued invoices and credit notes with nothing left to pay, only with
	 * the columns the bank matching needs. Without what was written off.
	 *
	 * @return list<Document>
	 */
	public function findSettled(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'company_id', 'type', 'number', 'currency', 'customer_id', 'customer_snapshot', 'due_date', 'gross_total', 'paid_total')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('type', $qb->createNamedParameter(['invoice', 'credit_note'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->eq('payment_status', $qb->createNamedParameter('paid')))
			->andWhere($qb->expr()->eq('written_off', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
}
