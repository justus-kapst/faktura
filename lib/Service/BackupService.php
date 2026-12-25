<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Backup\BackupRestorer;
use OCA\Faktura\Backup\BackupSettings;
use OCA\Faktura\Backup\BackupVerifier;
use OCA\Faktura\Backup\BackupWriter;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Exception\ValidationException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\Lock\LockedException;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Backup export of a company (docs/backup.md): a ZIP with all data in
 * readable formats and all archived files, written by hand or on a schedule
 * into a folder of the archive user, with the oldest ones removed.
 *
 * It complements, not replaces, the backup of the Nextcloud server: the
 * ZIP lies in the same Nextcloud unless a desktop client syncs it elsewhere.
 *
 * LockService gives a lock shared by all PHP processes (the cron job and a
 * click on "Back up now"), so one company is never backed up twice at the
 * same time.
 */
class BackupService {
	use TTransactional;

	public const FILE_PREFIX = 'Faktura-Sicherung-F';
	/** Seconds: storing a large ZIP is a single step that can take minutes */
	private const LOCK_LIFETIME = 900;

	public function __construct(
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private BackupWriter $writer,
		private DocumentExportService $archive,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private LockService $locks,
		private INotificationManager $notifications,
		private IConfig $config,
		private ITempManager $temp,
		private LoggerInterface $logger,
		private BackupRestorer $restorer,
		private IRootFolder $rootFolder,
	) {
	}

	/** @return array<string, mixed> settings, state of the last run, target folder and stored backups */
	public function get(string $userId, int $companyId): array {
		$this->access->requireOwner($userId, $companyId);
		return $this->view($this->companies->find($companyId));
	}

	/**
	 * @param array<string, mixed> $input enabled, interval, folder, keep
	 * @return array<string, mixed>
	 */
	public function save(string $userId, int $companyId, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		$current = BackupSettings::fromJson($company->getBackupSettings());
		$settings = BackupSettings::normalize($input, $current);
		$changes = array_keys(array_diff_assoc(array_map('json_encode', $settings), array_map('json_encode', $current)));
		if ($changes !== [] || $company->getBackupSettings() === null) {
			$this->atomic(function () use ($userId, $companyId, $settings, $changes): void {
				$company = $this->companies->find($companyId);
				$company->setBackupSettings(json_encode($settings, JSON_THROW_ON_ERROR));
				$company->setUpdatedAt($this->time->getTime());
				$this->companies->update($company);
				$this->audit->record($companyId, $userId, 'company', $companyId, 'backup_settings', ['settings' => $settings, 'changes' => $changes]);
			}, $this->db);
		}
		return $this->view($this->companies->find($companyId));
	}

	/**
	 * "Back up now": writes a backup into the target folder, whether the
	 * schedule is on or not.
	 *
	 * @return array<string, mixed> view with the new state
	 */
	public function runNow(string $userId, int $companyId): array {
		$this->access->requireOwner($userId, $companyId);
		$this->run($companyId, $userId);
		$view = $this->view($this->companies->find($companyId));
		return ['ok' => $view['state']['lastError'] === null] + $view;
	}

	/**
	 * A backup to download, not stored in Nextcloud.
	 *
	 * @return array{path: string, name: string, size: int}
	 */
	public function download(string $userId, int $companyId): array {
		$this->access->requireOwner($userId, $companyId);
		$result = $this->writer->write($companyId, $userId);
		$name = $this->fileName($companyId);
		$this->atomic(fn () => $this->audit->record($companyId, $userId, 'company', $companyId, 'backup', [
			'trigger' => 'download', 'name' => $name, 'sha256' => $result['sha256'], 'size' => $result['size'],
		]), $this->db);
		return ['path' => $result['path'], 'name' => $name, 'size' => $result['size']];
	}

	/** @return list<array{fileId: int, name: string, size: int, mtime: int}> backups in the target folder, newest first */
	public function list(string $userId, int $companyId): array {
		$this->access->requireOwner($userId, $companyId);
		return $this->stored($this->companies->find($companyId));
	}

