<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Service\PaidTaxes;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Records dated in a period that were booked after the period went to the tax
 * advisor: they are missing there, unless the period is exported again.
 * And payments deleted since, which are still booked there.
 */
class LateRecordMapper {
	/** kind => table, number, date, time of booking, amount, conditions */
	private const SOURCES = [
		'document' => ['faktura_documents', 'number', 'issue_date', 'finalized_at', 'gross_total', ['status' => 'final']],
		'expense' => ['faktura_expenses', 'number', 'receipt_date', 'booked_at', 'gross_total', ['status' => 'booked', 'reverses_id' => null]],
		'expense_payment' => ['faktura_expenses', 'number', 'paid_on', 'paid_at', 'gross_total', ['status' => 'booked', 'reverses_id' => null, 'discount_of_id' => null]],
		'reversal' => ['faktura_expenses', 'number', 'paid_on', 'booked_at', 'gross_total', ['status' => 'booked']],
		'payment' => ['faktura_payments', 'document_id', 'paid_on', 'created_at', 'amount', []],
		'cash' => ['faktura_cash_entries', 'number', 'entry_date', 'created_at', 'amount', ['payment_id' => null, 'expense_id' => null]],
	];

	public function __construct(
		private IDBConnection $db,
		private AuditLogEntryMapper $log,
		private DocumentMapper $documents,
		private DocumentTaxMapper $taxes,
		private ExpensePartMapper $parts,
	) {
	}

