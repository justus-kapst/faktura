<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Db\InboxItemMapper;
use OCA\Faktura\Db\InboxSource;
use OCA\Faktura\Db\InboxSourceMapper;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Inbox\FolderImporter;
use OCA\Faktura\Inbox\Imap\ImapException;
use OCA\Faktura\Inbox\ImapConnector;
use OCA\Faktura\Inbox\InboxException;
use OCA\Faktura\Inbox\InboxSettings;
use OCA\Faktura\Inbox\MailboxImporter;
use OCA\Faktura\Inbox\Mime\MailHeaders;
use OCA\Faktura\Inbox\RunResult;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\IManager as INotificationManager;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

/**
 * Receipt inbox: mailboxes and folders that are checked in the background
 * for incoming invoices, which become expense drafts (docs/expense-inbox.md).
 *
 * Owners of a company manage the sources. A source belongs to the user who
 * created it: the receipts are stored in that user's files and the drafts
 * are created in their name, so only they may change its settings (others
 * may pause, check or delete it).
 *
 * Nextcloud concept: ICrypto encrypts with the instance secret from
 * config.php, so the IMAP password in the database is useless without it.
 * It is never sent back to the browser.
 */
class InboxService {
	public const MIN_INTERVAL = 5;
	public const MAX_INTERVAL = 1440;
	/** a run older than this is considered crashed */
	private const STALE_AFTER = 1800;

