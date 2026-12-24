<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Locks between all PHP processes (web requests, cron job, occ) that a crash
 * does not leave behind: those of Nextcloud's ILockingProvider stay for an
 * hour, and until the cron job has run.
 *
 * A lock is a row that belongs to a process and expires. Long work extends
 * it with renew(). A process that is stuck for longer than the lifetime can
 * lose its lock without noticing. Where that matters, extend() tells; the
 * export of documents also checks before it links its files that nobody else
 * was faster.
 */
class LockService {
	/** For the user when a file or the work on it is locked */
	public const LOCKED = 'The files are in use right now, or still locked after an interruption. Please try again in a minute. If that does not help, Nextcloud unlocks them after about an hour.';

	/** Seconds a crash can block others */
	private const LIFETIME = 60;
	/**
	 * Seconds the clock of a web server may be behind the others and still
	 * respect their locks. One that is ahead takes a lock that much too early.
	 */
	private const CLOCK_TOLERANCE = 300;
	private const RENEW_AFTER = 10;
	private const TABLE = 'faktura_locks';

	/** Owner of the rows of this process */
	private string $token;
	/** @var array<string, int> key => lifetime of the locks held by this process */
	private array $held = [];
	private int $renewedAt = 0;

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $time,
	) {
		$this->token = bin2hex(random_bytes(16));
	}

	/**
	 * Takes the lock, or returns false if another process has it. Does not wait.
	 *
	 * @param int $lifetime seconds, longer than any single step between two calls of renew()
	 */
	public function acquire(string $name, int $lifetime = self::LIFETIME): bool {
		$this->renew();
		$key = md5($name);
		$now = $this->time->getTime();
		$expiresAt = $this->expiresAt($key);
		// Further away than any lock lasts: the clock of the server was set back
		if ($expiresAt !== null && $expiresAt > $now && $expiresAt <= $now + $lifetime + self::CLOCK_TOLERANCE) {
			return false;
		}
		try {
			if ($expiresAt === null) {
				$taken = $this->db->insertIgnoreConflict(self::TABLE, ['lock_key' => $key, 'token' => $this->token, 'expires_at' => $now + $lifetime]);
			} else {
				$qb = $this->db->getQueryBuilder();
				$taken = $qb->update(self::TABLE)
					->set('token', $qb->createNamedParameter($this->token))
					->set('expires_at', $qb->createNamedParameter($now + $lifetime, IQueryBuilder::PARAM_INT))
					->where($qb->expr()->eq('lock_key', $qb->createNamedParameter($key)))
					// Unless another process has just taken or renewed it
					->andWhere($qb->expr()->eq('expires_at', $qb->createNamedParameter($expiresAt, IQueryBuilder::PARAM_INT)))
					->executeStatement();
			}
		} catch (DbException $e) {
			// MariaDB: several processes insert the row that another one has just deleted
			if ($e->getReason() !== DbException::REASON_DEADLOCK) {
				throw $e;
			}
			return false;
		}
		if ($taken !== 1) {
			return false;
		}
		if ($this->held === []) {
			$this->renewedAt = $now;
		}
		$this->held[$key] = $lifetime;
		return true;
	}

	/** Does nothing if another process has the lock by now. */
	public function release(string $name): void {
		$key = md5($name);
		unset($this->held[$key]);
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete(self::TABLE)
				->where($qb->expr()->eq('lock_key', $qb->createNamedParameter($key)))
				->andWhere($qb->expr()->eq('token', $qb->createNamedParameter($this->token)))
				->executeStatement();
		} catch (DbException) {
			// The database is gone: the lock ends by itself, and the error of the work matters more
		}
	}

	/** Extends the locks this process still has; cheap enough to be called for every file of a long run. */
	public function renew(): void {
		$now = $this->time->getTime();
		if ($this->held === [] || $now < $this->renewedAt + self::RENEW_AFTER) {
			return;
		}
		$this->renewedAt = $now;
		foreach ($this->held as $key => $lifetime) {
			$this->extendTo((string)$key, $now + $lifetime);
		}
	}

	/** Extends the lock right now. False if it was lost: another process has it, or had it meanwhile. */
	public function extend(string $name): bool {
		$key = md5($name);
		return isset($this->held[$key]) && $this->extendTo($key, $this->time->getTime() + $this->held[$key]);
	}

	private function extendTo(string $key, int $expiresAt): bool {
		$qb = $this->db->getQueryBuilder();
		return $qb->update(self::TABLE)
			->set('expires_at', $qb->createNamedParameter($expiresAt, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('lock_key', $qb->createNamedParameter($key)))
			->andWhere($qb->expr()->eq('token', $qb->createNamedParameter($this->token)))
			->executeStatement() === 1;
	}

	private function expiresAt(string $key): ?int {
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('expires_at')
			->from(self::TABLE)
			->where($qb->expr()->eq('lock_key', $qb->createNamedParameter($key)))
			->executeQuery();
		$expiresAt = $result->fetchOne();
		$result->closeCursor();
		return $expiresAt === false ? null : (int)$expiresAt;
	}
}
