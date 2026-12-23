<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\BankSync\BankSyncException;
use OCA\Faktura\BankSync\BankSyncProvider;
use OCA\Faktura\BankSync\BankSyncSettings;
use OCA\Faktura\BankSync\EnableBanking\Jwt;
use OCA\Faktura\BankSync\ProviderCredentials;
use OCA\Faktura\BankSync\ProviderRegistry;
use OCA\Faktura\BankSync\PsuContext;
use OCA\Faktura\Db\BankAccount;
use OCA\Faktura\Db\BankAccountMapper;
use OCA\Faktura\Db\BankConnection;
use OCA\Faktura\Db\BankConnectionMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Payment\Import\BankStatement;
use OCA\Faktura\Payment\Import\BankTransaction;
use OCA\Faktura\Payment\Sepa\Iban;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\Notification\IManager as INotificationManager;
use OCP\Security\ICrypto;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;

/**
 * Automatic bank sync (docs/bank-sync.md): connections to banks through a
 * PSD2 account information provider (Enable Banking), whose booked
 * transactions are imported like a bank statement every day. Payments that
 * clearly belong to an open invoice are booked (AutoBookPolicy), the rest
 * waits in the bank view.
 *
 * Owners change the settings and connect banks; members may start a sync.
 * The private key of the provider application is stored encrypted with
 * Nextcloud's ICrypto (instance secret from config.php) and never sent
 * back to the browser.
 */
class BankSyncService {
	use TTransactional;

	/** Days before the consent expires when the user is reminded */
	public const REMIND_DAYS = 14;
	/** Longest consent asked for, even if the bank allows more */
	public const MAX_CONSENT_DAYS = 180;
	/** The background job syncs a connection at most this often */
	public const SYNC_EVERY = 86400 - 3600;
	/** Days read again before the last sync, for late bookings */
	public const OVERLAP_DAYS = 7;
	/** An authorization not finished within this time is given up */
	public const AUTH_TIMEOUT = 3600;
	/** A sync older than this is considered crashed */
	private const STALE_AFTER = 1800;
	public const COUNTRIES = ['AT', 'DE', 'BE', 'CZ', 'DK', 'EE', 'ES', 'FI', 'FR', 'IT', 'LT', 'LU', 'LV', 'NL', 'NO', 'PL', 'PT', 'SE', 'SK'];

	public function __construct(
		private CompanyAccess $access,
		private CompanyMapper $companies,
		private BankConnectionMapper $connections,
		private BankAccountMapper $accounts,
		private BankImportService $import,
		private ProviderRegistry $providers,
		private ICrypto $crypto,
		private ISecureRandom $random,
		private ITimeFactory $time,
		private IURLGenerator $urls,
		private INotificationManager $notifications,
		private ICacheFactory $cacheFactory,
		private IDBConnection $db,
		private AuditLogService $audit,
		private LoggerInterface $logger,
	) {
	}

	/** URL the bank sends the user back to; has to be registered at the provider. */
	public function redirectUrl(): string {
		return $this->urls->linkToRouteAbsolute(Application::APP_ID . '.banksync.callback');
	}

	/**
	 * Settings (owners only) and connections of the company.
	 *
	 * @return array<string, mixed>
	 */
	public function view(string $userId, int $companyId): array {
		$membership = $this->access->requireMember($userId, $companyId);
		$company = $this->companies->find($companyId);
		$settings = BankSyncSettings::fromJson($company->getBankSyncSettings());
		$owner = $membership->getRole() === CompanyAccess::ROLE_OWNER;
		return [
			'settings' => $owner ? $settings : ['enabled' => $settings['enabled'], 'autoMatch' => $settings['autoMatch']],
			'hasKey' => $owner ? ($company->getBankSyncSecret() ?? '') !== '' : null,
			'redirectUrl' => $owner ? $this->redirectUrl() : null,
			'providerName' => $this->providers->has($settings['provider']) ? $this->providers->get($settings['provider'])->name() : $settings['provider'],
			'countries' => self::COUNTRIES,
			'connections' => array_map(fn (BankConnection $c) => $this->serialize($c), $this->connections->findByCompany($companyId)),
		];
	}

