<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Asset;

use Closure;

/**
 * Correction of the input tax of an asset when the company changes between
 * small business and VAT. Rules of a country.
 */
interface InputTaxCorrection {
	/** Assets bought before the change */
	public const CHANGE = 'change';
	/** Bought, but not in use yet when the company changed */
	public const UNUSED = 'unused';
	/** Sold or taken for private use: the rest of the period at once */
	public const SUPPLY = 'supply';

	/** Not calculated: changed within a year, so the share of the year is needed */
	public const WITHIN_YEAR = 'within_year';
	/** Not calculated: that was the year of first use, so what was deducted then is not known */
	public const FIRST_YEAR = 'first_year';
	/** Not calculated: taken for private use although nothing was deducted */
	public const WITHDRAWN = 'withdrawn';
	/** Not calculated: no longer usable, or not entered what happened to it */
	public const GONE = 'gone';

	/**
	 * What belongs in the returns of a year. A positive amount is deducted in
	 * addition, a negative one is paid back; null if it cannot be calculated.
	 *
	 * @param Closure(string): bool $vat whether the company charged VAT on a day
	 * @param list<string> $changes days on which that changed, ascending
	 * @return list<array{day: string, amount: ?int, reason: string, annualOnly: bool}> day: decides about the advance return; annualOnly: only in the annual return
	 */
	public function inYear(AssetInputTax $asset, Closure $vat, array $changes, int $year): array;
}
