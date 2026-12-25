<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * "Today" for the companies (AT, DE). The server runs in UTC: around midnight
 * its date is still the day before, on New Year's Day even the year before.
 */
final class LocalDate {
	public const TIMEZONE = 'Europe/Vienna';

	public static function today(ITimeFactory $time): string {
		return self::ofTimestamp($time->getTime());
	}

	public static function ofTimestamp(int $timestamp): string {
		return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone(self::TIMEZONE))->format('Y-m-d');
	}

	public static function dayAfter(string $date): string {
		return (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
	}

	/**
	 * Whether the year (of a "Y-m-d" date) can be meant at all: "0026" is a
	 * mistyped 2026. Wide enough for buildings bought long ago and for the end
	 * of long contracts.
	 */
	public static function isPossibleYear(string $date): bool {
		return $date >= '1900' && $date < '2101';
	}

	/** Whether the text is a day of the calendar "Y-m-d". */
	public static function isDate(string $text): bool {
		return (DateTimeImmutable::createFromFormat('!Y-m-d', $text) ?: null)?->format('Y-m-d') === $text;
	}
}