	/**
	 * @param array<string, mixed> $input enabled, applicationId, autoMatch, initialDays, privateKey (PEM), removeKey
	 * @return array<string, mixed> view
	 */
	public function saveSettings(string $userId, int $companyId, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		$current = BankSyncSettings::fromJson($company->getBankSyncSettings());
		$settings = BankSyncSettings::normalize($input, $current, $this->providers->ids());
		$secret = $company->getBankSyncSecret();
		$keyChange = null;
		$key = $input['privateKey'] ?? null;
		if (is_string($key) && trim($key) !== '') {
			$error = Jwt::keyError(trim($key));
			if ($error !== null) {
				throw new ValidationException(['privateKey' => $error]);
			}
			$secret = $this->crypto->encrypt(trim($key));
			$keyChange = 'replaced';
		} elseif (($input['removeKey'] ?? false) === true) {
			$secret = null;
			$keyChange = 'removed';
		}
		if ($settings['enabled'] && ($secret ?? '') === '') {
			throw new ValidationException(['privateKey' => 'Required']);
		}
		$changes = array_keys(array_diff_assoc(array_map('json_encode', $settings), array_map('json_encode', $current)));
		if ($changes !== [] || $keyChange !== null || $company->getBankSyncSettings() === null) {
			$this->atomic(function () use ($userId, $companyId, $settings, $secret, $changes, $keyChange): void {
				$company = $this->companies->find($companyId);
				$company->setBankSyncSettings(json_encode($settings, JSON_THROW_ON_ERROR));
				$company->setBankSyncSecret($secret);
				$company->setUpdatedAt($this->time->getTime());
				$this->companies->update($company);
				$this->audit->record($companyId, $userId, 'company', $companyId, 'bank_sync_settings', ['settings' => $settings, 'changes' => $changes, 'key' => $keyChange]);
			}, $this->db);
		}
		return $this->view($userId, $companyId);
	}

	/**
	 * Asks the provider about the application of the stored settings.
	 *
	 * @return array{ok: bool, name?: string, environment?: ?string, active?: ?bool, redirectRegistered?: bool, error?: string, kind?: string}
	 */
	public function test(string $userId, int $companyId): array {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		try {
			[$provider, $credentials] = $this->provider($company);
			$app = $provider->application($credentials);
		} catch (BankSyncException $e) {
			return ['ok' => false, 'error' => $e->getMessage(), 'kind' => $e->kind];
		}
		return [
			'ok' => true, 'name' => $app['name'], 'environment' => $app['environment'], 'active' => $app['active'],
			'redirectRegistered' => in_array($this->redirectUrl(), $app['redirectUrls'], true),
		];
	}

	/**
	 * Banks of a country the user can connect.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function institutions(string $userId, int $companyId, string $country): array {
		$this->access->requireOwner($userId, $companyId);
		$country = strtoupper($country);
		if (!in_array($country, self::COUNTRIES, true)) {
			throw new ValidationException(['country' => 'Invalid value']);
		}
		[$provider, $credentials] = $this->provider($this->companies->find($companyId));
		return $this->cachedInstitutions($provider, $credentials, $country);
	}

	/**
	 * Starts connecting a bank: returns the URL of the bank's login and
	 * consent page.
	 *
	 * @return array{url: string, connection: array<string, mixed>}
	 */
	public function connect(string $userId, int $companyId, string $institution, string $country, string $psuType): array {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		$this->requireEnabled($company);
		$country = strtoupper($country);
		if (!in_array($psuType, ['business', 'personal'], true)) {
			throw new ValidationException(['psuType' => 'Invalid value']);
		}
		if (trim($institution) === '' || !in_array($country, self::COUNTRIES, true)) {
			throw new ValidationException(['institution' => 'Choose your bank']);
		}
		[$provider] = $this->provider($company);
		$now = $this->time->getTime();
		$connection = new BankConnection();
		$connection->setCompanyId($companyId);
		$connection->setUserId($userId);
		$connection->setProvider($provider->id());
		$connection->setInstitution(mb_substr(trim($institution), 0, 255));
		$connection->setCountry($country);
		$connection->setPsuType($psuType);
		$connection->setStatus(BankConnection::STATUS_PENDING);
		$connection->setAccountList([]);
		$connection->setCreatedAt($now);
		$connection->setUpdatedAt($now);
		$connection = $this->connections->insert($connection);
		try {
			$url = $this->authorize($company, $connection, $userId);
		} catch (BankSyncException $e) {
			$this->connections->delete($connection);
			throw $e;
		}
		return ['url' => $url, 'connection' => $this->serialize($connection)];
	}