	/**
	 * Checks a stored backup (by file id) against its manifest.
	 *
	 * @return array<string, mixed>
	 */
	public function verify(string $userId, int $companyId, int $fileId): array {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		// The id comes from the request: only the listed backups, no other file of anybody
		$file = in_array($fileId, array_column($this->stored($company), 'fileId'), true)
			? $this->archive->archiveRoot($companyId)->getFirstNodeById($fileId) : null;
		if (!$file instanceof File) {
			throw new DoesNotExistException('No backup file');
		}
		$path = $this->temp->getTemporaryFile('.zip');
		if ($path === false) {
			throw new \RuntimeException('No temporary file');
		}
		$in = $file->fopen('r');
		$out = fopen($path, 'w');
		if ($in === false || $out === false) {
			throw new \RuntimeException('Cannot read the backup');
		}
		stream_copy_to_stream($in, $out);
		fclose($in);
		fclose($out);
		$result = BackupVerifier::verify($path);
		if ($result['ok'] && ($result['company']['id'] ?? null) !== $companyId) {
			$result['warnings'][] = 'The backup belongs to another company';
		}
		return ['name' => $file->getName()] + $result;
	}

	/**
	 * What restoring a backup from the user's files would do (folder,
	 * members that do not exist here, what gets switched off).
	 *
	 * @param string $path path in the user's files, as returned by the file picker
	 * @return array<string, mixed>
	 */
	public function inspectRestore(string $userId, string $path): array {
		$zip = $this->userFileToTemp($userId, $path);
		return ['name' => basename($path)] + $this->restorer->inspect($zip, $userId);
	}

	/**
	 * Restores a backup from the user's files as a new company owned by
	 * the user (docs/backup.md, "Restore").
	 *
	 * @return array<string, mixed> see BackupRestorer::restore()
	 */
	public function restore(string $userId, string $path): array {
		$zip = $this->userFileToTemp($userId, $path);
		return $this->restorer->restore($zip, $userId, (string)hash_file('sha256', $zip));
	}

	private function userFileToTemp(string $userId, string $path): string {
		try {
			$file = $this->rootFolder->getUserFolder($userId)->get($path);
		} catch (NotFoundException) {
			throw new ValidationException(['file' => 'File not found']);
		}
		if (!$file instanceof File || !str_ends_with(strtolower($file->getName()), '.zip')) {
			throw new ValidationException(['file' => 'Choose a backup ZIP file']);
		}
		$tmp = $this->temp->getTemporaryFile('.zip');
		if ($tmp === false) {
			throw new \RuntimeException('No temporary file');
		}
		$in = $file->fopen('r');
		$out = fopen($tmp, 'w');
		if ($in === false || $out === false) {
			throw new \RuntimeException('Cannot read the backup');
		}
		stream_copy_to_stream($in, $out);
		fclose($in);
		fclose($out);
		return $tmp;
	}

	/** Background job: writes the backups that are due. */
	public function runDue(): void {
		$now = $this->time->getTime();
		foreach ($this->companies->findAllIds() as $companyId) {
			try {
				$company = $this->companies->find($companyId);
			} catch (DoesNotExistException) {
				continue;
			}
			$settings = BackupSettings::fromJson($company->getBackupSettings());
			if (BackupSettings::isDue($settings, $this->state($company), $now)) {
				$this->run($companyId, null);
			}
		}
	}

	/**
	 * occ faktura:backup:run: writes backups now, for one company or for
	 * all companies with the schedule turned on.
	 *
	 * @return list<array{id: int, name: string, error: ?string, file: ?string, size: ?int}>
	 */
	public function runAll(?int $companyId): array {
		$out = [];
		foreach ($this->companies->findAllIds() as $id) {
			$company = $this->companies->find($id);
			if ($companyId !== null ? $id !== $companyId : !BackupSettings::fromJson($company->getBackupSettings())['enabled']) {
				continue;
			}
			$this->run($id, null);
			$state = $this->state($this->companies->find($id));
			$out[] = ['id' => $id, 'name' => $company->getName(), 'error' => $state['lastError'] ?? null, 'file' => $state['lastFile'] ?? null, 'size' => $state['lastSize'] ?? null];
		}
		return $out;
	}

