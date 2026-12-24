<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Row of faktura_bank_connections: consent of a bank for the automatic
 * bank sync (docs/bank-sync.md), with the accounts it covers.
 *
 * @method int getCompanyId()
 * @method void setCompanyId(int $companyId)
 * @method string getUserId() who connected the bank; gets the notifications
 * @method void setUserId(string $userId)
 * @method string getProvider()
 * @method void setProvider(string $provider)
 * @method string getInstitution() name of the bank at the provider
 * @method void setInstitution(string $institution)
 * @method string getCountry()
 * @method void setCountry(string $country)
 * @method string getPsuType() business | personal
 * @method void setPsuType(string $psuType)
 * @method string getStatus() pending | active | expired | failed
 * @method void setStatus(string $status)
 * @method ?string getAuthState() random state of a running authorization
 * @method void setAuthState(?string $authState)
 * @method ?int getAuthStartedAt()
 * @method void setAuthStartedAt(?int $authStartedAt)
 * @method ?string getSessionId()
 * @method void setSessionId(?string $sessionId)
 * @method ?int getValidUntil()
 * @method void setValidUntil(?int $validUntil)
 * @method ?string getAccounts() JSON list of {uid, iban, name, currency, bankAccountId, syncedUntil}
 * @method void setAccounts(?string $accounts)
 * @method ?string getNotified() expiry notification already sent: soon | expired
 * @method void setNotified(?string $notified)
 * @method ?int getRunningSince()
 * @method void setRunningSince(?int $runningSince)
 * @method ?int getLastSyncAt()
 * @method void setLastSyncAt(?int $lastSyncAt)
 * @method ?string getLastError()
 * @method void setLastError(?string $lastError)
 * @method ?string getLastResult() JSON
 * @method void setLastResult(?string $lastResult)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int getUpdatedAt()
 * @method void setUpdatedAt(int $updatedAt)
 */
class BankConnection extends Entity {
	public const STATUS_PENDING = 'pending';
	public const STATUS_ACTIVE = 'active';
	public const STATUS_EXPIRED = 'expired';
	public const STATUS_FAILED = 'failed';

	protected int $companyId = 0;
	protected string $userId = '';
	protected string $provider = '';
	protected string $institution = '';
	protected string $country = '';
	protected string $psuType = 'business';
	protected string $status = self::STATUS_PENDING;
	protected ?string $authState = null;
	protected ?int $authStartedAt = null;
	protected ?string $sessionId = null;
	protected ?int $validUntil = null;
	protected ?string $accounts = null;
	protected ?string $notified = null;
	protected ?int $runningSince = null;
	protected ?int $lastSyncAt = null;
	protected ?string $lastError = null;
	protected ?string $lastResult = null;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;

	public function __construct() {
		foreach (['companyId', 'authStartedAt', 'validUntil', 'runningSince', 'lastSyncAt', 'createdAt', 'updatedAt'] as $field) {
			$this->addType($field, 'integer');
		}
		foreach (['userId', 'provider', 'institution', 'country', 'psuType', 'status', 'authState', 'sessionId', 'accounts', 'notified', 'lastError', 'lastResult'] as $field) {
			$this->addType($field, 'string');
		}
	}

	/**
	 * When transactions were last fetched without an error; lastSyncAt is the
	 * last attempt. Kept in lastResult ("successAt"), null if unknown.
	 */
	public function lastSuccessAt(): ?int {
		$result = json_decode($this->lastResult ?? '', true);
		if (is_array($result) && array_key_exists('successAt', $result)) {
			return is_int($result['successAt']) ? $result['successAt'] : null;
		}
		return $this->lastError === null ? $this->lastSyncAt : null;
	}

	/** @return list<array{uid: string, iban: ?string, name: string, currency: ?string, bankAccountId: ?int, syncedUntil: ?string}> */
	public function accountList(): array {
		$data = json_decode($this->accounts ?? '[]', true);
		$result = [];
		foreach (is_array($data) ? $data : [] as $a) {
			if (!is_array($a) || !is_string($a['uid'] ?? null)) {
				continue;
			}
			$result[] = [
				'uid' => $a['uid'],
				'iban' => isset($a['iban']) ? (string)$a['iban'] : null,
				'name' => (string)($a['name'] ?? ''),
				'currency' => isset($a['currency']) ? (string)$a['currency'] : null,
				'bankAccountId' => isset($a['bankAccountId']) ? (int)$a['bankAccountId'] : null,
				'syncedUntil' => isset($a['syncedUntil']) ? (string)$a['syncedUntil'] : null,
			];
		}
		return $result;
	}

	/** @param list<array<string, mixed>> $accounts */
	public function setAccountList(array $accounts): void {
		$this->setAccounts(json_encode(array_values($accounts), JSON_THROW_ON_ERROR));
	}
}