	/**
	 * Renews the consent of a connection (expired, or about to): a new
	 * login at the bank; the account assignment is kept.
	 *
	 * @return array{url: string, connection: array<string, mixed>}
	 */
	public function reconnect(string $userId, int $companyId, int $id): array {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		$this->requireEnabled($company);
		$connection = $this->find($companyId, $id);
		$url = $this->authorize($company, $connection, $userId);
		return ['url' => $url, 'connection' => $this->serialize($connection)];
	}

	private function authorize(Company $company, BankConnection $connection, string $userId): string {
		[$provider, $credentials] = $this->provider($company);
		$maxDays = self::MAX_CONSENT_DAYS;
		try {
			foreach ($this->cachedInstitutions($provider, $credentials, $connection->getCountry()) as $institution) {
				if ($institution['name'] === $connection->getInstitution()) {
					$maxDays = min($maxDays, max(1, (int)$institution['maxConsentDays']));
				}
			}
		} catch (BankSyncException) {
			$maxDays = 90; // unknown bank limits: a value every PSD2 bank accepts
		}
		$now = $this->time->getTime();
		$state = $this->random->generate(48, ISecureRandom::CHAR_ALPHANUMERIC);
		$url = $provider->startAuthorization($credentials, $connection->getInstitution(), $connection->getCountry(), $connection->getPsuType(),
			$this->redirectUrl(), $state, $now + $maxDays * 86400 - 600);
		$connection->setAuthState($state);
		$connection->setAuthStartedAt($now);
		// The user who renews the consent gets the notifications from now on
		$connection->setUserId($userId);
		$connection->setUpdatedAt($now);
		$this->connections->update($connection);
		return $url;
	}

	/**
	 * The bank sent the user back (callback route). Completes the
	 * authorization and, if that worked, syncs right away.
	 *
	 * @return ?int company id, null if the state is unknown
	 */
	public function complete(string $userId, string $state, ?string $code, ?string $error, ?string $errorDescription, ?PsuContext $psu): ?int {
		if ($state === '') {
			return null;
		}
		try {
			$connection = $this->connections->findByAuthState($state);
		} catch (DoesNotExistException) {
			return null;
		}
		$companyId = $connection->getCompanyId();
		if ($connection->getUserId() !== $userId) {
			// Only the user who started it may finish it (the state is a secret of their browser)
			throw new ForbiddenException('This bank authorization was started by another user');
		}
		$this->access->requireOwner($userId, $companyId);
		$now = $this->time->getTime();
		$connection->setAuthState(null);
		$connection->setUpdatedAt($now);
		if (($error !== null && $error !== '') || $code === null || $code === '' || (int)$connection->getAuthStartedAt() < $now - self::AUTH_TIMEOUT) {
			$message = $error !== null && $error !== ''
				? 'The bank did not give access: ' . $error . ($errorDescription ? ' (' . mb_substr($errorDescription, 0, 300) . ')' : '')
				: 'The authorization at the bank was not completed in time. Try again.';
			$this->failAuthorization($connection, $message);
			return $companyId;
		}
		try {
			[$provider, $credentials] = $this->provider($this->companies->find($companyId));
			$session = $provider->completeAuthorization($credentials, $code);
		} catch (BankSyncException $e) {
			$this->failAuthorization($connection, $e->getMessage());
			return $companyId;
		}
		$old = $connection->getSessionId();
		$connection->setSessionId($session->sessionId);
		$connection->setValidUntil($session->validUntil);
		$connection->setStatus(BankConnection::STATUS_ACTIVE);
		$connection->setNotified(null);
		$connection->setLastError(null);
		$connection->setAccountList($this->mergeAccounts($companyId, $connection->accountList(), $session->accounts));
		$this->atomic(function () use ($connection, $userId): void {
			$this->connections->update($connection);
			$this->audit->record($connection->getCompanyId(), $userId, 'bank_connection', (int)$connection->getId(), 'connected', [
				'institution' => $connection->getInstitution(), 'country' => $connection->getCountry(), 'validUntil' => $connection->getValidUntil(),
				'accounts' => array_map(static fn (array $a) => $a['iban'] !== null ? Iban::mask($a['iban']) : $a['name'], $connection->accountList()),
			]);
		}, $this->db);
		$this->dismissNotifications($connection);
		if ($old !== null && $old !== $session->sessionId) {
			try {
				$provider->deleteSession($credentials, $old);
			} catch (BankSyncException) {
				// the old session usually expired already
			}
		}
		$this->sync($connection, $userId, $psu, false);
		return $companyId;
	}