	/**
	 * Writes one backup into the target folder and removes old ones. Errors
	 * end up in the state (and a notification), not as an exception, so the
	 * job goes on with the next company.
	 */
	private function run(int $companyId, ?string $userId): void {
		$lock = 'backup/' . $companyId;
		if (!$this->locks->acquire($lock, self::LOCK_LIFETIME)) {
			if ($userId !== null) {
				throw new ValidationException(['backup' => 'A backup of this company is running right now. If it was interrupted, please try again in 15 minutes.']);
			}
			return;
		}
		$started = $this->time->getTime();
		$state = $this->state($this->companies->find($companyId));
		$hadError = ($state['lastError'] ?? null) !== null;
		try {
			$company = $this->companies->find($companyId);
			$settings = BackupSettings::fromJson($company->getBackupSettings());
			$result = $this->writer->write($companyId, $userId);
			$folder = $this->targetFolder($company, $settings);
			$name = $this->fileName($companyId);
			for ($i = 2; $folder->nodeExists($name); $i++) {
				$name = substr($this->fileName($companyId), 0, -4) . ' (' . $i . ').zip';
			}
			$this->locks->renew();
			$in = fopen($result['path'], 'r');
			if ($in === false) {
				throw new \RuntimeException('Cannot read the temporary backup');
			}
			$file = $folder->newFile($name, $in);
			if (is_resource($in)) {
				fclose($in);
			}
			$removed = $this->prune($folder, $companyId, (int)$settings['keep'], $file->getId());
			$root = $this->archive->archiveRoot($companyId);
			$path = ltrim((string)$root->getRelativePath($file->getPath()), '/');
			$this->atomic(fn () => $this->audit->record($companyId, $userId, 'company', $companyId, 'backup', [
				'trigger' => $userId === null ? 'schedule' : 'manual', 'path' => $path, 'sha256' => $result['sha256'], 'size' => $result['size'], 'removed' => $removed,
			]), $this->db);
			$this->saveState($companyId, [
				'lastRunAt' => $started, 'lastSuccessAt' => $started, 'lastError' => null,
				'lastFile' => $path, 'lastFileId' => $file->getId(), 'lastSize' => $result['size'],
				'lastRows' => $result['rows'], 'lastFiles' => $result['files'], 'lastMissingFiles' => $result['missingFiles'],
				'lastDuration' => $this->time->getTime() - $started,
			]);
			if ($hadError) {
				$this->clearFailure($companyId);
			}
		} catch (\Throwable $e) {
			$this->logger->error('Faktura backup failed', ['exception' => $e, 'company' => $companyId]);
			$this->saveState($companyId, ['lastRunAt' => $started, 'lastError' => $e instanceof LockedException ? LockService::LOCKED : mb_substr($e->getMessage(), 0, 1000)]);
			if (!$hadError) {
				$this->notifyFailure($companyId);
			}
		} finally {
			$this->locks->release($lock);
		}
	}

	/**
	 * Removes the oldest backups of this company beyond $keep. Only files
	 * named like Faktura's own backups are touched; they go to the trash bin.
	 *
	 * @return list<string> removed file names
	 */
	private function prune(Folder $folder, int $companyId, int $keep, int $newFileId): array {
		if ($keep <= 0) {
			return [];
		}
		$backups = self::ownBackups($folder, $companyId);
		$removed = [];
		foreach (array_slice($backups, $keep) as $node) {
			if ($node->getId() === $newFileId) {
				continue;
			}
			$removed[] = $node->getName();
			$node->delete();
		}
		return $removed;
	}

	/** @return list<File> backups of the company in the folder, newest first (the name holds the time) */
	public static function ownBackups(Folder $folder, int $companyId): array {
		$pattern = '/^' . preg_quote(self::FILE_PREFIX . $companyId, '/') . '-\d{4}-\d{2}-\d{2}_\d{6}( \(\d+\))?\.zip$/';
		$files = array_values(array_filter($folder->getDirectoryListing(), static fn ($n) => $n instanceof File && preg_match($pattern, $n->getName()) === 1));
		usort($files, static fn (File $a, File $b) => strcmp($b->getName(), $a->getName()));
		return $files;
	}

