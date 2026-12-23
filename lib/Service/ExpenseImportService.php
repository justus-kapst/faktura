<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Service;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\L10N\IFactory;

/**
 * Turns receipt files into expense drafts in bulk: files uploaded by drag
 * and drop (stored in the user's "<receipts folder>/Eingang") or all new
 * files of a folder. Each draft is prefilled from the e-invoice data or the
 * PDF text where possible; nothing is booked.
 */
class ExpenseImportService {
	public const MAX_FILES = 50;
	public const INBOX = 'Eingang';
	public const MIME = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'image/tiff', 'application/xml', 'text/xml'];

	public function __construct(
		private CompanyAccess $access,
		private CompanyMapper $companies,
		private ExpenseMapper $expenses,
		private ExpenseService $expenseService,
		private ReceiptScanService $scans,
		private FixedCostService $fixedCosts,
		private IRootFolder $rootFolder,
		private IFactory $l10n,
		private IUserManager $users,
	) {
	}

	/**
	 * Stores an uploaded receipt in the user's inbox folder and creates a draft.
	 *
	 * @return array{created: list<array<string, mixed>>, skipped: list<array{name: string, reason: string}>}
	 */
	public function upload(string $userId, int $companyId, string $name, string $content): array {
		$this->access->requireEditor($userId, $companyId);
		$name = self::safeName($name);
		if ($content === '' || strlen($content) > InboundInvoiceReader::MAX_BYTES) {
			throw new ValidationException(['file' => 'Invalid file size']);
		}
		$file = $this->store($userId, $companyId, $name, $content);
		return $this->import($userId, $companyId, [$file]);
	}

	/**
	 * Saves a receipt in the user's files: in $folder (relative to the
	 * user's files) or in the inbox folder "<receipts folder>/Eingang".
	 *
	 * @throws ValidationException for file types that cannot be receipts
	 */
	public function store(string $userId, int $companyId, string $name, string $content, string $folder = ''): File {
		$target = $folder !== '' ? $this->folder($userId, $folder) : $this->inbox($userId, $companyId);
		$file = $target->newFile($target->getNonExistingName(self::safeName($name)), $content);
		if (!in_array($file->getMimetype(), self::MIME, true)) {
			$file->delete();
			throw new ValidationException(['file' => 'Unsupported file type']);
		}
		return $file;
	}

	/**
	 * Creates a draft for one file (receipt inbox), or attaches it to the
	 * draft of its fixed cost. The note says where it came from.
	 *
	 * @param list<string> $origin mail sender and subject, to recognise fixed costs
	 * @return array{created: list<array<string, mixed>>, skipped: list<array{name: string, reason: string}>}
	 */
	public function importFile(string $userId, int $companyId, File $file, ?string $note = null, array $origin = []): array {
		$this->access->requireEditor($userId, $companyId);
		return $this->import($userId, $companyId, [$file], $note, $origin);
	}

	/**
	 * Creates drafts for files or for the new files directly inside a folder.
	 *
	 * @param list<string> $paths files or one folder, relative to the user's files
	 * @return array{created: list<array<string, mixed>>, skipped: list<array{name: string, reason: string}>}
	 */
	public function importPaths(string $userId, int $companyId, array $paths): array {
		$this->access->requireEditor($userId, $companyId);
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$files = [];
		foreach (array_slice($paths, 0, self::MAX_FILES) as $path) {
			try {
				$node = $userFolder->get((string)$path);
			} catch (NotFoundException) {
				throw new ValidationException(['paths' => 'File not found']);
			}
			if ($node instanceof Folder) {
				foreach ($node->getDirectoryListing() as $child) {
					if ($child instanceof File && in_array($child->getMimetype(), self::MIME, true)) {
						$files[] = $child;
					}
				}
			} elseif ($node instanceof File) {
				$files[] = $node;
			}
		}
		usort($files, fn (File $a, File $b) => strcmp($a->getName(), $b->getName()));
		return $this->import($userId, $companyId, $files);
	}

	/**
	 * @param list<File> $files
	 * @param list<string> $origin
	 * @return array{created: list<array<string, mixed>>, skipped: list<array{name: string, reason: string}>}
	 */
	private function import(string $userId, int $companyId, array $files, ?string $note = null, array $origin = []): array {
		$userFolder = $this->rootFolder->getUserFolder($userId);
		$used = array_flip($this->expenses->findUsedSourceFiles($companyId, array_map(fn (File $f) => $f->getId(), $files)));
		$created = $skipped = [];
		foreach ($files as $file) {
			if (count($created) >= self::MAX_FILES) {
				$skipped[] = ['name' => $file->getName(), 'reason' => 'limit'];
				continue;
			}
			if (isset($used[$file->getId()])) {
				$skipped[] = ['name' => $file->getName(), 'reason' => 'already_imported'];
				continue;
			}
			if (!in_array($file->getMimetype(), self::MIME, true)) {
				$skipped[] = ['name' => $file->getName(), 'reason' => 'type'];
				continue;
			}
			$path = $userFolder->getRelativePath($file->getPath());
			if ($path === null) {
				$skipped[] = ['name' => $file->getName(), 'reason' => 'not_found'];
				continue;
			}
			$suggestion = $this->scans->suggest($companyId, $file);
			$fileNote = $this->withWarnings($userId, $note, $suggestion);
			$fixed = $this->fixedCosts->attachReceipt($userId, $companyId, $file, $suggestion, $origin, $fileNote);
			if ($fixed !== null) {
				$used[$file->getId()] = true;
				$created[] = [
					'id' => $fixed['expense']->getId(),
					'name' => $file->getName(),
					'supplierName' => $fixed['expense']->getSupplierName(),
					'grossTotal' => $fixed['expense']->getGrossTotal(),
					'format' => $suggestion['format'] ?? null,
					'warnings' => $suggestion['warnings'] ?? [],
					'fixedCost' => $fixed['fixedCost'],
					'booked' => $fixed['booked'],
					'fixedCostState' => $fixed['state'],
				];
				continue;
			}
			$withText = $suggestion;
			unset($suggestion['text']);
			$extra = ['filePath' => $path] + ($fileNote !== null && $fileNote !== '' ? ['note' => mb_substr($fileNote, 0, 4000)] : []);
			$input = $extra + self::input($suggestion);
			try {
				$expense = $this->expenseService->create($userId, $companyId, $input);
			} catch (ValidationException) {
				// A suggestion the validator rejects must not lose the file
				$expense = $this->expenseService->create($userId, $companyId, $extra);
				$suggestion = null;
			}
			$used[$file->getId()] = true;
			if ($withText !== null) {
				$this->scans->improveDraftLater($userId, $companyId, (int)$expense->getId(), $withText);
			}
			$created[] = [
				'id' => $expense->getId(),
				'name' => $file->getName(),
				'supplierName' => $expense->getSupplierName(),
				'grossTotal' => $expense->getGrossTotal(),
				'format' => $suggestion['format'] ?? null,
				'warnings' => $suggestion['warnings'] ?? [],
			];
		}
		return ['created' => $created, 'skipped' => $skipped];
	}

	/**
	 * The draft's note with what the reader found doubtful, in the user's
	 * language: nobody sees the warnings of a receipt that arrives by itself.
	 * Warnings of an earlier reading of the same receipt are replaced.
	 * (A duplicate is looked up when the draft is opened, see ExpenseService::get().)
	 *
	 * @param array<string, mixed>|null $suggestion
	 */
	public function withWarnings(string $userId, ?string $note, ?array $suggestion): ?string {
		$user = $this->users->get($userId);
		$l = $this->l10n->get(Application::APP_ID, $user !== null ? $this->l10n->getUserLanguage($user) : null);
		$texts = [
			'ambiguous_total' => $l->t('The receipt names several totals; please check which amount applies.'),
			'credit_note' => $l->t('This is a credit note; the amounts are negative.'),
			'currency' => $l->t('The receipt is in %s. Convert the amounts before booking.', ['%s']),
			'own_invoice' => $l->t('The seller is your own company. Is this really an incoming invoice?'),
			'reverse_charge' => $l->t('Reverse charge or intra-community acquisition: you may owe the VAT yourself. This is not booked automatically, please check with your tax advisor.'),
			'total_mismatch' => $l->t('The invoice total does not match its VAT breakdown.'),
		];
		if ($note !== null) {
			$known = '/^(' . implode('|', array_map(static fn (string $t): string => str_replace('%s', '\S+', preg_quote($t, '/')), $texts)) . ')$/';
			$note = implode("\n", preg_grep($known, explode("\n", $note), PREG_GREP_INVERT) ?: []);
		}
		foreach (array_intersect_key($texts, array_flip($suggestion['warnings'] ?? [])) as $text) {
			$note = trim($note . "\n" . str_replace('%s', (string)($suggestion['currency'] ?? '?'), $text));
		}
		return $note;
	}

	/**
	 * @param array<string, mixed>|null $s suggestion of ReceiptScanService
	 * @return array<string, mixed> expense input
	 */
	public static function input(?array $s): array {
		if ($s === null) {
			return [];
		}
		$lines = [];
		foreach ($s['lines'] ?? [] as $line) {
			$lines[] = $line + ['privatePercent' => '0', 'deductible' => true];
		}
		return array_filter([
			'supplierName' => $s['supplierName'] ?? null,
			'supplierVatId' => $s['supplierVatId'] ?? null,
			'supplierCountry' => $s['supplierCountry'] ?? null,
			'receiptNumber' => $s['invoiceNumber'] ?? null,
			'receiptDate' => $s['issueDate'] ?? null,
			'paymentMethod' => $s['paymentMethod'] ?? null,
		], fn ($v) => $v !== null) + [
			'amountsAreGross' => (bool)($s['amountsAreGross'] ?? false),
			'lines' => $lines,
		];
	}

	/** The user's "<receipts folder>/Eingang", created on first use. */
	private function inbox(string $userId, int $companyId): Folder {
		$root = trim((string)($this->companies->find($companyId)->getReceiptsFolder() ?: DocumentExportService::DEFAULT_ROOT), '/');
		return $this->folder($userId, $root . '/' . self::INBOX);
	}

	/** A folder in the user's files, created on first use. */
	public function folder(string $userId, string $path): Folder {
		$folder = $this->rootFolder->getUserFolder($userId);
		foreach (explode('/', $path) as $segment) {
			if ($segment === '') {
				continue;
			}
			$next = $folder->nodeExists($segment) ? $folder->get($segment) : $folder->newFolder($segment);
			if (!$next instanceof Folder) {
				throw new ValidationException(['file' => sprintf('"%s" exists but is not a folder.', $segment)]);
			}
			$folder = $next;
		}
		return $folder;
	}

	private static function safeName(string $name): string {
		$name = basename(str_replace('\\', '/', $name));
		$name = (string)preg_replace('/[\x00-\x1F\x7F\/:*?"<>|]/u', '_', $name);
		$name = trim($name, ' .');
		return $name !== '' ? mb_substr($name, 0, 200) : 'Beleg';
	}
}