	private function failAuthorization(BankConnection $connection, string $message): void {
		$successAt = $connection->lastSuccessAt();
		if ($connection->getStatus() === BankConnection::STATUS_PENDING) {
			$connection->setStatus(BankConnection::STATUS_FAILED);
		}
		$connection->setLastError(mb_substr($message, 0, 1000));
		$connection->setLastResult(json_encode(['errorKind' => 'authorization', 'at' => $this->time->getTime(), 'successAt' => $successAt], JSON_THROW_ON_ERROR));
		$this->connections->update($connection);
	}

	/**
	 * Accounts of a new session, keeping the assignment of accounts known
	 * from the previous session (same IBAN). New accounts are assigned to
	 * the Faktura bank account with the same IBAN, if there is one.
	 *
	 * @param list<array<string, mixed>> $previous
	 * @param list<\OCA\Faktura\BankSync\RemoteAccount> $remote
	 * @return list<array<string, mixed>>
	 */
	private function mergeAccounts(int $companyId, array $previous, array $remote): array {
		$byIban = [];
		foreach ($previous as $a) {
			if ($a['iban'] !== null) {
				$byIban[$a['iban']] = $a;
			}
		}
		$own = [];
		foreach ($this->accounts->findByCompany($companyId, false) as $account) {
			if ($account->getIban() !== null) {
				$own[Iban::normalize($account->getIban())] = (int)$account->getId();
			}
		}
		$result = [];
		foreach ($remote as $r) {
			$known = $r->iban !== null ? ($byIban[$r->iban] ?? null) : null;
			$result[] = [
				'uid' => $r->uid,
				'iban' => $r->iban,
				'name' => $r->name,
				'currency' => $r->currency,
				'bankAccountId' => $known !== null ? $known['bankAccountId'] : ($r->iban !== null ? ($own[$r->iban] ?? null) : null),
				'syncedUntil' => $known['syncedUntil'] ?? null,
			];
		}
		return $result;
	}

	/**
	 * Which Faktura bank account each remote account goes to.
	 *
	 * @param list<array{uid?: mixed, bankAccountId?: mixed}> $input bankAccountId: id, null (not synced) or "new"
	 * @return array<string, mixed> connection
	 */
	public function assignAccounts(string $userId, int $companyId, int $id, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$connection = $this->find($companyId, $id);
		$wanted = [];
		foreach ($input as $row) {
			if (is_array($row) && is_string($row['uid'] ?? null)) {
				$wanted[$row['uid']] = $row['bankAccountId'] ?? null;
			}
		}
		$now = $this->time->getTime();
		$list = $connection->accountList();
		$used = [];
		foreach ($list as $account) {
			if (!array_key_exists($account['uid'], $wanted) && $account['bankAccountId'] !== null) {
				$used[$account['bankAccountId']] = true;
			}
		}
		foreach ($list as $i => $account) {
			if (!array_key_exists($account['uid'], $wanted)) {
				continue;
			}
			$target = $wanted[$account['uid']];
			if ($target === 'new') {
				$new = new BankAccount();
				$new->setCompanyId($companyId);
				$new->setName(mb_substr($account['name'] !== '' ? $account['name'] : $connection->getInstitution(), 0, 255));
				$new->setIban($account['iban']);
				$new->setArchived(false);
				$new->setCreatedAt($now);
				$new->setUpdatedAt($now);
				$target = (int)$this->accounts->insert($new)->getId();
			} elseif ($target !== null && $target !== '') {
				if (!is_numeric($target)) {
					throw new ValidationException(['accounts.' . $i . '.bankAccountId' => 'Invalid value']);
				}
				$target = (int)$target;
				try {
					$this->accounts->findInCompany($companyId, $target);
				} catch (DoesNotExistException) {
					throw new ValidationException(['accounts.' . $i . '.bankAccountId' => 'Invalid value']);
				}
			} else {
				$target = null;
			}
			if ($target !== null && isset($used[$target])) {
				throw new ValidationException(['accounts.' . $i . '.bankAccountId' => 'Two accounts of the bank cannot go to the same Faktura account']);
			}
			if ($target !== null) {
				$used[$target] = true;
			}
			if ($target !== $account['bankAccountId']) {
				// Another target account: read the history again
				$list[$i]['syncedUntil'] = null;
			}
			$list[$i]['bankAccountId'] = $target;
		}
		$connection->setAccountList($list);
		$connection->setUpdatedAt($now);
		$this->connections->update($connection);
		return $this->serialize($connection);
	}

