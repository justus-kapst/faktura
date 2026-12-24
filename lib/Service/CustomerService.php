<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\EInvoice\PeppolId;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;

/**
 * Customers of a company. Customers that appear on documents are never
 * deleted, only archived; issued documents keep their own snapshot anyway.
 */
class CustomerService {
	use TTransactional;

	public const KINDS = ['business', 'consumer', 'public'];

	public function __construct(
		private IDBConnection $db,
		private CustomerMapper $customers,
		private DocumentMapper $documents,
		private SepaMandateMapper $mandates,
		private CompanyAccess $access,
		private NumberRangeService $numbers,
		private AuditLogService $audit,
		private ITimeFactory $time,
	) {
	}

	/** @return list<Customer> */
	public function search(string $userId, int $companyId, ?string $query = null, bool $includeArchived = false): array {
		$this->access->requireMember($userId, $companyId);
		return $this->customers->search($companyId, $query, $includeArchived);
	}

	public function get(string $userId, int $companyId, int $id): Customer {
		$this->access->requireMember($userId, $companyId);
		return $this->customers->findInCompany($companyId, $id);
	}

	/**
	 * @param array<string, mixed> $input
	 * @throws ValidationException
	 */
	public function create(string $userId, int $companyId, array $input): Customer {
		$this->access->requireEditor($userId, $companyId);
		$customer = new Customer();
		$customer->setCompanyId($companyId);
		$this->apply($customer, $input);
		$this->assertUniqueDebtorAccount($companyId, $customer);
		$now = $this->time->getTime();
		$customer->setCreatedAt($now);
		$customer->setUpdatedAt($now);
		$today = new DateTimeImmutable(LocalDate::today($this->time));
		if ($customer->getCustomerNumber() === '') {
			$this->numbers->prepare($companyId, NumberRangeService::TYPE_CUSTOMER, $today);
		}

		return $this->withUniqueNumber(fn (): Customer => $this->atomic(function () use ($customer, $userId, $companyId, $today): Customer {
			if ($customer->getCustomerNumber() === '') {
				$customer->setCustomerNumber($this->numbers->next($companyId, NumberRangeService::TYPE_CUSTOMER, $today));
			}
			$customer = $this->customers->insert($customer);
			$this->audit->record($companyId, $userId, 'customer', $customer->getId(), 'create', [
				'customer_number' => $customer->getCustomerNumber(), 'name' => $customer->getName(),
			]);
			return $customer;
		}, $this->db));
	}

	/**
	 * Creates customers from the rows of a file. Rows with errors and
	 * customers that exist already (same number, or same name and address)
	 * are left out and reported.
	 *
	 * @param list<mixed> $rows each as for create()
	 * @param bool $dryRun only report what would happen
	 * @return array{created: int, rows: list<array{index: int, status: string, name: string, errors: array<string, string>}>}
	 * @throws ValidationException
	 */
	public function import(string $userId, int $companyId, array $rows, bool $dryRun = false): array {
		$this->access->requireEditor($userId, $companyId);
		$import = new MasterDataImport(static fn (Customer $c): array => [
			$c->getCustomerNumber() !== '' ? 'number:' . mb_strtolower($c->getCustomerNumber()) : null,
			'name:' . mb_strtolower(implode('|', [$c->getName(), $c->getPostalCode(), $c->getStreet()])),
		], $this->customers->findAllInCompany($companyId, 100000));
		return $import->run($rows, function (array $input) use ($companyId): Customer {
			$customer = new Customer();
			$customer->setCompanyId($companyId);
			$this->apply($customer, $input);
			$this->assertUniqueDebtorAccount($companyId, $customer);
			return $customer;
		}, $dryRun ? null : fn (array $input) => $this->create($userId, $companyId, $input));
	}

	/**
	 * @param array<string, mixed> $input
	 * @throws ValidationException
	 */
	public function update(string $userId, int $companyId, int $id, array $input): Customer {
		$this->access->requireEditor($userId, $companyId);
		$customer = $this->customers->findInCompany($companyId, $id);
		$before = $customer->jsonSerialize();
		$number = $customer->getCustomerNumber();
		$this->apply($customer, $input);
		$this->assertUniqueDebtorAccount($companyId, $customer);
		if ($customer->getCustomerNumber() === '') {
			$customer->setCustomerNumber($number);
		}
		if ($customer->getVatId() !== $before['vatId']) {
			// the VIES confirmation belongs to the old number
			$customer->setViesResult(null);
		}
		$changes = AuditDiff::changes($before, $customer->jsonSerialize());
		if ($changes === []) {
			return $customer;
		}
		$customer->setUpdatedAt($this->time->getTime());
		return $this->withUniqueNumber(fn (): Customer => $this->atomic(function () use ($customer, $userId, $companyId, $changes): Customer {
			$customer = $this->customers->update($customer);
			$this->audit->record($companyId, $userId, 'customer', $customer->getId(), 'update', ['changes' => $changes]);
			return $customer;
		}, $this->db));
	}

