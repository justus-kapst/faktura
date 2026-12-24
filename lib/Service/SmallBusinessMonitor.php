<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Money\Money;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Turnover of small businesses against the limits of the scheme.
 *
 * Turnover = finalized invoices minus finalized credit notes by issue date,
 * plus cash income without an invoice from the cash book, as recorded in
 * Faktura. Turnover invoiced elsewhere, exempt turnover that
 * does not count and the cash basis (date of payment) are not considered;
 * the figure is a warning aid, not a tax calculation.
 */
class SmallBusinessMonitor {
	public const WARN_PERCENT = 80;

	public function __construct(
		private DocumentMapper $documents,
		private CashEntryMapper $cashEntries,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private ITimeFactory $time,
	) {
	}

	/** @return array<string, mixed>|null null if the company is not a small business */
	public function status(string $userId, int $companyId): ?array {
		$this->access->requireMember($userId, $companyId);
		$company = $this->companies->find($companyId);
		if (!$company->getSmallBusiness()) {
			return null;
		}
		$year = (int)substr(LocalDate::today($this->time), 0, 4);
		$limits = $this->limitsInCents($company);
		$current = $this->turnover($companyId, $year);
		$previous = $this->turnover($companyId, $year - 1);
		$level = match (true) {
			$previous > $limits['previous'] || $current > $limits['current'] => 'exceeded',
			$current > $limits['previous'] || $current * 100 >= $limits['current'] * self::WARN_PERCENT => 'warning',
			default => 'ok',
		};
		return [
			'year' => $year,
			'turnover' => $current,
			'previousTurnover' => $previous,
			'limit' => $limits['current'],
			'previousLimit' => $limits['previous'],
			'note' => $limits['note'],
			// Over the limit for the previous year: the scheme ends with this year
			'endsNextYear' => $current > $limits['previous'],
			'level' => $level,
		];
	}

	/**
	 * Turnover of a year and the year before against the limits, for the
	 * annual report.
	 *
	 * @return array{turnover: int, previousTurnover: int, limit: int, previousLimit: int}
	 */
	public function yearStatus(Company $company, int $year): array {
		$limits = $this->limitsInCents($company);
		return [
			'turnover' => $this->turnover((int)$company->getId(), $year),
			'previousTurnover' => $this->turnover((int)$company->getId(), $year - 1),
			'limit' => $limits['current'],
			'previousLimit' => $limits['previous'],
		];
	}

	/**
	 * Gross amount (cents) by which an invoice of $amount would cross the
	 * current-year limit, 0 if it stays within.
	 */
	public function excess(Company $company, int $year, int $amount): int {
		$limits = $this->limitsInCents($company);
		$after = $this->turnover((int)$company->getId(), $year) + $amount;
		return max(0, $after - $limits['current']);
	}

	private function turnover(int $companyId, int $year): int {
		return $this->documents->sumFinalForYear($companyId, $year) + $this->cashEntries->sumIncomeForYear($companyId, $year);
	}

	/** @return array{previous: int, current: int, note: string} */
	private function limitsInCents(Company $company): array {
		$limits = $this->countries->get($company->getCountryCode())->getSmallBusinessLimits();
		return [
			'previous' => Money::of($limits['previous'])->getMinor(),
			'current' => Money::of($limits['current'])->getMinor(),
			'note' => $limits['note'],
		];
	}
}
