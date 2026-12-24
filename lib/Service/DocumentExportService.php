<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\EInvoice\EInvoiceRenderer;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\Exception\EInvoiceException;
use OCP\AppFramework\Db\TTransactional;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

/**
 * Writes the PDF/A-3 and the XML of a finalized document into the Nextcloud
 * filesystem and links them to the document.
 *
 * Nextcloud concept: IRootFolder is the virtual filesystem across all users
 * and storages; getUserFolder() returns a user's "Files" root. Files written
 * there show up in the Files app, are synced by the clients and get a stable
 * numeric file id, which is what we store.
 *
 * Existing files are never overwritten. Exporting again returns the files that
 * already exist, so the archived copy stays the one that was sent.
 */
class DocumentExportService {
	use TTransactional;

	public const DEFAULT_ROOT = 'Faktura';

	public function __construct(
		private DocumentMapper $documents,
		private CompanyMapper $companies,
		private InvoiceDataFactory $dataFactory,
		private EInvoiceRenderer $renderer,
		private IRootFolder $rootFolder,
		private AuditLogService $audit,
		private IDBConnection $db,
		private DesignService $design,
		private ILockingProvider $locks,
		private AuditLogEntryMapper $auditEntries,
		private IUserMountCache $mounts,
	) {
	}

	/**
	 * Files that are gone are created again, the other one stays.
	 *
	 * Does not check permissions: callers acting for a user check first that
	 * the user is a member of the company.
	 *
	 * @return array{pdf: File, xml: File}
	 * @throws EInvoiceException
	 */
	public function export(int $companyId, int $documentId, string $userId): array {
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $documentId);
		$pdf = $this->archivedFile($companyId, $document->getPdfFileId());
		$xml = $this->archivedFile($companyId, $document->getXmlFileId());
		if ($pdf !== null && $xml !== null) {
			return ['pdf' => $pdf, 'xml' => $xml];
		}
		// One export per document at a time, or each would store its own files
		return $this->oneAtATime('document/' . $documentId, fn (): array => $this->exportMissing($companyId, $documentId, $userId));
	}

	/**
	 * export() for sending: refuses files that were changed since they were stored.
	 *
	 * @return array{pdf: File, xml: File}
	 * @throws EInvoiceException reason "file_changed"
	 */
	public function exportUnchanged(int $companyId, int $documentId, string $userId): array {
		$files = $this->export($companyId, $documentId, $userId);
		foreach ($files as $kind => $file) {
			if (!$this->isAsRecorded($companyId, $documentId, 'export', $kind . '_sha256', $file)) {
				throw new EInvoiceException('file_changed', 'The stored PDF or e-invoice was changed after it was issued, so it is not sent. Please restore the original version in Files. Only if there is none, delete the changed file: it is then created again and may look different, for example with a new logo.');
			}
		}
		return $files;
	}

	/**
	 * Whether a stored file has one of the contents the audit log knows for
	 * it. Compared by content, not by file id: a restored backup has new ids.
	 * True when nothing was recorded.
	 */
	public function isAsRecorded(int $companyId, int $documentId, string $action, string $key, File $file): bool {
		$known = [];
		foreach ($this->auditEntries->findByEntity($companyId, 'document', $documentId) as $entry) {
			if ($entry->getAction() === $action) {
				$known[] = json_decode((string)$entry->getPayload(), true)[$key] ?? null;
			}
		}
		$known = array_filter($known);
		return $known === [] || in_array(hash('sha256', $file->getContent()), $known, true);
	}

	/** @return array{pdf: File, xml: File} */
	private function exportMissing(int $companyId, int $documentId, string $userId): array {
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $documentId);
		$userFolder = $this->archiveRoot($companyId);
		$pdf = $this->archivedFile($companyId, $document->getPdfFileId());
		$xml = $this->archivedFile($companyId, $document->getXmlFileId());
		if ($pdf !== null && $xml !== null) {
			return ['pdf' => $pdf, 'xml' => $xml];
		}

		$data = $this->dataFactory->fromDocument($document);
		$rendered = $this->renderer->render($data, $this->design->renderOptions($companyId));

		$folder = $this->targetFolder($userFolder, $companyId, 'Rechnungen', substr((string)$document->getIssueDate(), 0, 4));
		$base = self::fileBase((string)$document->getNumber());
		$created = [];
		try {
			// The audit log keeps the hash of each file as it was stored
			$payload = [];
			if ($pdf === null) {
				$created[] = $pdf = $this->newFile($folder, $base . '.pdf', $rendered->pdf);
				$payload += ['pdf_file_id' => $pdf->getId(), 'pdf_sha256' => hash('sha256', $rendered->pdf)];
			}
			if ($xml === null) {
				$content = $rendered->xrechnungXml ?? $rendered->xml;
				$created[] = $xml = $this->newFile($folder, $base . ($rendered->xrechnungXml !== null ? '-xrechnung.xml' : '.xml'), $content);
				$payload += ['xml_file_id' => $xml->getId(), 'xml_sha256' => hash('sha256', $content)];
			}
			$payload['path'] = $userFolder->getRelativePath($pdf->getPath()) ?? $pdf->getPath();
			if ($document->getPdfFileId() !== null || $document->getXmlFileId() !== null) {
				$payload['recreated'] = true;
			}

			$this->atomic(function () use ($document, $pdf, $xml, $payload, $companyId, $documentId, $userId): void {
				$this->audit->lock($companyId);
				$document->setPdfFileId($pdf->getId());
				$document->setXmlFileId($xml->getId());
				$this->documents->update($document);
				$this->audit->record($companyId, $userId, 'document', $documentId, 'export', $payload);
			}, $this->db);
		} catch (\Throwable $e) {
			// Leave no file behind that no document knows
			foreach ($created as $file) {
				try {
					$file->delete();
				} catch (\Exception) {
					// The first error is the one that matters
				}
			}
			throw $e;
		}
		return ['pdf' => $pdf, 'xml' => $xml];
	}

	/**
	 * Stores a new file (e.g. a payment reminder) in the company's folder,
	 * <root>/<kind>/<year>/<name>, never overwriting an existing file.
	 */
	public function storeNew(int $companyId, string $kind, string $year, string $name, string $content): File {
		$folder = $this->targetFolder($this->archiveRoot($companyId), $companyId, $kind, $year);
		return $this->newFile($folder, $name, $content);
	}

	/**
	 * Files root of the user who holds the company's archive. All members'
	 * exports go there, so the archive stays in one place; the owner can share
	 * the folder in Nextcloud.
	 */
	public function archiveRoot(int $companyId): Folder {
		$company = $this->companies->find($companyId);
		$userId = $company->getArchiveUserId();
		if ($userId === null || $userId === '') {
			throw new EInvoiceException('storage', 'No archive user set for this company.');
		}
		return $this->rootFolder->getUserFolder($userId);
	}

	/** Archived file by id, or null if it was deleted. */
	public function archivedFile(int $companyId, ?int $fileId): ?File {
		if ($fileId === null) {
			return null;
		}
		return $this->findFile($fileId, $this->archiveRoot($companyId));
	}

	/**
	 * A file by its stored id: in the archive holder's files or, for one that
	 * was archived before the archive changed hands, in the files of whoever
	 * has it. Null when it was deleted (also when it is in the trash bin).
	 *
	 * @throws EInvoiceException when it exists but cannot be reached
	 */
	public function findFile(int $fileId, ?Folder $holder = null): ?File {
		$node = $holder?->getFirstNodeById($fileId);
		if ($node instanceof File) {
			return $node;
		}
		$unreachable = false;
		foreach ($this->mounts->getMountsForFileId($fileId) as $mount) {
			$userId = $mount->getUser()->getUID();
			if (!str_starts_with($mount->getPath(), '/' . $userId . '/files/')) {
				continue;
			}
			try {
				$node = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($fileId);
			} catch (\Exception) {
				$node = null;
			}
			if ($node instanceof File) {
				return $node;
			}
			$unreachable = true;
		}
		if ($unreachable) {
			throw new EInvoiceException('storage', 'The archived file exists but cannot be opened at the moment. It is not created again, so that there is only one original.');
		}
		return null;
	}

	/** Archived file, or null if it was deleted or is no longer the one that was stored. */
	public function unchangedFile(int $companyId, ?int $fileId, ?string $sha256): ?File {
		$file = $this->archivedFile($companyId, $fileId);
		return $file !== null && $sha256 !== null && hash_equals($sha256, hash('sha256', $file->getContent())) ? $file : null;
	}

	/** Existing <root>/<kind> folder of the company's archive, or null. $holder: a former archive user */
	public function kindFolder(int $companyId, string $kind, ?string $holder = null): ?Folder {
		$company = $this->companies->find($companyId);
		$path = trim((string)($company->getReceiptsFolder() ?: self::DEFAULT_ROOT), '/') . '/' . $kind;
		try {
			$node = ($holder !== null ? $this->rootFolder->getUserFolder($holder) : $this->archiveRoot($companyId))->get($path);
		} catch (\Exception $e) {
			// A former holder may not exist any more
			if ($holder === null && !$e instanceof NotFoundException) {
				throw $e;
			}
			return null;
		}
		return $node instanceof Folder ? $node : null;
	}

	private function targetFolder(Folder $userFolder, int $companyId, string $kind, string $year): Folder {
		$company = $this->companies->find($companyId);
		$root = trim((string)($company->getReceiptsFolder() ?: self::DEFAULT_ROOT), '/');
		$path = $root . '/' . $kind . '/' . $year;

		$folder = $userFolder;
		foreach (explode('/', $path) as $segment) {
			if ($segment === '') {
				continue;
			}
			$next = $this->folderNode($folder, $segment);
			if (!$next instanceof Folder) {
				throw new EInvoiceException('storage', sprintf('"%s" exists but is not a folder.', $segment));
			}
			$folder = $next;
		}
		return $folder;
	}

	private function folderNode(Folder $folder, string $segment): Node {
		try {
			return $folder->get($segment);
		} catch (NotFoundException) {
			return $this->oneAtATime($folder->getPath(), static fn (): Node => $folder->nodeExists($segment) ? $folder->get($segment) : $folder->newFolder($segment));
		}
	}

	/** Never overwrites: a name clash gets a numeric suffix. */
	private function newFile(Folder $folder, string $name, string $content): File {
		return $this->oneAtATime($folder->getPath(), static function () use ($folder, $name, $content): File {
			$candidate = $name;
			$dot = strrpos($name, '.');
			for ($i = 2; $folder->nodeExists($candidate); $i++) {
				$candidate = substr($name, 0, (int)$dot) . ' (' . $i . ')' . substr($name, (int)$dot);
			}
			return $folder->newFile($candidate, $content);
		});
	}

	/**
	 * Requests create files and folders in a folder (or the files of a
	 * document) one after the other. Two
	 * creating the same name would overwrite each other, or block each other
	 * until both fail, as Nextcloud's database locking keeps shared locks
	 * until a request ends.
	 *
	 * @template T
	 * @param callable(): T $create
	 * @return T
	 */
	private function oneAtATime(string $what, callable $create): mixed {
		$lock = 'faktura/' . md5($what);
		for ($attempt = 1; ; $attempt++) {
			try {
				$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
				break;
			} catch (LockedException $e) {
				if ($attempt >= 100) {
					throw $e;
				}
				usleep(random_int(20000, 80000));
			}
		}
		try {
			return $create();
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** Document numbers may contain "/" (e.g. "2026/001"); keep file names safe. */
	public static function fileBase(string $number): string {
		return trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', $number), '_.') ?: 'document';
	}
}
