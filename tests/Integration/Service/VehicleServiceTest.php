<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\Vehicle;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CashBookService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\FixedCostService;
use OCA\Faktura\Service\VehicleService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class VehicleServiceTest extends TestCase {
	private const USER = 'faktura-vehicle-test';

	private VehicleService $vehicles;
	private ExpenseService $expenses;
	private int $companyId;
	private int $otherId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->vehicles = Server::get(VehicleService::class);
		$this->expenses = Server::get(ExpenseService::class);
		$data = ['name' => 'Fuhrpark GmbH', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Weg 1', 'postalCode' => '10115', 'city' => 'Berlin'];
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, $data)->getId();
		$this->otherId = Server::get(CompanyService::class)->create(self::USER, ['name' => 'Andere GmbH'] + $data)->getId();
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ([$this->companyId, $this->otherId] as $id) {
			foreach (array_keys(BackupTables::TABLES) as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
		}
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	private function today(): string {
		return date('Y-m-d', time());
	}

	private function vehicle(string $plate, ?string $name = null): Vehicle {
		return $this->vehicles->create(self::USER, $this->companyId, ['plate' => $plate, 'name' => $name]);
	}

	/** @return array<string, mixed> */
	private function fuel(?string $vehicle, string $amount = '119.00', string $method = 'card'): array {
		return [
			'supplierName' => 'Aral', 'receiptNumber' => '4711', 'receiptDate' => $this->today(), 'paidOn' => $this->today(), 'paymentMethod' => $method,
			'lines' => [['category' => 'vehicle', 'description' => 'Diesel', 'amount' => $amount, 'vatRate' => '19', 'vehicle' => $vehicle]],
		];
	}

	private function assertInvalid(string $field, callable $action): void {
		try {
			$action();
			$this->fail('Expected validation error for ' . $field);
		} catch (ValidationException $e) {
			$this->assertSame([$field], array_keys($e->errors));
		}
	}

	public function testAPlateIsInTheListOnce(): void {
		$this->assertSame('B-AB 123', $this->vehicle('  b-ab   123 ', 'Crafter')->getPlate());
		$this->assertInvalid('plate', fn () => $this->vehicle('B AB123'));
		// Another district, so another vehicle
		$this->assertSame('BA-B 123', $this->vehicle('BA-B 123')->getPlate());
		foreach (['', '=1+1', '-B 1', 'B;A 1', str_repeat('A', 21)] as $wrong) {
			$this->assertInvalid('plate', fn () => $this->vehicle($wrong));
		}
		$found = $this->vehicles->search(self::USER, $this->companyId, 'craft');
		$this->assertSame(['B-AB 123'], array_map(static fn (Vehicle $v): string => $v->getPlate(), $found));
		$this->assertSame([], $this->vehicles->search(self::USER, $this->otherId));
	}

	public function testOthersHaveNoAccess(): void {
		$id = $this->vehicle('B-AB 123')->getId();
		foreach ([
			fn () => $this->vehicles->search('stranger', $this->companyId),
			fn () => $this->vehicles->create('stranger', $this->companyId, ['plate' => 'X 1']),
			fn () => $this->vehicles->update('stranger', $this->companyId, $id, ['plate' => 'X 1']),
			fn () => $this->vehicles->delete('stranger', $this->companyId, $id),
		] as $action) {
			try {
				$action();
				$this->fail('Expected no access');
			} catch (ForbiddenException) {
				$this->addToAssertionCount(1);
			}
		}
		$this->expectException(DoesNotExistException::class);
		$this->vehicles->get(self::USER, $this->otherId, $id);
	}

	public function testExpenseKeepsThePlateOfItsVehicle(): void {
		$vehicle = $this->vehicle('B-AB 123');
		$this->assertInvalid('lines.0.vehicle', fn () => $this->expenses->create(self::USER, $this->companyId, $this->fuel('B-XX 9')));
		$this->assertInvalid('lines.0.vehicle', fn () => $this->expenses->create(self::USER, $this->otherId, $this->fuel('B-AB 123')));

		$id = (int)$this->expenses->create(self::USER, $this->companyId, $this->fuel('b ab 123'))->getId();
		$this->expenses->book(self::USER, $this->companyId, $id);
		$this->assertSame('B-AB 123', $this->expenses->get(self::USER, $this->companyId, $id)['lines'][0]->getVehicle());

		$this->assertInvalid('plate', fn () => $this->vehicles->update(self::USER, $this->companyId, $vehicle->getId(), ['plate' => 'B-AB 124']));
		$this->assertSame('Crafter', $this->vehicles->update(self::USER, $this->companyId, $vehicle->getId(), ['plate' => 'B-AB 123', 'name' => 'Crafter'])->getName());
		$this->assertFalse($this->vehicles->delete(self::USER, $this->companyId, $vehicle->getId()));
		$this->assertSame([], $this->vehicles->search(self::USER, $this->companyId));
		$this->assertCount(1, $this->vehicles->search(self::USER, $this->companyId, null, true));

		$reversal = $this->expenses->reverse(self::USER, $this->companyId, $id);
		$this->assertSame('B-AB 123', $this->expenses->get(self::USER, $this->companyId, (int)$reversal->getId())['lines'][0]->getVehicle());
		$this->assertTrue($this->vehicles->delete(self::USER, $this->companyId, $this->vehicle('B-ZZ 1')->getId()));
	}

	public function testTheVehicleIsPartOfTheHashOnlyWhereThereIsOne(): void {
		$this->vehicle('B-AB 123');
		$content = new \ReflectionMethod(ExpenseService::class, 'hashedContent');
		$lengths = [];
		foreach (['B-AB 123', null] as $plate) {
			$expense = $this->expenses->create(self::USER, $this->companyId, $this->fuel($plate));
			$lines = $this->expenses->get(self::USER, $this->companyId, (int)$expense->getId())['lines'];
			$lengths[] = count($content->invoke(null, Server::get(ExpenseMapper::class)->findInCompany($this->companyId, (int)$expense->getId()), $lines)['lines'][0]);
		}
		$this->assertSame([8, 7], $lengths);
	}

	public function testCostsPerVehicleInTheReports(): void {
		$this->vehicle('B-AB 123', 'Crafter');
		$this->vehicle('B-CD 5');
		foreach ([['B-AB 123', '119.00'], ['B-AB 123', '59.50'], ['B-CD 5', '11.90'], [null, '23.80']] as [$plate, $amount]) {
			$this->expenses->book(self::USER, $this->companyId, (int)$this->expenses->create(self::USER, $this->companyId, $this->fuel($plate, $amount))->getId());
		}
		$year = (int)substr($this->today(), 0, 4);
		$report = Server::get(CashBasisService::class)->year(self::USER, $this->companyId, $year);
		$this->assertSame([
			['plate' => 'B-AB 123', 'name' => 'Crafter', 'amount' => 15000, 'count' => 2],
			['plate' => 'B-CD 5', 'name' => '', 'amount' => 1000, 'count' => 1],
			['plate' => '', 'name' => '', 'amount' => 2000, 'count' => 1],
		], $report['vehicles']);
		$this->assertSame(18000, $report['expenseTotal']);
		$this->assertStringContainsString(';100,00;19,00;119,00;"B-AB 123"', Server::get(CashBasisService::class)->csv(self::USER, $this->companyId, $year));
	}

	public function testCashPurchaseShowsThePlateInTheBook(): void {
		$this->vehicle('B-AB 123');
		$cash = Server::get(CashBookService::class);
		$cash->start(self::USER, $this->companyId, ['startDate' => $this->today(), 'openingBalance' => '500']);
		$purchase = ['type' => 'expense', 'supplierName' => 'Aral', 'receiptNumber' => '4711', 'category' => 'vehicle', 'text' => 'Diesel', 'amount' => '119', 'vatRate' => '19'];
		$this->assertInvalid('vehicle', fn () => $cash->add(self::USER, $this->companyId, $purchase + ['vehicle' => 'B-XX 9']));
		$entry = $cash->add(self::USER, $this->companyId, $purchase + ['vehicle' => 'b-ab 123']);
		$this->assertSame('Aral 4711, B-AB 123: Diesel', $entry['text']);
	}

	public function testFixedCostPassesTheVehicleOn(): void {
		$vehicle = $this->vehicle('B-AB 123');
		$fixedCost = [
			'name' => 'Leasing', 'supplierName' => 'Leasing AG', 'frequency' => 'monthly', 'startDate' => $this->today(), 'paymentMethod' => 'direct_debit',
			'lines' => [['category' => 'rent', 'amount' => '238', 'vatRate' => '19', 'vehicle' => 'B-AB 123']],
		];
		$service = Server::get(FixedCostService::class);
		$this->assertInvalid('lines.0.vehicle', fn () => $service->create(self::USER, $this->companyId, array_replace_recursive($fixedCost, ['lines' => [['vehicle' => 'B-XX 9']]])));
		$service->create(self::USER, $this->companyId, $fixedCost);
		$this->assertFalse($this->vehicles->delete(self::USER, $this->companyId, $vehicle->getId()));
	}
}
