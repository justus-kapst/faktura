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
			$count++;
			$data = json_decode($file->getContent(), true);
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
		$max = 0;
		foreach ($this->anchorFiles($companyId) as $file) {
			if (preg_match('/^audit-\d{4}-\d{2}-\d{2}-(\d+)/', $file->getName(), $m) === 1) {
				$max = max($max, (int)$m[1]);
			}
		}
		return $max;
	}

	/** @return list<File> */
	private function anchorFiles(int $companyId): array {
		$folder = $this->export->kindFolder($companyId, self::KIND);
		if ($folder === null) {
			return [];
		}
		$files = [];
		foreach ($folder->getDirectoryListing() as $year) {
			if ($year instanceof Folder) {
				foreach ($year->getDirectoryListing() as $node) {
					if ($node instanceof File && str_starts_with($node->getName(), 'audit-')) {
						$files[] = $node;
					}
				}
			}
		}
		return $files;
	}
}
