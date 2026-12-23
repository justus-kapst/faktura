<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Payment\Import;

use DateTimeImmutable;
use OCA\Faktura\Money\Money;

/**
 * Parses amounts and dates as they appear in bank CSV exports, without ever
 * going through floats.
 */
final class CsvValueParser {
	/**
	 * Accepts e.g. "1.234,56", "-1.234,56", "1.234,56-" (trailing minus, common
	 * in AT exports), "+12,00", "EUR 12,00", "(12.00)" (accounting negative).
	 *
	 * @throws InvalidValueException
	 */
	public static function amount(string $raw, string $currency, string $decimalSeparator, string $thousandsSeparator): Money {
		$value = str_replace(["\u{00A0}", "\u{202F}", ' ', "'"], '', trim($raw));
		$value = preg_replace('/^[A-Z]{3}|[A-Z]{3}$|€/u', '', $value) ?? '';
		$negative = false;
		if (preg_match('/^\((.*)\)$/', $value, $m)) {
			$negative = true;
			$value = $m[1];
		}
		if (preg_match('/^([+-])(.*)$/', $value, $m)) {
			$negative = $negative || $m[1] === '-';
			$value = $m[2];
		} elseif (preg_match('/^(.*)([+-])$/', $value, $m)) {
			$negative = $negative || $m[2] === '-';
			$value = $m[1];
		}
		// Thousands separators only between groups of three digits: with the wrong
		// separators "12,50" must not become 1250
		$pattern = sprintf('/^(\d+|\d{1,3}(?:%s\d{3})+)(?:%s(\d+))?$/', preg_quote($thousandsSeparator, '/'), preg_quote($decimalSeparator, '/'));
		if (!preg_match($pattern, $value, $m)) {
			throw new InvalidValueException('Invalid amount "%1$s"', [$raw]);
		}
		$value = str_replace($thousandsSeparator, '', $m[1]) . (isset($m[2]) ? '.' . $m[2] : '');
		$money = Money::of($value, $currency);
		return $negative ? $money->negated() : $money;
	}

	/**
	 * @return string date as Y-m-d
	 * @throws InvalidValueException
	 */
	public static function date(string $raw, string $format): string {
		$raw = trim($raw);
		// "!" resets all fields not in the format, so no current time leaks in.
		$date = DateTimeImmutable::createFromFormat('!' . $format, $raw);
		$errors = DateTimeImmutable::getLastErrors();
		// "Y" also reads "26" as the year 26
		if ($date === false || (int)$date->format('Y') < 1900 || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
			throw new InvalidValueException('Invalid date "%1$s" (expected %2$s)', [$raw, $format]);
		}
		return $date->format('Y-m-d');
	}
}
