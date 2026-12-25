<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Asset;

use OCA\Faktura\Vendor\Brick\Math\BigDecimal;
use OCA\Faktura\Vendor\Brick\Math\RoundingMode;

/**
 * Austrian allowances that lower the taxable profit without being paid:
 *
 * - Investitionsfreibetrag (§ 11 EStG): a share of the cost of a new asset in
 *   the year it was acquired. It has to be claimed.
 * - Grundfreibetrag (§ 10 EStG): 15 % of the profit of a natural person, once
 *   a year. The tax office grants it by itself.
 *
 * The investment-based part of the Gewinnfreibetrag is not calculated.
 */
final class ProfitAllowances {
	/** What the user chose for an asset; null = not decided yet */
	public const NONE = 'none';
	public const STANDARD = 'standard';
	public const ECO = 'eco';
	public const CHOICES = [self::NONE, self::STANDARD, self::ECO];

	/** The asset has to stay for four years, and be usable that long */
	public const YEARS = 4;
	/** Cost per year the allowance is granted for, cents */
	public const MAX_BASE = 100_000_000;

	public const ADD_BACK_FIELD = '9337 Nachzuversteuernder Investitionsfreibetrag';
	public const BASIC_FIELD = '9221 Grundfreibetrag';

	/** From, percent, form field; standard and ecological. The raised rates end with 2026 (§ 124b Z 480 EStG). */
	private const PERIODS = [
		['from' => '2027-01-01', 'to' => null, 'standard' => [10, '9276 Investitionsfreibetrag (10 %)'], 'eco' => [15, '9277 Investitionsfreibetrag (15 %)']],
		['from' => '2025-11-01', 'to' => '2026-12-31', 'standard' => [20, '9344 Befristet erhöhter Investitionsfreibetrag (20 %)'], 'eco' => [22, '9345 Befristet erhöhter Investitionsfreibetrag (22 %)']],
		['from' => '2023-01-01', 'to' => '2025-10-31', 'standard' => [10, '9276 Investitionsfreibetrag (10 %)'], 'eco' => [15, '9277 Investitionsfreibetrag (15 %)']],
	];

	/** @return ?array{standard: array{0: int, 1: string}, eco: array{0: int, 1: string}} percent and form field, null before 2023 */
	public static function rates(string $acquiredOn): ?array {
		foreach (self::PERIODS as $p) {
			if ($acquiredOn >= $p['from'] && ($p['to'] === null || $acquiredOn <= $p['to'])) {
				return ['standard' => $p['standard'], 'eco' => $p['eco']];
			}
		}
		return null;
	}

	/** Periods for the frontend. */
	public static function periods(): array {
		return array_map(static fn (array $p): array => ['from' => $p['from'], 'to' => $p['to'], 'standard' => $p['standard'][0], 'eco' => $p['eco'][0]], self::PERIODS);
	}

	/** Why an asset gets no investment allowance, or null when nothing known speaks against it. */
	public static function obstacle(string $acquiredOn, int $usefulLifeYears, string $method, bool $used, string $assetType, int $privatePercentE6): ?string {
		return match (true) {
			self::rates($acquiredOn) === null => 'Only for assets acquired since 2023',
			$method === Depreciation::IMMEDIATE => 'Not for low-value assets that are written off at once',
			$usefulLifeYears < self::YEARS => 'Only with a useful life of at least 4 years',
			$used => 'Not for used assets',
			$assetType === CarRules::CAR => 'Not for cars with CO₂ emissions',
			// Then the asset belongs to the private assets (EStR 2000 Rz 479 to 481 and 3811)
			$privatePercentE6 > 50_000_000 => 'Not for assets used privately for more than half',
			default => null,
		};
	}

	/** Whether the asset left before the four years were over; they start on the day after the purchase (EStR 2000 Rz 3827). */
	public static function leftEarly(string $acquiredOn, string $disposedOn): bool {
		return $disposedOn <= ((int)substr($acquiredOn, 0, 4) + self::YEARS) . substr($acquiredOn, 4);
	}

	public static function percentOf(int $amount, int $percent): int {
		return BigDecimal::of($amount)->multipliedBy($percent)->dividedBy(100, 0, RoundingMode::HALF_UP)->toInt();
	}

	/** Grundfreibetrag for a profit, 0 for a loss. Not known before 2022. */
	public static function basic(int $profit, int $year): int {
		if ($profit <= 0 || $year < 2022) {
			return 0;
		}
		return self::percentOf(min($profit, $year < 2024 ? 3_000_000 : 3_300_000), 15);
	}

	/**
	 * Corporations do not get the Grundfreibetrag, partners only by their
	 * share. The legal form is free text.
	 *
	 * @return 'person'|'partnership'|'corporation'
	 */
	public static function owner(string $legalForm, string $name): string {
		$text = ' ' . $legalForm . ' ' . $name . ' ';
		return match (true) {
			preg_match('/(?<!\pL)(G\.?m\.?b\.?H\.?|m\.?\s?b\.?\s?H\.?|AG|FlexCo|FlexKapG|Flexible Kapitalgesellschaft|Aktiengesellschaft|Genossenschaft|e\.?\s?Gen\.?|Verein|SE)(?!\pL)/ui', $text) === 1
				&& preg_match('/(?<!\pL)KG(?!\pL)/u', $text) !== 1 => 'corporation',
			preg_match('/(?<!\pL)(OG|KG|GesbR|GesnbR)(?!\pL)/u', $text) === 1 => 'partnership',
			default => 'person',
		};
	}
}
