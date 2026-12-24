<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;

/**
 * Anchors the audit chain outside the database.
 *
 * The hash chain detects changed or deleted entries, but someone with
 * database access could rewrite the whole chain. So the latest hash is also
 * written as a small file into the company's archive (Audit/<year>/). Those
 * files are synced to the clients and versioned by Nextcloud; a rewritten
 * chain no longer matches them.
 */
class AuditAnchorService {
	public const KIND = 'Audit';

	public function __construct(
		private AuditLogEntryMapper $entries,
		private CompanyMapper $companies,
		private DocumentExportService $export,
		private AuditLogService $audit,
		private ITimeFactory $time,
	) {
	}

	/** Writes an anchor file if there are entries since the last one. */
	public function anchor(int $companyId): ?File {
		$latest = $this->entries->findLatest($companyId);
		if ($latest === null) {
			return null;
		}
		$now = (new \DateTimeImmutable('@' . $this->time->getTime()));
		$name = sprintf('audit-%s-%d.json', $now->format('Y-m-d'), $latest->getId());
		if ($this->lastAnchoredId($companyId) >= $latest->getId()) {
			return null;
		}
		$content = json_encode([
			'company_id' => $companyId,
			'company' => $this->companies->find($companyId)->getName(),
			'entry_id' => $latest->getId(),
			'hash' => $latest->getHash(),
			'entry_created_at' => $latest->getCreatedAt(),
			'anchored_at' => $now->format(DATE_ATOM),
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
		return $this->export->storeNew($companyId, self::KIND, $now->format('Y'), $name, $content);
	}

	/**
	 * Checks the chain and every anchor file. The chain is in the database, so
	 * it is also checked when the archive cannot be reached, for example
	 * because its user was deleted; archiveError then says why.
	 *
	 * @return array{brokenEntry: ?int, anchors: int, mismatches: list<string>, archiveError: ?string}
	 */
	public function verify(int $companyId): array {
		$mismatches = [];
		$count = 0;
		$files = [];
		$archiveError = null;
		try {
			$files = $this->anchorFiles($companyId);
		} catch (\Throwable $e) {
			$archiveError = $e->getMessage() ?: $e::class;
		}
		foreach ($files as $file) {
			$data = json_decode($file->getContent(), true);
			if (!self::belongsTo($data, $companyId)) {
				continue;
			}
			$count++;
			if (!is_array($data) || !isset($data['entry_id'], $data['hash'])) {
				$mismatches[] = $file->getName() . ': unreadable';
				continue;
			}
			$entry = $this->entries->findEntry($companyId, (int)$data['entry_id']);
			if ($entry === null) {
				$mismatches[] = sprintf('%s: entry %d is missing', $file->getName(), $data['entry_id']);
			} elseif (!hash_equals($entry->getHash(), (string)$data['hash'])) {
				$mismatches[] = sprintf('%s: hash of entry %d differs', $file->getName(), $data['entry_id']);
			}
		}
		return ['brokenEntry' => $this->audit->verify($companyId), 'anchors' => $count, 'mismatches' => $mismatches, 'archiveError' => $archiveError];
	}

	private function lastAnchoredId(int $companyId): int {
		$files = [];
		foreach ($this->anchorFiles($companyId) as $file) {
			if (preg_match('/^audit-\d{4}-\d{2}-\d{2}-(\d+)/', $file->getName(), $m) === 1) {
				$files[(int)$m[1]] = $file;
			}
		}
		// Newest first: normally only one file is read
		krsort($files);
		foreach ($files as $entryId => $file) {
			if (self::belongsTo(json_decode($file->getContent(), true), $companyId)) {
				return $entryId;
			}
		}
		return 0;
	}

	/** Two companies may use the same invoice folder; each one checks only its own anchors. */
	private static function belongsTo(mixed $data, int $companyId): bool {
		return !is_array($data) || (int)($data['company_id'] ?? $companyId) === $companyId;
	}

	/** @return list<File> also those stored before the archive was handed to another user */
	private function anchorFiles(int $companyId): array {
		$folders = [$this->export->kindFolder($companyId, self::KIND)];
		foreach ($this->entries->findByEntity($companyId, 'company', $companyId) as $entry) {
			// Not from a restored backup: its anchors belong to the original company, and a file must not name users
			$former = $entry->getAction() === 'archive_user' && $entry->getOrigCompanyId() === null ? (json_decode((string)$entry->getPayload(), true)['from'] ?? null) : null;
			if (is_string($former) && $former !== '') {
				$folders[] = $this->export->kindFolder($companyId, self::KIND, $former);
			}
		}
		$files = [];
		foreach (array_filter($folders) as $folder) {
			foreach ($folder->getDirectoryListing() as $year) {
				if ($year instanceof Folder) {
					foreach ($year->getDirectoryListing() as $node) {
						if ($node instanceof File && str_starts_with($node->getName(), 'audit-')) {
							// By id: the archive may have come back, or the folder is shared
							$files[$node->getId()] = $node;
						}
					}
				}
			}
		}
		return array_values($files);
	}
}
