<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeInterface;
use InvalidArgumentException;
use LogicException;
use OCA\Faktura\Db\NumberRange;
use OCA\Faktura\Db\NumberRangeMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Hands out gapless document numbers.
 *
 * Gapless works because the counter is incremented inside the caller's
 * transaction: the UPDATE row-locks the range (PostgreSQL, MySQL) or the
 * whole database (SQLite) until commit, so concurrent finalizations queue up,
 * and if anything later in the transaction fails, the rollback also undoes the
 * increment. Numbers are therefore only consumed by committed documents.
 *
 * Range rows are created by prepare() BEFORE the transaction: on PostgreSQL a
 * failed INSERT (unique violation from a concurrent request) would abort the
 * whole surrounding transaction.
 *
 * Ranges: the row with year = 0 holds the configured pattern for a document
 * type. Patterns with a year token get one counter row per year (reset on
 * 1 January); other patterns count continuously in the year = 0 row.
 */
class NumberRangeService {
	public const TYPE_CUSTOMER = 'customer';

	public const DEFAULT_PATTERNS = [
		'invoice' => 'RE-{YYYY}-{NNNN}',
		'credit_note' => 'RK-{YYYY}-{NNNN}',
		'quote' => 'AN-{YYYY}-{NNNN}',
		'order_confirmation' => 'AU-{YYYY}-{NNNN}',
		'delivery_note' => 'LS-{YYYY}-{NNNN}',
		'expense' => 'AB-{YYYY}-{NNNN}',
		'cash' => 'KB-{YYYY}-{NNNN}',
		// Not legally required to be gapless, but sequential numbers are expected
		self::TYPE_CUSTOMER => 'K-{NNNNN}',
	];

	/** Ranges a company can set up itself. The cash book keeps its own, it must not be renumbered. */
	public const CONFIGURABLE = ['invoice', 'credit_note', 'quote', 'order_confirmation', 'delivery_note', 'expense', self::TYPE_CUSTOMER];

	/** Without a legal need for gapless numbers, so numbers may be skipped at any time */
	private const MAY_SKIP = ['quote', 'order_confirmation', 'delivery_note', self::TYPE_CUSTOMER];

	private const MAX_NEXT = 99_999_999;

	/** type => table and columns that hold the assigned numbers */
	private const NUMBERED = [
		'expense' => ['faktura_expenses', 'number'],
		self::TYPE_CUSTOMER => ['faktura_customers', 'customer_number'],
	];

	public function __construct(
		private IDBConnection $db,
		private NumberRangeMapper $mapper,
	) {
	}

	/**
	 * Makes sure the range rows needed for next() exist. Call outside of any
	 * transaction. Idempotent and safe under concurrency.
	 */
	public function prepare(int $companyId, string $documentType, DateTimeInterface $date): void {
		$template = $this->findOrCreate($companyId, $documentType, 0, self::DEFAULT_PATTERNS[$documentType]
			?? throw new LogicException('No number range for document type ' . $documentType));
		if ((new NumberPattern($template->getPattern()))->usesYearlyReset()) {
			$this->findOrCreate($companyId, $documentType, (int)$date->format('Y'), $template->getPattern());
		}
	}

	/**
	 * Reserves and returns the next number. Must run inside a transaction,
	 * after prepare() for the same company, type and date.
	 */
	public function next(int $companyId, string $documentType, DateTimeInterface $date): string {
		if (!$this->db->inTransaction()) {
			throw new LogicException('Document numbers may only be assigned inside a transaction');
		}
		$template = $this->mapper->findRange($companyId, $documentType, 0);
		$pattern = new NumberPattern($template->getPattern());
		$range = $pattern->usesYearlyReset()
			? $this->mapper->findRange($companyId, $documentType, (int)$date->format('Y'))
			: $template;

		do {
			$number = $pattern->format($this->increment($range->getId()), $date);
			// A customer number may have come with an import or been typed by hand
		} while ($documentType === self::TYPE_CUSTOMER && $this->isAssigned($companyId, $documentType, $number));
		return $number;
	}

	/** Whether the numbers of a type start again every year. */
	public function restartsYearly(int $companyId, string $documentType): bool {
		try {
			$pattern = $this->mapper->findRange($companyId, $documentType, 0)->getPattern();
		} catch (DoesNotExistException) {
			$pattern = self::DEFAULT_PATTERNS[$documentType];
		}
		return (new NumberPattern($pattern))->usesYearlyReset();
	}