	/** @return list<array{fileId: int, name: string, size: int, mtime: int}> */
	private function stored(Company $company): array {
		try {
			$folder = $this->archive->archiveRoot((int)$company->getId())->get($this->folderPath($company, BackupSettings::fromJson($company->getBackupSettings())));
		} catch (NotFoundException|\OCA\Faktura\Exception\EInvoiceException) {
			return [];
		}
		if (!$folder instanceof Folder) {
			return [];
		}
		return array_map(static fn (File $f) => ['fileId' => $f->getId(), 'name' => $f->getName(), 'size' => (int)$f->getSize(), 'mtime' => $f->getMTime()],
			self::ownBackups($folder, (int)$company->getId()));
	}

	/** @param array<string, mixed> $settings */
	private function folderPath(Company $company, array $settings): string {
		return BackupSettings::targetFolder($settings, (string)($company->getReceiptsFolder() ?: DocumentExportService::DEFAULT_ROOT));
	}

	/** @param array<string, mixed> $settings */
	private function targetFolder(Company $company, array $settings): Folder {
		$folder = $this->archive->archiveRoot((int)$company->getId());
		foreach (explode('/', $this->folderPath($company, $settings)) as $segment) {
			if ($segment === '') {
				continue;
			}
			try {
				$next = $folder->get($segment);
			} catch (NotFoundException) {
				$next = $folder->newFolder($segment);
			}
			if (!$next instanceof Folder) {
				throw new \RuntimeException(sprintf('"%s" exists but is not a folder.', $segment));
			}
			$folder = $next;
		}
		return $folder;
	}

	/** Faktura-Sicherung-F<company>-<date>_<time>.zip, in the archive user's time zone. */
	private function fileName(int $companyId): string {
		$zone = 'UTC';
		try {
			$user = (string)$this->companies->find($companyId)->getArchiveUserId();
			$zone = $user !== '' ? $this->config->getUserValue($user, 'core', 'timezone', '') : '';
			$zone = in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : (date_default_timezone_get() ?: 'UTC');
		} catch (\Throwable) {
			$zone = 'UTC';
		}
		$time = (new DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new DateTimeZone($zone));
		return self::FILE_PREFIX . $companyId . '-' . $time->format('Y-m-d_His') . '.zip';
	}

	/** @return array<string, mixed> */
	private function state(Company $company): array {
		$state = json_decode((string)$company->getBackupState(), true);
		return is_array($state) ? $state : [];
	}

	/** @param array<string, mixed> $changes */
	private function saveState(int $companyId, array $changes): void {
		$company = $this->companies->find($companyId);
		$company->setBackupState(json_encode(array_replace($this->state($company), $changes), JSON_THROW_ON_ERROR));
		$this->companies->update($company);
	}

	private function notifyFailure(int $companyId): void {
		try {
			$company = $this->companies->find($companyId);
			$user = (string)$company->getArchiveUserId();
			if ($user === '') {
				return;
			}
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)
				->setUser($user)
				->setDateTime(new \DateTime('@' . $this->time->getTime()))
				->setObject('backup', (string)$companyId)
				->setSubject('backup_failed', ['company' => $company->getName()]);
			$this->notifications->notify($n);
		} catch (\Throwable $e) {
			$this->logger->warning('Faktura backup: notification failed', ['exception' => $e]);
		}
	}

	private function clearFailure(int $companyId): void {
		try {
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)->setObject('backup', (string)$companyId);
			$this->notifications->markProcessed($n);
		} catch (\Throwable) {
			// only cosmetic
		}
	}

	/** @return array<string, mixed> */
	private function view(Company $company): array {
		$settings = BackupSettings::fromJson($company->getBackupSettings());
		$state = $this->state($company);
		$interval = BackupSettings::INTERVALS[$settings['interval']] ?? BackupSettings::INTERVALS['weekly'];
		$next = null;
		if ($settings['enabled']) {
			$next = isset($state['lastSuccessAt']) ? (int)$state['lastSuccessAt'] + $interval : $this->time->getTime();
		}
		return [
			'settings' => $settings,
			'state' => $state + ['lastRunAt' => null, 'lastSuccessAt' => null, 'lastError' => null, 'lastFile' => null, 'lastSize' => null],
			'nextRunAt' => $next,
			'targetFolder' => $this->folderPath($company, $settings),
			'defaultFolder' => $this->folderPath($company, ['folder' => '']),
			'backups' => $this->stored($company),
		];
	}
}
