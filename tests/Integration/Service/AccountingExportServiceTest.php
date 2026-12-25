<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\PaymentService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class AccountingExportServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments',
		'faktura_customers', 'faktura_expense_lines', 'faktura_expenses', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users', 'faktura_creditors'];
	private const USER = 'faktura-accounting-test';

	private int $companyId = 0;
	private string $today;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->today = date('Y-m-d');
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	/** Two invoices (domestic, EU service), a paid half of the first, and a booked expense. */
	private function setUpCompany(string $country): void {
		$at = $country === 'AT';
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, $at
			? ['name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien']
			: ['name' => 'Muster IT', 'countryCode' => 'DE', 'vatId' => 'DE123456789', 'street' => 'Hauptstraße 1', 'postalCode' => '10115', 'city' => 'Berlin'],
		)->getId();
		$customers = Server::get(CustomerService::class);
		$local = $customers->create(self::USER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => $country, 'street' => 'Ring 5', 'city' => 'Linz', 'postalCode' => '4020'])->getId();
		$eu = $customers->create(self::USER, $this->companyId, ['name' => 'Exemple SARL', 'countryCode' => 'FR', 'vatId' => 'FR40303265045', 'city' => 'Paris', 'postalCode' => '75001', 'street' => 'Rue 1'])->getId();
		$documents = Server::get(DocumentService::class);
		$invoice = $documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $local,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard']],
		])->getId());
		$documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $eu,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '300', 'vatRateKey' => 'reverse_charge']],
		])->getId());
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '100', 'paidOn' => $this->today]);
		$expenses = Server::get(ExpenseService::class);
		$e = $expenses->create(self::USER, $this->companyId, [
			'supplierName' => 'Büro GmbH', 'receiptDate' => $this->today, 'paidOn' => $this->today,
			'lines' => [['category' => 'office', 'amount' => '120', 'vatRate' => $at ? '20' : '19']],
		]);
		$expenses->book(self::USER, $this->companyId, $e->getId());
	}

	/** @return list<list<string>> */
	private static function rows(string $content, string $separator = ';'): array {
		$lines = explode("\r\n", rtrim(mb_convert_encoding($content, 'UTF-8', 'Windows-1252'), "\r\n"));
		return array_map(fn ($l) => str_getcsv($l, $separator, '"', ''), $lines);
	}

	public function testAustriaRzl(): void {
		$this->setUpCompany('AT');
		$service = Server::get(AccountingExportService::class);
		$settings = $service->settings(self::USER, $this->companyId);
		$this->assertSame(['rzl'], $settings['formats']);
		$this->assertSame('EKR', $settings['settings']['chart']);

		$preview = $service->preview(self::USER, $this->companyId, 'rzl', (int)date('Y'), date('m'));
		$this->assertSame(4, $preview['count']);
		$result = $service->export(self::USER, $this->companyId, 'rzl', (int)date('Y'), 'year');
		$this->assertStringStartsWith('RZL_Buchungen_' . date('Y') . '-Jahr', $result['name']);
		$rows = self::rows($result['content']);
		$this->assertCount(8, $rows);
		$byKind = [];
		foreach ($rows as $row) {
			$this->assertCount(41, $row);
			$byKind[$row[13]][] = $row;
		}
		// Invoice 1,200 gross on debtors 20000 / revenue 4000 with 20 %
		$this->assertSame(['20000', '4000'], array_slice($byKind['AR'][0], 0, 2));
		$this->assertSame(['1200,00', '0,00'], array_slice($byKind['AR'][0], 6, 2));
		$this->assertSame(['20', '2', '0'], array_slice($byKind['AR'][1], 16, 3));
		// EU service: reverse charge key 03 and the buyer's VAT ID
		$this->assertSame(['03', '2', '0'], array_slice($byKind['AR'][2], 16, 3));
		$this->assertSame('FR40303265045', $byKind['AR'][2][25]);
		// Expense on office supplies with 20.00 input tax against the bank
		$this->assertSame(['100,00', '0,00', '20,00'], array_slice($byKind['ER'][0], 6, 3));
		$this->assertSame(['20', '1', '0'], array_slice($byKind['ER'][0], 16, 3));
		$this->assertSame('2800', $byKind['ER'][1][0]);
		// Payment of 100 clears the open item
		$this->assertSame(['2800', '20000'], array_slice($byKind['BA'][0], 0, 2));
		$this->assertSame('99', $byKind['BA'][1][18]);
	}

	/** RZL clears an invoice only when the discount comes before the payment, both with special code 99 */
	public function testRzlOpenItemsOfDiscountAndCreditNote(): void {
		$this->setUpCompany('AT');
		$documents = Server::get(DocumentService::class);
		$payments = Server::get(PaymentService::class);
		$customer = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Skonto GmbH', 'countryCode' => 'AT', 'street' => 'Ring 6', 'city' => 'Linz', 'postalCode' => '4020'])->getId();
		$finalize = fn (string $type, array $more = []) => $documents->finalize(self::USER, $this->companyId, $documents->create(self::USER, $this->companyId, [
			'type' => $type, 'customerId' => $customer,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '1000', 'vatRateKey' => 'standard']],
		] + $more)->getId());
		$invoice = $finalize('invoice', ['discountPercent' => '2', 'discountDays' => 14]);
		$payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '1176', 'paidOn' => $this->today, 'withDiscount' => true]);
		$credit = $finalize('credit_note', ['referencedDocumentId' => $invoice->getId()]);
		$payments->add(self::USER, $this->companyId, $credit->getId(), ['amount' => '1176', 'paidOn' => $this->today]);

		$rows = self::rows(Server::get(AccountingExportService::class)->export(self::USER, $this->companyId, 'rzl', (int)date('Y'), 'year')['content']);
		$of = static fn (string $number): array => array_values(array_filter($rows, static fn (array $r): bool => $r[14] === $number && $r[0] === '20000'));
		$paid = $of($invoice->getNumber());
		$this->assertSame([['1200,00', '0,00', '0'], ['0,00', '24,00', '99'], ['0,00', '1176,00', '99']], array_map(static fn (array $r): array => [$r[6], $r[7], $r[18]], $paid));
		$this->assertCount(1, array_unique(array_column($paid, 2)));
		$refunded = $of($credit->getNumber());
		// The credit note takes the discount back, so only the money received is to be paid back
		$this->assertSame([['0,00', '1200,00', '0'], ['0,00', '-24,00', '99'], ['1176,00', '0,00', '99']], array_map(static fn (array $r): array => [$r[6], $r[7], $r[18]], $refunded));
		$this->assertCount(1, array_unique(array_column($refunded, 2)));
		$this->assertMatchesRegularExpression('/^9\d{15}$/', $refunded[0][2]);
	}

	public function testGermanyDatev(): void {
		$this->setUpCompany('DE');
		$service = Server::get(AccountingExportService::class);
		try {
			$service->export(self::USER, $this->companyId, 'datev', (int)date('Y'), date('m'));
			$this->fail('consultant number missing');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('consultantNumber', $e->errors);
		}
		try {
			$service->export(self::USER, $this->companyId, 'rzl', (int)date('Y'), date('m'));
			$this->fail('RZL is not offered in Germany');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('format', $e->errors);
		}
		$saved = $service->updateSettings(self::USER, $this->companyId, [
			'chart' => 'SKR04', 'consultantNumber' => '1234567', 'clientNumber' => '815', 'accountLength' => '4',
			'fiscalYearStartMonth' => '1', 'accounts' => ['bank' => '1810'],
		]);
		$this->assertSame('1810', $saved['settings']['accounts']['bank']);
		$this->assertSame(['SKR03', 'SKR04'], array_keys($saved['charts']));

		$result = $service->export(self::USER, $this->companyId, 'datev', (int)date('Y'), 'Q' . (intdiv((int)date('n') - 1, 3) + 1));
		$rows = self::rows($result['content']);
		$this->assertSame(['EXTF', '700', '21', 'Buchungsstapel'], array_slice($rows[0], 0, 4));
		$this->assertSame(['1234567', '815'], array_slice($rows[0], 10, 2));
		$this->assertSame('04', $rows[0][26]);
		$this->assertCount(125, $rows[1]);
		$this->assertCount(6, $rows, 'header, columns, two invoices, payment, expense');
		$accounts = array_map(fn ($r) => [$r[6], $r[7], $r[8]], array_slice($rows, 2));
		$this->assertContains(['10000', '4400', ''], $accounts);
		$this->assertContains(['10000', '4336', ''], $accounts);
		$this->assertContains(['1810', '10000', ''], $accounts);
		$this->assertContains(['6815', '1810', '9'], $accounts);

		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->select('action')->from('faktura_audit_log')->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)));
		$actions = $qb->executeQuery()->fetchAll(\PDO::FETCH_COLUMN);
		$this->assertContains('accounting_settings', $actions);
		$this->assertContains('accounting_export', $actions);
	}

	public function testPersonalDebtorAccounts(): void {
		$this->setUpCompany('DE');
		$service = Server::get(AccountingExportService::class);
		$customers = Server::get(CustomerService::class);
		$list = Server::get(\OCA\Faktura\Db\CustomerMapper::class)->findAllInCompany($this->companyId);
		[$local, $eu] = [$list[0], $list[1]];
		// One customer has an account already (and a second one cannot reuse it)
		$customers->update(self::USER, $this->companyId, $eu->getId(), ['name' => $eu->getName(), 'countryCode' => 'FR', 'debtorAccount' => '10001']);
		try {
			$customers->update(self::USER, $this->companyId, $local->getId(), ['name' => $local->getName(), 'countryCode' => 'DE', 'debtorAccount' => '10001']);
			$this->fail('duplicate debtor account');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('debtorAccount', $e->errors);
		}
		$service->updateSettings(self::USER, $this->companyId, [
			'chart' => 'SKR03', 'consultantNumber' => '1234567', 'clientNumber' => '815', 'accountLength' => '4',
			'fiscalYearStartMonth' => '1', 'personalDebtors' => true, 'firstDebtorAccount' => '10001',
		]);
		$quarter = 'Q' . (intdiv((int)date('n') - 1, 3) + 1);

		// The preview announces the new account but does not store it
		$preview = $service->preview(self::USER, $this->companyId, 'datev', (int)date('Y'), $quarter);
		$this->assertContains(['code' => 'debtors_to_assign', 'document' => '1'], $preview['warnings']);
		$this->assertNull($customers->get(self::USER, $this->companyId, $local->getId())->getDebtorAccount());

		$result = $service->export(self::USER, $this->companyId, 'datev', (int)date('Y'), $quarter);
		$this->assertContains(['code' => 'debtors_assigned', 'document' => '1'], $result['warnings']);
		$this->assertSame('10002', $customers->get(self::USER, $this->companyId, $local->getId())->getDebtorAccount(), 'next free number');
		$accounts = array_map(fn ($r) => [$r[6], $r[7]], array_slice(self::rows($result['content']), 2));
		$this->assertContains(['10002', '8400'], $accounts);
		$this->assertContains(['10001', '8336'], $accounts);
		$this->assertContains(['1200', '10002'], $accounts);

		// Accounts with the wrong length for DATEV are reported
		$customers->update(self::USER, $this->companyId, $eu->getId(), ['name' => $eu->getName(), 'countryCode' => 'FR', 'debtorAccount' => '1234']);
		$warnings = $service->preview(self::USER, $this->companyId, 'datev', (int)date('Y'), $quarter)['warnings'];
		$this->assertContains(['code' => 'debtor_length', 'document' => '1234'], $warnings);
	}

	public function testPersonalCreditorAccounts(): void {
		$this->setUpCompany('DE');
		$expenses = Server::get(ExpenseService::class);
		// Same supplier again (other spelling) and a second supplier with VAT ID
		foreach ([['BÜRO  gmbh', null], ['Hosting AG', 'DE 811 128 135']] as [$name, $vatId]) {
			$e = $expenses->create(self::USER, $this->companyId, [
				'supplierName' => $name, 'supplierVatId' => $vatId, 'receiptDate' => $this->today, 'paidOn' => $this->today,
				'lines' => [['category' => 'telecom', 'amount' => '119', 'vatRate' => '19']],
			]);
			$expenses->book(self::USER, $this->companyId, $e->getId());
		}
		$service = Server::get(AccountingExportService::class);
		$service->updateSettings(self::USER, $this->companyId, [
			'chart' => 'SKR03', 'consultantNumber' => '1234567', 'clientNumber' => '815', 'accountLength' => '4',
			'fiscalYearStartMonth' => '1', 'personalCreditors' => true,
		]);
		$quarter = 'Q' . (intdiv((int)date('n') - 1, 3) + 1);

		$preview = $service->preview(self::USER, $this->companyId, 'datev', (int)date('Y'), $quarter);
		$this->assertContains(['code' => 'creditors_to_assign', 'document' => '2'], $preview['warnings']);
		$this->assertSame([], $service->listCreditors(self::USER, $this->companyId), 'preview stores nothing');

		$result = $service->export(self::USER, $this->companyId, 'datev', (int)date('Y'), $quarter);
		$this->assertContains(['code' => 'creditors_assigned', 'document' => '2'], $result['warnings']);
		$creditors = $service->listCreditors(self::USER, $this->companyId);
		$this->assertSame(['70001', '70002'], array_map(fn ($c) => $c->getAccount(), $creditors));
		$this->assertSame('Büro GmbH', $creditors[0]->getName());

		$rows = array_slice(self::rows($result['content']), 2);
		$accounts = array_map(fn ($r) => [$r[1], $r[6], $r[7], $r[8]], $rows);
		// Expenses against the creditor, payments clear it (bank credited)
		$this->assertContains(['S', '4930', '70001', '9'], $accounts);
		$this->assertContains(['S', '4920', '70001', '9'], $accounts);
		$this->assertContains(['S', '4920', '70002', '9'], $accounts);
		$this->assertContains(['H', '1200', '70001', ''], $accounts);
		$this->assertContains(['H', '1200', '70002', ''], $accounts);
		$this->assertCount(9, $rows, 'two invoices, customer payment, three expenses, three expense payments');

		// The account number can be changed, but not to one in use
		$changed = $service->updateCreditor(self::USER, $this->companyId, $creditors[1]->getId(), '70100');
		$this->assertSame('70100', $changed->getAccount());
		try {
			$service->updateCreditor(self::USER, $this->companyId, $creditors[1]->getId(), '70001');
			$this->fail('duplicate creditor account');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('account', $e->errors);
		}
		$again = $service->export(self::USER, $this->companyId, 'datev', (int)date('Y'), $quarter);
		$this->assertNotContains('creditors_assigned', array_column($again['warnings'], 'code'));
		$this->assertStringContainsString('70100', $again['content']);
	}

	public function testPersonalCreditorAccountsRzl(): void {
		$this->setUpCompany('AT');
		$service = Server::get(AccountingExportService::class);
		$service->updateSettings(self::USER, $this->companyId, ['chart' => 'EKR', 'personalCreditors' => true]);
		$result = $service->export(self::USER, $this->companyId, 'rzl', (int)date('Y'), 'year');
		$byKind = [];
		foreach (self::rows($result['content']) as $row) {
			$byKind[$row[13]][] = $row;
		}
		// Expense: creditor line carries the open item number
		$this->assertSame('33001', $byKind['ER'][1][0]);
		$this->assertNotSame('0', $byKind['ER'][1][2]);
		// Payment of the expense: bank against creditor, open item cleared
		$payment = array_values(array_filter($byKind['BA'], fn ($r) => $r[0] === '33001'));
		$this->assertCount(1, $payment);
		$this->assertSame(['120,00', '0,00'], array_slice($payment[0], 6, 2));
		$this->assertSame('99', $payment[0][18]);
		$this->assertSame($byKind['ER'][1][2], $payment[0][2]);
	}

	public function testDatevWithReceiptImages(): void {
		$this->setUpCompany('DE');
		$service = Server::get(AccountingExportService::class);
		$service->updateSettings(self::USER, $this->companyId, [
			'chart' => 'SKR03', 'consultantNumber' => '1234567', 'clientNumber' => '815', 'accountLength' => '4', 'fiscalYearStartMonth' => '1',
		]);
		$result = $service->export(self::USER, $this->companyId, 'datev', (int)date('Y'), 'year', true);
		$this->assertStringEndsWith('.zip', $result['name']);
		// The expense of the fixture has no receipt file
		$this->assertContains('receipt_missing', array_column($result['warnings'], 'code'));

		$path = tempnam(sys_get_temp_dir(), 'datev');
		file_put_contents($path, $result['content']);
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($path));
		$csv = (string)$zip->getFromName('EXTF_Buchungsstapel_' . date('Y') . '-Jahr.csv');
		$inner = (string)$zip->getFromName('Belegbilder_' . date('Y') . '-Jahr.zip');
		$zip->close();
		$this->assertNotSame('', $csv);
		file_put_contents($path, $inner);
		$this->assertTrue($zip->open($path));
		$xml = (string)$zip->getFromName('document.xml');
		$this->assertSame(3, $zip->numFiles, 'document.xml and the PDFs of both invoices');
		$zip->close();
		unlink($path);

		preg_match_all('/guid="([0-9A-F-]{36})"/', $xml, $m);
		$this->assertCount(2, $m[1]);
		$links = [];
		foreach (array_slice(self::rows($csv), 2) as $row) {
			if ($row[19] !== '') {
				$links[] = $row[19];
			}
		}
		$this->assertCount(2, $links, 'both invoice bookings link to their PDF');
		foreach ($m[1] as $guid) {
			$this->assertContains('BEDI "' . $guid . '"', $links);
		}
		// A second export uses the same GUIDs
		$again = $service->export(self::USER, $this->companyId, 'datev', (int)date('Y'), 'year', true);
		$this->assertSame(1, preg_match('/BEDI ""' . $m[1][0] . '""/', mb_convert_encoding($this->csvOf($again['content']), 'UTF-8', 'Windows-1252')));
	}

	private function csvOf(string $zipContent): string {
		$path = tempnam(sys_get_temp_dir(), 'datev');
		file_put_contents($path, $zipContent);
		$zip = new \ZipArchive();
		$zip->open($path);
		$csv = (string)$zip->getFromIndex(0);
		$zip->close();
		unlink($path);
		return $csv;
	}
}
