<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\Document;

/**
 * How a company was taxed on a given day: small business or not, VAT on
 * payments received (Ist) or on invoices issued (Soll).
 *
 * The company has the current settings, and the days on which they changed.
 * Each change turned the setting over, so the state before is known. Without
 * a day, the current setting counts for all years.
 */
class TaxHistory {
	public const SMALL_BUSINESS = 'smallBusiness';
	public const CASH_BASIS = 'vatCashBasis';

	public static function smallBusinessOn(Company $company, string $day): bool {
		return self::on(self::changes($company, self::SMALL_BUSINESS), (bool)$company->getSmallBusiness(), $day);
	}

	public static function cashBasisOn(Company $company, string $day): bool {
		return self::on(self::cashBasisChanges($company), (bool)$company->getVatCashBasis(), $day);
	}

	/**
	 * Whether a document that is not issued yet is one of a small business. The
	 * day of the supply decides (AT UStR 2000 Rz 996, DE UStAE 19.7 Abs. 1 and
	 * 5), without one the date of the invoice. Templates of recurring invoices
	 * and offers without a date of supply are about what comes.
	 *
	 * @param bool $laterPaymentsTaxed DE: a change within the year means that the limit was exceeded; then
	 *                                 everything paid afterwards is taxed, also for supplies made before
	 *                                 (see CountryModule::countsSmallBusinessTurnoverWhenPaid())
	 */
	public static function smallBusinessFor(Company $company, Document $document, bool $laterPaymentsTaxed, string $today): bool {
		if ($document->getStatus() === 'template') {
			return (bool)$company->getSmallBusiness();
		}
		$day = $document->getServiceDateTo() ?? $document->getServiceDateFrom() ?? ($document->isPaper() ? null : $document->getIssueDate()) ?? $today;
		$day = substr($day, 0, 10);
		if (!self::smallBusinessOn($company, $day)) {
			return false;
		}
		// The next change after a day as a small business is one to VAT
		$next = array_values(array_filter(self::changes($company, self::SMALL_BUSINESS), static fn (string $c): bool => $c > $day))[0] ?? null;
		return !$laterPaymentsTaxed || $next === null || str_ends_with($next, '-01-01');
	}

	/** Whether a year has not a single day with VAT. */
	public static function smallBusinessAllYear(Company $company, int $year): bool {
		$changed = array_filter(self::changes($company, self::SMALL_BUSINESS), static fn (string $c): bool => $c > $year . '-01-01' && $c <= $year . '-12-31');
		return $changed === [] && self::smallBusinessOn($company, $year . '-01-01');
	}

	/** @return list<string> days on which the company became a small business or stopped being one, ascending */
	public static function smallBusinessChanges(Company $company): array {
		return self::changes($company, self::SMALL_BUSINESS);
	}

	/** @return list<string> days on which the method changed, ascending; empty if the current one counts for all years */
	public static function cashBasisChanges(Company $company): array {
		return self::changes($company, self::CASH_BASIS);
	}

	/** The day since when the current setting counts, null for all years. */
	public static function since(Company $company, string $setting): ?string {
		$changes = self::changes($company, $setting);
		return $changes === [] ? null : end($changes);
	}

	/**
	 * Whether the VAT of an invoice counts when it is paid, by the method on
	 * the day of the supply (or of the invoice, if that was issued earlier).
	 *
	 * Issued under Soll, it stays like that. Under Ist too, with one exception:
	 * where open amounts fall due with the change to Soll (AT), what happens
	 * to the invoice from that day on goes by the invoice.
	 *
	 * @param array<int, string> $supplied day by id of the invoice, see DocumentMapper::findSupplyDays()
	 * @param bool $openFallsDue see CountryModule::taxesOpenInvoicesOnChange()
	 * @return callable(array<string, mixed>): bool for rows of PaidTaxes and DocumentTaxMapper
	 */
	public static function countsWhenPaid(Company $company, array $supplied, bool $openFallsDue): callable {
		$changes = self::cashBasisChanges($company);
		if ($changes === []) {
			$always = (bool)$company->getVatCashBasis();
			return static fn (array $r): bool => $always;
		}
		return static function (array $r) use ($company, $supplied, $changes, $openFallsDue): bool {
			$day = $supplied[$r['invoice_id'] ?? 0] ?? $r['date'];
			if (!self::cashBasisOn($company, $day)) {
				return false;
			}
			// The next change after a day under Ist is one to Soll
			$next = array_values(array_filter($changes, static fn (string $c): bool => $c > $day))[0] ?? null;
			return !$openFallsDue || $next === null || $r['date'] < $next;
		};
	}

	/**
	 * Applies a change of a setting that the company has already taken over.
	 *
	 * @param bool $before the setting until now
	 * @param ?string $since first day of the new setting, or of the unchanged one if only the day is corrected; null: for all years
	 */
	public static function change(Company $company, string $setting, bool $before, ?string $since): void {
		$now = (bool)($setting === self::SMALL_BUSINESS ? $company->getSmallBusiness() : $company->getVatCashBasis());
		$changes = self::changes($company, $setting);
		if ($now === $before) {
			// Only the day is corrected: as if the last change had not been made yet
			array_pop($changes);
			$before = !$now;
		}
		if ($since === null) {
			$changes = [];
		} else {
			$until = date('Y-m-d', (int)strtotime($since . ' -1 day'));
			$changed = self::on($changes, $before, $until) !== $now;
			$changes = array_values(array_filter($changes, static fn (string $c): bool => $c < $since));
			if ($changed) {
				$changes[] = $since;
			}
		}
		$all = [$setting => $changes] + self::all($company);
		$all = array_filter($all, static fn (array $days): bool => $days !== []);
		$company->setTaxChanges($all === [] ? null : json_encode($all, JSON_THROW_ON_ERROR));
	}

	/** @param list<string> $changes */
	private static function on(array $changes, bool $current, string $day): bool {
		$later = count(array_filter($changes, static fn (string $c): bool => $c > $day));
		return $later % 2 === 0 ? $current : !$current;
	}

	/** @return list<string> */
	private static function changes(Company $company, string $setting): array {
		return self::all($company)[$setting] ?? [];
	}

	/** @return array<string, list<string>> */
	private static function all(Company $company): array {
		$all = json_decode((string)$company->getTaxChanges(), true);
		$result = [];
		foreach (is_array($all) ? $all : [] as $setting => $days) {
			$days = array_values(array_filter((array)$days, is_string(...)));
			sort($days);
			$result[$setting] = $days;
		}
		return $result;
	}
}
