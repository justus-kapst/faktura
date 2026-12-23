<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use LogicException;
use OCA\Faktura\Db\AuditLogEntry;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Append-only audit log with a hash chain per company:
 *
 *   hash = sha256(prev_hash . "\n" . canonical_json(entry))
 *
 * Changing, deleting or reordering any entry breaks every later hash, which
 * verify() detects. This does not prevent manipulation by someone with full
 * database access (they could recompute the chain), but it makes accidental
 * or casual changes evident. Anchoring the latest hash externally (e.g. in
 * the exported PDF/A or a periodic file in Nextcloud) can be added later.
 */
class AuditLogService {
	public function __construct(
		private IDBConnection $db,
		private AuditLogEntryMapper $mapper,
		private ITimeFactory $time,
	) {
	}

	/**
	 * Appends an entry. Must run inside the transaction of the change it
	 * documents, so that change and log entry are committed together.
	 *
	 * @param array<string, mixed> $payload no floats (use cents / strings)
	 */
	public function record(int $companyId, ?string $userId, string $entityType, int $entityId, string $action, array $payload = []): AuditLogEntry {
		if (!$this->db->inTransaction()) {
			throw new LogicException('Audit entries must be written inside the transaction of the change');
		}
		$this->lock($companyId);

		$entry = new AuditLogEntry();
		$entry->setCompanyId($companyId);
		$entry->setUserId($userId);
		$entry->setEntityType($entityType);
		$entry->setEntityId($entityId);
		$entry->setAction($action);
		$entry->setPayload(CanonicalJson::encode((object)$payload));
		$entry->setCreatedAt($this->time->getTime());
		$entry->setPrevHash($this->mapper->findLatestHash($companyId));
		$entry->setHash(self::computeHash($entry));
		return $this->mapper->insert($entry);
	}

	/**
	 * Checks the whole chain of a company.
	 *
	 * @return int|null id of the first broken entry, null if the chain is intact
	 */
	public function verify(int $companyId): ?int {
		$prev = null;
		$afterId = 0;
		do {
			$chunk = $this->mapper->findChunk($companyId, $afterId, 500);
			foreach ($chunk as $entry) {
				if ($entry->getPrevHash() !== $prev || !hash_equals(self::computeHash($entry), $entry->getHash())) {
					return $entry->getId();
				}
				$prev = $entry->getHash();
				$afterId = $entry->getId();
			}
		} while (count($chunk) === 500);
		return null;
	}

	/**
	 * Entries restored from a backup keep the ids they were hashed with in
	 * orig_company_id / orig_entity_id (their company and entity ids are new).
	 */
	public static function computeHash(AuditLogEntry $entry): string {
		$data = CanonicalJson::encode([
			'company_id' => $entry->getOrigCompanyId() ?? $entry->getCompanyId(),
			'user_id' => $entry->getUserId(),
			'entity_type' => $entry->getEntityType(),
			'entity_id' => $entry->getOrigEntityId() ?? $entry->getEntityId(),
			'action' => $entry->getAction(),
			'payload' => $entry->getPayload(),
			'created_at' => $entry->getCreatedAt(),
		]);
		return hash('sha256', ($entry->getPrevHash() ?? '') . "\n" . $data);
	}

	/**
	 * Serializes writers per company so two requests cannot both append to
	 * the same predecessor. A no-op UPDATE takes a row lock on the company
	 * until commit (PostgreSQL, MySQL); SQLite locks the whole database.
	 * Also useful to check something before the change that is logged.
	 */
	public function lock(int $companyId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('faktura_companies')
			->set('updated_at', $qb->createFunction($qb->getColumnName('updated_at')))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