	/**
	 * "Fetch now": syncs one connection or all active connections of the
	 * company, with the user present (PSU headers are forwarded).
	 *
	 * @return array<string, mixed> view
	 */
	public function syncNow(string $userId, int $companyId, ?int $id, ?PsuContext $psu): array {
		$this->access->requireEditor($userId, $companyId);
		$this->requireEnabled($this->companies->find($companyId));
		$targets = $id !== null ? [$this->find($companyId, $id)] : array_values(array_filter(
			$this->connections->findByCompany($companyId),
			static fn (BankConnection $c) => $c->getStatus() === BankConnection::STATUS_ACTIVE,
		));
		foreach ($targets as $connection) {
			if ($connection->getStatus() !== BankConnection::STATUS_ACTIVE) {
				throw new ValidationException(['connection' => 'Connect the bank again first']);
			}
			$this->sync($connection, $userId, $psu, false);
		}
		return $this->view($userId, $companyId);
	}

	public function delete(string $userId, int $companyId, int $id): void {
		$this->access->requireOwner($userId, $companyId);
		$connection = $this->find($companyId, $id);
		if ($connection->getSessionId() !== null) {
			try {
				[$provider, $credentials] = $this->provider($this->companies->find($companyId));
				$provider->deleteSession($credentials, $connection->getSessionId());
			} catch (BankSyncException $e) {
				$this->logger->info('Bank sync: session could not be closed at the provider', ['exception' => $e]);
			}
		}
		$this->atomic(function () use ($connection, $userId): void {
			$this->connections->delete($connection);
			$this->audit->record($connection->getCompanyId(), $userId, 'bank_connection', (int)$connection->getId(), 'disconnected', ['institution' => $connection->getInstitution()]);
		}, $this->db);
		$this->dismissNotifications($connection);
	}

	/** Forgets the connections of a deleted user. */
	public function removeUser(string $userId): void {
		foreach ($this->connections->findByUser($userId) as $connection) {
			$this->connections->delete($connection);
		}
	}

	/**
	 * Background job: expiry reminders, given-up authorizations, and the
	 * daily sync of every active connection of companies with the bank sync
	 * turned on. One summary notification per company and user.
	 */
	public function runDue(): void {
		$now = $this->time->getTime();
		/** @var array<int, array<string, array{booked: int, review: int}>> $summary */
		$summary = [];
		$enabled = [];
		foreach ($this->connections->findForJob() as $connection) {
			try {
				$companyId = $connection->getCompanyId();
				if ($connection->getAuthState() !== null && (int)$connection->getAuthStartedAt() < $now - self::AUTH_TIMEOUT) {
					$connection->setAuthState(null);
					if ($connection->getStatus() === BankConnection::STATUS_PENDING) {
						$this->failAuthorization($connection, 'The authorization at the bank was not completed. Try again.');
						continue;
					}
					$this->connections->update($connection);
				}
				if ($connection->getStatus() !== BankConnection::STATUS_ACTIVE) {
					continue;
				}
				if ($this->checkExpiry($connection)) {
					continue;
				}
				$enabled[$companyId] ??= BankSyncSettings::fromJson($this->companies->find($companyId)->getBankSyncSettings())['enabled'];
				if (!$enabled[$companyId] || ($connection->getLastSyncAt() !== null && $connection->getLastSyncAt() > $now - self::SYNC_EVERY)) {
					continue;
				}
				$result = $this->sync($connection, $connection->getUserId(), null, true);
				if ($result !== null) {
					$entry = $summary[$companyId][$connection->getUserId()] ?? ['booked' => 0, 'review' => 0];
					$entry['booked'] += $result['booked'];
					$entry['review'] += $result['review'];
					$summary[$companyId][$connection->getUserId()] = $entry;
				}
			} catch (\Throwable $e) {
				$this->logger->error('Bank sync: background run failed', ['exception' => $e, 'connection' => $connection->getId()]);
			}
		}
		foreach ($summary as $companyId => $users) {
			foreach ($users as $user => $counts) {
				if ($counts['booked'] + $counts['review'] > 0) {
					$this->notify($user, 'bank_sync_summary', 'bank_sync_run', $companyId . '-' . gmdate('Y-m-d', $now), $counts + ['company' => $this->companyName($companyId)]);
				}
			}
		}
	}