	/** How many numbers of a type have been assigned so far, over all years. */
	public function assigned(int $companyId, string $documentType): int {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('next_value', 'first_value')
			->from('faktura_number_ranges')
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('document_type', $qb->createNamedParameter($documentType)))
			->executeQuery();
		$sum = 0;
		while (($row = $result->fetch()) !== false) {
			$sum += (int)$row['next_value'] - (int)$row['first_value'];
		}
		$result->closeCursor();
		return $sum;
	}

	/** Sets the pattern for a document type (only affects numbers assigned afterwards). */
	public function setPattern(int $companyId, string $documentType, string $pattern): void {
		new NumberPattern($pattern); // validate
		$template = $this->findOrCreate($companyId, $documentType, 0, $pattern);
		$template->setPattern($pattern);
		$this->mapper->update($template);
	}

	/**
	 * The ranges a company can set up, as they apply on the given date.
	 *
	 * @return list<array{type: string, pattern: string, next: int, preview: string, started: bool, maySkip: bool}>
	 */
	public function overview(int $companyId, DateTimeInterface $date): array {
		return array_map(function (string $type) use ($companyId, $date): array {
			$this->prepare($companyId, $type, $date);
			$pattern = new NumberPattern($this->mapper->findRange($companyId, $type, 0)->getPattern());
			$range = $this->counter($companyId, $type, $pattern, $date);
			return [
				'type' => $type,
				'pattern' => $pattern->pattern,
				'next' => $range->getNextValue(),
				'preview' => $pattern->format($range->getNextValue(), $date),
				'started' => $range->getNextValue() > $range->getFirstValue(),
				'maySkip' => in_array($type, self::MAY_SKIP, true),
			];
		}, self::CONFIGURABLE);
	}

	/**
	 * Sets pattern and next number of the ranges. Numbers of invoices,
	 * corrections and expenses have to be gapless: their counter can be set
	 * only until the first number was assigned. Must run inside a transaction
	 * that holds the lock of the company, after prepareConfigure().
	 *
	 * @param array<string, array{pattern: string, next: ?int}> $ranges by type
	 * @return array<string, string> errors by "type.field"
	 */
	public function configure(int $companyId, array $ranges, DateTimeInterface $date): array {
		$errors = [];
		$seen = [];
		foreach (array_diff(array_diff(self::CONFIGURABLE, [self::TYPE_CUSTOMER]), array_keys($ranges)) as $type) {
			$seen[self::shape($this->mapper->findRange($companyId, $type, 0)->getPattern())] = true;
		}
		foreach ($ranges as $type => ['pattern' => $text, 'next' => $next]) {
			try {
				$pattern = self::checkedPattern($text);
			} catch (InvalidArgumentException) {
				$errors[$type . '.pattern'] = 'Invalid number pattern';
				continue;
			}
			$shape = self::shape($text);
			if ($type !== self::TYPE_CUSTOMER) {
				if (isset($seen[$shape])) {
					$errors[$type . '.pattern'] = 'Another number range has this pattern';
					continue;
				}
				$seen[$shape] = true;
			}
			$template = $this->mapper->findRange($companyId, $type, 0);
			if ($template->getPattern() !== $text) {
				$template->setPattern($text);
				$template = $this->mapper->update($template);
			}
			$range = $pattern->usesYearlyReset() ? $this->counter($companyId, $type, $pattern, $date) : $template;
			$old = $range->getNextValue();
			if ($next !== null && $next !== $old) {
				$started = $old > $range->getFirstValue();
				if ($next < 1 || $next > self::MAX_NEXT) {
					$errors[$type . '.next'] = 'Out of range';
					continue;
				}
				if ($started && !in_array($type, self::MAY_SKIP, true)) {
					$errors[$type . '.next'] = 'Numbers have already been assigned, so the counter can no longer be changed';
					continue;
				}
				if ($started && $next < $old) {
					$errors[$type . '.next'] = 'Must not be below the numbers already assigned';
					continue;
				}
				$range->setFirstValue($started ? $range->getFirstValue() + $next - $old : $next);
				$range->setNextValue($next);
				$this->mapper->update($range);
			}
			if ($this->isAssigned($companyId, $type, $pattern->format($range->getNextValue(), $date))) {
				$errors[$type . '.next'] = 'This number is already in use';
			}
		}
		return $errors;
	}

	/** Creates the rows configure() needs. Call outside of any transaction. */
	public function prepareConfigure(int $companyId, DateTimeInterface $date): void {
		foreach (self::CONFIGURABLE as $type) {
			$this->findOrCreate($companyId, $type, 0, self::DEFAULT_PATTERNS[$type]);
			$this->findOrCreate($companyId, $type, (int)$date->format('Y'), self::DEFAULT_PATTERNS[$type]);
		}
	}

	/** Two kinds of documents with the same numbers could not be told apart, however many digits they have */
	private static function shape(string $pattern): string {
		return mb_strtolower((string)preg_replace('/\{N+\}/', '{N}', $pattern));
	}

	private static function checkedPattern(string $text): NumberPattern {
		$pattern = new NumberPattern($text);
		if (mb_strlen($text) > 40 || preg_match('#^[\p{L}\p{N}{} ._/-]+$#u', $text) !== 1 || trim($text) !== $text) {
			throw new InvalidArgumentException('Invalid number pattern');
		}
		return $pattern;
	}

	private function counter(int $companyId, string $type, NumberPattern $pattern, DateTimeInterface $date): NumberRange {
		return $this->mapper->findRange($companyId, $type, $pattern->usesYearlyReset() ? (int)$date->format('Y') : 0);
	}

	private function isAssigned(int $companyId, string $type, string $number): bool {
		[$table, $column] = self::NUMBERED[$type] ?? ['faktura_documents', 'number'];
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($table)
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq($column, $qb->createNamedParameter($number)))
			->setMaxResults(1);
		if ($table === 'faktura_documents') {
			$qb->andWhere($qb->expr()->eq('type', $qb->createNamedParameter($type)));
		}
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	private function increment(int $rangeId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update('faktura_number_ranges')
			->set('next_value', $qb->createFunction($qb->getColumnName('next_value') . ' + 1'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($rangeId, IQueryBuilder::PARAM_INT)))
			->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('next_value')
			->from('faktura_number_ranges')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($rangeId, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$next = (int)$result->fetchOne();
		$result->closeCursor();
		return $next - 1;
	}

	private function findOrCreate(int $companyId, string $documentType, int $year, string $pattern): NumberRange {
		try {
			return $this->mapper->findRange($companyId, $documentType, $year);
		} catch (DoesNotExistException) {
		}
		$range = new NumberRange();
		$range->setCompanyId($companyId);
		$range->setDocumentType($documentType);
		$range->setYear($year);
		$range->setPattern($pattern);
		$range->setNextValue(1);
		$range->setFirstValue(1);
		try {
			return $this->mapper->insert($range);
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			// Created concurrently by another request
			return $this->mapper->findRange($companyId, $documentType, $year);
		}
	}
}