	/**
	 * Deletes an unused customer; one with documents or direct debit mandates
	 * is archived. A mandate is evidence towards the bank and needs its debtor;
	 * an unused one can be deleted first.
	 *
	 * @return bool true if deleted, false if archived
	 */
	public function delete(string $userId, int $companyId, int $id): bool {
		$this->access->requireEditor($userId, $companyId);
		$customer = $this->customers->findInCompany($companyId, $id);
		return $this->atomic(function () use ($customer, $userId, $companyId): bool {
			$this->audit->lock($companyId);
			if ($this->documents->countByCustomer($companyId, $customer->getId()) > 0
				|| $this->mandates->findByCompany($companyId, $customer->getId()) !== []) {
				$customer->setArchived(true);
				$customer->setUpdatedAt($this->time->getTime());
				$this->customers->update($customer);
				$this->audit->record($companyId, $userId, 'customer', $customer->getId(), 'archive');
				return false;
			}
			$this->customers->delete($customer);
			$this->audit->record($companyId, $userId, 'customer', $customer->getId(), 'delete', [
				'customer_number' => $customer->getCustomerNumber(), 'name' => $customer->getName(),
			]);
			return true;
		}, $this->db);
	}

	/**
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	private function withUniqueNumber(callable $fn): mixed {
		try {
			return $fn();
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ValidationException(['customerNumber' => 'Customer number already exists']);
			}
			throw $e;
		}
	}

	private function assertUniqueDebtorAccount(int $companyId, Customer $customer): void {
		if ($customer->getDebtorAccount() === null) {
			return;
		}
		foreach ($this->customers->findAllInCompany($companyId, 100000) as $other) {
			if ($other->getId() !== $customer->getId() && $other->getDebtorAccount() === $customer->getDebtorAccount()) {
				throw new ValidationException(['debtorAccount' => 'Another customer has this debtor account']);
			}
		}
	}

	/** @param array<string, mixed> $input */
	private function apply(Customer $c, array $input): void {
		$v = new Validator($input);
		$c->setCustomerNumber((string)$v->string('customerNumber', false, 32));
		$c->setKind((string)$v->oneOf('kind', self::KINDS, 'business'));
		$c->setName((string)$v->string('name', true));
		$c->setContactName($v->string('contactName'));
		$c->setStreet($v->string('street'));
		$c->setPostalCode($v->string('postalCode', false, 16));
		$c->setCity($v->string('city', false, 128));
		$c->setCountryCode((string)$v->country('countryCode'));
		$c->setEmail($v->email('email'));
		$c->setPhone($v->string('phone', false, 64));
		$c->setVatId($v->vatId('vatId'));
		$peppol = $v->string('peppolId', false, 120);
		if ($peppol !== null && !PeppolId::isValid($peppol)) {
			$v->addError('peppolId', 'Invalid Peppol ID');
		}
		$c->setPeppolId($peppol !== null ? (string)PeppolId::parse($peppol) : null);
		$c->setBuyerReference($v->string('buyerReference', false, 64));
		$c->setSupplierNumber($v->string('supplierNumber', false, 64));
		$debtor = $v->string('debtorAccount', false, 9);
		if ($debtor !== null && (preg_match('/^\d{1,9}$/', $debtor) !== 1 || (int)$debtor === 0)) {
			$v->addError('debtorAccount', 'Invalid account');
		}
		$c->setDebtorAccount($debtor);
		$c->setPaymentTermsDays($v->int('paymentTermsDays', 0, 365));
		$c->setNotes($v->string('notes', false, 10000));
		$c->setArchived($v->bool('archived'));
		if ($v->has('bankAccounts')) {
			$c->setBankAccountList(self::bankAccounts($input['bankAccounts'], $v));
		}
		$v->throwIfInvalid();
	}

	public const MAX_BANK_ACCOUNTS = 10;

	/**
	 * Validates the account list of a customer form; errors are reported as
	 * "bankAccounts.<index>.<field>". Empty rows are dropped, an IBAN only once.
	 *
	 * @return list<array{holder: ?string, iban: string, bic: ?string}>
	 */
	public static function bankAccounts(mixed $rows, Validator $v): array {
		if ($rows === null || $rows === '') {
			return [];
		}
		if (!is_array($rows) || !array_is_list($rows)) {
			$v->addError('bankAccounts', 'Invalid value');
			return [];
		}
		$result = [];
		foreach ($rows as $i => $row) {
			if (!is_array($row)) {
				$v->addError("bankAccounts.$i.iban", 'Invalid value');
				continue;
			}
			$rv = new Validator($row);
			$holder = $rv->string('holder', false, 140);
			$iban = $rv->iban('iban');
			$bic = $rv->bic('bic');
			if ($iban === null && $holder === null && $bic === null && $rv->errors() === []) {
				continue;
			}
			if ($iban === null && !isset($rv->errors()['iban'])) {
				$rv->addError('iban', 'Required');
			}
			foreach ($rv->errors() as $field => $message) {
				$v->addError("bankAccounts.$i.$field", $message);
			}
			if ($iban === null || in_array($iban, array_column($result, 'iban'), true)) {
				continue;
			}
			$result[] = ['holder' => $holder, 'iban' => $iban, 'bic' => $bic];
		}
		if (count($result) > self::MAX_BANK_ACCOUNTS) {
			$v->addError('bankAccounts', 'At most 10 accounts');
		}
		return $result;
	}

	/**
	 * Adds an account to the customer's list unless its IBAN is already there
	 * (used when a mandate is recorded for a new account).
	 */
	public static function rememberBankAccount(Customer $c, string $iban, ?string $holder, ?string $bic): bool {
		$list = $c->getBankAccountList();
		if (in_array($iban, array_column($list, 'iban'), true) || count($list) >= self::MAX_BANK_ACCOUNTS) {
			return false;
		}
		$list[] = ['holder' => $holder, 'iban' => $iban, 'bic' => $bic];
		$c->setBankAccountList($list);
		return true;
	}
}
