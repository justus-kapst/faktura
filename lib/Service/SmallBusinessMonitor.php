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
	 * What was received without VAT although the limit of the year was already
	 * exceeded. Where turnover counts when it is paid, the payment that exceeds
	 * the limit is taxed in full, and so is everything received after it, also
	 * for supplies made before (DE UStAE 19.7 Abs. 1). Left out once a credit
	 * note took the invoice back.
	 *
	 * @param string $from [from, to) within one year, for the payments that are named
	 * @return list<array{number: string, date: string, amount: int}> amount: cents received since then, less refunds
	 */
	public function untaxedAboveLimit(Company $company, string $from, string $to): array {
		$year = (int)substr($from, 0, 4);
		$start = sprintf('%04d-01-01', $year);
		$limits = $this->limitsInCents($company, $year);
		if (!$limits['whenPaid'] || !TaxHistory::smallBusinessOn($company, $start) || in_array(self::CURRENT, self::checked($company)[$year] ?? [], true)) {
			return [];
		}
		$payments = [];
		foreach ($this->received($company, $year) as $row) {
			// The parts of one payment belong together
			$key = $row['date'] . '|' . ($row['payment_id'] ?? $row['number']) . '|' . $row['key'];
			$payments[$key] ??= ['base' => 0, 'untaxed' => 0] + $row;
			$payments[$key]['base'] += $row['base'];
			$payments[$key]['untaxed'] += $row['exempt'] ? $row['base'] : 0;
		}
		usort($payments, static fn (array $a, array $b): int => [$a['date'], $a['payment_id'] ?? 0] <=> [$b['date'], $b['payment_id'] ?? 0]);
		$sum = 0;
		$above = false;
		$found = [];
		foreach ($payments as $p) {
			$sum += $p['base'];
			$above = $above || $sum > $limits['current'];
			if ($above && $p['untaxed'] !== 0) {
				$found[$p['key']] ??= ['number' => $p['number'], 'date' => $p['date'], 'amount' => 0, 'named' => false];
				$found[$p['key']]['amount'] += $p['untaxed'];
				$found[$p['key']]['named'] = $found[$p['key']]['named'] || ($p['untaxed'] > 0 && $p['date'] >= $from && $p['date'] < $to);
			}
		}
		return array_values(array_map(static fn (array $f): array => ['number' => $f['number'], 'date' => $f['date'], 'amount' => $f['amount']],
			array_filter($found, static fn (array $f): bool => $f['named'] && $f['amount'] > 0)));
	}

	/** @return list<array{number: string, date: string, amount: int}> see untaxedAboveLimit(), of the current year */
	public function untaxedThisYear(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$year = (int)substr(LocalDate::today($this->time), 0, 4);
		return $this->untaxedAboveLimit($this->companies->find($companyId), sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1));
	}

	/**
	 * The first day with VAT if a small business turns the setting off now.
	 * Within a year that is the day the limit was exceeded: from this supply
	 * on (AT UStR 2000 Rz 996), or from this payment on (DE UStAE 19.7 Abs.
	 * 1). Otherwise the scheme ends with a year.
	 *
	 * @return array{day: ?string, reason: string, countsWhenPaid: bool} reason: limit, previous (the turnover of the
	 *                                                                   year before), year (nothing issued yet), or unknown without a day
	 */
	public function firstVatDay(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$company = $this->companies->find($companyId);
		$today = LocalDate::today($this->time);
		$year = (int)substr($today, 0, 4);
		$start = sprintf('%04d-01-01', $year);
		$whenPaid = $this->limitsInCents($company, $year)['whenPaid'];
		$found = static fn (?string $day, string $reason): array => ['day' => $day, 'reason' => $reason, 'countsWhenPaid' => $whenPaid];

		// Exceeded last year and not noticed until now
		$day = TaxHistory::smallBusinessOn($company, sprintf('%04d-01-01', $year - 1)) ? $this->exceededOn($company, $year - 1) : null;
		if ($day !== null) {
			return $found($day, 'limit');
		}
		$limits = $this->limitsInCents($company, $year);
		if ($this->turnover($company, $year - 1) > $limits['previous'] && !in_array(self::PREVIOUS, self::checked($company)[$year] ?? [], true)) {
			return $found($start, 'previous');
		}
		$day = $this->exceededOn($company, $year);
		if ($day !== null && $day <= $today) {
			return $found($day, 'limit');
		}
		$issued = $this->turnover($company, $year) !== 0 || $this->documents->sumSuppliedByDay($companyId, $year) !== [];
		return $issued ? $found(null, 'unknown') : $found($start, 'year');
	}

	/** The day on which the turnover of a year exceeded its limit, null if it did not or the user has overruled it */
	private function exceededOn(Company $company, int $year): ?string {
		$limits = $this->limitsInCents($company, $year);
		if (in_array(self::CURRENT, self::checked($company)[$year] ?? [], true)) {
			return null;
		}
		$days = $limits['whenPaid'] ? [] : $this->documents->sumSuppliedByDay((int)$company->getId(), $year);
		foreach ($this->received($company, $year, !$limits['whenPaid']) as $row) {
			$days[$row['date']] = ($days[$row['date']] ?? 0) + $row['base'];
		}
		ksort($days);
		$sum = 0;
		foreach ($days as $day => $amount) {
			$sum += $amount;
			if ($sum > $limits['current']) {
				return (string)$day;
			}
		}
		return null;
	}

	/**
	 * Turnover received in a year, invoices and cash income.
	 *
	 * @return list<array{key: string, number: string, date: string, payment_id: ?int, base: int, exempt: bool}>
	 */
	private function received(Company $company, int $year, bool $onlyCash = false): array {
		$from = sprintf('%04d-01-01', $year);
		$to = sprintf('%04d-01-01', $year + 1);
		$rows = [];
		foreach ($onlyCash ? [] : $this->paidTaxes->between((int)$company->getId(), $from, $to) as $r) {
			if ($r['category'] !== PaidTaxes::EXCESS) {
				// Invoices only have the category E when they were issued as a small business
				$rows[] = ['key' => 'i' . $r['invoice_id'], 'number' => $r['number'], 'date' => $r['date'], 'payment_id' => $r['payment_id'], 'base' => $r['base'], 'exempt' => $r['category'] === 'E'];
			}
		}
		foreach ($this->cashEntries->findProfitAndLoss((int)$company->getId(), $from, $to) as $e) {
			if ($e->getType() === CashTypes::INCOME) {
				$tax = array_sum(array_column($e->taxRows(), 'tax'));
				$rows[] = ['key' => 'c' . $e->getId(), 'number' => (string)$e->getNumber(), 'date' => $e->getEntryDate(), 'payment_id' => null, 'base' => $e->getAmount() - $tax,
					'exempt' => $tax === 0 && TaxHistory::smallBusinessOn($company, $e->getEntryDate())];
			}
		}
		return $rows;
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