	/**
	 * Marks an expired consent and reminds before it expires.
	 *
	 * @return bool true if the connection expired
	 */
	private function checkExpiry(BankConnection $connection): bool {
		$validUntil = $connection->getValidUntil();
		if ($validUntil === null) {
			return false;
		}
		$now = $this->time->getTime();
		if ($validUntil <= $now) {
			$this->expire($connection, null);
			return true;
		}
		if ($validUntil - self::REMIND_DAYS * 86400 <= $now && $connection->getNotified() === null) {
			$connection->setNotified('soon');
			$this->connections->update($connection);
			$this->notify($connection->getUserId(), 'bank_sync_expiring', 'bank_connection', (string)$connection->getId(), [
				'bank' => $connection->getInstitution(), 'days' => max(1, intdiv($validUntil - $now + 86399, 86400)),
				'date' => gmdate('Y-m-d', $validUntil), 'company' => $this->companyName($connection->getCompanyId()),
			]);
		}
		return false;
	}

	private function expire(BankConnection $connection, ?string $message): void {
		$successAt = $connection->lastSuccessAt();
		$connection->setStatus(BankConnection::STATUS_EXPIRED);
		$connection->setLastError($message !== null ? mb_substr($message, 0, 1000) : null);
		$connection->setLastResult(json_encode(['errorKind' => 'expired', 'at' => $this->time->getTime(), 'successAt' => $successAt], JSON_THROW_ON_ERROR));
		$connection->setRunningSince(null);
		$notify = $connection->getNotified() !== 'expired';
		$connection->setNotified('expired');
		$connection->setUpdatedAt($this->time->getTime());
		$this->connections->update($connection);
		if ($notify) {
			$this->notify($connection->getUserId(), 'bank_sync_expired', 'bank_connection', (string)$connection->getId(), [
				'bank' => $connection->getInstitution(), 'company' => $this->companyName($connection->getCompanyId()),
			]);
		}
	}

