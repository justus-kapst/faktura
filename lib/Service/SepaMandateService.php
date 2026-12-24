<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\SepaMandate;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\Db\SepaRunItemMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Payment\Sepa\DirectDebitMandate;
use OCA\Faktura\Payment\Sepa\MandateLifecycle;
use OCA\Faktura\Payment\Sepa\SepaText;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * SEPA direct debit mandates of customers.
 *
 * A mandate that was already used for a collection keeps its reference,
 * IBAN and signature date: the creditor may not silently change them (an
 * amendment would have to be flagged in the next file). For a new account
 * the user revokes the old mandate and records a new one.
 */
class SepaMandateService {
	use TTransactional;

	public function __construct(
		private SepaMandateMapper $mandates,
		private SepaRunItemMapper $runItems,
		private CustomerMapper $customers,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function list(string $userId, int $companyId, ?int $customerId = null): array {
		$this->access->requireMember($userId, $companyId);
		$names = [];
		$today = $this->today();
		return array_map(function (SepaMandate $m) use ($companyId, &$names, $today): array {
			$cid = $m->getCustomerId();
			if (!array_key_exists($cid, $names)) {
				try {
					$names[$cid] = $this->customers->findInCompany($companyId, $cid)->getName();
				} catch (\Throwable) {
					$names[$cid] = null;
				}
			}
			return $this->toJson($m, $today) + ['customerName' => $names[$cid]];
		}, $this->mandates->findByCompany($companyId, $customerId));
	}

	/** @param array<string, mixed> $input */
	public function create(string $userId, int $companyId, array $input): SepaMandate {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $input): SepaMandate {
			$m = new SepaMandate();
			$m->setCompanyId($companyId);
			$this->apply($m, $input, true);
			$now = $this->time->getTime();
			$m->setStatus(SepaMandate::STATUS_ACTIVE);
			$m->setSequenceState(SepaMandate::SEQUENCE_FIRST);
			$m->setCreatedAt($now);
			$m->setUpdatedAt($now);
			$m = $this->mandates->insert($m);
			$this->audit->record($companyId, $userId, 'sepa_mandate', $m->getId(), 'create', [
				'reference' => $m->getMandateReference(), 'customer_id' => $m->getCustomerId(),
			]);
			$this->rememberAccount($userId, $m, $input);
			return $m;
		}, $this->db);
	}

	/** @param array<string, mixed> $input */
	public function update(string $userId, int $companyId, int $id, array $input): SepaMandate {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $id, $input): SepaMandate {
			/** @var SepaMandate $m */
			$m = $this->mandates->findInCompany($companyId, $id);
			if ($m->getStatus() === SepaMandate::STATUS_REVOKED) {
				throw new FinalizationException('mandate_revoked', 'A revoked mandate cannot be changed.');
			}
			$before = $m->jsonSerialize();
			$this->apply($m, $input, !$this->isUsed($m));
			$m->setUpdatedAt($this->time->getTime());
			$m = $this->mandates->update($m);
			$this->audit->record($companyId, $userId, 'sepa_mandate', $id, 'update', AuditDiff::changes($before, $m->jsonSerialize()));
			$this->rememberAccount($userId, $m, $input);
			return $m;
		}, $this->db);
	}

	public function revoke(string $userId, int $companyId, int $id): SepaMandate {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $id): SepaMandate {
			/** @var SepaMandate $m */
			$m = $this->mandates->findInCompany($companyId, $id);
			if ($m->getStatus() !== SepaMandate::STATUS_REVOKED) {
				$m->setStatus(SepaMandate::STATUS_REVOKED);
				$m->setRevokedAt($this->time->getTime());
				$m->setUpdatedAt($this->time->getTime());
				$m = $this->mandates->update($m);
				$this->audit->record($companyId, $userId, 'sepa_mandate', $id, 'revoke', ['reference' => $m->getMandateReference()]);
			}
			return $m;
		}, $this->db);
	}

	/** Only mandates that were never used in a direct debit file can be deleted. */
	public function delete(string $userId, int $companyId, int $id): void {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($userId, $companyId, $id): void {
			/** @var SepaMandate $m */
			$m = $this->mandates->findInCompany($companyId, $id);
			if ($this->isUsed($m)) {
				throw new FinalizationException('mandate_used', 'This mandate was used for a direct debit and can only be revoked.');
			}
			$this->mandates->delete($m);
			$this->audit->record($companyId, $userId, 'sepa_mandate', $id, 'delete', ['reference' => $m->getMandateReference()]);
		}, $this->db);
	}

	/** @return array<string, mixed> */
	public function toJson(SepaMandate $m, ?string $today = null): array {
		$today ??= $this->today();
		$signedOn = substr($m->getSignedOn(), 0, 10);
		$lastUsedOn = $m->getLastUsedOn() === null ? null : substr($m->getLastUsedOn(), 0, 10);
		$reason = MandateLifecycle::unusableReason(DirectDebitMandate::fromEntity($m), $today);
		return array_merge($m->jsonSerialize(), [
			'signedOn' => $signedOn,
			'lastUsedOn' => $lastUsedOn,
			'expiresOn' => MandateLifecycle::expiresOn($signedOn, $lastUsedOn),
			'usable' => $reason === null,
			'unusableReason' => self::reasonCode($m, $reason),
			'used' => $this->isUsed($m),
		]);
	}

	/**
	 * Stable code for MandateLifecycle::unusableReason() (whose text is English).
	 */
	public static function reasonCode(SepaMandate $m, ?string $reason): ?string {
		if ($reason === null) {
			return null;
		}
		return match (true) {
			$m->getStatus() === SepaMandate::STATUS_REVOKED => 'revoked',
			str_starts_with($reason, 'expired') => 'expired',
			$m->getSequenceState() === SepaMandate::SEQUENCE_FINAL => 'final',
			str_starts_with($reason, 'signed after') => 'not_yet_signed',
			default => 'other',
		};
	}

	private function isUsed(SepaMandate $m): bool {
		return $m->getLastUsedOn() !== null || $this->runItems->countByMandate($m->getCompanyId(), $m->getId()) > 0;
	}

	public function today(): string {
		// AT and DE share the CET/CEST calendar day
		return $this->time->getDateTime('now', new \DateTimeZone('Europe/Vienna'))->format('Y-m-d');
	}

	/**
	 * @param array<string, mixed> $input
	 * @param bool $full also reference, customer, IBAN, signature date, scheme and type
	 */
	private function apply(SepaMandate $m, array $input, bool $full): void {
		$v = new Validator($input);
		$companyId = $m->getCompanyId();
		$customer = null;
		if ($full) {
			$customerId = $v->int('customerId', 1);
			if ($customerId === null) {
				$v->addError('customerId', 'Required');
			} else {
				try {
					/** @var Customer $customer */
					$customer = $this->customers->findInCompany($companyId, $customerId);
					$m->setCustomerId($customerId);
				} catch (\OCP\AppFramework\Db\DoesNotExistException) {
					$v->addError('customerId', 'Unknown customer');
				}
			}
		}

		$name = $v->string('debtorName', false, 140);
		if ($name === null && $customer !== null) {
			$name = $customer->getName();
		}
		if ($name === null || trim($name) === '') {
			$v->addError('debtorName', 'Required');
		} else {
			try {
				SepaText::name($name);
			} catch (\InvalidArgumentException) {
				$v->addError('debtorName', 'Contains no usable characters');
			}
		}
		$m->setDebtorName(trim((string)$name));
		$oldIban = $m->getDebtorIban();
		$oldBic = $m->getDebtorBic();
		$m->setDebtorBic($v->bic('debtorBic'));

		// Used mandate, new account of the debtor: a mandate amendment that the
		// next collection reports to the banks (EPC SDD rulebook)
		if (!$full && $v->has('debtorIban')) {
			$iban = $v->iban('debtorIban');
			if ($iban === null && !isset($v->errors()['debtorIban'])) {
				$v->addError('debtorIban', 'Required');
			} elseif ($iban !== null && $iban !== $oldIban) {
				if ($m->getAmendedFromIban() === null) {
					$m->setAmendedFromIban($oldIban);
					$m->setAmendedFromBic($oldBic);
				} elseif ($m->getAmendedFromIban() === $iban) {
					// back to the account the banks know: nothing to report
					$m->setAmendedFromIban(null);
					$m->setAmendedFromBic(null);
				}
				$m->setDebtorIban($iban);
			}
		}

		// Used mandate, new reference: reported as OrgnlMndtId with the next collection
		if (!$full && $v->has('mandateReference')) {
			$reference = $v->string('mandateReference', true, 35);
			if ($reference !== null && $reference !== $m->getMandateReference()) {
				if (!SepaText::isValidIdentifier($reference)) {
					$v->addError('mandateReference', 'Only letters, digits and / - ? : ( ) . , \' + without spaces, at most 35 characters');
				} elseif ($this->mandates->referenceExists($companyId, $reference, $m->getId())) {
					$v->addError('mandateReference', 'This mandate reference is already used');
				} else {
					if ($m->getAmendedFromReference() === null) {
						$m->setAmendedFromReference($m->getMandateReference());
					} elseif ($m->getAmendedFromReference() === $reference) {
						$m->setAmendedFromReference(null);
					}
					$m->setMandateReference($reference);
				}
			}
		}

		if ($full) {
			$iban = $v->iban('debtorIban');
			if ($iban === null && !isset($v->errors()['debtorIban'])) {
				$v->addError('debtorIban', 'Required');
			}
			$m->setDebtorIban((string)$iban);

			$signedOn = $v->date('signedOn', true);
			if ($signedOn !== null && $signedOn > $this->today()) {
				$v->addError('signedOn', 'Must not be in the future');
			}
			$m->setSignedOn((string)$signedOn);

			$scheme = (string)$v->oneOf('scheme', [SepaMandate::SCHEME_CORE, SepaMandate::SCHEME_B2B], SepaMandate::SCHEME_CORE);
			if ($scheme === SepaMandate::SCHEME_B2B && $customer !== null && $customer->getKind() === 'consumer') {
				$v->addError('scheme', 'B2B direct debits are not allowed for consumers');
			}
			$m->setScheme($scheme);
			$m->setMandateType((string)$v->oneOf('mandateType', [SepaMandate::TYPE_RECURRING, SepaMandate::TYPE_ONE_OFF], SepaMandate::TYPE_RECURRING));

			$reference = $v->string('mandateReference', false, 35);
			if ($reference === null && $customer !== null && $v->errors() === []) {
				$reference = $this->nextReference($companyId, $customer);
			}
			if ($reference !== null) {
				$reference = trim($reference);
				if (!SepaText::isValidIdentifier($reference)) {
					$v->addError('mandateReference', 'Only letters, digits and / - ? : ( ) . , \' + without spaces, at most 35 characters');
				} elseif ($this->mandates->referenceExists($companyId, $reference, $m->getId())) {
					$v->addError('mandateReference', 'This mandate reference is already used');
				}
				$m->setMandateReference($reference);
			} elseif (!isset($v->errors()['customerId'])) {
				$v->addError('mandateReference', 'Required');
			}
		}
		$v->throwIfInvalid();
	}

	/**
	 * With "saveAccount", the mandate's account is added to the customer's
	 * bank accounts, so the next mandate can pick it.
	 *
	 * @param array<string, mixed> $input
	 */
	private function rememberAccount(string $userId, SepaMandate $m, array $input): void {
		if (($input['saveAccount'] ?? false) !== true || $m->getDebtorIban() === '') {
			return;
		}
		/** @var Customer $customer */
		$customer = $this->customers->findInCompany($m->getCompanyId(), $m->getCustomerId());
		$before = $customer->jsonSerialize();
		if (CustomerService::rememberBankAccount($customer, $m->getDebtorIban(), $m->getDebtorName(), $m->getDebtorBic())) {
			$customer->setUpdatedAt($this->time->getTime());
			$this->customers->update($customer);
			$this->audit->record($m->getCompanyId(), $userId, 'customer', $customer->getId(), 'update', [
				'changes' => AuditDiff::changes($before, $customer->jsonSerialize()),
			]);
		}
	}

	/** "<customer number>-<n>", e.g. "K-1007-1". */
	private function nextReference(int $companyId, Customer $customer): string {
		$base = (string)preg_replace("/[^A-Za-z0-9\\-?:().,'+]/", '', SepaText::convert($customer->getCustomerNumber(), 30));
		$base = $base !== '' ? $base : 'M' . $customer->getId();
		for ($n = 1; ; $n++) {
			$candidate = substr($base, 0, 35 - strlen((string)$n) - 1) . '-' . $n;
			if (!$this->mandates->referenceExists($companyId, $candidate)) {
				return $candidate;
			}
		}
	}
}