	public function __construct(
		private CompanyAccess $access,
		private InboxSourceMapper $sources,
		private InboxItemMapper $items,
		private MailboxImporter $mailbox,
		private FolderImporter $folder,
		private ImapConnector $connector,
		private IRootFolder $rootFolder,
		private ICrypto $crypto,
		private ITimeFactory $time,
		private IUserManager $users,
		private IFactory $l10n,
		private INotificationManager $notifications,
		private LoggerInterface $logger,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function list(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return array_map(fn (InboxSource $s) => $this->serialize($s, $userId), $this->sources->findByCompany($companyId));
	}

	/** @return array<string, mixed> */
	public function defaults(string $userId, int $companyId, string $type): array {
		$this->access->requireOwner($userId, $companyId);
		if (!in_array($type, InboxSettings::TYPES, true)) {
			throw new ValidationException(['type' => 'Invalid value']);
		}
		return InboxSettings::defaults($type);
	}

	/**
	 * @param array<string, mixed> $input name, type, enabled, intervalMinutes, settings, password
	 * @return array<string, mixed>
	 */
	public function create(string $userId, int $companyId, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$type = (string)($input['type'] ?? '');
		if (!in_array($type, InboxSettings::TYPES, true)) {
			throw new ValidationException(['type' => 'Invalid value']);
		}
		$source = new InboxSource();
		$source->setCompanyId($companyId);
		$source->setUserId($userId);
		$source->setType($type);
		$source->setCreatedAt($this->time->getTime());
		$this->apply($source, $input, true);
		$source->setUpdatedAt($this->time->getTime());
		return $this->serialize($this->sources->insert($source), $userId);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function update(string $userId, int $companyId, int $id, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$source = $this->find($companyId, $id);
		if ($source->getUserId() !== $userId) {
			// Others may only pause or resume it
			$input = array_intersect_key($input, ['enabled' => true]);
		}
		$this->apply($source, $input, false);
		$source->setUpdatedAt($this->time->getTime());
		return $this->serialize($this->sources->update($source), $userId);
	}

	public function delete(string $userId, int $companyId, int $id): void {
		$this->access->requireOwner($userId, $companyId);
		// Items stay: they keep the same receipts from being imported again by another source
		$this->sources->delete($this->find($companyId, $id));
	}

	/**
	 * Checks a source now (button in the settings), regardless of its interval.
	 *
	 * @param bool $rescan forget the position in the mailbox and failed items
	 * @return array<string, mixed>
	 */
	public function runNow(string $userId, int $companyId, int $id, bool $rescan = false): array {
		$this->access->requireOwner($userId, $companyId);
		$source = $this->find($companyId, $id);
		if ($rescan) {
			$this->items->deleteFailed($companyId, $id);
			$source->setState(null);
			$this->sources->update($source);
		}
		$this->run($source);
		return $this->serialize($this->find($companyId, $id), $userId);
	}

	/** @return list<array<string, mixed>> */
	public function items(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		$this->find($companyId, $id);
		return array_map(fn ($i) => $i->jsonSerialize(), $this->items->findRecent($companyId, $id));
	}

	/**
	 * Tries the IMAP login with the form's settings and lists the folders.
	 * Without a password the stored one of source $id is used.
	 *
	 * @param array<string, mixed> $settings
	 * @return array{ok: bool, mailboxes: list<string>, error?: string, kind?: string}
	 */
	public function testMailbox(string $userId, int $companyId, array $settings, string $password, ?int $id): array {
		$this->access->requireOwner($userId, $companyId);
		$s = InboxSettings::normalize('imap', $settings);
		if ($password === '' && $id !== null) {
			$source = $this->find($companyId, $id);
			if ($source->getUserId() !== $userId) {
				throw new ForbiddenException('Only the user who set up this mailbox can use its password');
			}
			$password = $this->password($source);
		}
		try {
			$client = $this->connector->connect($s, $password);
			try {
				$mailboxes = $client->listMailboxes();
			} finally {
				$client->logout();
			}
		} catch (ImapException $e) {
			return ['ok' => false, 'mailboxes' => [], 'error' => $e->getMessage(), 'kind' => $e->kind()];
		}
		return ['ok' => true, 'mailboxes' => $mailboxes];
	}

	/** Background job: checks every enabled source whose interval has passed. */
	public function runDue(): void {
		$now = $this->time->getTime();
		foreach ($this->sources->findEnabled() as $source) {
			$due = (int)$source->getLastRunAt() + $source->getIntervalMinutes() * 60;
			// A little slack, so a 5-minute job does not skip every other 5-minute source
			if ($source->getLastRunAt() === null || $due <= $now + 30) {
				$this->run($source);
			}
		}
	}

	/**
	 * occ faktura:inbox:check: checks sources now, regardless of interval
	 * and of being paused.
	 *
	 * @return list<array{id: int, name: string, error: ?string, result: array<string, mixed>|null}>
	 */
	public function checkAll(?int $id): array {
		$out = [];
		foreach ($this->sources->findAllSources() as $source) {
			if ($id !== null && $source->getId() !== $id) {
				continue;
			}
			$this->run($source);
			$fresh = $this->sources->findInCompany($source->getCompanyId(), (int)$source->getId());
			$result = json_decode($fresh->getLastResult() ?? '', true);
			$out[] = ['id' => (int)$fresh->getId(), 'name' => $fresh->getName(), 'error' => $fresh->getLastError(), 'result' => is_array($result) ? $result : null];
		}
		return $out;
	}

	/** Disables and forgets the sources of a deleted user. */
	public function removeUser(string $userId): void {
		foreach ($this->sources->findByUser($userId) as $source) {
			$this->sources->delete($source);
		}
	}

	private function run(InboxSource $source): void {
		$now = $this->time->getTime();
		if (!$this->sources->claim((int)$source->getId(), $now, $now - self::STALE_AFTER)) {
			return;
		}
		$state = null;
		$error = null;
		$kind = null;
		$result = new RunResult();
		try {
			// The owner may have left the company or lost write access
			$this->access->requireEditor($source->getUserId(), $source->getCompanyId());
			$s = InboxSettings::normalize($source->getType(), $source->settingsArray());
			if ($source->getType() === 'imap') {
				$newState = $this->mailbox->run($source, $s, $this->password($source), $source->stateArray(), fn (MailHeaders $m) => $this->note($source, $m), $result);
				$state = json_encode($newState, JSON_THROW_ON_ERROR);
			} else {
				$this->folder->run($source, $s, $result);
			}
		} catch (ImapException $e) {
			[$error, $kind] = [$e->getMessage(), $e->kind()];
		} catch (InboxException $e) {
			[$error, $kind] = [$e->getMessage(), $e->kind];
		} catch (ForbiddenException $e) {
			[$error, $kind] = [$e->getMessage(), 'access'];
		} catch (ValidationException $e) {
			[$error, $kind] = ['Invalid settings: ' . implode(', ', array_keys($e->errors)), 'settings'];
		} catch (\Throwable $e) {
			$this->logger->error('Receipt inbox: check failed', ['exception' => $e, 'source' => $source->getId()]);
			[$error, $kind] = [$e->getMessage(), 'internal'];
		}
		$data = $result->toArray() + ['errorKind' => $kind, 'at' => $now];
		$this->sources->finishRun((int)$source->getId(), $this->time->getTime(), $state, $error !== null ? mb_substr($error, 0, 1000) : null, json_encode($data, JSON_THROW_ON_ERROR));
		$this->notify($source, $result, $error, $kind);
	}

	private function notify(InboxSource $source, RunResult $result, ?string $error, ?string $kind): void {
		if (!($source->settingsArray()['notify'] ?? true)) {
			return;
		}
		try {
			if ($result->imported > 0) {
				$n = $this->notifications->createNotification();
				$n->setApp(Application::APP_ID)
					->setUser($source->getUserId())
					->setDateTime(new \DateTime('@' . $this->time->getTime()))
					->setObject('inbox_run', $source->getId() . '-' . $this->time->getTime())
					->setSubject('inbox_imported', ['count' => $result->imported, 'source' => $source->getName(), 'company' => $source->getCompanyId()]);
				$this->notifications->notify($n);
			}
			// Each failed file is counted by one run only
			if ($result->failed > 0) {
				$n = $this->notifications->createNotification();
				$n->setApp(Application::APP_ID)
					->setUser($source->getUserId())
					->setDateTime(new \DateTime('@' . $this->time->getTime()))
					->setObject('inbox_run_failed', $source->getId() . '-' . $this->time->getTime())
					->setSubject('inbox_item_failed', ['count' => $result->failed, 'source' => $source->getName(), 'company' => $source->getCompanyId()]);
				$this->notifications->notify($n);
			}
			// Only when a working source starts failing, not on every run
			if ($error !== null && $source->getLastError() === null) {
				$n = $this->notifications->createNotification();
				$n->setApp(Application::APP_ID)
					->setUser($source->getUserId())
					->setDateTime(new \DateTime('@' . $this->time->getTime()))
					->setObject('inbox_source', (string)$source->getId())
					->setSubject('inbox_failed', ['source' => $source->getName(), 'kind' => (string)$kind, 'company' => $source->getCompanyId()]);
				$this->notifications->notify($n);
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Receipt inbox: notification failed', ['exception' => $e]);
		}
	}

	/** The draft's note: where the receipt came from, in the owner's language. */
	private function note(InboxSource $source, MailHeaders $mail): string {
		$user = $this->users->get($source->getUserId());
		$l = $this->l10n->get(Application::APP_ID, $user !== null ? $this->l10n->getUserLanguage($user) : null);
		$lines = [$l->t('Imported from the e-mail of %s', [$mail->from])];
		if ($mail->subject !== '') {
			$lines[] = $l->t('Subject: %s', [$mail->subject]);
		}
		if ($mail->date !== null) {
			$lines[] = $l->t('Received: %s', [$mail->date->format('d.m.Y H:i')]);
		}
		return implode("\n", $lines);
	}

	/**
	 * @param array<string, mixed> $input
	 */
	private function apply(InboxSource $source, array $input, bool $isNew): void {
		$errors = [];
		if ($isNew || array_key_exists('name', $input)) {
			$name = trim((string)($input['name'] ?? ''));
			if ($name === '' || mb_strlen($name) > 255) {
				$errors['name'] = 'Required';
			}
			$source->setName($name);
		}
		if ($isNew || array_key_exists('enabled', $input)) {
			$source->setEnabled((bool)($input['enabled'] ?? true));
		}
		if ($isNew || array_key_exists('intervalMinutes', $input)) {
			$interval = $input['intervalMinutes'] ?? 15;
			if (!is_numeric($interval) || (int)$interval < self::MIN_INTERVAL || (int)$interval > self::MAX_INTERVAL) {
				$errors['intervalMinutes'] = sprintf('Enter a number from %d to %d', self::MIN_INTERVAL, self::MAX_INTERVAL);
			} else {
				$source->setIntervalMinutes((int)$interval);
			}
		}
		$settings = $source->settingsArray();
		if ($isNew || array_key_exists('settings', $input)) {
			try {
				$new = InboxSettings::normalize($source->getType(), is_array($input['settings'] ?? null) ? $input['settings'] : [], $settings);
				if ($source->getType() === 'folder') {
					$this->checkFolder($source->getUserId(), (string)$new['path'], $errors);
				}
				// Another server, account or folder: the stored position means nothing there
				foreach (['host', 'username', 'mailbox'] as $key) {
					if (($settings[$key] ?? null) !== ($new[$key] ?? null)) {
						$source->setState(null);
					}
				}
				$source->setSettings(json_encode($new, JSON_THROW_ON_ERROR));
			} catch (ValidationException $e) {
				foreach ($e->errors as $key => $message) {
					$errors['settings.' . $key] = $message;
				}
			}
		}
		if ($source->getType() === 'imap') {
			$password = $input['password'] ?? null;
			if (is_string($password) && $password !== '') {
				$source->setSecret($this->crypto->encrypt($password));
			} elseif ($isNew) {
				$errors['password'] = 'Required';
			}
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
	}

	/** @param array<string, string> $errors */
	private function checkFolder(string $userId, string $path, array &$errors): void {
		if ($path === '') {
			return;
		}
		try {
			if (!$this->rootFolder->getUserFolder($userId)->get($path) instanceof Folder) {
				$errors['settings.path'] = 'Not a folder';
			}
		} catch (NotFoundException) {
			$errors['settings.path'] = 'Folder not found';
		}
	}

	private function password(InboxSource $source): string {
		try {
			return $this->crypto->decrypt((string)$source->getSecret());
		} catch (\Exception) {
			throw new InboxException('The stored password cannot be decrypted (was the instance secret changed?). Enter it again.', 'login');
		}
	}

	private function find(int $companyId, int $id): InboxSource {
		try {
			return $this->sources->findInCompany($companyId, $id);
		} catch (DoesNotExistException) {
			throw new ForbiddenException('No such inbox source');
		}
	}

	/** @return array<string, mixed> */
	private function serialize(InboxSource $s, string $userId): array {
		$result = json_decode($s->getLastResult() ?? '', true);
		return [
			'id' => $s->getId(),
			'type' => $s->getType(),
			'name' => $s->getName(),
			'enabled' => (bool)$s->getEnabled(),
			'intervalMinutes' => $s->getIntervalMinutes(),
			'settings' => $s->settingsArray() + InboxSettings::defaults($s->getType()),
			'hasPassword' => $s->getSecret() !== null && $s->getSecret() !== '',
			'userId' => $s->getUserId(),
			'userDisplayName' => $this->users->getDisplayName($s->getUserId()) ?? $s->getUserId(),
			'canEdit' => $s->getUserId() === $userId,
			'running' => $s->getRunningSince() !== null && $s->getRunningSince() > $this->time->getTime() - self::STALE_AFTER,
			'lastRunAt' => $s->getLastRunAt(),
			'lastError' => $s->getLastError(),
			'lastResult' => is_array($result) ? $result : null,
		];
	}
}