	/**
	 * Fetches and imports the transactions of all assigned accounts of a
	 * connection.
	 *
	 * @param string $userId user the import is made for (createdBy)
	 * @param bool $background run by the background job (no user present)
	 * @return ?array{booked: int, review: int} null if it did not run
	 */
	private function sync(BankConnection $connection, string $userId, ?PsuContext $psu, bool $background): ?array {
		$now = $this->time->getTime();
		$id = (int)$connection->getId();
		if (!$this->connections->claim($id, $now, $now - self::STALE_AFTER)) {
			if ($background) {
				return null;
			}
			throw new ValidationException(['connection' => 'A sync of this bank is running right now']);
		}
		$companyId = $connection->getCompanyId();
		$connection = $this->connections->findInCompany($companyId, $id);
		$result = ['fetched' => 0, 'imported' => 0, 'booked' => 0, 'review' => 0, 'open' => 0, 'duplicates' => 0, 'pending' => 0, 'accounts' => 0];
		$error = null;
		$kind = null;
		try {
			$this->access->requireEditor($userId, $companyId);
			$company = $this->companies->find($companyId);
			$settings = BankSyncSettings::fromJson($company->getBankSyncSettings());
			[$provider, $credentials] = $this->provider($company);
			if ($connection->getSessionId() === null) {
				throw new BankSyncException('The bank is not connected yet.', 'expired');
			}
			$today = gmdate('Y-m-d', $now);
			$list = $connection->accountList();
			foreach ($list as $i => $remote) {
				if ($remote['bankAccountId'] === null) {
					continue;
				}
				try {
					$account = $this->accounts->findInCompany($companyId, $remote['bankAccountId']);
				} catch (DoesNotExistException) {
					$list[$i]['bankAccountId'] = null;
					continue;
				}
				if ($account->getArchived()) {
					continue;
				}
				$from = $remote['syncedUntil'] !== null
					? gmdate('Y-m-d', (int)strtotime($remote['syncedUntil'] . ' -' . self::OVERLAP_DAYS . ' days'))
					: gmdate('Y-m-d', $now - $settings['initialDays'] * 86400);
				$page = $provider->transactions($credentials, (string)$connection->getSessionId(), $remote['uid'], $remote['iban'], $from, $psu);
				$result['accounts']++;
				$result['fetched'] += count($page->transactions);
				$result['pending'] += $page->skipped;
				if ($remote['iban'] !== null && $account->getIban() === null) {
					$account->setIban($remote['iban']);
					$account->setUpdatedAt($now);
					$this->accounts->update($account);
				}
				if ($page->transactions !== []) {
					// The account is given; the bank's IBAN must not create another one
					$statement = new BankStatement(array_map(static fn (BankTransaction $t) => $t->withAccountIban(null), $page->transactions));
					$label = sprintf('%s · %s · %s', $provider->name(), $connection->getInstitution(), $account->getName());
					$imported = $this->import->importSynced($userId, $companyId, $label, $statement, $account, $settings['autoMatch']);
					$result['imported'] += $imported['import']->getEntryCount();
					$result['booked'] += $imported['import']->getBookedCount();
					$result['duplicates'] += $imported['import']->getDuplicateCount();
					$result['open'] += $imported['open'];
					$result['review'] += $imported['openIncoming'];
				}
				$list[$i]['syncedUntil'] = $today;
				// Saved per account: a failure later does not fetch this one again from the start
				$connection->setAccountList($list);
			}
		} catch (BankSyncException $e) {
			[$error, $kind] = [$e->getMessage(), $e->kind];
		} catch (ForbiddenException $e) {
			[$error, $kind] = [$e->getMessage(), 'access'];
		} catch (\Throwable $e) {
			$this->logger->error('Bank sync failed', ['exception' => $e, 'connection' => $id]);
			[$error, $kind] = [$e->getMessage(), 'internal'];
		}
		$fresh = $this->connections->findInCompany($companyId, $id);
		$fresh->setAccounts($connection->getAccounts());
		$fresh->setRunningSince(null);
		if ($kind === 'expired') {
			$this->expire($fresh, $error);
			return null;
		}
		$wasFailing = $fresh->getLastError() !== null;
		// The automatic dunning relies on this, not on the last attempt
		$successAt = $error === null ? $now : $fresh->lastSuccessAt();
		$fresh->setLastSyncAt($this->time->getTime());
		$fresh->setLastError($error !== null ? mb_substr($error, 0, 1000) : null);
		$fresh->setLastResult(json_encode($result + ['errorKind' => $kind, 'at' => $now, 'background' => $background, 'successAt' => $successAt], JSON_THROW_ON_ERROR));
		$fresh->setUpdatedAt($this->time->getTime());
		$this->connections->update($fresh);
		if ($error !== null && !$wasFailing && $background) {
			$this->notify($fresh->getUserId(), 'bank_sync_failed', 'bank_connection', (string)$id, [
				'bank' => $fresh->getInstitution(), 'kind' => (string)$kind, 'company' => $this->companyName($companyId),
			]);
		}
		return ['booked' => $result['booked'], 'review' => $result['review']];
	}

