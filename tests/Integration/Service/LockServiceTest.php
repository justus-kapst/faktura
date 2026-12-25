<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Service\LockService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Each LockService object stands for one PHP process. */
final class LockServiceTest extends TestCase {
	private const NAME = 'lock-test';

	private int $now;

	protected function setUp(): void {
		$this->now = time();
	}

	protected function tearDown(): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->delete('faktura_locks')->executeStatement();
	}

	/** @param int $clock seconds its clock is ahead of the others */
	private function process(int $clock = 0): LockService {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now + $clock);
		return new LockService(Server::get(IDBConnection::class), $time);
	}

	public function testOneProcessAtATime(): void {
		[$a, $b] = [$this->process(), $this->process()];
		self::assertTrue($a->acquire(self::NAME));
		self::assertFalse($a->acquire(self::NAME));
		self::assertFalse($b->acquire(self::NAME));
		self::assertTrue($b->acquire('another'));
		$b->release(self::NAME);
		self::assertFalse($b->acquire(self::NAME), 'Only the holder can release a lock');
		$a->release(self::NAME);
		self::assertTrue($b->acquire(self::NAME));
	}

	public function testLockOfADeadProcessEnds(): void {
		foreach (['short' => 60, 'long' => 900] as $name => $lifetime) {
			[$dead, $b, $c] = [$this->process(), $this->process(), $this->process()];
			self::assertTrue($dead->acquire($name, $lifetime));
			$this->now += $lifetime - 1;
			self::assertFalse($b->acquire($name, $lifetime));
			$this->now += 1;
			self::assertTrue($b->acquire($name, $lifetime));
			self::assertFalse($c->acquire($name, $lifetime));
		}
	}

	public function testRenewedLocksStay(): void {
		[$long, $b] = [$this->process(), $this->process()];
		self::assertTrue($long->acquire(self::NAME));
		self::assertTrue($long->acquire('backup', 900));
		for ($i = 0; $i < 40; $i++) {
			$this->now += 30;
			$long->renew();
			self::assertFalse($b->acquire(self::NAME));
		}
		// Each keeps its own lifetime
		$this->now += 899;
		self::assertFalse($b->acquire('backup', 900));
		self::assertTrue($b->acquire(self::NAME));
	}

	public function testTakingAnotherLockRenewsTheFirst(): void {
		[$long, $b] = [$this->process(), $this->process()];
		self::assertTrue($long->acquire(self::NAME));
		$this->now += 50;
		self::assertTrue($long->acquire('another'));
		$this->now += 50;
		self::assertFalse($b->acquire(self::NAME));
	}

	/** A process that was stuck for too long must not end or extend the lock of the next one. */
	public function testLostLockBelongsToTheNextOne(): void {
		[$stuck, $b, $c] = [$this->process(), $this->process(), $this->process()];
		self::assertTrue($stuck->acquire(self::NAME));
		$this->now += 60;
		self::assertTrue($b->acquire(self::NAME));
		$this->now += 30;
		$stuck->renew();
		$stuck->release(self::NAME);
		self::assertFalse($c->acquire(self::NAME));
		$this->now += 30;
		self::assertTrue($c->acquire(self::NAME));
	}

	public function testExtendTellsWhetherTheLockIsStillThere(): void {
		[$a, $b] = [$this->process(), $this->process()];
		self::assertFalse($a->extend(self::NAME));
		self::assertTrue($a->acquire(self::NAME));
		self::assertTrue($a->extend(self::NAME));
		$this->now += 5;
		self::assertTrue($a->extend(self::NAME));
		$this->now += 59;
		self::assertFalse($b->acquire(self::NAME));
		// Too late, but nobody else has taken it
		$this->now += 60;
		self::assertTrue($a->extend(self::NAME));
		self::assertFalse($b->acquire(self::NAME));

		$this->now += 60;
		self::assertTrue($b->acquire(self::NAME));
		self::assertFalse($a->extend(self::NAME));
		$b->release(self::NAME);
		self::assertFalse($a->extend(self::NAME), 'Another process had it meanwhile');
	}

	/** The clocks of two web servers are never exactly the same. */
	public function testOtherClockDoesNotTakeAFreshLock(): void {
		self::assertTrue($this->process()->acquire(self::NAME));
		foreach ([-300, -30, -1, 1, 30, 59] as $clock) {
			self::assertFalse($this->process($clock)->acquire(self::NAME), 'Clock ' . $clock);
		}
	}

	public function testClockSetBackDoesNotKeepALock(): void {
		self::assertTrue($this->process()->acquire(self::NAME));
		$this->now -= 86400;
		self::assertTrue($this->process()->acquire(self::NAME));
	}
}
