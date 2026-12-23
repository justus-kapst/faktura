<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\BankSync\EnableBanking;

use OCA\Faktura\BankSync\BankSyncException;
use OCA\Faktura\BankSync\BankSyncProvider;
use OCA\Faktura\BankSync\ProviderCredentials;
use OCA\Faktura\BankSync\ProviderSession;
use OCA\Faktura\BankSync\PsuContext;
use OCA\Faktura\BankSync\RemoteAccount;
use OCA\Faktura\BankSync\TransactionPage;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\IConfig;

/**
 * Enable Banking (https://enablebanking.com/docs/api/reference/), an
 * account information service provider licensed under PSD2. Each company
 * registers its own application in the Enable Banking control panel; in
 * "restricted mode" (free, without a contract) it can only read accounts
 * the owner linked to the application there.
 *
 * Nextcloud concept: IClientService is Nextcloud's HTTP client (Guzzle),
 * which respects the proxy settings of the instance.
 */
class EnableBankingProvider implements BankSyncProvider {
	public const BASE_URL = 'https://api.enablebanking.com';
	/** Upper bound of pages per account and run (continuation_key) */
	public const MAX_PAGES = 50;

	/** Error codes meaning "the session cannot be used any more" */
	private const EXPIRED = ['EXPIRED_SESSION', 'REVOKED_SESSION', 'CLOSED_SESSION', 'SESSION_DOES_NOT_EXIST', 'WRONG_SESSION_STATUS', 'EXPIRED_AUTHORIZATION_CODE'];
	private const RATE_LIMIT = ['ASPSP_RATE_LIMIT_EXCEEDED', 'RATE_LIMIT_EXCEEDED'];
	private const CREDENTIALS = ['UNAUTHORIZED_ACCESS', 'AUTHORIZATION_NOT_PROVIDED', 'ACCESS_DENIED'];

	public function __construct(
		private IClientService $clients,
		private ITimeFactory $time,
		private IConfig $config,
	) {
	}

	public function id(): string {
		return 'enablebanking';
	}

	public function name(): string {
		return 'Enable Banking';
	}

	public function application(ProviderCredentials $credentials): array {
		$data = $this->request($credentials, 'GET', '/application');
		return [
			'name' => (string)($data['name'] ?? ''),
			'environment' => isset($data['environment']) ? (string)$data['environment'] : null,
			'active' => isset($data['active']) ? (bool)$data['active'] : null,
			'redirectUrls' => array_values(array_map('strval', is_array($data['redirect_urls'] ?? null) ? $data['redirect_urls'] : [])),
		];
	}

