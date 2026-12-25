<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\CashBook\CashTypes;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Money\Money;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Turnover of small businesses against the limits of the scheme.
 *
 * Austria counts what was supplied in the year, by the date of supply on the
 * invoice. Germany counts what was received. Cash income without an invoice is
 * added. Faktura does not know turnover from elsewhere, and cannot tell what
 * does not count (sale of assets, services taxable abroad, some exempt
 * turnover). So the figure is an aid: the user can overrule it, see confirm().
 */
class SmallBusinessMonitor {
	use TTransactional;

	public const WARN_PERCENT = 80;

	/** The turnover of the year before the supply was above the limit */
	public const PREVIOUS = 'small_business_previous';
	/** Above the limit of the year with this invoice, or already before it */
	public const CURRENT = 'small_business_limit';
	/** Turnover counts when it is paid: above the limit if the invoice is paid within the year */
	public const WHEN_PAID = 'small_business_when_paid';

	private const MESSAGES = [
		self::PREVIOUS => 'The turnover of the year before was above the small business limit, so this invoice must show VAT: turn off the small business setting. Supplies made before 1 January stay without VAT; for those, enter the date of supply.',
		self::CURRENT => 'With this invoice the turnover exceeds the small business limit. The invoice must show VAT: turn off the small business setting and charge VAT.',
		self::WHEN_PAID => 'If this invoice is paid this year, the turnover exceeds the small business limit. The invoice must then show VAT: turn off the small business setting and charge VAT.',
	];

	public function __construct(
		private DocumentMapper $documents,
		private CashEntryMapper $cashEntries,
		private PaidTaxes $paidTaxes,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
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
		$limits = $this->limitsInCents($company, $year);
		$current = $this->turnover($company, $year);
		$previous = $this->turnover($company, $year - 1);
		$checked = self::checked($company)[$year] ?? [];
		$exceeded = match (true) {
			$previous > $limits['previous'] && !in_array(self::PREVIOUS, $checked, true) => 'previous',
			$current > $limits['current'] && !in_array(self::CURRENT, $checked, true) => 'current',
			default => null,
		};
		$level = match (true) {
			$exceeded !== null => 'exceeded',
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
			'exceeded' => $exceeded,
			'countsWhenPaid' => $limits['whenPaid'],
		];
	}

	/**
	 * Turnover of a year and the year before against the limits, for the
	 * annual report.
	 *
	 * @return array{turnover: int, previousTurnover: int, limit: int, previousLimit: int}
	 */
	public function yearStatus(Company $company, int $year): array {
		$limits = $this->limitsInCents($company, $year);
		return [
			'turnover' => $this->turnover($company, $year),
			'previousTurnover' => $this->turnover($company, $year - 1),
			'limit' => $limits['current'],
			'previousLimit' => $limits['previous'],
		];
	}

	/**
	 * Refuses an invoice without VAT when the turnover is above a limit, unless
	 * the user has confirmed it for that year. What was supplied before the
	 * scheme ended stays without VAT, also when it is invoiced later (AT UStR
	 * 2000 Rz 996, DE UStAE 19.7 Abs. 1), so the year of the supply decides.
	 *
	 * @throws FinalizationException reason PREVIOUS, CURRENT or WHEN_PAID
	 */
	public function assertWithinLimits(Company $company, Document $document): void {
		$found = $this->find($company, $document);
		if ($found !== null) {
			throw new FinalizationException($found['reason'], self::MESSAGES[$found['reason']]);
		}
	}

	/**
	 * The user has checked the turnover: invoices like this one may still be
	 * issued without VAT. Counts for all invoices with the same year and limit.
	 *
	 * @return array{year: ?int, reason: ?string} null if no limit is in the way
	 */
	public function confirm(string $userId, int $companyId, int $documentId): array {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $documentId): array {
			$this->audit->lock($companyId);
			$company = $this->companies->find($companyId);
			$document = $this->documents->findInCompany($companyId, $documentId);
			$found = $document->getSmallBusiness() && $document->getType() === 'invoice' ? $this->find($company, $document) : null;
			if ($found === null) {
				return ['year' => null, 'reason' => null];
			}
			$checked = self::checked($company);
			$checked[$found['year']][] = $found['reason'];
			$company->setSmallBusinessChecked(json_encode($checked, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
			$company->setUpdatedAt($this->time->getTime());
			$this->companies->update($company);
			$this->audit->record($companyId, $userId, 'company', $companyId, 'small_business_checked', $found + ['document_id' => $documentId]);
			return $found;
		}, $this->db);
	}

	/** @return ?array{year: int, reason: string} the first limit an invoice without VAT is above and the user has not checked */
	private function find(Company $company, Document $document): ?array {
		$issued = $document->getIssueDate() ?? LocalDate::today($this->time);
		$year = (int)substr($document->getServiceDateTo() ?? $document->getServiceDateFrom() ?? $issued, 0, 4);
		$limits = $this->limitsInCents($company, $year);
		$turnover = $this->turnover($company, $year);
		$above = $turnover + $document->getNetTotal() > $limits['current'];
		$reason = match (true) {
			$turnover > $limits['current'] || ($above && !$limits['whenPaid']) => self::CURRENT,
			// What is only invoiced after the year is paid too late to count there
			$above && (int)substr(max($issued, LocalDate::today($this->time)), 0, 4) === $year => self::WHEN_PAID,
			default => null,
		};
		$reasons = array_diff(array_filter([$this->turnover($company, $year - 1) > $limits['previous'] ? self::PREVIOUS : null, $reason]), self::checked($company)[$year] ?? []);
		return $reasons === [] ? null : ['year' => $year, 'reason' => reset($reasons)];
	}

	/** @return array<int, list<string>> reasons the user has checked, by year */
	private static function checked(Company $company): array {
		$checked = json_decode((string)$company->getSmallBusinessChecked(), true);
		return is_array($checked) ? array_map(static fn (mixed $reasons): array => array_values((array)$reasons), $checked) : [];
	}

	private function turnover(Company $company, int $year): int {
		$companyId = (int)$company->getId();
		$from = sprintf('%04d-01-01', $year);
		$to = sprintf('%04d-01-01', $year + 1);
		$sum = 0;
		if ($this->countries->get($company->getCountryCode())->countsSmallBusinessTurnoverWhenPaid()) {
			foreach ($this->paidTaxes->between($companyId, $from, $to) as $row) {
				$sum += $row['category'] === PaidTaxes::EXCESS ? 0 : $row['base'];
			}
		} else {
			$sum = $this->documents->sumSuppliedInYear($companyId, $year);
		}
		foreach ($this->cashEntries->findProfitAndLoss($companyId, $from, $to) as $entry) {
			if ($entry->getType() === CashTypes::INCOME) {
				$sum += $entry->getAmount() - array_sum(array_column($entry->taxRows(), 'tax'));
			}
		}
		return $sum;
	}

	/** @return array{previous: int, current: int, whenPaid: bool, note: string} */
	private function limitsInCents(Company $company, int $year): array {
		$country = $this->countries->get($company->getCountryCode());
		$limits = $country->getSmallBusinessLimits();
		$founded = $limits['founding'] !== null && (int)substr((string)$company->getBusinessStart(), 0, 4) === $year;
		return [
			'previous' => Money::of($limits['previous'])->getMinor(),
			'current' => Money::of($founded ? $limits['founding'] : $limits['current'])->getMinor(),
			'whenPaid' => $country->countsSmallBusinessTurnoverWhenPaid(),
			'note' => $limits['note'],
		];
	}
}