	/**
	 * @return array{0: BankSyncProvider, 1: ProviderCredentials}
	 * @throws BankSyncException
	 */
	private function provider(Company $company): array {
		$settings = BankSyncSettings::fromJson($company->getBankSyncSettings());
		$provider = $this->providers->get($settings['provider']);
		$secret = $company->getBankSyncSecret();
		if ($settings['applicationId'] === '' || $secret === null || $secret === '') {
			throw new BankSyncException('Enter the application ID and upload the private key first.', 'credentials');
		}
		try {
			$key = $this->crypto->decrypt($secret);
		} catch (\Exception) {
			throw new BankSyncException('The stored private key cannot be decrypted (was the instance secret changed?). Upload it again.', 'credentials');
		}
		return [$provider, new ProviderCredentials($settings['applicationId'], $key)];
	}

	/** @return list<array<string, mixed>> */
	private function cachedInstitutions(BankSyncProvider $provider, ProviderCredentials $credentials, string $country): array {
		$cache = $this->cacheFactory->createDistributed('faktura-banksync');
		$key = 'institutions-' . $provider->id() . '-' . hash('sha256', $credentials->applicationId) . '-' . $country;
		$cached = $cache->get($key);
		if (is_string($cached)) {
			$data = json_decode($cached, true);
			if (is_array($data)) {
				return $data;
			}
		}
		$list = $provider->institutions($credentials, $country);
		$cache->set($key, json_encode($list, JSON_THROW_ON_ERROR), 6 * 3600);
		return $list;
	}

	private function requireEnabled(Company $company): void {
		if (!BankSyncSettings::fromJson($company->getBankSyncSettings())['enabled']) {
			throw new ValidationException(['enabled' => 'Turn on the bank sync in the company settings first']);
		}
	}

	private function find(int $companyId, int $id): BankConnection {
		try {
			return $this->connections->findInCompany($companyId, $id);
		} catch (DoesNotExistException) {
			throw new ForbiddenException('No such bank connection');
		}
	}

	private function companyName(int $companyId): string {
		try {
			return $this->companies->find($companyId)->getName();
		} catch (DoesNotExistException) {
			return '';
		}
	}

	/** @param array<string, mixed> $params */
	private function notify(string $userId, string $subject, string $objectType, string $objectId, array $params): void {
		try {
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)
				->setUser($userId)
				->setDateTime(new \DateTime('@' . $this->time->getTime()))
				->setObject($objectType, $objectId)
				->setSubject($subject, $params);
			$this->notifications->notify($n);
		} catch (\Throwable $e) {
			$this->logger->warning('Bank sync: notification failed', ['exception' => $e]);
		}
	}

	/** Removes reminders of a connection that was renewed or deleted. */
	private function dismissNotifications(BankConnection $connection): void {
		try {
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)->setObject('bank_connection', (string)$connection->getId());
			$this->notifications->markProcessed($n);
		} catch (\Throwable $e) {
			$this->logger->warning('Bank sync: notification could not be removed', ['exception' => $e]);
		}
	}

	/** @return array<string, mixed> */
	private function serialize(BankConnection $c): array {
		$result = json_decode($c->getLastResult() ?? '', true);
		$now = $this->time->getTime();
		return [
			'id' => $c->getId(),
			'provider' => $c->getProvider(),
			'institution' => $c->getInstitution(),
			'country' => $c->getCountry(),
			'psuType' => $c->getPsuType(),
			'status' => $c->getStatus(),
			'authorizing' => $c->getAuthState() !== null && (int)$c->getAuthStartedAt() >= $now - self::AUTH_TIMEOUT,
			'validUntil' => $c->getValidUntil(),
			'expiresSoon' => $c->getValidUntil() !== null && $c->getValidUntil() - self::REMIND_DAYS * 86400 <= $now,
			'accounts' => array_map(static fn (array $a) => [
				'uid' => $a['uid'], 'iban' => $a['iban'], 'name' => $a['name'], 'currency' => $a['currency'],
				'bankAccountId' => $a['bankAccountId'], 'syncedUntil' => $a['syncedUntil'],
			], $c->accountList()),
			'userId' => $c->getUserId(),
			'running' => $c->getRunningSince() !== null && $c->getRunningSince() > $now - self::STALE_AFTER,
			'lastSyncAt' => $c->getLastSyncAt(),
			'lastError' => $c->getLastError(),
			'lastResult' => is_array($result) ? $result : null,
		];
	}
}
