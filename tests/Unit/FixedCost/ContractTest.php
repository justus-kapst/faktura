<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\FixedCost;

use DateTimeImmutable;
use OCA\Faktura\FixedCost\Contract;
use PHPUnit\Framework\TestCase;

final class ContractTest extends TestCase {
	public function testCancelBySubtractsTheNoticePeriod(): void {
		self::assertSame('2027-02-28', Contract::cancelBy('2027-05-31', 3, 'months'));
		self::assertSame('2027-02-15', Contract::cancelBy('2027-03-01', 2, 'weeks'));
		self::assertSame('2027-01-30', Contract::cancelBy('2027-03-01', 30, 'days'));
		self::assertSame('2027-03-01', Contract::cancelBy('2027-03-01', null, null));
		self::assertNull(Contract::cancelBy(null, 3, 'months'));
	}

	public function testRenewsATermThatEndedWithoutCancellation(): void {
		$today = new DateTimeImmutable('2027-06-10');
		self::assertSame('2028-03-31', Contract::currentEnd('2027-03-31', 12, $today));
		self::assertSame('2027-06-10', Contract::currentEnd('2027-06-10', 12, $today));
		self::assertSame('2027-03-31', Contract::currentEnd('2027-03-31', null, $today), 'no renewal: the end stays');
		self::assertSame('2027-07-31', Contract::currentEnd('2027-01-31', 1, new DateTimeImmutable('2027-07-15')));
	}

	public function testRemindsThirtyAndSevenDaysBefore(): void {
		self::assertNull(Contract::dueReminder('2027-03-31', new DateTimeImmutable('2027-02-27')));
		self::assertSame(30, Contract::dueReminder('2027-03-31', new DateTimeImmutable('2027-03-01')));
		self::assertSame(30, Contract::dueReminder('2027-03-31', new DateTimeImmutable('2027-03-23')));
		self::assertSame(7, Contract::dueReminder('2027-03-31', new DateTimeImmutable('2027-03-24')));
		self::assertSame(7, Contract::dueReminder('2027-03-31', new DateTimeImmutable('2027-03-31 15:00')));
		self::assertNull(Contract::dueReminder('2027-03-31', new DateTimeImmutable('2027-04-01')));
	}

	public function testPeriodsPerYear(): void {
		self::assertSame(12, Contract::perYear('monthly'));
		self::assertSame(4, Contract::perYear('quarterly'));
		self::assertSame(2, Contract::perYear('halfyearly'));
		self::assertSame(1, Contract::perYear('yearly'));
		self::assertSame(52, Contract::perYear('weekly'));
	}
}
