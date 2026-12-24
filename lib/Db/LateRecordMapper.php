<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Records dated in a period that were booked after the period went to the tax
 * advisor: they are missing there, unless the period is exported again.
 */
class LateRecordMapper {
	/** kind => table, number, date, time of booking, amount, conditions */
	private const SOURCES = [
		'document' => ['faktura_documents', 'number', 'issue_date', 'finalized_at', 'gross_total', ['status' => 'final']],
		'expense' => ['faktura_expenses', 'number', 'receipt_date', 'booked_at', 'gross_total', ['status' => 'booked', 'reverses_id' => null]],
		'reversal' => ['faktura_expenses', 'number', 'paid_on', 'booked_at', 'gross_total', ['status' => 'booked']],
		'payment' => ['faktura_payments', 'document_id', 'paid_on', 'created_at', 'amount', []],
		'cash' => ['faktura_cash_entries', 'number', 'entry_date', 'created_at', 'amount', ['payment_id' => null, 'expense_id' => null]],
	];

	public function __construct(
		private IDBConnection $db,
		private AuditLogEntryMapper $log,
		private DocumentMapper $documents,
	) {
	}

	/**
	 * @param string $from first day, Y-m-d
	 * @param string $until last day, Y-m-d
	 * @param list<string> $kinds see SOURCES
	 * @param bool $byPayment also reversals only paid in the period; their tax belongs to the period of Expense::taxDate()
	 * @return ?array{since: int, records: list<array{kind: string, number: string, date: string, amount: int}>} null without an export of the whole period
	 */
	public function find(int $companyId, string $from, string $until, array $kinds = ['document', 'expense', 'reversal', 'payment', 'cash'], bool $byPayment = true): ?array {
		$since = null;
		foreach ($this->log->findByEntity($companyId, 'company', $companyId) as $entry) {
			$p = $entry->getAction() === 'accounting_export' ? json_decode((string)$entry->getPayload(), true) : null;
			// An export before the end of the period was only a part of it
			if (is_array($p) && $p['from'] <= $from && $p['until'] >= $until && date('Y-m-d', $entry->getCreatedAt()) > $until) {
				$since = $entry->getCreatedAt();
			}
		}
		if ($since === null) {
			return null;
		}
		$records = [];
		foreach ($kinds as $kind) {
			[$table, $number, $date, $booked, $amount, $conditions] = self::SOURCES[$kind];
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($table)
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->gt($booked, $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
			$within = static fn (string $column) => $qb->expr()->andX(
				$qb->expr()->gte($column, $qb->createNamedParameter($from)), $qb->expr()->lte($column, $qb->createNamedParameter($until)),
			);
			$qb->andWhere($kind === 'reversal' ? $qb->expr()->orX($within('paid_on'), $within('receipt_date')) : $within($date));
			foreach ($conditions as $column => $value) {
				$qb->andWhere($value === null ? $qb->expr()->isNull($column) : $qb->expr()->eq($column, $qb->createNamedParameter($value)));
			}
			if ($kind === 'reversal') {
				$qb->andWhere($qb->expr()->isNotNull('reverses_id'));
			} elseif ($kind === 'document') {
				$qb->andWhere($qb->expr()->in('type', $qb->createNamedParameter(['invoice', 'credit_note'], IQueryBuilder::PARAM_STR_ARRAY)));
			}
			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$day = substr((string)$row[$date], 0, 10);
				if ($kind === 'reversal') {
					$taxDate = Expense::fromRow($row)->taxDate();
					if ($taxDate < $from || $taxDate > $until) {
						if (!$byPayment || $day < $from || $day > $until) {
							continue;
						}
					} else {
						$day = $taxDate;
					}
				}
				$document = $kind === 'payment' ? $this->documents->findInCompany($companyId, (int)$row['document_id']) : null;
				$sign = ($document?->getType() ?? $row['type'] ?? '') === 'credit_note' ? -1 : 1;
				$records[] = ['kind' => $kind, 'number' => (string)($document?->getNumber() ?? $row[$number]), 'date' => $day, 'amount' => $sign * (int)$row[$amount]];
			}
			$result->closeCursor();
		}
		usort($records, static fn (array $a, array $b): int => [$a['date'], $a['number']] <=> [$b['date'], $b['number']]);
		return ['since' => $since, 'records' => $records];
	}
}
