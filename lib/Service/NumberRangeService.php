<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeInterface;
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
		'expense' => 'AB-{YYYY}-{NNNN}',
		'cash' => 'KB-{YYYY}-{NNNN}',
		// Not legally required to be gapless, but sequential numbers are expected
		self::TYPE_CUSTOMER => 'K-{NNNNN}',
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

		$counter = $this->increment($range->getId());
		return $pattern->format($counter, $date);
	}

	/** How many numbers of a type have been assigned so far, over all years. */
	public function assigned(int $companyId, string $documentType): int {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('next_value')
			->from('faktura_number_ranges')
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('document_type', $qb->createNamedParameter($documentType)))
			->executeQuery();
		$sum = 0;
		while (($next = $result->fetchOne()) !== false) {
			$sum += (int)$next - 1;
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
