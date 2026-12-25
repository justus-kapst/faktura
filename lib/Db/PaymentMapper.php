<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<Payment>
 */
class PaymentMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_payments', Payment::class);
	}

	/** @return list<Payment> */
	public function findByDocument(int $companyId, int $documentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('document_id', $qb->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
			->orderBy('paid_on', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Payments that count in the year with their document's totals (cash basis):
	 * received in it, unless the user chose the year before or after,
	 * without cash discounts and what was written off: they are no money.
	 *
	 * @return list<array{id: int, document_id: int, amount: int, paid_on: string, type: string, number: ?string, net_total: int, tax_total: int, gross_total: int}>
	 */
	public function findPaidInWithDocument(int $companyId, int $year): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.id', 'p.document_id', 'p.amount', 'p.paid_on', 'd.type', 'd.number', 'd.net_total', 'd.tax_total', 'd.gross_total')
			->from($this->getTableName(), 'p')
			->innerJoin('p', 'faktura_documents', 'd', $qb->expr()->andX(
				$qb->expr()->eq('d.id', 'p.document_id'),
				$qb->expr()->eq('d.company_id', 'p.company_id'),
			))
			->where($qb->expr()->eq('p.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('p.count_year', $qb->createNamedParameter($year, IQueryBuilder::PARAM_INT)),
				$qb->expr()->andX(
					$qb->expr()->isNull('p.count_year'),
					$qb->expr()->gte('p.paid_on', $qb->createNamedParameter(sprintf('%04d-01-01', $year))),
					$qb->expr()->lt('p.paid_on', $qb->createNamedParameter(sprintf('%04d-01-01', $year + 1))),
				),
			))
			->andWhere($qb->expr()->notIn('p.method', $qb->createNamedParameter(Payment::NO_MONEY, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('p.paid_on', 'ASC')->addOrderBy('p.id', 'ASC');
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[] = [
				'id' => (int)$row['id'], 'document_id' => (int)$row['document_id'], 'amount' => (int)$row['amount'],
				'paid_on' => substr((string)$row['paid_on'], 0, 10), 'type' => (string)$row['type'],
				'number' => $row['number'] !== null ? (string)$row['number'] : null, 'net_total' => (int)$row['net_total'],
				'tax_total' => (int)$row['tax_total'], 'gross_total' => (int)$row['gross_total'],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	/** @return array<int, int> year chosen by the user, by payment id */
	public function findCountYears(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'count_year')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('count_year'));
		$result = $qb->executeQuery();
		$out = [];
		while ($row = $result->fetch()) {
			$out[(int)$row['id']] = (int)$row['count_year'];
		}
		$result->closeCursor();
		return $out;
	}

	/**
	 * Money received for invoices in [from, to), of one customer or all.
	 *
	 * @return list<Payment>
	 */
	public function findReceived(int $companyId, string $from, string $to, ?int $customerId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.*')
			->from($this->getTableName(), 'p')
			->innerJoin('p', 'faktura_documents', 'd', $qb->expr()->andX(
				$qb->expr()->eq('d.id', 'p.document_id'),
				$qb->expr()->eq('d.company_id', 'p.company_id'),
			))
			->where($qb->expr()->eq('p.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('d.type', $qb->createNamedParameter('invoice')))
			->andWhere($qb->expr()->in('p.method', $qb->createNamedParameter(Payment::METHODS, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gt('p.amount', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('p.paid_on', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lt('p.paid_on', $qb->createNamedParameter($to)))
			->orderBy('p.paid_on', 'ASC')->addOrderBy('p.id', 'ASC');
		if ($customerId !== null) {
			$qb->andWhere($qb->expr()->eq('d.customer_id', $qb->createNamedParameter($customerId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * Payments in [from, to) with their document, for the booking export.
	 *
	 * @return list<array{id: int, document_id: int, amount: int, paid_on: string, method: string, type: string, bank_account_id: ?int, number: ?string, customer_id: ?int, customer: array<string, mixed>}>
	 */
	public function findForExport(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.id', 'p.document_id', 'p.amount', 'p.paid_on', 'p.method', 'p.bank_account_id', 'd.type', 'd.number', 'd.customer_id', 'd.customer_snapshot')
			->from($this->getTableName(), 'p')
			->innerJoin('p', 'faktura_documents', 'd', $qb->expr()->andX(
				$qb->expr()->eq('d.id', 'p.document_id'),
				$qb->expr()->eq('d.company_id', 'p.company_id'),
			))
			->where($qb->expr()->eq('p.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('p.paid_on', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lt('p.paid_on', $qb->createNamedParameter($to)))
			->orderBy('p.paid_on', 'ASC')->addOrderBy('p.id', 'ASC');
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$snapshot = json_decode((string)$row['customer_snapshot'], true);
			$rows[] = [
				'id' => (int)$row['id'], 'document_id' => (int)$row['document_id'], 'amount' => (int)$row['amount'],
				'paid_on' => substr((string)$row['paid_on'], 0, 10), 'method' => (string)$row['method'], 'type' => (string)$row['type'],
				'bank_account_id' => $row['bank_account_id'] !== null ? (int)$row['bank_account_id'] : null,
				'number' => $row['number'] !== null ? (string)$row['number'] : null,
				'customer_id' => $row['customer_id'] !== null ? (int)$row['customer_id'] : null,
				'customer' => is_array($snapshot) ? $snapshot : [],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	/**
	 * Cash payments in [from, to), for the start of a cash book.
	 *
	 * @return list<Payment>
	 */
	public function findCashBetween(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('method', $qb->createNamedParameter('cash')))
			->andWhere($qb->expr()->gte('paid_on', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lt('paid_on', $qb->createNamedParameter($to)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<Payment> cash discounts granted with a payment, and what it changed of a write-off */
	public function findDiscountsOf(int $companyId, int $paymentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('discount_of', $qb->createNamedParameter($paymentId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/** The other payment of a set-off */
	public function findOffsetPartner(Payment $payment): ?Payment {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($payment->getCompanyId(), IQueryBuilder::PARAM_INT)))
			->andWhere($payment->getOffsetOf() !== null
				? $qb->expr()->eq('id', $qb->createNamedParameter($payment->getOffsetOf(), IQueryBuilder::PARAM_INT))
				: $qb->expr()->eq('offset_of', $qb->createNamedParameter((int)$payment->getId(), IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb)[0] ?? null;
	}

	/** The payment made by a request, if it got through before. */
	public function findByRequest(int $companyId, string $requestId): ?Payment {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('request_key', $qb->createNamedParameter($requestId)));
		return $this->findEntities($qb)[0] ?? null;
	}

	/** @return list<Payment> payments recorded from one bank transaction, without cash discounts */
	public function findByFingerprint(int $companyId, string $fingerprint): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('transaction_fingerprint', $qb->createNamedParameter($fingerprint)));
		return $this->findEntities($qb);
	}
}
