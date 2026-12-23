<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\FixedCostMapper;
use OCA\Faktura\Db\Vehicle;
use OCA\Faktura\Db\VehicleMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;

/**
 * Vehicles whose costs are told apart by their licence plate. Expense lines
 * hold a copy of the plate; a plate that is in use can therefore neither be
 * changed nor deleted, only archived.
 */
class VehicleService {
	use TTransactional;

	public const MAX_PLATE = 20;

	public function __construct(
		private IDBConnection $db,
		private VehicleMapper $vehicles,
		private ExpenseLineMapper $lines,
		private FixedCostMapper $fixedCosts,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
	) {
	}

	/** @return list<Vehicle> */
	public function search(string $userId, int $companyId, ?string $query = null, bool $includeArchived = false): array {
		$this->access->requireMember($userId, $companyId);
		return $this->vehicles->search($companyId, $query, $includeArchived);
	}

	public function get(string $userId, int $companyId, int $id): Vehicle {
		$this->access->requireMember($userId, $companyId);
		return $this->vehicles->findInCompany($companyId, $id);
	}

	/**
	 * @param array<string, mixed> $input plate, name, archived
	 * @throws ValidationException
	 */
	public function create(string $userId, int $companyId, array $input): Vehicle {
		$this->access->requireEditor($userId, $companyId);
		$vehicle = new Vehicle();
		$vehicle->setCompanyId($companyId);
		$this->apply($vehicle, $input);
		$now = $this->time->getTime();
		$vehicle->setCreatedAt($now);
		$vehicle->setUpdatedAt($now);
		return $this->store(function () use ($vehicle, $userId, $companyId): Vehicle {
			$vehicle = $this->vehicles->insert($vehicle);
			$this->audit->record($companyId, $userId, 'vehicle', $vehicle->getId(), 'create', ['plate' => $vehicle->getPlate()]);
			return $vehicle;
		});
	}

	/**
	 * @param array<string, mixed> $input plate, name, archived
	 * @throws ValidationException
	 */
	public function update(string $userId, int $companyId, int $id, array $input): Vehicle {
		$this->access->requireEditor($userId, $companyId);
		$vehicle = $this->vehicles->findInCompany($companyId, $id);
		$before = $vehicle->jsonSerialize();
		$this->apply($vehicle, $input);
		$changes = AuditDiff::changes($before, $vehicle->jsonSerialize());
		if ($changes === []) {
			return $vehicle;
		}
		if ($vehicle->getPlate() !== $before['plate'] && $this->inUse($companyId, $before['plate'])) {
			throw new ValidationException(['plate' => 'This licence plate is used on expenses. Archive the vehicle and add a new one.']);
		}
		$vehicle->setUpdatedAt($this->time->getTime());
		return $this->store(function () use ($vehicle, $userId, $companyId, $changes): Vehicle {
			$vehicle = $this->vehicles->update($vehicle);
			$this->audit->record($companyId, $userId, 'vehicle', $vehicle->getId(), 'update', ['changes' => $changes]);
			return $vehicle;
		});
	}

	/**
	 * Deletes a vehicle, or archives it when expenses use it.
	 *
	 * @return bool whether it was deleted
	 */
	public function delete(string $userId, int $companyId, int $id): bool {
		$this->access->requireEditor($userId, $companyId);
		$vehicle = $this->vehicles->findInCompany($companyId, $id);
		$used = $this->inUse($companyId, $vehicle->getPlate());
		$this->atomic(function () use ($vehicle, $userId, $companyId, $used): void {
			if ($used) {
				$vehicle->setArchived(true);
				$vehicle->setUpdatedAt($this->time->getTime());
				$this->vehicles->update($vehicle);
			} else {
				$this->vehicles->delete($vehicle);
			}
			$this->audit->record($companyId, $userId, 'vehicle', $vehicle->getId(), $used ? 'archive' : 'delete', ['plate' => $vehicle->getPlate()]);
		}, $this->db);
		return !$used;
	}

	/**
	 * The plate as it is written in the list, however it was typed
	 * ("b ab 123" finds "B-AB 123"); null if there is no such vehicle.
	 * Without permission check, for services that have made it.
	 */
	public function plate(int $companyId, string $plate): ?string {
		return $this->vehicles->findByKey($companyId, self::key($plate))?->getPlate();
	}

	/**
	 * Letters and digits in groups: "B-AB 123" and "b ab123" are the same,
	 * "BA-B 123" is another vehicle.
	 */
	public static function key(string $plate): string {
		preg_match_all('/\p{L}+|\p{N}+/u', mb_strtoupper($plate), $groups);
		return implode(' ', $groups[0]);
	}

	/** @param array<string, mixed> $input */
	private function apply(Vehicle $vehicle, array $input): void {
		$v = new Validator($input);
		$plate = mb_strtoupper((string)preg_replace('/\s+/u', ' ', (string)$v->string('plate', true, self::MAX_PLATE)));
		// Starts with a letter or digit, so it is never a formula in a spreadsheet
		if ($plate !== '' && preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .\-]*$/u', $plate) !== 1) {
			$v->addError('plate', 'Only letters, digits, spaces and hyphens');
		}
		$name = $v->string('name', false, 255);
		$archived = $v->bool('archived');
		if ($v->errors() === []) {
			$same = $this->vehicles->findByKey($vehicle->getCompanyId(), self::key($plate));
			if ($same !== null && $same->getId() !== $vehicle->getId()) {
				$v->addError('plate', $same->getArchived() ? 'This licence plate is in the list already, but archived.' : 'This licence plate is in the list already.');
			}
		}
		$v->throwIfInvalid();
		$vehicle->setPlate($plate);
		$vehicle->setPlateKey(self::key($plate));
		$vehicle->setName($name);
		$vehicle->setArchived($archived);
	}

	private function inUse(int $companyId, string $plate): bool {
		if ($this->lines->usesVehicle($companyId, $plate)) {
			return true;
		}
		foreach ($this->fixedCosts->findAllInCompany($companyId, 10000) as $fixedCost) {
			if (in_array($plate, array_column($fixedCost->lines(), 'vehicle'), true)) {
				return true;
			}
		}
		return false;
	}

	/** @param callable(): Vehicle $change */
	private function store(callable $change): Vehicle {
		try {
			return $this->atomic($change, $this->db);
		} catch (DbException $e) {
			// Somebody else added the same plate at this moment
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ValidationException(['plate' => 'This licence plate is in the list already.']);
			}
			throw $e;
		}
	}
}