	/**
	 * @param string $from first day, Y-m-d
	 * @param string $until last day, Y-m-d
	 * @param list<string> $kinds see SOURCES; 'payment' includes the deleted ones ('payment_deleted')
	 * @param bool $allPayments false: only those that change the VAT with accrual taxation, i.e. of down payment invoices and cash discounts
	 * @param bool $byPayment also reversals and expenses only paid in the period; their tax belongs to the period of $inputTaxDay
	 * @param ?callable(array<string, mixed>): bool $byInvoice whether the VAT of a row of PaidTaxes counts by the invoice; null: always, as in the export
	 * @param ?callable(array<string, mixed>): bool $whenRefunded whether a row of a credited invoice also changes with other payments, see DownPaymentPeriods::countsWhenRefunded(); null: never
	 * @param ?callable(Expense): ?string $inputTaxDay day on which the input tax of an expense counts, see InputTax::day(); null: Expense::taxDate()
	 * @return ?array{since: int, records: list<array{kind: string, number: string, date: string, amount: int}>} null without an export of the whole period
	 */
	public function find(int $companyId, string $from, string $until, array $kinds = ['document', 'expense', 'expense_payment', 'reversal', 'payment', 'cash'], bool $allPayments = true, bool $byPayment = true, ?callable $byInvoice = null, ?callable $whenRefunded = null, ?callable $inputTaxDay = null): ?array {
		$inputTaxDay ??= static fn (Expense $e): ?string => $e->taxDate();
		$since = null;
		foreach ($this->log->findByEntity($companyId, 'company', $companyId) as $entry) {
			$p = $entry->getAction() === 'accounting_export' ? json_decode((string)$entry->getPayload(), true) : null;
			// An export before the end of the period was only a part of it
			if (is_array($p) && $p['from'] <= $from && $p['until'] >= $until && LocalDate::ofTimestamp($entry->getCreatedAt()) > $until) {
				$since = $entry->getCreatedAt();
			}
		}
		if ($since === null) {
			return null;
		}
		$records = $earlier = [];
		foreach ($kinds as $kind) {
			[$table, $number, $date, $booked, $amount, $conditions] = self::SOURCES[$kind];
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($table)
				->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->gt($booked, $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)));
			$within = static fn (string $column) => $qb->expr()->andX(
				$qb->expr()->gte($column, $qb->createNamedParameter($from)), $qb->expr()->lte($column, $qb->createNamedParameter($until)),
			);
			$qb->andWhere(match ($kind) {
				'expense', 'expense_payment', 'reversal' => $qb->expr()->orX($within('paid_on'), $within('receipt_date')),
				'payment' => $qb->expr()->lte($date, $qb->createNamedParameter($until)),
				default => $within($date),
			});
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
				if ($kind === 'expense' || $kind === 'expense_payment') {
					$expense = Expense::fromRow($row);
					$taxDate = $inputTaxDay($expense);
					$counts = $taxDate !== null && $taxDate >= $from && $taxDate <= $until;
					$byItsPayment = $counts && self::dayUnpaid($expense, $inputTaxDay) !== $taxDate;
					if ($kind === 'expense') {
						if (!$counts) {
							continue;
						}
						$day = $taxDate;
					} elseif ($counts && (int)$row['booked_at'] > $since) {
						continue; // the expense itself is on the list
					} elseif ($byItsPayment) {
						$day = $taxDate;
					} elseif (!$byPayment || !$expense->movedMoney() || $day < $from || $day > $until) {
						continue;
					}
				}
				if ($kind === 'reversal') {
					$taxDate = (string)$inputTaxDay(Expense::fromRow($row));
					if ($taxDate < $from || $taxDate > $until) {
						if (!$byPayment || $day < $from || $day > $until) {
							continue;
						}
					} else {
						$day = $taxDate;
					}
				}
				$document = $kind === 'payment' ? $this->documents->findInCompany($companyId, (int)$row['document_id']) : null;
				$certain = $allPayments || $document === null || $this->changesAccrualVat($companyId, $document, $row['method']);
				if (!$certain && $whenRefunded === null) {
					continue;
				}
				$sign = ($document?->getType() ?? $row['type'] ?? '') === 'credit_note' ? -1 : 1;
				$record = ['kind' => $kind, 'number' => (string)($document?->getNumber() ?? $row[$number]), 'date' => $day, 'amount' => $sign * (int)$row[$amount]
					- ($kind === 'expense_payment' ? array_sum(array_map(static fn (ExpensePart $p): int => $p->getAmount(), $this->parts->findByExpense($companyId, (int)$row['id']))) : 0)];
				if (!$certain || ($kind === 'payment' && $day < $from)) {
					$earlier[] = ['record' => $record, 'payment' => self::payment((int)$row['id'], $row, (int)$row['document_id'])];
				} else {
					$records[] = $record;
				}
			}
			$result->closeCursor();
		}
		if (in_array('expense_payment', $kinds, true)) {
			array_push($records, ...$this->partPayments($companyId, $from, $until, $since, $byPayment, $inputTaxDay));
			array_push($records, ...$this->deletedExpensePayments($companyId, $from, $until, $since, $byPayment, $inputTaxDay));
		}
		if (in_array('payment', $kinds, true)) {
			foreach ($this->deletedPayments($companyId, $until, $since, $allPayments, $whenRefunded !== null) as $deleted) {
				if (!$deleted['certain'] || $deleted['record']['date'] < $from) {
					$earlier[] = $deleted;
				} else {
					$records[] = $deleted['record'];
				}
			}
			$records = [...$records, ...$this->changingLater($companyId, $from, $until, $earlier, $byInvoice, $whenRefunded)];
		}
		usort($records, static fn (array $a, array $b): int => [$a['date'], $a['number']] <=> [$b['date'], $b['number']]);
		return ['since' => $since, 'records' => $records];
	}

	/**
	 * Part payments of expenses recorded after the export.
	 *
	 * @param callable(Expense): ?string $inputTaxDay see find()
	 * @return list<array{kind: string, number: string, date: string, amount: int}>
	 */
	private function partPayments(int $companyId, string $from, string $until, int $since, bool $byPayment, callable $inputTaxDay): array {
		$records = [];
		foreach ($this->parts->findRecordedSince($companyId, $since, $until) as $part) {
			$expense = $this->expense($companyId, $part->getExpenseId());
			if ($expense === null) {
				continue;
			}
			$paid = clone $expense;
			$paid->setPaidOn($part->getPaidOn());
			$taxDay = $inputTaxDay($paid);
			$counts = $taxDay !== null && $taxDay >= $from && $taxDay <= $until;
			if ($counts && self::dayUnpaid($expense, $inputTaxDay) !== $taxDay) {
				$day = $taxDay;
			} elseif ($byPayment && $part->getPaidOn() >= $from && !($counts && $expense->getBookedAt() > $since)) {
				$day = $part->getPaidOn();
			} else {
				continue;
			}
			$records[] = ['kind' => 'expense_payment', 'number' => (string)$expense->getNumber(), 'date' => $day, 'amount' => $part->getAmount()];
		}
		return $records;
	}

	private function expense(int $companyId, int $id): ?Expense {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('*')->from('faktura_expenses')
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? null : Expense::fromRow($row);
	}

	/**
	 * Payments of expenses in the period that were exported and taken back afterwards.
	 *
	 * @param callable(Expense): ?string $inputTaxDay see find()
	 * @return list<array{kind: string, number: string, date: string, amount: int}>
	 */
	private function deletedExpensePayments(int $companyId, string $from, string $until, int $since, bool $byPayment, callable $inputTaxDay): array {
		$records = [];
		foreach ($this->log->findByAction($companyId, 'unpay', $since) as $entry) {
			$deleted = json_decode((string)$entry->getPayload(), true);
			if ($deleted['paid_on'] < $from || $deleted['paid_on'] > $until || $deleted['paid_at'] > $since) {
				continue;
			}
			if (!$byPayment) {
				// Only where the input tax waits for the payment
				$expense = $this->expense($companyId, (int)$entry->getEntityId());
				if ($expense === null || self::dayUnpaid($expense, $inputTaxDay) !== null) {
					continue;
				}
			}
			$records[] = ['kind' => 'expense_payment_deleted', 'number' => $deleted['number'], 'date' => $deleted['paid_on'], 'amount' => -(int)$deleted['amount']];
		}
		return $records;
	}

	/** @param callable(Expense): ?string $inputTaxDay see find() */
	private static function dayUnpaid(Expense $expense, callable $inputTaxDay): ?string {
		$unpaid = clone $expense;
		$unpaid->setPaidOn(null);
		return $inputTaxDay($unpaid);
	}

	/** @return list<array{certain: bool, record: array{kind: string, number: string, date: string, amount: int}, payment: array{id: int, document_id: int, amount: int, date: string, discount: bool}}> certain: false if it has to be calculated whether it changes the VAT; payments until the end of the period that were exported and deleted afterwards */
	private function deletedPayments(int $companyId, string $until, int $since, bool $all, bool $whenRefunded): array {
		$records = [];
		foreach ($this->log->findByAction($companyId, 'payment_delete', $since) as $entry) {
			$deleted = json_decode((string)$entry->getPayload(), true);
			// Recorded after the export as well: it was never in the file. Older log entries do not say when.
			if ($deleted['paid_on'] > $until || ($deleted['created_at'] ?? 0) > $since) {
				continue;
			}
			$document = $this->documents->findInCompany($companyId, (int)$entry->getEntityId());
			$certain = $all || $this->changesAccrualVat($companyId, $document, $deleted['method'] ?? null);
			if (!$certain && !$whenRefunded) {
				continue;
			}
			$sign = $document->getType() === 'credit_note' ? 1 : -1;
			$records[] = ['certain' => $certain, 'record' => ['kind' => 'payment_deleted', 'number' => (string)$document->getNumber(), 'date' => $deleted['paid_on'], 'amount' => $sign * (int)$deleted['amount']],
				'payment' => self::payment((int)($deleted['payment_id'] ?? 0), $deleted, (int)$document->getId())];
		}
		return $records;
	}

	/**
	 * Payments that change the period although they are dated before it, because
	 * a credit note of the period takes back the cash discount or splits what
	 * was received in another way, and those that only matter for a credited
	 * invoice: the period is calculated with and without them.
	 *
	 * @param list<array{record: array{kind: string, number: string, date: string, amount: int}, payment: array{id: int, document_id: int, amount: int, date: string, discount: bool}}> $earlier added or deleted since
	 * @param ?callable(array<string, mixed>): bool $byInvoice see find()
	 * @return list<array{kind: string, number: string, date: string, amount: int}>
	 */
	private function changingLater(int $companyId, string $from, string $until, array $earlier, ?callable $byInvoice, ?callable $whenRefunded): array {
		$surplus = $whenRefunded !== null;
		$whenRefunded ??= static fn (array $r): bool => false;
		$records = [];
		$to = date('Y-m-d', (int)strtotime($until . ' +1 day'));
		foreach ($earlier === [] ? [] : $this->taxes->findSettlements($companyId, $from, $to) as ['invoice' => $invoice, 'credits' => $credits, 'payments' => $payments]) {
			$ids = [$invoice['id'], ...array_column($credits, 'id')];
			$changes = array_filter($earlier, static fn (array $e): bool => in_array($e['payment']['document_id'], $ids, true));
			$deleted = array_column(array_filter($changes, static fn (array $e): bool => $e['record']['kind'] === 'payment_deleted'), 'payment');
			$added = array_column(array_column(array_filter($changes, static fn (array $e): bool => $e['record']['kind'] === 'payment'), 'payment'), 'id');
			$before = [...array_filter($payments, static fn (array $p): bool => !in_array($p['id'], $added, true)), ...$deleted];
			$found = [];
			foreach ([false, true] as $whenPaid) {
				$sums = static function (array $payments) use ($invoice, $credits, $from, $until, $byInvoice, $whenPaid, $whenRefunded, $surplus): array {
					$sums = [];
					$rows = $whenPaid ? PaidTaxes::rows($invoice, $credits, $payments) : [
						...array_filter(PaidTaxes::correctionRows($invoice, $credits, $payments), $whenRefunded),
						...array_filter(PaidTaxes::discountRows($invoice, $credits, $payments), static fn (array $r): bool => !$whenRefunded($r)),
						// Not in the export, which leaves the surplus on the customer account
						...($surplus ? PaidTaxes::surplusRows($invoice, $credits, $payments) : []),
					];
					foreach ($rows as $r) {
						if ($r['date'] >= $from && $r['date'] <= $until && $r['category'] !== PaidTaxes::EXCESS
							&& $whenPaid === ($invoice['prepayment'] || ($byInvoice !== null && !$byInvoice($r)))) {
							$key = $r['category'] . '|' . $r['rate_e6'];
							$sums[$key] = [($sums[$key][0] ?? 0) + $r['base'], ($sums[$key][1] ?? 0) + $r['tax']];
						}
					}
					return array_filter($sums, static fn (array $s): bool => $s !== [0, 0]);
				};
				if ($sums($before) != $sums($payments)) {
					// Those that matter on their own, if there are any
					$without = static fn (array $e): array => $e['record']['kind'] === 'payment_deleted' ? [...$payments, $e['payment']]
						: array_filter($payments, static fn (array $p): bool => $p['id'] !== $e['payment']['id']);
					$found += array_filter($changes, static fn (array $e): bool => $whenPaid || $sums($without($e)) != $sums($payments)) ?: $changes;
				}
			}
			array_push($records, ...array_column($found, 'record'));
		}
		return $records;
	}

	/**
	 * @param array<string, mixed> $row of the table or of the log
	 * @return array{id: int, document_id: int, amount: int, date: string, discount: bool, write_off: bool} see DocumentTaxMapper::findSettlements()
	 */
	private static function payment(int $id, array $row, int $documentId): array {
		return ['id' => $id, 'document_id' => $documentId, 'amount' => (int)$row['amount'], 'date' => substr((string)$row['paid_on'], 0, 10), 'discount' => in_array($row['method'] ?? null, Payment::NO_MONEY, true), 'write_off' => ($row['method'] ?? null) === Payment::WRITE_OFF];
	}

	private function changesAccrualVat(int $companyId, Document $document, ?string $method): bool {
		return in_array($method, Payment::NO_MONEY, true) || $document->getPrepayment()
			|| ($document->getReferencedDocumentId() !== null && $this->documents->findInCompany($companyId, $document->getReferencedDocumentId())->getPrepayment());
	}
}
