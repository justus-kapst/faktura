<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\EInvoice\EInvoiceRenderer;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\Exception\EInvoiceException;
use OCP\AppFramework\Db\TTransactional;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IDBConnection;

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
	) {
	}

	/**
	 * Does not check permissions: callers acting for a user check first that
	 * the user is a member of the company.
	 *
	 * @return array{pdf: File, xml: File}
	 * @throws EInvoiceException
	 */
	public function export(int $companyId, int $documentId, string $userId): array {
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $documentId);
		$userFolder = $this->archiveRoot($companyId);

		$existing = $this->existingFiles($userFolder, $document);
		if ($existing !== null) {
			return $existing;
		}

		$data = $this->dataFactory->fromDocument($document);
		$rendered = $this->renderer->render($data, $this->design->renderOptions($companyId));

		$folder = $this->targetFolder($userFolder, $companyId, 'Rechnungen', substr((string)$document->getIssueDate(), 0, 4));
		$base = self::fileBase((string)$document->getNumber());
		$pdf = $this->newFile($folder, $base . '.pdf', $rendered->pdf);
		$xmlName = $rendered->xrechnungXml !== null ? $base . '-xrechnung.xml' : $base . '.xml';
		$xml = $this->newFile($folder, $xmlName, $rendered->xrechnungXml ?? $rendered->xml);

		$this->atomic(function () use ($document, $pdf, $xml, $rendered, $companyId, $documentId, $userId, $userFolder): void {
			$document->setPdfFileId($pdf->getId());
			$document->setXmlFileId($xml->getId());
			$this->documents->update($document);

			$this->audit->record($companyId, $userId, 'document', $documentId, 'export', [
				'pdf_file_id' => $pdf->getId(),
				'pdf_sha256' => hash('sha256', $rendered->pdf),
				'xml_file_id' => $xml->getId(),
				'xml_sha256' => hash('sha256', $rendered->xrechnungXml ?? $rendered->xml),
				'path' => $userFolder->getRelativePath($pdf->getPath()),
			]);
		}, $this->db);
		return ['pdf' => $pdf, 'xml' => $xml];
	}

	/** @return array{pdf: File, xml: File}|null */
	private function existingFiles(Folder $userFolder, Document $document): ?array {
		if ($document->getPdfFileId() === null || $document->getXmlFileId() === null) {
			return null;
		}
		$pdf = $userFolder->getFirstNodeById($document->getPdfFileId());
		$xml = $userFolder->getFirstNodeById($document->getXmlFileId());
		if ($pdf instanceof File && $xml instanceof File) {
			return ['pdf' => $pdf, 'xml' => $xml];
		}
		// Files were deleted or are not visible to this user: render again.
		// The audit log keeps the hashes of the original export.
		return null;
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
		$node = $this->archiveRoot($companyId)->getFirstNodeById($fileId);
		return $node instanceof File ? $node : null;
	}

	/** Existing <root>/<kind> folder of the company's archive, or null. */
	public function kindFolder(int $companyId, string $kind): ?Folder {
		$company = $this->companies->find($companyId);
		$path = trim((string)($company->getReceiptsFolder() ?: self::DEFAULT_ROOT), '/') . '/' . $kind;
		try {
			$node = $this->archiveRoot($companyId)->get($path);
		} catch (NotFoundException) {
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
			try {
				$next = $folder->get($segment);
			} catch (NotFoundException) {
				$next = $folder->newFolder($segment);
			}
			if (!$next instanceof Folder) {
				throw new EInvoiceException('storage', sprintf('"%s" exists but is not a folder.', $segment));
			}
			$folder = $next;
		}
		return $folder;
	}

	/** Never overwrites: a name clash gets a numeric suffix. */
	private function newFile(Folder $folder, string $name, string $content): File {
		$candidate = $name;
		$dot = strrpos($name, '.');
		for ($i = 2; $folder->nodeExists($candidate); $i++) {
			$candidate = substr($name, 0, (int)$dot) . ' (' . $i . ')' . substr($name, (int)$dot);
		}
		return $folder->newFile($candidate, $content);
	}

	/** Document numbers may contain "/" (e.g. "2026/001"); keep file names safe. */
	public static function fileBase(string $number): string {
		return trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', $number), '_.') ?: 'document';
	}
}
