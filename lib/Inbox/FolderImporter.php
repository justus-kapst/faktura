<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Inbox;

use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\InboxItem;
use OCA\Faktura\Db\InboxSource;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\ExpenseImportService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;

/**
 * One run of a folder source: every file in the watched folder of the
 * owner's Nextcloud files that has not been taken before becomes an
 * expense draft. Files dropped there by the desktop or mobile client, a
 * scanner or a shared upload link are all picked up.
 *
 * Nextcloud concept: the folder is polled by the background job rather
 * than watched with file events, because events do not fire for changes
 * on external storage (SMB, …) and need the uploading request to run the
 * import. A file keeps its id when moved, so the draft still finds it
 * after "move to subfolder".
 */
class FolderImporter {
	private const MIME = [
		'pdf' => ['application/pdf'],
		'xml' => ['application/xml', 'text/xml'],
		'image' => ['image/png', 'image/jpeg', 'image/webp', 'image/tiff'],
	];

	public function __construct(
		private IRootFolder $rootFolder,
		private ExpenseMapper $expenses,
		private ExpenseImportService $imports,
		private ItemRecorder $items,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param array<string, mixed> $s normalized settings
	 * @param RunResult $result filled along the way, so it is right even if the run ends with an exception
	 */
	public function run(InboxSource $source, array $s, RunResult $result): void {
		$recovered = $this->items->recover($source, $result);
		$userFolder = $this->rootFolder->getUserFolder($source->getUserId());
		try {
			$folder = $userFolder->get((string)$s['path']);
		} catch (NotFoundException) {
			throw new InboxException(sprintf('Folder "%s" not found', $s['path']), 'folder');
		}
		if (!$folder instanceof Folder) {
			throw new InboxException(sprintf('"%s" is not a folder', $s['path']), 'folder');
		}
		$movePath = $s['afterImport'] === 'move' ? $folder->getPath() . '/' . $s['moveTo'] : null;
		$files = [];
		$this->collect($folder, (bool)$s['recursive'], $movePath, $s, $files);
		// Oldest first, but recovered files before all others: a later run would not move them any more
		$order = fn (File $f): array => [!in_array('file:' . $f->getId(), $recovered, true), $f->getMTime(), $f->getName()];
		usort($files, fn (File $a, File $b) => $order($a) <=> $order($b));

		$used = array_flip($this->expenses->findUsedSourceFiles($source->getCompanyId(), array_map(fn (File $f) => $f->getId(), $files)));
		$moveTarget = null;
		foreach ($files as $file) {
			$key = 'file:' . $file->getId();
			$done = in_array($key, $recovered, true);
			if (!$done && $this->items->seen($source, $key)) {
				continue;
			}
			if ($result->checked >= (int)$s['maxFilesPerRun']) {
				$result->more = true;
				break;
			}
			$result->checked++;
			$hash = (string)$file->hash('sha256');
			$status = isset($used[$file->getId()]) || ($s['skipDuplicateFiles'] && $this->items->isDuplicateContent($source, $hash))
				? InboxItem::DUPLICATE
				: InboxItem::RUNNING;
			$item = $done ? null : $this->items->claim($source, $key, $hash, $file->getName(), $status);
			if ($item === null && !$done) {
				continue;
			}
			if ($item === null) {
				// The draft exists, only moving the file is left
				$result->duplicates++;
			} elseif ($status === InboxItem::DUPLICATE) {
				$result->duplicates++;
			} else {
				try {
					$created = $this->imports->importFile($source->getUserId(), $source->getCompanyId(), $file);
					$expenseId = $created['created'][0]['id'] ?? null;
					$this->items->imported($item, $expenseId !== null ? (int)$expenseId : null);
					if ($expenseId === null) {
						$result->duplicates++;
					} else {
						$result->imported++;
						$result->expenseIds[] = (int)$expenseId;
					}
				} catch (ValidationException $e) {
					$this->items->failed($item, implode(', ', $e->errors) ?: $e->getMessage());
					$result->failed++;
					continue;
				} catch (\Throwable $e) {
					$this->logger->warning('Receipt inbox: cannot import a file', ['exception' => $e, 'source' => $source->getId()]);
					$this->items->failed($item, $e->getMessage());
					$result->failed++;
					continue;
				}
			}
			if ($movePath !== null) {
				$moveTarget ??= $this->imports->folder($source->getUserId(), (string)$userFolder->getRelativePath($movePath));
				try {
					$file->move($moveTarget->getPath() . '/' . $moveTarget->getNonExistingName($file->getName()));
				} catch (\Throwable $e) {
					$this->logger->warning('Receipt inbox: cannot move an imported file', ['exception' => $e, 'source' => $source->getId()]);
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $s
	 * @param list<File> $files
	 */
	private function collect(Folder $folder, bool $recursive, ?string $skipPath, array $s, array &$files, int $depth = 0): void {
		foreach ($folder->getDirectoryListing() as $node) {
			if (str_starts_with($node->getName(), '.') || str_ends_with($node->getName(), '.part')) {
				continue;
			}
			if ($node instanceof Folder) {
				if ($recursive && $depth < 10 && $node->getPath() !== $skipPath) {
					$this->collect($node, true, $skipPath, $s, $files, $depth + 1);
				}
				continue;
			}
			if ($node instanceof File && $this->wanted($node, $s)) {
				$files[] = $node;
			}
		}
	}

	/** @param array<string, mixed> $s */
	private function wanted(File $file, array $s): bool {
		$kind = null;
		foreach (self::MIME as $type => $mimes) {
			if (in_array($file->getMimetype(), $mimes, true)) {
				$kind = $type;
			}
		}
		if ($kind === null || !in_array($kind, $s['fileTypes'], true)) {
			return false;
		}
		if ($kind === 'image' && $file->getSize() < (int)$s['minImageKb'] * 1024) {
			return false;
		}
		return InboxRules::matches((string)$s['filenameFilter'], $file->getName());
	}
}
