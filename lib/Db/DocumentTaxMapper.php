<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<DocumentTax>
 */
class DocumentTaxMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_document_taxes', DocumentTax::class);
	}

	/**
	 * @return list<DocumentTax>
	 */
	public function findByDocument(int $companyId, int $documentId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('document_id', $qb->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function deleteByDocument(int $companyId, int $documentId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('document_id', $qb->createNamedParameter($documentId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * Tax lines of final invoices and credit notes issued in [from, to).
	 *
	 * @return list<array{document_id: int, type: string, number: string, date: string, buyer_country: string, gross_total: int, category: string, rate_e6: int, base: int, tax: int, paid: ?int}>
	 */
	public function findIssuedForVatReturn(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('t.document_id', 'd.type', 'd.number', 'd.issue_date', 'd.customer_snapshot', 'd.gross_total', 't.vat_category', 't.vat_rate_e6', 't.base_amount', 't.tax_amount')
			->from($this->getTableName(), 't')
			->innerJoin('t', 'faktura_documents', 'd', $qb->expr()->andX(
				$qb->expr()->eq('d.id', 't.document_id'),
				$qb->expr()->eq('d.company_id', 't.company_id'),
			))
			->where($qb->expr()->eq('t.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('d.status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->in('d.type', $qb->createNamedParameter(['invoice', 'credit_note'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gte('d.issue_date', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lt('d.issue_date', $qb->createNamedParameter($to)))
			->orderBy('d.issue_date', 'ASC')->addOrderBy('t.id', 'ASC');
		return self::rows($qb->executeQuery(), 'issue_date', null);
	}

	/**
	 * Tax lines of documents with payments received in [from, to), one row
	 * per payment and tax line (cash basis).
	 *
	 * @return list<array{document_id: int, type: string, number: string, date: string, buyer_country: string, gross_total: int, category: string, rate_e6: int, base: int, tax: int, paid: ?int}>
	 */
	public function findPaidForVatReturn(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.id AS payment_id', 't.document_id', 'd.type', 'd.number', 'p.paid_on', 'd.customer_snapshot', 'd.gross_total', 't.vat_category', 't.vat_rate_e6', 't.base_amount', 't.tax_amount', 'p.amount')
			->from('faktura_payments', 'p')
			->innerJoin('p', 'faktura_documents', 'd', $qb->expr()->andX(
				$qb->expr()->eq('d.id', 'p.document_id'),
				$qb->expr()->eq('d.company_id', 'p.company_id'),
			))
			->innerJoin('d', $this->getTableName(), 't', $qb->expr()->andX(
				$qb->expr()->eq('t.document_id', 'd.id'),
				$qb->expr()->eq('t.company_id', 'd.company_id'),
			))
			->where($qb->expr()->eq('p.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gte('p.paid_on', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lt('p.paid_on', $qb->createNamedParameter($to)))
			->orderBy('p.paid_on', 'ASC')->addOrderBy('p.id', 'ASC')->addOrderBy('t.id', 'ASC');
		return self::rows($qb->executeQuery(), 'paid_on', 'amount');
	}

	/**
	 * Tax lines of final invoices and credit notes issued in [from, to) with
	 * the buyer snapshot, for the booking export.
	 *
	 * @return list<array{document_id: int, type: string, number: string, date: string, due_date: ?string, customer: array<string, mixed>, category: string, rate_e6: int, base: int, tax: int}>
	 */
	public function findIssuedForExport(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('t.document_id', 'd.type', 'd.number', 'd.issue_date', 'd.due_date', 'd.customer_snapshot', 't.vat_category', 't.vat_rate_e6', 't.base_amount', 't.tax_amount')
			->from($this->getTableName(), 't')
			->innerJoin('t', 'faktura_documents', 'd', $qb->expr()->andX(
				$qb->expr()->eq('d.id', 't.document_id'),
				$qb->expr()->eq('d.company_id', 't.company_id'),
			))
			->where($qb->expr()->eq('t.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('d.status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->in('d.type', $qb->createNamedParameter(['invoice', 'credit_note'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gte('d.issue_date', $qb->createNamedParameter($from)))
			->andWhere($qb->expr()->lt('d.issue_date', $qb->createNamedParameter($to)))
			->orderBy('d.issue_date', 'ASC')->addOrderBy('d.number', 'ASC')->addOrderBy('t.id', 'ASC');
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$snapshot = json_decode((string)$row['customer_snapshot'], true);
			$rows[] = [
				'document_id' => (int)$row['document_id'], 'type' => (string)$row['type'], 'number' => (string)$row['number'],
				'date' => substr((string)$row['issue_date'], 0, 10),
				'due_date' => $row['due_date'] !== null ? substr((string)$row['due_date'], 0, 10) : null,
				'customer' => is_array($snapshot) ? $snapshot : [],
				'category' => (string)$row['vat_category'], 'rate_e6' => (int)$row['vat_rate_e6'],
				'base' => (int)$row['base_amount'], 'tax' => (int)$row['tax_amount'],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	/** @return list<array<string, mixed>> */
	private static function rows(\OCP\DB\IResult $result, string $dateColumn, ?string $paidColumn): array {
		$rows = [];
		while ($row = $result->fetch()) {
			$snapshot = json_decode((string)$row['customer_snapshot'], true);
			$rows[] = [
				'document_id' => (int)$row['document_id'], 'type' => (string)$row['type'], 'number' => (string)$row['number'],
				'date' => substr((string)$row[$dateColumn], 0, 10),
				'buyer_country' => is_array($snapshot) ? (string)($snapshot['country_code'] ?? '') : '',
				'gross_total' => (int)$row['gross_total'], 'category' => (string)$row['vat_category'], 'rate_e6' => (int)$row['vat_rate_e6'],
				'base' => (int)$row['base_amount'], 'tax' => (int)$row['tax_amount'],
				'paid' => $paidColumn !== null ? (int)$row[$paidColumn] : null, 'payment_id' => isset($row['payment_id']) ? (int)$row['payment_id'] : null,
			];
		}
		$result->closeCursor();
		return $rows;
	}
}
