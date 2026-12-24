<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends CompanyScopedMapper<InboxItem>
 */
class InboxItemMapper extends CompanyScopedMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'faktura_inbox_items', InboxItem::class);
	}

	/** Status of an item, null when there is none. */
	public function status(int $sourceId, string $itemKey): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('status')
			->from($this->getTableName())
			->where($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('item_key', $qb->createNamedParameter($itemKey)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$status = $result->fetchOne();
		$result->closeCursor();
		return $status !== false ? (string)$status : null;
	}

	/** @return list<InboxItem> items claimed before $before whose import never ended */
	public function findUnfinished(int $companyId, int $sourceId, int $before): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(InboxItem::RUNNING)))
			->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/** Takes an item that is to be tried once more; null when there is none or another run was faster. */
	public function takeRetry(int $sourceId, string $itemKey, string $status, ?string $message, int $now): ?InboxItem {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($status))
			->set('message', $qb->createNamedParameter($message))
			->set('created_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('item_key', $qb->createNamedParameter($itemKey)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(InboxItem::RETRY)));
		if ($qb->executeStatement() !== 1) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('item_key', $qb->createNamedParameter($itemKey)));
		return $this->findEntity($qb);
	}

	public function deleteRetry(int $sourceId, string $itemKey): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('item_key', $qb->createNamedParameter($itemKey)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(InboxItem::RETRY)));
		$qb->executeStatement();
	}

	/** @return int number of items that were waiting for a second try and have failed now */
	public function failRetries(int $sourceId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter(InboxItem::FAILED))
			->where($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(InboxItem::RETRY)));
		return $qb->executeStatement();
	}

	/** Whether a file with this content was already imported for the company, from any source. */
	public function hashImported(int $companyId, string $hash): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('file_hash', $qb->createNamedParameter($hash)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(InboxItem::IMPORTED)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/** @return list<InboxItem> newest first */
	public function findRecent(int $companyId, int $sourceId, int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** Forgets failed items so the next run tries them again. */
	public function deleteFailed(int $companyId, int $sourceId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('source_id', $qb->createNamedParameter($sourceId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter(InboxItem::FAILED)));
		$qb->executeStatement();
	}
}
