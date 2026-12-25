<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Listener\ReceiptAiListener;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\ExpenseImportService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Service\ReceiptScanService;
use OCA\Faktura\Vendor\Dompdf\Dompdf;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\TestCase;

final class ExpenseServiceTest extends TestCase {
	private const TABLES = ['faktura_expense_lines', 'faktura_expenses', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-expense-test';

	private ExpenseService $expenses;
	private int $companyId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->expenses = Server::get(ExpenseService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'iban' => 'AT611904300234573201',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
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
		foreach (['Faktura', 'receipt-test.pdf', 'receipt-learn.pdf', 'einvoice-test.xml', 'Belege-Import'] as $name) {
			if ($folder->nodeExists($name)) {
				$folder->get($name)->delete();
			}
		}
	}

	/** Several browser tabs or users at once: the purchase is taken back only once */
	public function testConcurrentReversalsReverseOnce(): void {
		$id = (int)$this->expenses->create(self::USER, $this->companyId, $this->input())->getId();
		$this->expenses->book(self::USER, $this->companyId, $id);
		$procs = [];
		$pipes = [];
		for ($i = 0; $i < 6; $i++) {
			$procs[$i] = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/reverse-expense.php', self::USER, (string)$this->companyId, (string)$id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
		}
		$reversed = 0;
		foreach ($procs as $i => $proc) {
			stream_get_contents($pipes[$i][1]);
			$error = stream_get_contents($pipes[$i][2]);
			if (proc_close($proc) === 0) {
				$reversed++;
			} else {
				self::assertMatchesRegularExpression('/already been reversed|database is locked/', $error);
			}
		}
		self::assertSame(1, $reversed);
		self::assertSame(1, Server::get(ExpenseMapper::class)->countReversals($this->companyId, $id));
	}

	/** Somebody saves the draft while its receipt is copied: what was not seen is not booked */
	public function testBookRefusesADraftThatWasChangedMeanwhile(): void {
		Server::get(IRootFolder::class)->getUserFolder(self::USER)->newFile('receipt-test.pdf', '%PDF-1.4');
		$id = (int)$this->expenses->create(self::USER, $this->companyId, $this->input(['filePath' => '/receipt-test.pdf']))->getId();
		$export = $this->createMock(DocumentExportService::class);
		$export->expects(self::once())->method('storeNew')->willReturnCallback(function (mixed ...$file) use ($id): File {
			$this->expenses->update(self::USER, $this->companyId, $id, $this->input(['lines' => [['category' => 'office', 'description' => 'Papier', 'amount' => '1800.00', 'vatRate' => '20']]]));
			return Server::get(DocumentExportService::class)->storeNew(...$file);
		});
		$slow = clone $this->expenses;
		(new \ReflectionProperty(ExpenseService::class, 'export'))->setValue($slow, $export);
		try {
			$slow->book(self::USER, $this->companyId, $id);
			self::fail('Booked although it was changed');
		} catch (FinalizationException $e) {
			self::assertSame('changed', $e->reason);
		}
		$booked = $this->expenses->book(self::USER, $this->companyId, $id);
		self::assertSame(['booked', 180000], [$booked->getStatus(), $booked->getGrossTotal()]);
	}

	/** @param callable(): mixed $action */
	private function assertChanged(callable $action): void {
		try {
			$action();
			self::fail('Not refused');
		} catch (FinalizationException $e) {
			self::assertSame('changed', $e->reason);
		}
	}

	/** Two windows with the same draft */
	public function testRevisionPreventsLostUpdates(): void {
		$draft = $this->expenses->create(self::USER, $this->companyId, $this->input());
		$id = (int)$draft->getId();
		$read = fn (): array => $this->expenses->get(self::USER, $this->companyId, $id);
		$save = function (array $input) use ($id): void {
			$expense = $this->expenses->update(self::USER, $this->companyId, $id, $this->input($input));
			// A person needs longer than a test
			$expense->setUpdatedAt($expense->getCreatedAt() + 60);
			Server::get(ExpenseMapper::class)->update($expense);
		};
		$first = $read()['revision'];
		$save(['note' => 'Neu', 'revision' => $first]);
		$second = $read()['revision'];
		self::assertNotSame($first, $second);

		$this->assertChanged(fn () => $save(['note' => 'Alt', 'revision' => $first]));
		$this->assertChanged(fn () => $this->expenses->delete(self::USER, $this->companyId, $id, $first));
		$this->assertChanged(fn () => $this->expenses->book(self::USER, $this->companyId, $id, revision: $first));
		self::assertSame(['Neu', 'draft'], [$read()['expense']->getNote(), $read()['expense']->getStatus()]);

		// The answer was lost and the same is sent again: nothing to overwrite
		$save(['note' => 'Neu', 'revision' => $first]);
		self::assertSame($second, $read()['revision']);
		// What the app notes about a fixed cost is no change; without a revision everything works as before
		$expense = $read()['expense'];
		$expense->setFixedCostState('review');
		Server::get(ExpenseMapper::class)->update($expense);
		self::assertSame($second, $read()['revision']);
		$save(['note' => 'Neu']);
		self::assertSame('booked', $this->expenses->book(self::USER, $this->companyId, $id, revision: $second)->getStatus());
	}

	public function testImpossibleYearsAreRefused(): void {
		foreach (['0026-12-24', '2206-12-24'] as $date) {
			try {
				$this->expenses->create(self::USER, $this->companyId, $this->input(['receiptDate' => $date, 'paidOn' => $date]));
				self::fail('Accepted ' . $date);
			} catch (ValidationException $e) {
				self::assertSame(array_fill_keys(['receiptDate', 'paidOn'], 'The year must be between 1900 and 2100'), $e->errors);
			}
		}
		// An invoice received with such a date still becomes a draft, without the date
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER)->newFolder('Belege-Import');
		$xml = (string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml');
		$folder->newFile('typo.xml', (string)preg_replace('/(IssueDate>)\d{4}/', '${1}0026', $xml));
		$created = Server::get(ExpenseImportService::class)->importPaths(self::USER, $this->companyId, ['/Belege-Import'])['created'];
		$expense = $this->expenses->get(self::USER, $this->companyId, $created[0]['id'])['expense'];
		self::assertSame([null, 20613], [$expense->getReceiptDate(), $expense->getGrossTotal()]);
	}

	/** "1.200" may well mean one thousand two hundred, so it is not taken as 1.20 */
	public function testAmountWithThreeDecimalPlacesIsRefused(): void {
		foreach (['1.200', '1,200', '0.005'] as $amount) {
			try {
				$this->expenses->create(self::USER, $this->companyId, $this->input(['lines' => [['category' => 'office', 'amount' => $amount, 'vatRate' => '20']]]));
				self::fail('Accepted ' . $amount);
			} catch (ValidationException $e) {
				self::assertSame(['lines.0.amount' => 'At most 2 decimal places'], $e->errors);
			}
		}
	}

	/** @return array<string, mixed> */
	private function input(array $override = []): array {
		return $override + [
			'supplierName' => 'Büro & Co GmbH', 'receiptNumber' => 'R-77', 'receiptDate' => '2026-03-02', 'paidOn' => '2026-03-05',
			'paymentMethod' => 'card', 'amountsAreGross' => true,
			'lines' => [
				['category' => 'office', 'description' => 'Papier', 'amount' => '120.00', 'vatRate' => '20'],
				['category' => 'telecom', 'description' => 'Handy', 'amount' => '60.00', 'vatRate' => '20', 'privatePercent' => '50'],
			],
		];
	}

	public function testDraftTotalsAndUpdate(): void {
		$expense = $this->expenses->create(self::USER, $this->companyId, $this->input());
		$this->assertSame('draft', $expense->getStatus());
		$this->assertSame(15000, $expense->getNetTotal());
		$this->assertSame(3000, $expense->getTaxTotal());
		$this->assertSame(18000, $expense->getGrossTotal());
		// 20.00 + 50 % of 10.00
		$this->assertSame(2500, $expense->getDeductibleTax());

		$updated = $this->expenses->update(self::USER, $this->companyId, $expense->getId(), $this->input(['amountsAreGross' => false,
			'lines' => [['category' => 'goods', 'amount' => '100', 'vatRate' => '10']]]));
		$this->assertSame(11000, $updated->getGrossTotal());
		$this->assertCount(1, $this->expenses->get(self::USER, $this->companyId, $expense->getId())['lines']);
	}

	/** A request with only some fields must not empty the draft; an empty list still does. */
	public function testUpdateWithoutLinesKeepsThem(): void {
		// Entered net: the amounts must come back to the cent
		$id = $this->expenses->create(self::USER, $this->companyId, $this->input(['amountsAreGross' => false, 'lines' => [
			['category' => 'office', 'description' => 'Papier', 'amount' => '0.07', 'vatRate' => '20', 'deductible' => false],
			['category' => 'telecom', 'amount' => '33.33', 'vatRate' => '13', 'privatePercent' => '50'],
			['category' => 'goods', 'amount' => '-10.02', 'vatRate' => '10'],
		]]))->getId();
		$lines = fn (): array => array_map(static fn (ExpenseLine $l): array => array_diff_key($l->jsonSerialize(), ['id' => 0]),
			$this->expenses->get(self::USER, $this->companyId, $id)['lines']);
		$before = $lines();
		$input = $this->input(['note' => 'x']);
		unset($input['lines'], $input['amountsAreGross']);
		foreach ([$input, $input + ['lines' => null, 'amountsAreGross' => false]] as $partial) {
			$updated = $this->expenses->update(self::USER, $this->companyId, $id, $partial);
			self::assertSame('x', $updated->getNote());
			self::assertSame($before, $lines());
		}
		self::assertSame(0, $this->expenses->update(self::USER, $this->companyId, $id, $input + ['lines' => []])->getGrossTotal());
		self::assertSame([], $lines());
	}

	public function testValidation(): void {
		try {
			$this->expenses->create(self::USER, $this->companyId, $this->input(['paidOn' => '2026-02-30',
				'lines' => [['category' => 'nonsense', 'amount' => '1.234']]]));
			$this->fail('Expected validation error');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('paidOn', $e->errors);
			$this->assertArrayHasKey('lines.0.category', $e->errors);
			$this->assertArrayHasKey('lines.0.amount', $e->errors);
		}
	}

	public function testScanReceipt(): void {
		$scans = Server::get(ReceiptScanService::class);
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		$folder->newFile('einvoice-test.xml', (string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml'));
		$result = $scans->scan(self::USER, $this->companyId, '/einvoice-test.xml');
		$this->assertSame('done', $result['status']);
		$this->assertSame('2026-4711', $result['suggestion']['invoiceNumber'] ?? null);
		$this->assertCount(2, $result['suggestion']['lines'] ?? []);

		// PDF with a text layer: heuristic suggestion
		$dompdf = new Dompdf();
		$dompdf->loadHtml('<p>Elektro Huber GmbH</p><p>UID ATU87654321</p><p>Rechnung Nr. 2026/0815 vom 03.11.2026</p><p>USt 20 %: 211,47</p><p>Gesamtbetrag EUR 1.268,80</p>');
		$dompdf->render();
		$folder->newFile('receipt-test.pdf', (string)$dompdf->output());
		$result = $scans->scan(self::USER, $this->companyId, '/receipt-test.pdf');
		$this->assertSame('done', $result['status']);
		$this->assertSame('pdf_text', $result['suggestion']['format'] ?? null);
		$this->assertSame('1268.80', $result['suggestion']['total'] ?? null);
		$this->assertSame('20', $result['suggestion']['lines'][0]['vatRate'] ?? null);

		$folder->newFile('einvoice-test.txt', 'nothing here');
		$this->assertSame('none', $scans->scan(self::USER, $this->companyId, '/einvoice-test.txt')['status']);
		$folder->get('einvoice-test.txt')->delete();

		$this->expectException(ValidationException::class);
		$scans->scan(self::USER, $this->companyId, '/missing.xml');
	}

	public function testScanLearnsFromTheSuppliersLastExpense(): void {
		$checked = $this->expenses->create(self::USER, $this->companyId, $this->input([
			'supplierName' => 'Elektro Huber Handels GmbH', 'supplierVatId' => 'ATU87654321', 'receiptNumber' => '2026/0700',
		]));
		$this->expenses->book(self::USER, $this->companyId, $checked->getId());

		$dompdf = new Dompdf();
		$dompdf->loadHtml('<p>Herr</p><p>Max Muster</p><p>Ring 1</p><p>1010 Wien</p><p>Rechnung Nr. 2026/0815 vom 03.11.2026</p><p>Gesamtbetrag EUR 90,00</p><p>Elektro Huber GmbH, UID ATU87654321</p>');
		$dompdf->render();
		Server::get(IRootFolder::class)->getUserFolder(self::USER)->newFile('receipt-learn.pdf', (string)$dompdf->output());
		$s = Server::get(ReceiptScanService::class)->scan(self::USER, $this->companyId, '/receipt-learn.pdf')['suggestion'];

		$this->assertSame('Elektro Huber Handels GmbH', $s['supplierName']);
		$this->assertContains('learned', $s['warnings']);
		// 120 € office + 60 € telecom (50 % private) last time: 90 € split 2:1
		$this->assertSame(['60.00', '30.00'], array_column($s['lines'], 'amount'));
		$this->assertSame(['office', 'telecom'], array_column($s['lines'], 'category'));
		$this->assertSame(['0', '50'], array_column($s['lines'], 'privatePercent'));
	}

	public function testAssistantAnswerFillsAnUntouchedDraftOnly(): void {
		$draft = $this->expenses->create(self::USER, $this->companyId, ['supplierName' => 'Herr', 'receiptNumber' => '11.12.2026Rechnungsdatum', 'note' => 'From the inbox', 'lines' => []]);
		$answer = '{"supplierName": "Hutchison Drei Austria GmbH", "supplierVatId": "ATU41029105", "invoiceNumber": "81654058", "issueDate": "2026-12-11", "total": "4.99", "lines": [{"description": "Hörbi 60", "amount": "4.99", "vatRate": "20"}]}';
		$event = function (int $expenseId) use ($answer): TaskSuccessfulEvent {
			$task = new Task('core:text2text', ['input' => "x\n<document>\nHerr\n</document>"], 'faktura', self::USER, ReceiptScanService::DRAFT_TASK . $this->companyId . ':' . $expenseId);
			$task->setStatus(Task::STATUS_SUCCESSFUL);
			$task->setOutput(['output' => $answer]);
			return new TaskSuccessfulEvent($task);
		};
		$seen = $this->expenses->get(self::USER, $this->companyId, (int)$draft->getId())['revision'];
		Server::get(ReceiptAiListener::class)->handle($event((int)$draft->getId()));

		$filled = $this->expenses->get(self::USER, $this->companyId, (int)$draft->getId());
		$this->assertSame('Hutchison Drei Austria GmbH', $filled['expense']->getSupplierName());
		$this->assertSame('81654058', $filled['expense']->getReceiptNumber());
		$this->assertSame('From the inbox', $filled['expense']->getNote());
		$this->assertSame(499, $filled['expense']->getGrossTotal());
		$this->assertSame($filled['expense']->getCreatedAt(), $filled['expense']->getUpdatedAt(), 'still unchecked');
		// Somebody had opened the draft before: his input counts, but only what he has seen is booked
		$this->assertChanged(fn () => $this->expenses->book(self::USER, $this->companyId, (int)$draft->getId(), revision: $seen));
		$saved = $this->expenses->update(self::USER, $this->companyId, (int)$draft->getId(), ['supplierName' => 'Drei', 'lines' => [], 'revision' => $seen]);
		$this->assertSame('Drei', $saved->getSupplierName());

		// Saved by a person later: the answer no longer applies
		$touched = $this->expenses->create(self::USER, $this->companyId, ['supplierName' => 'Eigener Name', 'lines' => []]);
		$touched->setUpdatedAt($touched->getCreatedAt() + 60);
		Server::get(ExpenseMapper::class)->update($touched);
		Server::get(ReceiptAiListener::class)->handle($event((int)$touched->getId()));
		$this->assertSame('Eigener Name', $this->expenses->get(self::USER, $this->companyId, (int)$touched->getId())['expense']->getSupplierName());
	}

	public function testImportFolderAndUpload(): void {
		$imports = Server::get(ExpenseImportService::class);
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER)->newFolder('Belege-Import');
		$folder->newFile('a-einvoice.xml', (string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml'));
		$folder->newFile('b-scan.png', "\x89PNG\r\n\x1a\n");
		$folder->newFile('c-notes.txt', 'not a receipt');

		$result = $imports->importPaths(self::USER, $this->companyId, ['/Belege-Import']);
		$this->assertSame(['a-einvoice.xml', 'b-scan.png'], array_column($result['created'], 'name'));
		$this->assertSame('ubl', $result['created'][0]['format']);
		$this->assertSame(20613, $result['created'][0]['grossTotal']);
		$this->assertSame('Bürobedarf Nord GmbH', $result['created'][0]['supplierName']);
		$draft = $this->expenses->get(self::USER, $this->companyId, $result['created'][0]['id']);
		$this->assertSame('2026-4711', $draft['expense']->getReceiptNumber());
		$this->assertSame('a-einvoice.xml', $draft['fileName']);

		// Second run: nothing new
		$again = $imports->importPaths(self::USER, $this->companyId, ['/Belege-Import']);
		$this->assertSame([], $again['created']);
		$this->assertSame(['already_imported', 'already_imported'], array_column($again['skipped'], 'reason'));

		// Same invoice under another name: imported, but flagged
		$folder->newFile('d-copy.xml', (string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml'));
		$copy = $imports->importPaths(self::USER, $this->companyId, ['/Belege-Import/d-copy.xml']);
		$this->assertSame(['duplicate'], $copy['created'][0]['warnings']);

		$upload = $imports->upload(self::USER, $this->companyId, '../evil/Rechnung.xml', (string)file_get_contents(dirname(__DIR__, 2) . '/Fixtures/einvoice/ubl-invoice.xml'));
		$this->assertSame('Rechnung.xml', $upload['created'][0]['name']);
		$this->assertTrue(Server::get(IRootFolder::class)->getUserFolder(self::USER)->nodeExists('Faktura/Eingang/Rechnung.xml'));
	}

	public function testBookArchivesReceiptAndFreezes(): void {
		$userFolder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		$userFolder->newFile('receipt-test.pdf', '%PDF-1.4 receipt');
		$expense = $this->expenses->create(self::USER, $this->companyId, $this->input(['filePath' => '/receipt-test.pdf']));

		$booked = $this->expenses->book(self::USER, $this->companyId, $expense->getId());
		$this->assertSame('booked', $booked->getStatus());
		$this->assertMatchesRegularExpression('/^AB-\d{4}-0001$/', (string)$booked->getNumber());
		$this->assertSame(64, strlen((string)$booked->getContentHash()));

		$archived = Server::get(DocumentExportService::class)->archivedFile($this->companyId, $booked->getFileId());
		$this->assertNotNull($archived, 'receipt copied into the archive');
		$this->assertSame('%PDF-1.4 receipt', $archived->getContent());
		$this->assertStringContainsString('/Belege/', $archived->getPath());

		$actions = array_map(fn ($e) => $e->getAction(), Server::get(AuditLogEntryMapper::class)->findByEntity($this->companyId, 'expense', $expense->getId()));
		$this->assertContains('book', $actions);

		$this->expectException(FinalizationException::class);
		$this->expenses->update(self::USER, $this->companyId, $expense->getId(), $this->input());
	}

	public function testBookRequiresData(): void {
		$expense = $this->expenses->create(self::USER, $this->companyId, ['supplierName' => '', 'lines' => []]);
		try {
			$this->expenses->book(self::USER, $this->companyId, $expense->getId());
			$this->fail('Expected missing data');
		} catch (FinalizationException $e) {
			$this->assertSame(['supplierName', 'receiptDate', 'paidOn', 'lines'], $e->fields);
		}
	}

	public function testReverse(): void {
		$expense = $this->expenses->create(self::USER, $this->companyId, $this->input());
		$this->expenses->book(self::USER, $this->companyId, $expense->getId());
		$reversal = $this->expenses->reverse(self::USER, $this->companyId, $expense->getId(), '2026-04-01');
		$this->assertSame(-18000, $reversal->getGrossTotal());
		$this->assertSame(-2500, $reversal->getDeductibleTax());
		$this->assertSame('2026-04-01', substr((string)$reversal->getPaidOn(), 0, 10));
		$this->assertSame($expense->getId(), $reversal->getReversesId());
		$this->assertCount(2, $this->expenses->get(self::USER, $this->companyId, $reversal->getId())['lines']);

		$this->expectException(FinalizationException::class);
		$this->expenses->reverse(self::USER, $this->companyId, $expense->getId());
	}

	/** The VAT return of a month before the receipt, or before the payment, must not change. */
	public function testReversalIsNotDatedBeforeTheExpenseOrInTheFuture(): void {
		$day = static fn (int $days): string => (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Vienna')))->modify($days . ' days')->format('Y-m-d');
		$book = function (string $receipt, string $paid): int {
			$id = (int)$this->expenses->create(self::USER, $this->companyId, $this->input(['receiptDate' => $receipt, 'paidOn' => $paid]))->getId();
			$this->expenses->book(self::USER, $this->companyId, $id);
			return $id;
		};
		// receipt, payment, refused, first day, default
		foreach ([
			[-20, -30, [-30, -21, 1], -20, 0],
			[-30, -20, [-30, -21, 1], -20, 0],
			// A day in the future, often mistyped, does not hold up the reversal
			[5, -3, [-4, 1, 5], -3, 0],
			[-3, 5, [-4, 1, 5], -3, 0],
			[5, 6, [-1, 1, 5], 0, 0],
		] as [$receipt, $paid, $refused, $first, $default]) {
			$id = $book($day($receipt), $day($paid));
			foreach ($refused as $date) {
				try {
					$this->expenses->reverse(self::USER, $this->companyId, $id, $day($date));
					$this->fail('Accepted ' . $date);
				} catch (ValidationException $e) {
					$this->assertSame(['date'], array_keys($e->errors));
				}
			}
			$this->assertSame([null, $day($first)], array_values(array_intersect_key($this->expenses->get(self::USER, $this->companyId, $id), ['reversedBy' => 1, 'reversibleFrom' => 1])));
			$reversal = $this->expenses->reverse(self::USER, $this->companyId, $id);
			$this->assertSame($day($default), substr((string)$reversal->getPaidOn(), 0, 10));

			$original = $this->expenses->get(self::USER, $this->companyId, $id);
			$this->assertSame([['id' => $reversal->getId(), 'number' => $reversal->getNumber()], null], [$original['reversedBy'], $original['reversibleFrom']]);
			$this->assertNull($this->expenses->get(self::USER, $this->companyId, $reversal->getId())['reversibleFrom']);

			$id = $book($day($receipt), $day($paid));
			$this->assertSame($day($first), substr((string)$this->expenses->reverse(self::USER, $this->companyId, $id, $day($first))->getPaidOn(), 0, 10));
		}
	}

	public function testCategoriesCarryFormField(): void {
		$categories = array_column($this->expenses->categories(self::USER, $this->companyId), 'formField', 'key');
		$this->assertStringStartsWith('9230', $categories['office']);
		$this->assertStringStartsWith('9160', $categories['travel']);
	}

	public function testInputTaxOfCarsIsOnlyDeductedInAustriaWhenSaidSo(): void {
		$line = ['category' => 'vehicle', 'amount' => '120', 'vatRate' => '20'];
		self::assertSame(0, $this->expenses->create(self::USER, $this->companyId, $this->input(['lines' => [$line]]))->getDeductibleTax());
		self::assertSame(2000, $this->expenses->create(self::USER, $this->companyId, $this->input(['lines' => [$line + ['deductible' => true]]]))->getDeductibleTax());
		$laws = array_column($this->expenses->categories(self::USER, $this->companyId), 'noInputTaxLaw', 'key');
		self::assertSame(['vehicle'], array_keys(array_filter($laws)));
	}

	public function testTravelAllowanceLines(): void {
		$result = $this->expenses->travelAllowance(self::USER, $this->companyId, '2026-12-01T07:30', '2026-12-01T16:45', 370, 'Wien – Linz – Wien', 'Kunde');
		$this->assertSame(['185.00', '25.00'], array_column($result['lines'], 'amount'));
		$this->assertSame('travel', $result['lines'][0]['category']);
		$this->assertStringContainsString('370 km × 0,50', $result['lines'][0]['description']);

		$this->expectException(ValidationException::class);
		$this->expenses->travelAllowance(self::USER, $this->companyId, '2026-12-02T07:30', '2026-12-01T16:45', 0, '', '');
	}

	public function testAReversedExpenseIsNoDuplicate(): void {
		$wrong = $this->expenses->create(self::USER, $this->companyId, $this->input());
		$this->expenses->book(self::USER, $this->companyId, $wrong->getId());
		$again = $this->expenses->create(self::USER, $this->companyId, $this->input());
		$this->assertTrue($this->expenses->get(self::USER, $this->companyId, $again->getId())['duplicate']);
		$this->expenses->reverse(self::USER, $this->companyId, $wrong->getId());
		$this->assertFalse($this->expenses->get(self::USER, $this->companyId, $again->getId())['duplicate']);
	}

	/** Input tax is taken back on the day of the reversal, but never before the receipt counted. */
	public function testReversalTakesInputTaxBackWhereItWasClaimed(): void {
		$today = LocalDate::today(Server::get(\OCP\AppFramework\Utility\ITimeFactory::class));
		$day = static fn (string $days): string => (new \DateTimeImmutable($today))->modify($days)->format('Y-m-d');
		$mapper = Server::get(\OCA\Faktura\Db\ExpenseMapper::class);
		$tax = fn (string $on): int => array_sum(array_map(static fn ($e): int => $e->getDeductibleTax(), $mapper->findForInputTax($this->companyId, $on, LocalDate::dayAfter($on))));
		$reversed = function (string $receipt, string $paid): void {
			$id = (int)$this->expenses->create(self::USER, $this->companyId, $this->input(['receiptDate' => $receipt, 'paidOn' => $paid]))->getId();
			$this->expenses->book(self::USER, $this->companyId, $id);
			$this->expenses->reverse(self::USER, $this->companyId, $id);
		};
		// Received, to be paid next month, cancelled today
		$reversed($day('-40 days'), $day('+30 days'));
		$claimed = $tax($day('-40 days'));
		self::assertGreaterThan(0, $claimed);
		self::assertSame([-$claimed, 0], [$tax($today), $tax($day('+30 days'))]);
		// Receipt date mistyped by a year: nothing was claimed until then, so nothing is taken back before
		$reversed($day('+365 days'), $day('-1 day'));
		self::assertSame([-$claimed, 0], [$tax($today), $tax($day('+365 days'))]);
	}
}
