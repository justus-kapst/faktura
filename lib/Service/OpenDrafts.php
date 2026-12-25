<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseMapper;

/**
 * Expense drafts that belong to a period but are not booked, so they are
 * missing in its reports. A draft may have no date yet: then the due day of
 * its fixed cost counts, or else the day it was entered.
 */
class OpenDrafts {
	public function __construct(
		private ExpenseMapper $expenses,
	) {
	}

	/**
	 * @param string $from "Y-m-d"
	 * @param string $to "Y-m-d", not included
	 * @param bool $byReceipt by receipt date (input tax) instead of payment date (cash basis)
	 * @return array{count: int, gross: int}
	 */
	public function between(int $companyId, string $from, string $to, bool $byReceipt): array {
		$out = ['count' => 0, 'gross' => 0];
		foreach ($this->expenses->findDrafts($companyId) as $e) {
			$date = self::date($e, $byReceipt);
			if ($date >= $from && $date < $to) {
				$out['count']++;
				$out['gross'] += $e->getGrossTotal();
			}
		}
		return $out;
	}

	private static function date(Expense $e, bool $byReceipt): string {
		$dates = $byReceipt
			? [$e->getReceiptDate(), $e->getFixedCostDue(), $e->getPaidOn()]
			: [$e->getPaidOn(), $e->getFixedCostDue(), $e->getReceiptDate()];
		foreach ($dates as $date) {
			if ($date !== null && $date !== '') {
				return substr($date, 0, 10);
			}
		}
		return date('Y-m-d', $e->getCreatedAt());
	}
}
