<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\AssetService;
use OCA\Faktura\Service\CashBasisService;
use OCA\Faktura\Service\CashBookService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\TaxHistory;
use OCA\Faktura\Service\VatReturnService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Supplier invoices booked before they are paid */
final class UnpaidExpenseTest extends TestCase {
	private const USER = 'faktura-unpaid-test';

	/** @var list<int> */
	private array $companies = [];
	private ExpenseService $expenses;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->expenses = Server::get(ExpenseService::class);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ($this->companies as $id) {
			foreach (['faktura_expense_parts', 'faktura_assets', 'faktura_cash_entries', 'faktura_cash_books', 'faktura_expense_lines', 'faktura_expenses', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users', 'faktura_creditors'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	private function company(string $country, bool $whenPaid): int {
		$id = (int)Server::get(CompanyService::class)->create(self::USER, $country === 'AT'
			? ['name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'vatCashBasis' => $whenPaid, 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien']
			: ['name' => 'Muster IT', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'vatCashBasis' => $whenPaid, 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin'])->getId();
		$this->companies[] = $id;
		self::assertSame($whenPaid, (bool)Server::get(CompanyMapper::class)->find($id)->getVatCashBasis());
		return $id;
	}

	/** An invoice of 1,200 with 200 VAT of 2 March, due on 1 April */
	private function book(int $company, array $more = []): Expense {
		$id = (int)$this->expenses->create(self::USER, $company, $more + [
			'supplierName' => 'Druck GmbH', 'receiptNumber' => 'D-1', 'receiptDate' => '2026-03-02', 'dueOn' => '2026-04-01',
			'lines' => [['category' => 'office', 'amount' => '1200', 'vatRate' => '20']],
		])->getId();
		return $this->expenses->book(self::USER, $company, $id, unpaid: true);
	}

	/** @return array<string, int> input tax per month, only months with some */
	private function inputTax(int $company): array {
		$out = [];
		foreach (['03', '04', '05', '06'] as $month) {
			$out[$month] = Server::get(VatReturnService::class)->report(self::USER, $company, 2026, $month)['inputTax'];
		}
		return array_filter($out);
	}

	private function spent(int $company): int {
		return Server::get(CashBasisService::class)->year(self::USER, $company, 2026)['expenseTotal'];
	}

	public function testBookingWithoutPaymentHasToBeWanted(): void {
		$company = $this->company('AT', false);
		$id = (int)$this->expenses->create(self::USER, $company, ['supplierName' => 'Druck GmbH', 'receiptDate' => '2026-03-02', 'lines' => [['category' => 'office', 'amount' => '12', 'vatRate' => '20']]])->getId();
		$this->expectException(FinalizationException::class);
		$this->expenses->book(self::USER, $company, $id);
	}

	/** @return array<string, array{string, bool, array<string, int>, array<string, int>}> country, taxed when paid, input tax while unpaid and paid in May */
	public static function methods(): array {
		return [
			'AT by invoice' => ['AT', false, ['03' => 20000], ['03' => 20000]],
			'AT when paid' => ['AT', true, [], ['05' => 20000]],
			'DE by invoice' => ['DE', false, ['03' => 20000], ['03' => 20000]],
			'DE when paid' => ['DE', true, ['03' => 20000], ['03' => 20000]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('methods')]
	public function testInputTaxAndExpenseCountWhenTheyShould(string $country, bool $whenPaid, array $unpaid, array $paid): void {
		$company = $this->company($country, $whenPaid);
		$expense = $this->book($company);
		$id = (int)$expense->getId();
		$waiting = fn (string $month): array => array_column(Server::get(VatReturnService::class)->report(self::USER, $company, 2026, $month)['unpaidExpenses'], 'number');

		self::assertSame([null, null], [$expense->getPaidOn(), $expense->getPaymentMethod()]);
		self::assertSame([$id], array_map(static fn (Expense $e): int => (int)$e->getId(), $this->expenses->unpaid(self::USER, $company)));
		self::assertSame([$unpaid, 0], [$this->inputTax($company), $this->spent($company)]);
		self::assertSame($unpaid === [] ? [$expense->getNumber()] : [], $waiting('04'));

		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2026-05-04', 'paymentMethod' => 'transfer']);
		self::assertSame([$paid, true], [$this->inputTax($company), $this->spent($company) > 0]);
		self::assertSame([$unpaid === [] ? [$expense->getNumber()] : [], []], [$waiting('04'), $waiting('05')]);
		self::assertSame([], $this->expenses->unpaid(self::USER, $company));

		$this->expenses->unpay(self::USER, $company, $id);
		self::assertSame([$unpaid, 0], [$this->inputTax($company), $this->spent($company)]);
	}

	/** Returns that were filed must not change with the update */
	public function testExpensesBookedBeforeTheUpdateKeepTheirMonth(): void {
		$company = $this->company('AT', true);
		$expense = $this->book($company);
		$expense = $this->expenses->pay(self::USER, $company, (int)$expense->getId(), ['paidOn' => '2026-05-04']);
		$expense->setInputTaxRule(null);
		$expense->setPaidAt(null);
		Server::get(ExpenseMapper::class)->update($expense);
		self::assertSame(['03' => 20000], $this->inputTax($company));
	}

	/** UStR 2000 Rz 2481: nothing is deducted twice or lost when the method changes */
	public function testChangeOfTheMethodCountsInputTaxOnce(): void {
		foreach ([[false, '2026-04-01', ['03' => 20000]], [true, '2026-04-01', ['04' => 20000]]] as [$before, $since, $counted]) {
			$company = $this->company('AT', $before);
			$expense = $this->book($company);
			$mapper = Server::get(CompanyMapper::class);
			$entity = $mapper->find($company);
			$entity->setVatCashBasis(!$before);
			TaxHistory::change($entity, TaxHistory::CASH_BASIS, $before, $since);
			$mapper->update($entity);
			self::assertSame($counted, $this->inputTax($company));
			$named = array_column(Server::get(VatReturnService::class)->report(self::USER, $company, 2026, '04')['openExpenses'], 'number');
			self::assertSame($before ? [$expense->getNumber()] : [], $named);
			$this->expenses->pay(self::USER, $company, (int)$expense->getId(), ['paidOn' => '2026-05-04']);
			self::assertSame($counted, $this->inputTax($company));
		}
	}

	public function testCashDiscountLowersCostAndInputTaxOnTheDayOfThePayment(): void {
		$company = $this->company('DE', false);
		$expense = $this->book($company, ['lines' => [
			['category' => 'office', 'amount' => '800', 'vatRate' => '19'],
			['category' => 'telecom', 'amount' => '400.01', 'vatRate' => '7', 'privatePercent' => '50'],
		]]);
		$id = (int)$expense->getId();
		$pay = fn (array $more) => $this->expenses->pay(self::USER, $company, $id, $more + ['paidOn' => '2026-05-04']);
		foreach ([['amount' => '1300'], ['amount' => '1300', 'discount' => true], ['amount' => '0', 'discount' => true], ['paidOn' => '2100-01-01']] as $refused) {
			try {
				$pay($refused);
				self::fail('Accepted ' . json_encode($refused));
			} catch (ValidationException $e) {
				self::assertCount(1, $e->errors);
			}
		}
		$before = $this->inputTax($company)['03'];
		$pay(['amount' => '1176', 'discount' => true]);
		$read = $this->expenses->get(self::USER, $company, $id);
		self::assertSame(2401, $read['discount']['amount']);
		$discount = $this->expenses->get(self::USER, $company, $read['discount']['id']);
		self::assertSame(-2401, array_sum(array_map(static fn ($l): int => $l->getNet() + $l->getTax(), $discount['lines'])));
		// 16.01 with 19 % and 8.00 with 7 %, half of it private
		self::assertSame(['03' => $before, '05' => -256 - 26], $this->inputTax($company));
		try {
			$this->expenses->reverse(self::USER, $company, $read['discount']['id']);
			self::fail('The discount was reversed on its own');
		} catch (FinalizationException $e) {
			self::assertSame('expense_discount', $e->reason);
		}

		$spent = $this->spent($company);
		$this->expenses->unpay(self::USER, $company, $id);
		self::assertSame(['03' => $before], $this->inputTax($company));
		self::assertNull($this->expenses->get(self::USER, $company, $id)['discount']);
		$pay(['amount' => '1176', 'discount' => true]);
		self::assertSame($spent, $this->spent($company));

		$this->expenses->reverse(self::USER, $company, $id, '2026-06-01');
		self::assertSame(0, $this->spent($company));
		self::assertSame(0, array_sum($this->inputTax($company)));
	}

	/** @return array<string, array{string, bool, array<string, int>}> country, taxed when paid, input tax by month */
	public static function parts(): array {
		return [
			'AT by invoice' => ['AT', false, ['03' => 16667]],
			// UStR 2000 Rz 1819: in proportion to what was paid
			'AT when paid' => ['AT', true, ['04' => 4167, '05' => 4166, '06' => 8334]],
			'DE when paid' => ['DE', true, ['03' => 16667]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('parts')]
	public function testEachPartCountsWhenItIsPaid(string $country, bool $whenPaid, array $inputTax): void {
		$company = $this->company($country, $whenPaid);
		// 1,000 incl. 20 %, half of the second line is private
		$expense = $this->book($company, ['lines' => [
			['category' => 'office', 'amount' => '1000', 'vatRate' => '20'],
			['category' => 'telecom', 'amount' => '200', 'vatRate' => '0', 'privatePercent' => '50'],
		]]);
		$id = (int)$expense->getId();
		$unpaidSpent = $this->spent($company);
		$pay = fn (string $day, ?string $amount = null) => $this->expenses->pay(self::USER, $company, $id, ['paidOn' => $day, 'amount' => $amount]);
		$pay('2026-04-10', '300');
		$first = $this->spent($company);
		$pay('2026-05-04', '300');
		$read = $this->expenses->get(self::USER, $company, $id);
		self::assertSame([true, true, 60000, null, 2], [$read['payable'], $read['unpayable'], $read['open'], $read['reversibleFrom'], count($read['parts'])]);
		self::assertSame([60000], array_map(static fn (Expense $e): ?int => $e->open, $this->expenses->unpaid(self::USER, $company)));
		self::assertSame(['04' => 4167, '05' => 4166], $whenPaid && $country === 'AT' ? $this->inputTax($company) : ['04' => 4167, '05' => 4166]);
		try {
			$this->expenses->reverse(self::USER, $company, $id);
			self::fail('Reversed although part of it is paid');
		} catch (FinalizationException $e) {
			self::assertSame('expense_parts', $e->reason);
		}
		try {
			$pay('2026-04-30');
			self::fail('The last payment is before a part');
		} catch (ValidationException $e) {
			self::assertSame(['paidOn'], array_keys($e->errors));
		}

		// Taken back one by one, the last one first
		$this->expenses->unpay(self::USER, $company, $id);
		self::assertSame([$first, 90000], [$this->spent($company), $this->expenses->get(self::USER, $company, $id)['open']]);
		$pay('2026-05-04', '300');
		$pay('2026-06-03');
		self::assertSame($inputTax, $this->inputTax($company));
		self::assertSame([], $this->expenses->unpaid(self::USER, $company));
		$whole = $this->spent($company);
		self::assertSame([0, true, true], [$unpaidSpent, $first > 0, abs($whole - 4 * $first) <= 4]);
		$bank = $country === 'AT' ? '2800' : '1200';
		$creditors = $country === 'AT' ? '33000' : '70000';
		self::assertSame([-120000, 0], [$this->balances($company, $country)[$bank], $this->balances($company, $country)[$creditors]]);

		// The same as paid at once
		$other = $this->company($country, $whenPaid);
		$once = $this->book($other, ['lines' => [
			['category' => 'office', 'amount' => '1000', 'vatRate' => '20'],
			['category' => 'telecom', 'amount' => '200', 'vatRate' => '0', 'privatePercent' => '50'],
		]]);
		$this->expenses->pay(self::USER, $other, (int)$once->getId(), ['paidOn' => '2026-06-03']);
		self::assertSame($this->spent($other), $whole);

		$this->expenses->reverse(self::USER, $company, $id, '2026-06-10');
		self::assertSame([0, 0], [$this->spent($company), array_sum($this->inputTax($company))]);
		self::assertSame([0, 0], [$this->balances($company, $country)[$bank], $this->balances($company, $country)[$creditors]]);
	}

	public function testPartsCountInTheirYearAndTheRestCanBeADiscount(): void {
		$company = $this->company('DE', false);
		$expense = $this->book($company, ['receiptDate' => '2025-11-20']);
		$id = (int)$expense->getId();
		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2025-12-01', 'amount' => '600']);
		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2026-02-02', 'amount' => '576', 'discount' => true]);
		$years = array_map(static fn (int $year): int => Server::get(CashBasisService::class)->year(self::USER, $company, $year)['expenseTotal'], [2025, 2026]);
		self::assertSame([50000, 48000], $years);
		self::assertSame(2400, $this->expenses->get(self::USER, $company, $id)['discount']['amount']);
		$this->expectException(FinalizationException::class);
		$this->expenses->pay(self::USER, $company, (int)$this->partly($company)->getId(), ['paidOn' => '2026-03-20', 'paymentMethod' => 'cash']);
	}

	private function partly(int $company): Expense {
		return $this->expenses->pay(self::USER, $company, (int)$this->book($company)->getId(), ['paidOn' => '2026-03-10', 'amount' => '100']);
	}

	/** Turnover above EUR 2 million in the year before: by receipt date although taxed on payments (UStR 2000 Rz 1819) */
	public function testInputTaxByReceiptInTheYearsEntered(): void {
		$company = $this->company('AT', true);
		$expense = $this->book($company);
		self::assertSame([], $this->inputTax($company));
		$companies = Server::get(CompanyService::class);
		$mapper = Server::get(CompanyMapper::class);
		$years = fn (string $years) => $companies->update(self::USER, $company, ['inputTaxYears' => $years] + array_intersect_key($mapper->find($company)->jsonSerialize(), array_flip(['name', 'countryCode', 'vatId', 'vatCashBasis', 'street', 'postalCode', 'city'])));
		try {
			$years('soon');
			self::fail('Not a year');
		} catch (ValidationException $e) {
			self::assertSame(['inputTaxYears'], array_keys($e->errors));
		}
		$years('2027 2026');
		self::assertSame('2026, 2027', $mapper->find($company)->getInputTaxYears());
		self::assertSame(['03' => 20000], $this->inputTax($company));
		$report = Server::get(VatReturnService::class)->report(self::USER, $company, 2026, '04');
		self::assertSame([[], false, false], [$report['unpaidExpenses'], $report['inputTaxWhenPaid'], $report['turnoverByReceipt']]);
		$this->expenses->pay(self::USER, $company, (int)$expense->getId(), ['paidOn' => '2026-05-04']);
		self::assertSame(['03' => 20000], $this->inputTax($company));
		$years('2025');
		self::assertSame(['05' => 20000], $this->inputTax($company));
	}

	/** UStR 2000 Rz 2481: on the change to VAT by invoice date the rest counts, what was paid did already */
	public function testChangeOfTheMethodCountsOnlyTheRest(): void {
		$company = $this->company('AT', true);
		$expense = $this->partly($company);
		$mapper = Server::get(CompanyMapper::class);
		$entity = $mapper->find($company);
		$entity->setVatCashBasis(false);
		TaxHistory::change($entity, TaxHistory::CASH_BASIS, true, '2026-04-01');
		$mapper->update($entity);
		$counted = ['03' => 1667, '04' => 18333];
		self::assertSame($counted, $this->inputTax($company));
		$this->expenses->pay(self::USER, $company, (int)$expense->getId(), ['paidOn' => '2026-05-04', 'amount' => '500']);
		self::assertSame($counted, $this->inputTax($company));
		$this->expenses->pay(self::USER, $company, (int)$expense->getId(), ['paidOn' => '2026-06-04']);
		self::assertSame($counted, $this->inputTax($company));
	}

	/** A machine of 3,600 with 600 VAT, and office supplies of 1,200 with 200 VAT */
	private function machine(int $company, string $receiptDate = '2026-03-02'): Expense {
		return $this->book($company, ['receiptDate' => $receiptDate, 'lines' => [
			['category' => 'office', 'amount' => '1200', 'vatRate' => '20'], ['category' => 'depreciation', 'amount' => '3600', 'vatRate' => '20'],
		]]);
	}

	/** @return array<string, mixed> the only asset, taken over from the receipt */
	private function takeOver(int $company): array {
		$assets = Server::get(AssetService::class);
		[$line] = $assets->candidates(self::USER, $company);
		return $assets->create(self::USER, $company, ['name' => 'Drucker', 'acquiredOn' => '2026-03-02', 'cost' => sprintf('%.2f', $line['cost'] / 100), 'usefulLifeYears' => 5, 'method' => 'linear', 'expenseLineId' => $line['expenseLineId']]);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('countries')]
	public function testDiscountLowersTheCostOfAnAsset(string $country, bool $whenPaid): void {
		$company = $this->company($country, $whenPaid);
		$assets = Server::get(AssetService::class);
		$id = (int)$this->machine($company)->getId();
		$asset = $this->takeOver($company);
		self::assertSame(300000, $asset['cost']);
		$cost = fn (): int => $assets->get(self::USER, $company, $asset['id'])['cost'];

		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2026-05-04', 'amount' => '4656', 'discount' => true]);
		self::assertSame([291000, 77600], [$cost(), array_sum($this->inputTax($company))]);
		// Office supplies less 3 %, and the depreciation: AT half a year or a whole one, DE ten months
		$year = Server::get(CashBasisService::class)->year(self::USER, $company, 2026);
		$depreciation = $assets->register(self::USER, $company, 2026)['totals']['amount'];
		self::assertSame($country === 'AT' ? 58200 : 48500, $depreciation);
		// Export: the account of fixed assets follows, for DATEV with VAT
		self::assertSame($country === 'AT' ? 291000 : 349200, array_sum(array_slice($this->balances($company, $country, $country === 'AT' ? '0600' : '490', '0490'), 4)));
		self::assertSame(97000 + $depreciation, array_sum(array_column(array_filter($year['expenses'], static fn (array $e): bool => in_array($e['category'], ['office', 'depreciation'], true)), 'amount')));

		$this->expenses->unpay(self::USER, $company, $id);
		self::assertSame(300000, $cost());
		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2026-05-04']);
		self::assertSame(100000 + $assets->register(self::USER, $company, 2026)['totals']['amount'], array_sum(array_column(array_filter(Server::get(CashBasisService::class)->year(self::USER, $company, 2026)['expenses'], static fn (array $e): bool => in_array($e['category'], ['office', 'depreciation'], true)), 'amount')));
	}

	public function testAssetTakenOverAfterTheDiscountHasTheLowerCost(): void {
		$company = $this->company('DE', false);
		$id = (int)$this->machine($company)->getId();
		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2026-05-04', 'amount' => '4656', 'discount' => true]);
		$asset = $this->takeOver($company);
		self::assertSame(291000, $asset['cost']);
		$this->expenses->unpay(self::USER, $company, $id);
		self::assertSame(300000, Server::get(AssetService::class)->get(self::USER, $company, $asset['id'])['cost']);
	}

	public function testDiscountOfAnAssetFromAnEarlierYearIsRefused(): void {
		$company = $this->company('AT', false);
		$expense = $this->machine($company, '2025-12-10');
		$this->expectException(FinalizationException::class);
		$this->expenses->pay(self::USER, $company, (int)$expense->getId(), ['paidOn' => '2026-01-04', 'amount' => '4656', 'discount' => true]);
	}

	/** @return array<string, array{bool}> */
	public static function cashBooks(): array {
		return ['entered in the cash book' => [true], 'taken over when it starts' => [false]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('cashBooks')]
	public function testCashDiscountPaidInCash(bool $before): void {
		$company = $this->company('AT', false);
		$books = Server::get(CashBookService::class);
		$start = fn () => $books->start(self::USER, $company, ['startDate' => '2026-05-01', 'openingBalance' => '1180']);
		$id = (int)$this->book($company)->getId();
		if ($before) {
			$start();
		}
		// 1,200 would be more than there is
		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2026-05-04', 'paymentMethod' => 'cash', 'amount' => '1176', 'discount' => true]);
		if (!$before) {
			$start();
		}
		$month = $books->month(self::USER, $company, '2026-05');
		self::assertSame([-117600, 400], [$month['entries'][0]['amount'], $month['closingBalance']]);
		self::assertSame(['office'], array_column($month['categories'], 'category'));
		self::assertSame([[98000, 19600]], array_map(static fn (array $t): array => [$t['net'], $t['tax']], $month['taxes']));
		self::assertSame([98000, 19600], [$this->spent($company), array_sum($this->inputTax($company))]);
		self::assertSame(0, $this->balances($company, 'AT')['33000']);

		$this->expenses->reverse(self::USER, $company, $id, '2026-05-04', 'Irrtum');
		$month = $books->month(self::USER, $company, '2026-05');
		self::assertSame([118000, 0, 0], [$month['closingBalance'], $this->spent($company), array_sum($this->inputTax($company))]);
	}

	/** @return array<string, array{string, bool}> */
	public static function countries(): array {
		return ['AT' => ['AT', true], 'DE' => ['DE', false]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('countries')]
	public function testReversedUnpaidMovesNothing(string $country, bool $whenPaid): void {
		$company = $this->company($country, $whenPaid);
		$expense = $this->book($company);
		$this->expenses->reverse(self::USER, $company, (int)$expense->getId(), '2026-05-10');
		self::assertSame([], $this->expenses->unpaid(self::USER, $company));
		self::assertSame([0, 0], [$this->spent($company), array_sum($this->inputTax($company))]);
		self::assertSame(['2800' => 0, '33000' => 0, '1200' => 0, '70000' => 0], $this->balances($company, $country));
	}

	/** @return array<string, array{string, bool, bool}> */
	public static function exports(): array {
		return ['AT when paid' => ['AT', true, false], 'AT by invoice' => ['AT', false, false], 'DE' => ['DE', false, false], 'DE personal accounts' => ['DE', false, true]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('exports')]
	public function testExportClearsTheCreditor(string $country, bool $whenPaid, bool $personal): void {
		$company = $this->company($country, $whenPaid);
		if ($personal) {
			$service = Server::get(AccountingExportService::class);
			$service->updateSettings(self::USER, $company, ['personalCreditors' => true, 'firstCreditorAccount' => '70000'] + $service->settings(self::USER, $company)['settings']);
		}
		$bank = $country === 'AT' ? '2800' : '1200';
		$creditors = $country === 'AT' ? '33000' : '70000';
		$expense = $this->book($company);
		$id = (int)$expense->getId();
		self::assertSame([0, $whenPaid ? 0 : -120000], [$this->balances($company, $country)[$bank], $this->balances($company, $country)[$creditors]]);

		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2026-05-04', 'amount' => '1176', 'discount' => true]);
		self::assertSame([-117600, 0], [$this->balances($company, $country)[$bank], $this->balances($company, $country)[$creditors]]);

		$this->expenses->reverse(self::USER, $company, $id, '2026-06-01');
		self::assertSame([0, 0], [$this->balances($company, $country)[$bank], $this->balances($company, $country)[$creditors]]);
	}

	/** The tax advisor has the file already: what was paid since, or taken back, is named */
	#[\PHPUnit\Framework\Attributes\DataProvider('countries')]
	public function testPaymentsAfterTheExportAreNamed(string $country, bool $whenPaid): void {
		$company = $this->company($country, $whenPaid);
		$number = $this->book($company)->getNumber();
		$id = (int)$this->expenses->unpaid(self::USER, $company)[0]->getId();
		$format = $country === 'AT' ? 'rzl' : 'datev';
		$service = Server::get(AccountingExportService::class);
		if ($country === 'DE') {
			$service->updateSettings(self::USER, $company, ['consultantNumber' => 1001, 'clientNumber' => 1] + $service->settings(self::USER, $company)['settings']);
		}
		$export = function () use ($service, $company, $format): void {
			$service->export(self::USER, $company, $format, 2026, '05');
			// The clock has seconds only
			sleep(1);
		};
		$late = fn (): array => array_map(static fn (?array $l): array => array_map(static fn (array $r): array => [$r['kind'], $r['number'], $r['amount']], $l['records'] ?? []), [
			$service->preview(self::USER, $company, $format, 2026, '05')['late'], Server::get(VatReturnService::class)->report(self::USER, $company, 2026, '05')['late'],
		]);
		$export();
		self::assertSame([[], []], $late());
		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2026-05-04']);
		$paid = [['expense_payment', $number, 120000]];
		self::assertSame([$paid, $whenPaid ? $paid : []], $late());

		$export();
		self::assertSame([[], []], $late());
		$this->expenses->unpay(self::USER, $company, $id);
		$undone = [['expense_payment_deleted', $number, -120000]];
		self::assertSame([$undone, $whenPaid ? $undone : []], $late());

		// A part payment is named the same way
		$export();
		$this->expenses->pay(self::USER, $company, $id, ['paidOn' => '2026-05-06', 'amount' => '500']);
		$paid = [['expense_payment', $number, 50000]];
		self::assertSame([$paid, $whenPaid ? $paid : []], $late());
		$export();
		$this->expenses->unpay(self::USER, $company, $id);
		$undone = [['expense_payment_deleted', $number, -50000]];
		self::assertSame([$undone, $whenPaid ? $undone : []], $late());
	}

	/** @return array<string, int> balances of the year on bank and creditors, cents */
	private function balances(int $company, string $country, string ...$more): array {
		$sum = array_fill_keys(['2800', '33000', '1200', '70000', ...$more], 0);
		$cents = static fn (string $amount): int => (int)str_replace(',', '', $amount);
		$service = Server::get(AccountingExportService::class);
		if ($country === 'AT') {
			$rows = explode("\r\n", rtrim($service->export(self::USER, $company, 'rzl', 2026, 'year')['content']));
			foreach (array_filter($rows) as $row) {
				$f = explode(';', $row);
				if (isset($sum[$f[0]])) {
					$sum[$f[0]] += $cents($f[6]) - $cents($f[7]);
				}
			}
			return $sum;
		}
		$service->updateSettings(self::USER, $company, ['consultantNumber' => 1001, 'clientNumber' => 1] + $service->settings(self::USER, $company)['settings']);
		$rows = array_slice(explode("\r\n", rtrim($service->export(self::USER, $company, 'datev', 2026, 'year')['content'])), 2);
		foreach ($rows as $row) {
			$f = str_getcsv($row, ';', '"', '');
			$amount = $cents($f[0]) * ($f[1] === 'S' ? 1 : -1);
			foreach ([$f[6] => $amount, $f[7] => -$amount] as $account => $value) {
				if (isset($sum[$account])) {
					$sum[$account] += $value;
				}
			}
		}
		return $sum;
	}
}
