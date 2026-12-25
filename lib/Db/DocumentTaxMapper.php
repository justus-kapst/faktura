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
	 * @return list<array{document_id: int, type: string, number: string, date: string, buyer_country: string, gross_total: int, category: string, rate_e6: int, base: int, tax: int}>
	 */
	public function findIssuedForVatReturn(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('t.document_id', 'd.type', 'd.number', 'd.issue_date', 'd.customer_snapshot', 'd.gross_total', 'd.prepayment', 'd.referenced_document_id', 't.vat_category', 't.vat_rate_e6', 't.base_amount', 't.tax_amount')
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
		return self::rows($qb->executeQuery(), $this->prepayments($companyId));
	}

	/**
	 * Invoices whose payments, credit notes or refunds fall into [from, to),
	 * each with all its credit notes and all payments before $to.
	 *
	 * @return list<array{invoice: array<string, mixed>, credits: list<array<string, mixed>>, payments: list<array{id: int, document_id: int, amount: int, date: string, discount: bool, write_off: bool, booked_at: int}>}> see Service\PaidTaxes::rows()
	 */
	public function findSettlements(int $companyId, string $from, string $to): array {
		$roots = [];
		foreach (['p.paid_on', 'd.issue_date'] as $date) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('d.id', 'd.type', 'd.referenced_document_id')->from('faktura_documents', 'd')
				->where($qb->expr()->eq('d.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)));
			if ($date === 'p.paid_on') {
				$qb->innerJoin('d', 'faktura_payments', 'p', $qb->expr()->andX($qb->expr()->eq('p.document_id', 'd.id'), $qb->expr()->eq('p.company_id', 'd.company_id')));
			} else {
				$qb->andWhere($qb->expr()->eq('d.type', $qb->createNamedParameter('credit_note')));
			}
			$qb->andWhere($qb->expr()->eq('d.status', $qb->createNamedParameter('final')))
				->andWhere($qb->expr()->gte($date, $qb->createNamedParameter($from)))
				->andWhere($qb->expr()->lt($date, $qb->createNamedParameter($to)));
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$root = $row['type'] === 'credit_note' ? (int)$row['referenced_document_id'] : (int)$row['id'];
				$roots[$root] = $root;
			}
			$result->closeCursor();
		}
		return $this->settlements($companyId, array_values($roots), $to);
	}

	/** @return list<array{invoice: array<string, mixed>, credits: list<array<string, mixed>>, payments: list<array{id: int, document_id: int, amount: int, date: string, discount: bool, booked_at: int}>}> all invoices issued before a day except down payments, with the payments before it */
	public function findSettlementsBefore(int $companyId, string $day): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('faktura_documents')
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter('invoice')))
			->andWhere($qb->expr()->lt('issue_date', $qb->createNamedParameter($day)))
			->orderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$roots = [];
		while (($id = $result->fetchOne()) !== false) {
			$roots[] = (int)$id;
		}
		$result->closeCursor();
		return array_values(array_filter($this->settlements($companyId, $roots, $day), static fn (array $s): bool => !$s['invoice']['prepayment']));
	}

	/** @return ?array{invoice: array<string, mixed>, credits: list<array<string, mixed>>, payments: list<array<string, mixed>>} one invoice with all its credit notes and payments, see findSettlements(); null without tax lines */
	public function findSettlement(int $companyId, int $invoiceId): ?array {
		return $this->settlements($companyId, [$invoiceId], null)[0] ?? null;
	}

	/**
	 * @param list<int> $roots ids of the invoices
	 * @param ?string $to day after the last day of the payments; null: all
	 * @return list<array{invoice: array<string, mixed>, credits: list<array<string, mixed>>, payments: list<array{id: int, document_id: int, amount: int, date: string, discount: bool, write_off: bool, booked_at: int}>}>
	 */
	private function settlements(int $companyId, array $roots, ?string $to): array {
		$groups = [];
		foreach (array_chunk($roots, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$ids = $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY);
			$qb->select('d.id', 'd.type', 'd.number', 'd.issue_date', 'd.gross_total', 'd.customer_id', 'd.customer_snapshot', 'd.prepayment', 'd.paid_charges', 'd.referenced_document_id', 'd.finalized_at', 't.vat_category', 't.vat_rate_e6', 't.base_amount', 't.tax_amount')
				->from('faktura_documents', 'd')
				->innerJoin('d', $this->getTableName(), 't', $qb->expr()->andX($qb->expr()->eq('t.document_id', 'd.id'), $qb->expr()->eq('t.company_id', 'd.company_id')))
				->where($qb->expr()->eq('d.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('d.status', $qb->createNamedParameter('final')))
				->andWhere($qb->expr()->orX(
					$qb->expr()->in('d.id', $ids),
					$qb->expr()->andX($qb->expr()->eq('d.type', $qb->createNamedParameter('credit_note')), $qb->expr()->in('d.referenced_document_id', $ids)),
				))
				->orderBy('d.issue_date', 'ASC')->addOrderBy('d.id', 'ASC')->addOrderBy('t.id', 'ASC');
			$result = $qb->executeQuery();
			$documents = [];
			$rootOf = [];
			while ($row = $result->fetch()) {
				$id = (int)$row['id'];
				$snapshot = json_decode((string)$row['customer_snapshot'], true);
				$rootOf[$id] = $row['type'] === 'credit_note' ? (int)$row['referenced_document_id'] : $id;
				$documents[$id] ??= ['id' => $id, 'number' => (string)$row['number'], 'date' => substr((string)$row['issue_date'], 0, 10), 'gross' => (int)$row['gross_total'],
					'buyer_country' => is_array($snapshot) ? (string)($snapshot['country_code'] ?? '') : '', 'customer_id' => $row['customer_id'] !== null ? (int)$row['customer_id'] : null, 'customer' => is_array($snapshot) ? $snapshot : [],
					'prepayment' => (bool)$row['prepayment'], 'booked_at' => (int)$row['finalized_at'],
					'charges' => $row['paid_charges'] !== null ? (int)$row['paid_charges'] : null, 'claims' => [], 'taxes' => []];
				$documents[$id]['taxes'][] = ['category' => (string)$row['vat_category'], 'rate_e6' => (int)$row['vat_rate_e6'], 'base' => (int)$row['base_amount'], 'tax' => (int)$row['tax_amount']];
			}
			$result->closeCursor();
			$rootOf = array_filter($rootOf, static fn (int $root): bool => isset($documents[$root]));
			foreach ($rootOf as $id => $root) {
				$groups[$root] ??= ['invoice' => $documents[$root], 'credits' => [], 'payments' => []];
				if ($id !== $root) {
					$groups[$root]['credits'][] = $documents[$id];
				}
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('document_id', 'issue_date', 'fee', 'interest')->from('faktura_dunnings')
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->in('document_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('issue_date', 'ASC')->addOrderBy('id', 'ASC');
			$result = $qb->executeQuery();
			$fees = [];
			while ($row = $result->fetch()) {
				$id = (int)$row['document_id'];
				if (isset($groups[$id])) {
					// Each reminder asks for the fees of all of them, and for the interest until its day
					$fees[$id] = ($fees[$id] ?? 0) + (int)$row['fee'];
					$groups[$id]['invoice']['claims'][] = ['date' => substr((string)$row['issue_date'], 0, 10), 'amount' => $fees[$id] + (int)$row['interest']];
				}
			}
			$result->closeCursor();
			foreach (array_chunk(array_keys($rootOf), 500) as $documentIds) {
				$qb = $this->db->getQueryBuilder();
				$qb->select('id', 'document_id', 'amount', 'paid_on', 'method', 'created_at')->from('faktura_payments')
					->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
					->andWhere($qb->expr()->in('document_id', $qb->createNamedParameter($documentIds, IQueryBuilder::PARAM_INT_ARRAY)))
					->orderBy('paid_on', 'ASC')->addOrderBy('id', 'ASC');
				if ($to !== null) {
					$qb->andWhere($qb->expr()->lt('paid_on', $qb->createNamedParameter($to)));
				}
				$result = $qb->executeQuery();
				while ($row = $result->fetch()) {
					$groups[$rootOf[(int)$row['document_id']]]['payments'][] = ['id' => (int)$row['id'], 'document_id' => (int)$row['document_id'], 'amount' => (int)$row['amount'], 'date' => substr((string)$row['paid_on'], 0, 10), 'discount' => in_array($row['method'], Payment::NO_MONEY, true), 'write_off' => $row['method'] === Payment::WRITE_OFF, 'booked_at' => (int)$row['created_at']];
				}
				$result->closeCursor();
			}
		}
		return array_values($groups);
	}

	/**
	 * Tax lines of final invoices and credit notes issued in [from, to) with
	 * the buyer snapshot, for the booking export.
	 *
	 * @return list<array{document_id: int, type: string, number: string, date: string, due_date: ?string, customer_id: ?int, customer: array<string, mixed>, category: string, rate_e6: int, base: int, tax: int}>
	 */
	public function findIssuedForExport(int $companyId, string $from, string $to): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('t.document_id', 'd.type', 'd.number', 'd.issue_date', 'd.due_date', 'd.customer_id', 'd.customer_snapshot', 'd.prepayment', 'd.referenced_document_id', 't.vat_category', 't.vat_rate_e6', 't.base_amount', 't.tax_amount')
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
		$prepayments = $this->prepayments($companyId);
		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$snapshot = json_decode((string)$row['customer_snapshot'], true);
			$rows[] = [
				'document_id' => (int)$row['document_id'], 'type' => (string)$row['type'], 'number' => (string)$row['number'],
				'date' => substr((string)$row['issue_date'], 0, 10),
				'due_date' => $row['due_date'] !== null ? substr((string)$row['due_date'], 0, 10) : null,
				'customer_id' => $row['customer_id'] !== null ? (int)$row['customer_id'] : null,
				'customer' => is_array($snapshot) ? $snapshot : [],
				'prepayment' => (bool)$row['prepayment'] || isset($prepayments[(int)$row['referenced_document_id']]),
				'category' => (string)$row['vat_category'], 'rate_e6' => (int)$row['vat_rate_e6'],
				'base' => (int)$row['base_amount'], 'tax' => (int)$row['tax_amount'],
			];
		}
		$result->closeCursor();
		return $rows;
	}

	/** @return array<int, true> ids of the issued down payment invoices */
	private function prepayments(int $companyId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('faktura_documents')
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('final')))
			->andWhere($qb->expr()->eq('prepayment', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL)));
		$result = $qb->executeQuery();
		$ids = [];
		while (($id = $result->fetchOne()) !== false) {
			$ids[(int)$id] = true;
		}
		$result->closeCursor();
		return $ids;
	}

	/**
	 * @param array<int, true> $prepayments a credit note for one of them counts like it
	 * @return list<array<string, mixed>>
	 */
	private static function rows(\OCP\DB\IResult $result, array $prepayments): array {
		$rows = [];
		while ($row = $result->fetch()) {
			$snapshot = json_decode((string)$row['customer_snapshot'], true);
			$rows[] = [
				'document_id' => (int)$row['document_id'], 'type' => (string)$row['type'], 'number' => (string)$row['number'],
				'invoice_id' => $row['type'] === 'credit_note' ? (int)$row['referenced_document_id'] : (int)$row['document_id'],
				'date' => substr((string)$row['issue_date'], 0, 10),
				'buyer_country' => is_array($snapshot) ? (string)($snapshot['country_code'] ?? '') : '',
				'prepayment' => (bool)$row['prepayment'] || isset($prepayments[(int)$row['referenced_document_id']]),
				'gross_total' => (int)$row['gross_total'], 'category' => (string)$row['vat_category'], 'rate_e6' => (int)$row['vat_rate_e6'],
				'base' => (int)$row['base_amount'], 'tax' => (int)$row['tax_amount'],
			];
		}
		$result->closeCursor();
		return $rows;
	}
}