	public function institutions(ProviderCredentials $credentials, string $country): array {
		$data = $this->request($credentials, 'GET', '/aspsps', ['country' => strtoupper($country), 'service' => 'AIS']);
		$result = [];
		foreach (is_array($data['aspsps'] ?? null) ? $data['aspsps'] : [] as $aspsp) {
			if (!is_array($aspsp) || !isset($aspsp['name'], $aspsp['country'])) {
				continue;
			}
			$seconds = (int)($aspsp['maximum_consent_validity'] ?? 0);
			$result[] = [
				'name' => (string)$aspsp['name'],
				'country' => (string)$aspsp['country'],
				'logo' => isset($aspsp['logo']) ? (string)$aspsp['logo'] : null,
				'psuTypes' => array_values(array_intersect(['business', 'personal'], is_array($aspsp['psu_types'] ?? null) ? $aspsp['psu_types'] : ['business', 'personal'])),
				'maxConsentDays' => $seconds > 0 ? intdiv($seconds, 86400) : 90,
				'beta' => (bool)($aspsp['beta'] ?? false),
				'bic' => isset($aspsp['bic']) ? (string)$aspsp['bic'] : null,
			];
		}
		usort($result, static fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));
		return $result;
	}

	public function startAuthorization(ProviderCredentials $credentials, string $institution, string $country, string $psuType, string $redirectUrl, string $state, int $validUntil, string $language = 'de'): string {
		$data = $this->request($credentials, 'POST', '/auth', [], [
			'access' => ['valid_until' => gmdate('Y-m-d\TH:i:s.000000+00:00', $validUntil)],
			'aspsp' => ['name' => $institution, 'country' => strtoupper($country)],
			'state' => $state,
			'redirect_url' => $redirectUrl,
			'psu_type' => $psuType,
			'language' => $language,
		]);
		$url = $data['url'] ?? null;
		if (!is_string($url) || !str_starts_with($url, 'https://')) {
			throw new BankSyncException('Enable Banking did not return an authorization URL.', 'internal');
		}
		return $url;
	}

	public function completeAuthorization(ProviderCredentials $credentials, string $code): ProviderSession {
		$data = $this->request($credentials, 'POST', '/sessions', [], ['code' => $code]);
		$sessionId = $data['session_id'] ?? null;
		if (!is_string($sessionId) || $sessionId === '') {
			throw new BankSyncException('Enable Banking did not return a session.', 'internal');
		}
		$accounts = [];
		foreach (is_array($data['accounts'] ?? null) ? $data['accounts'] : [] as $account) {
			if (!is_array($account) || !is_string($account['uid'] ?? null)) {
				continue;
			}
			$iban = is_array($account['account_id'] ?? null) ? ($account['account_id']['iban'] ?? null) : null;
			$accounts[] = new RemoteAccount(
				$account['uid'],
				is_string($iban) && $iban !== '' ? strtoupper(str_replace(' ', '', $iban)) : null,
				trim((string)($account['name'] ?? $account['product'] ?? '')),
				isset($account['currency']) ? (string)$account['currency'] : null,
			);
		}
		$validUntil = is_array($data['access'] ?? null) ? ($data['access']['valid_until'] ?? null) : null;
		$ts = is_string($validUntil) ? strtotime($validUntil) : false;
		return new ProviderSession($sessionId, $ts !== false ? $ts : null, $accounts);
	}

	public function transactions(ProviderCredentials $credentials, string $sessionId, string $accountUid, ?string $accountIban, string $dateFrom, ?PsuContext $psu = null): TransactionPage {
		$transactions = [];
		$skipped = 0;
		$query = ['date_from' => $dateFrom];
		for ($page = 0; $page < self::MAX_PAGES; $page++) {
			$data = $this->request($credentials, 'GET', '/accounts/' . rawurlencode($accountUid) . '/transactions', $query, null, $psu);
			foreach (is_array($data['transactions'] ?? null) ? $data['transactions'] : [] as $tx) {
				try {
					$mapped = is_array($tx) ? TransactionMapper::map($tx, $accountIban) : null;
				} catch (\InvalidArgumentException) {
					$mapped = null;
				}
				if ($mapped === null) {
					$skipped++;
					continue;
				}
				$transactions[] = $mapped;
			}
			$next = $data['continuation_key'] ?? null;
			if (!is_string($next) || $next === '') {
				return new TransactionPage($transactions, $skipped);
			}
			$query = ['date_from' => $dateFrom, 'continuation_key' => $next];
		}
		// Taking only a part would lose the rest: the next sync starts at today
		throw new BankSyncException('The bank has more transactions than can be fetched at once. Reduce "First fetch: days back" in the bank sync settings.');
	}

	public function deleteSession(ProviderCredentials $credentials, string $sessionId): void {
		$this->request($credentials, 'DELETE', '/sessions/' . rawurlencode($sessionId));
	}

	/**
	 * @param array<string, string> $query
	 * @param ?array<string, mixed> $json
	 * @return array<string, mixed>
	 * @throws BankSyncException
	 */
	private function request(ProviderCredentials $credentials, string $method, string $path, array $query = [], ?array $json = null, ?PsuContext $psu = null): array {
		if (!$this->config->getSystemValueBool('has_internet_connection', true)) {
			throw new BankSyncException('This Nextcloud has no internet connection (has_internet_connection = false).', 'connect');
		}
		$headers = [
			'Authorization' => 'Bearer ' . Jwt::create($credentials->applicationId, $credentials->privateKey, $this->time->getTime()),
			'Accept' => 'application/json',
		];
		if ($psu !== null) {
			$headers['Psu-Ip-Address'] = $psu->ipAddress;
			$headers['Psu-User-Agent'] = mb_substr($psu->userAgent, 0, 500);
		}
		$options = ['headers' => $headers, 'timeout' => 60, 'http_errors' => false];
		if ($query !== []) {
			$options['query'] = $query;
		}
		if ($json !== null) {
			$options['json'] = $json;
		}
		$url = self::BASE_URL . $path;
		try {
			$client = $this->clients->newClient();
			$response = match ($method) {
				'GET' => $client->get($url, $options),
				'POST' => $client->post($url, $options),
				'DELETE' => $client->delete($url, $options),
				default => throw new \LogicException('Unsupported method ' . $method),
			};
		} catch (\LogicException $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new BankSyncException('Enable Banking could not be reached: ' . $e->getMessage(), 'connect', null, $e);
		}
		$status = $response->getStatusCode();
		$body = (string)$response->getBody();
		$data = json_decode($body, true);
		if ($status >= 200 && $status < 300) {
			return is_array($data) ? $data : [];
		}
		throw self::error($status, is_array($data) ? $data : []);
	}

	/** @param array<string, mixed> $data ErrorResponse {message, code, error, detail} */
	public static function error(int $status, array $data): BankSyncException {
		$code = is_string($data['error'] ?? null) ? $data['error'] : null;
		$message = is_string($data['message'] ?? null) && $data['message'] !== '' ? $data['message'] : 'HTTP ' . $status;
		$detail = $data['detail'] ?? null;
		if (is_string($detail) && $detail !== '') {
			$message .= ' (' . mb_substr($detail, 0, 300) . ')';
		}
		$kind = match (true) {
			in_array($code, self::EXPIRED, true) => 'expired',
			in_array($code, self::RATE_LIMIT, true) || $status === 429 => 'rate_limit',
			$code === 'REDIRECT_URI_NOT_ALLOWED' => 'redirect',
			in_array($code, self::CREDENTIALS, true) => 'credentials',
			$status === 401 && $code === null => 'credentials',
			$status === 401 || $status === 403 => 'expired',
			$code !== null && str_starts_with($code, 'ASPSP_') => 'bank',
			$status >= 500 || $status === 408 => 'bank',
			default => 'internal',
		};
		return new BankSyncException('Enable Banking: ' . ($code !== null ? $code . ': ' : '') . $message, $kind, $code);
	}
}
