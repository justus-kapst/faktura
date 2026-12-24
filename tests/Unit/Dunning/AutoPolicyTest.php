<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Dunning;

use DateTimeImmutable;
use OCA\Faktura\Dunning\AutoPolicy;
use PHPUnit\Framework\TestCase;

final class AutoPolicyTest extends TestCase {
	/** @param array<string, mixed> $o */
	private static function reason(array $o = []): ?string {
		$o += [
			'blocked' => false, 'directDebit' => false, 'smallRest' => false, 'lastLevel' => 0, 'lastSent' => false, 'lastDeadline' => null,
			'due' => true, 'email' => true, 'max' => 3,
		];
		return AutoPolicy::reason($o['blocked'], $o['directDebit'], $o['smallRest'], $o['lastLevel'], $o['lastSent'], $o['lastDeadline'],
			$o['due'], $o['email'], $o['max'], new DateTimeImmutable('2026-12-17'));
	}

	public function testFirstReminderWhenDue(): void {
		self::assertNull(self::reason());
		self::assertSame(AutoPolicy::NOT_DUE, self::reason(['due' => false]));
		self::assertSame(AutoPolicy::NO_EMAIL, self::reason(['email' => false]));
	}

	public function testBlockedAndDirectDebitComeFirst(): void {
		self::assertSame(AutoPolicy::BLOCKED, self::reason(['blocked' => true, 'directDebit' => true, 'email' => false]));
		self::assertSame(AutoPolicy::DIRECT_DEBIT, self::reason(['directDebit' => true, 'due' => false]));
	}

	public function testASmallRestIsNotReminded(): void {
		self::assertSame(AutoPolicy::SMALL_REST, self::reason(['smallRest' => true]));
		self::assertFalse(AutoPolicy::needsAttention(AutoPolicy::SMALL_REST));
	}

	public function testNextLevelOnlyAfterTheDeadlineOfTheLastOne(): void {
		$sent = ['lastLevel' => 1, 'lastSent' => true];
		self::assertNull(self::reason($sent + ['lastDeadline' => '2026-12-16']));
		self::assertSame(AutoPolicy::DEADLINE_OPEN, self::reason($sent + ['lastDeadline' => '2026-12-17']));
		self::assertSame(AutoPolicy::DEADLINE_OPEN, self::reason($sent + ['lastDeadline' => '2026-12-24']));
	}

	public function testUnsentLastReminderStopsTheRun(): void {
		self::assertSame(AutoPolicy::LAST_UNSENT, self::reason(['lastLevel' => 1, 'lastSent' => false, 'lastDeadline' => '2026-12-01']));
		self::assertTrue(AutoPolicy::needsAttention(AutoPolicy::LAST_UNSENT));
		self::assertTrue(AutoPolicy::needsAttention(AutoPolicy::PAYMENT_TO_ASSIGN));
		self::assertFalse(AutoPolicy::needsAttention(AutoPolicy::NOT_DUE));
	}

	public function testHighestLevelIsNeverRepeated(): void {
		self::assertSame(AutoPolicy::MAX_LEVEL, self::reason(['lastLevel' => 3, 'lastSent' => true, 'lastDeadline' => '2026-12-01']));
		// automatic up to level 2 only: the final reminder stays manual
		self::assertSame(AutoPolicy::MAX_LEVEL, self::reason(['lastLevel' => 2, 'lastSent' => true, 'lastDeadline' => '2026-12-01', 'max' => 2]));
		self::assertNull(self::reason(['lastLevel' => 1, 'lastSent' => true, 'lastDeadline' => '2026-12-01', 'max' => 2]));
	}
}
