<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupRestorer;
use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Backup\BackupWriter;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\InboxSourceMapper;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\BackupService;
use OCA\Faktura\Service\CashBookService;
use OCA\Faktura\Service\ChangedFigures;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentFinalizer;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\InboxService;
use OCA\Faktura\Service\PaymentService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** Backup, restore as a new company, compare. */
final class BackupRestoreTest extends TestCase {
	private const USER = 'faktura-restore-test';
	private const OTHER = 'faktura-restore-other';

	private int $companyId;
	/** @var list<int> */
	private array $restored = [];
	private Folder $files;
	/** @var list<string> */
	private array $temp = [];

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::USER, self::OTHER] as $user) {
			if (!$users->userExists($user)) {
				$users->createUser($user, 'Test-Password-' . bin2hex(random_bytes(8)));
			}
		}
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Restore Test e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'iban' => 'AT611904300234573201',
			'email' => 'office@restore.example', 'phone' => '+43 1 234567', 'currency' => 'EUR',
		])->getId();
		$this->files = Server::get(IRootFolder::class)->getUserFolder(self::USER);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ([$this->companyId, ...$this->restored] as $id) {
			foreach (array_keys(BackupTables::TABLES) as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
		}
		foreach ([self::USER, self::OTHER] as $user) {
			$folder = Server::get(IRootFolder::class)->getUserFolder($user);
			foreach ($folder->getDirectoryListing() as $node) {
				if (str_starts_with($node->getName(), 'Faktura')) {
					$node->delete();
				}
			}
		}
		foreach ($this->temp as $path) {
			@unlink($path);
		}
	}

	private function finalizedInvoice(): Document {
		$cu = new Customer();
		$cu->setCompanyId($this->companyId);
		$cu->setCustomerNumber('K-1');
		$cu->setKind('business');
		$cu->setName('Beispiel GmbH');
		$cu->setStreet('Ring 5');
		$cu->setPostalCode('80331');
		$cu->setCity('München');
		$cu->setCountryCode('DE');
		$cu->setCreatedAt(time());
		$cu->setUpdatedAt(time());
		$cu = Server::get(CustomerMapper::class)->insert($cu);

		$d = new Document();
		$d->setCompanyId($this->companyId);
		$d->setType('invoice');
		$d->setStatus('draft');
		$d->setCustomerId($cu->getId());
		$d->setIssueDate('2026-12-09');
		$d->setServiceDateFrom('2026-12-01');
		$d->setServiceDateTo('2026-12-01');
		$d->setDueDate('2026-12-23');
		$d->setCurrency('EUR');
		$d->setCountryCode('AT');
		$d->setLanguage('de');
		$d->setCreatedAt(time());
		$d->setUpdatedAt(time());
		$d = Server::get(DocumentMapper::class)->insert($d);

		$l = new DocumentLine();
		$l->setCompanyId($this->companyId);
		$l->setDocumentId($d->getId());
		$l->setPosition(1);
		$l->setName('Beratung');
		$l->setQuantityE6(ScaledDecimal::toInt('7.5'));
		$l->setUnitCode('HUR');
		$l->setUnitPriceE6(ScaledDecimal::toInt('95'));
		$l->setVatCategory('S');
		$l->setVatRateE6(ScaledDecimal::toInt('20'));
		Server::get(DocumentLineMapper::class)->insert($l);

		$doc = Server::get(DocumentFinalizer::class)->finalize($this->companyId, $d->getId(), self::USER);
		Server::get(DocumentExportService::class)->export($this->companyId, $doc->getId(), self::USER);
		return $doc;
	}

	private function backup(): string {
		$result = Server::get(BackupWriter::class)->write($this->companyId, self::USER);
		$this->temp[] = $result['path'];
		return $result['path'];
	}

	private function restore(string $zip, string $user): array {
		$result = Server::get(BackupRestorer::class)->restore($zip, $user, (string)hash_file('sha256', $zip));
		$this->restored[] = $result['companyId'];
		return $result;
	}

	public function testRestoreKeepsDocumentsFilesAndAuditChain(): void {
		$invoice = $this->finalizedInvoice();
		Server::get(PaymentService::class)->record($this->companyId, $invoice->getId(), 5000, '2026-12-10', 'transfer', 'Teilzahlung', null, self::USER, requestId: 'run-1');
		$draft = Server::get(DocumentService::class)->derive(self::USER, $this->companyId, $invoice->getId(), 'credit_note');
		$credit = Server::get(DocumentFinalizer::class)->finalize($this->companyId, $draft->getId(), self::USER);
		$zip = $this->backup();

		$inspect = Server::get(BackupRestorer::class)->inspect($zip, self::OTHER);
		self::assertTrue($inspect['ok'], implode(', ', $inspect['errors']));
		self::assertSame('Faktura', $inspect['folder']);
		self::assertSame([], $inspect['missingUsers']);

		$result = $this->restore($zip, self::OTHER);
		$newId = $result['companyId'];
		self::assertNotSame($this->companyId, $newId);
		self::assertSame('Faktura', $result['folder']);
		self::assertSame('Restore Test e.U.', $result['name']);

		$company = Server::get(CompanyMapper::class)->find($newId);
		self::assertSame(self::OTHER, $company->getArchiveUserId());
		$roles = [];
		foreach (Server::get(CompanyUserMapper::class)->findByCompany($newId) as $m) {
			$roles[$m->getUserId()] = $m->getRole();
		}
		self::assertSame(['faktura-restore-test' => 'owner', 'faktura-restore-other' => 'owner'], $roles);

		$docs = Server::get(DocumentMapper::class);
		$old = [$docs->findInCompany($this->companyId, $invoice->getId()), $docs->findInCompany($this->companyId, $credit->getId())];
		$new = [];
		foreach ($old as $o) {
			$match = array_values(array_filter($docs->findAllInCompany($newId), static fn (Document $d) => $d->getNumber() === $o->getNumber()));
			self::assertCount(1, $match, (string)$o->getNumber());
			$n = $match[0];
			self::assertSame($o->getContentHash(), $n->getContentHash());
			self::assertSame($o->getGrossTotal(), $n->getGrossTotal());
			self::assertSame($o->getStatus(), $n->getStatus());
			self::assertSame($o->getCustomerSnapshot(), $n->getCustomerSnapshot());
			$new[] = $n;
		}
		// References point to the new rows
		self::assertSame($new[0]->getId(), $new[1]->getReferencedDocumentId());
		self::assertNotSame($old[0]->getCustomerId(), $new[0]->getCustomerId());
		$payments = Server::get(PaymentMapper::class)->findByDocument($newId, $new[0]->getId());
		self::assertCount(1, $payments);
		self::assertSame(5000, $payments[0]->getAmount());
		self::assertSame('run-1', $payments[0]->getRequestKey());
		self::assertCount(1, Server::get(DocumentLineMapper::class)->findByDocument($newId, $new[0]->getId()));

		// The archived PDF is in the restoring user's files, byte for byte
		$pdf = Server::get(IRootFolder::class)->getUserFolder(self::OTHER)->getFirstNodeById((int)$new[0]->getPdfFileId());
		self::assertInstanceOf(File::class, $pdf);
		$original = $this->files->getFirstNodeById((int)$old[0]->getPdfFileId());
		self::assertInstanceOf(File::class, $original);
		self::assertSame(hash('sha256', $original->getContent()), hash('sha256', $pdf->getContent()));
		self::assertStringStartsWith('/' . self::OTHER . '/files/Faktura/Rechnungen/', $pdf->getPath());

		// The audit chain verifies and ends with the restore
		self::assertNull(Server::get(AuditLogService::class)->verify($newId));
		$latest = Server::get(AuditLogEntryMapper::class)->findLatest($newId);
		self::assertSame('restore', $latest->getAction());
		self::assertSame($this->companyId, json_decode((string)$latest->getPayload(), true)['originalCompanyId']);

		// Numbering continues
		$next = Server::get(DocumentService::class)->create(self::OTHER, $newId, [
			'type' => 'invoice', 'customerId' => $new[0]->getCustomerId(),
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'HUR', 'unitPrice' => '95', 'vatRateKey' => 'standard']],
		]);
		$next = Server::get(DocumentFinalizer::class)->finalize($newId, $next->getId(), self::OTHER);
		self::assertNotSame($new[0]->getNumber(), $next->getNumber());
		self::assertNull(Server::get(AuditLogService::class)->verify($newId));

		// A backup of the restored company restores again, chain intact
		$originalId = $this->companyId;
		$this->companyId = $newId;
		$zip = $this->backup();
		$this->companyId = $originalId;
		$again = $this->restore($zip, self::OTHER);
		self::assertSame('Faktura (wiederhergestellt)', $again['folder']);
		self::assertNull(Server::get(AuditLogService::class)->verify($again['companyId']));
	}

	/** Customers get new ids, their debtor accounts and what is known about earlier exports stay. */
	public function testTheAccountingExportOfARestoredBackupIsTheSame(): void {
		$invoice = $this->finalizedInvoice();
		$other = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Zweite GmbH', 'countryCode' => 'AT', 'street' => 'Weg 1', 'postalCode' => '1010', 'city' => 'Wien']);
		$documents = Server::get(DocumentService::class);
		$discounted = (int)$documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $other->getId(), 'issueDate' => '2026-12-10', 'discountPercent' => '2', 'discountDays' => 14,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'HUR', 'unitPrice' => '95', 'vatRateKey' => 'standard']],
		])->getId();
		$documents->finalize(self::USER, $this->companyId, $discounted);
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $discounted, ['amount' => '111.72', 'paidOn' => '2026-12-12', 'withDiscount' => true]);
		Server::get(PaymentService::class)->record($this->companyId, $invoice->getId(), 5000, '2026-12-10', 'transfer', null, null, self::USER);
		$service = Server::get(AccountingExportService::class);
		$service->updateSettings(self::USER, $this->companyId, ['chart' => 'EKR', 'personalDebtors' => true, 'firstDebtorAccount' => '20001']);
		$before = $service->export(self::USER, $this->companyId, 'rzl', 2026, '12');
		self::assertStringContainsString('20001', $before['content']);
		self::assertStringContainsString('20002', $before['content']);

		$restored = $this->restore($this->backup(), self::USER)['companyId'];
		$after = $service->export(self::USER, $restored, 'rzl', 2026, '12');
		self::assertSame($before['content'], $after['content']);
		// Two invoices, two payments and the cash discount
		self::assertSame(5, $after['count']);
		self::assertStringContainsString('Skonto', $after['content']);
	}

	/** A backup from before the rule that a credit note takes a cash discount back */
	public function testStoredAmountsOfOldCreditNotesAreCorrected(): void {
		$invoice = $this->finalizedInvoice();
		Server::get(PaymentService::class)->record($this->companyId, $invoice->getId(), 83790, '2026-12-10', 'transfer', null, null, self::USER, discount: 1710);
		$documents = Server::get(DocumentService::class);
		$credit = $documents->finalize(self::USER, $this->companyId, (int)$documents->derive(self::USER, $this->companyId, (int)$invoice->getId(), 'credit_note')->getId());
		self::assertSame([85500, 1710], [$credit->getGrossTotal(), $credit->getPaidTotal()]);
		$credit->setPaidTotal(0);
		$credit->setPaymentStatus('open');
		$mapper = Server::get(DocumentMapper::class);
		$mapper->update($credit);

		$restored = $this->restore($this->backup(), self::USER)['companyId'];
		$new = array_values(array_filter($mapper->findAllInCompany($restored), static fn (Document $d): bool => $d->getType() === 'credit_note'));
		self::assertSame([1710, 'partial'], [$new[0]->getPaidTotal(), $new[0]->getPaymentStatus()]);
	}

	/** The reports then name the periods whose figures are calculated in another way since 0.13. */
	public function testABackupOfVersion012BringsItsOldFiguresAlong(): void {
		$changedAt = fn (string $zip): ?int => Server::get(CompanyMapper::class)->find($this->restore($zip, self::USER)['companyId'])->getFiguresChangedAt();
		self::assertNull($changedAt($this->backup()));

		$old = fn (string $version): string => $this->withoutFiguresChangedAt($this->backup(), $version);
		self::assertSame((int)strtotime('2026-12-20T10:00:00Z') + 1, $changedAt($old('0.12.0')));

		$config = Server::get(IAppConfig::class);
		$since = $config->getValueInt('faktura', ChangedFigures::SINCE);
		try {
			$config->deleteKey('faktura', ChangedFigures::SINCE);
			self::assertNull($changedAt($old('0.13.0')), 'never updated');
			$config->setValueInt('faktura', ChangedFigures::SINCE, 1000);
			self::assertSame(1000, $changedAt($old('0.13.0')));
		} finally {
			$config->setValueInt('faktura', ChangedFigures::SINCE, $since);
		}

		$mapper = Server::get(CompanyMapper::class);
		$company = $mapper->find($this->companyId);
		$company->setFiguresChangedAt(2000);
		$mapper->update($company);
		self::assertSame(2000, $changedAt($this->backup()));
	}

	/** As if an earlier version had written the backup */
	private function withoutFiguresChangedAt(string $path, string $version): string {
		$zip = new ZipArchive();
		$zip->open($path);
		$manifest = json_decode((string)$zip->getFromName('manifest.json'), true);
		$name = $manifest['tables']['faktura_companies']['json'];
		$rows = json_decode((string)$zip->getFromName($name), true);
		unset($rows[0]['figures_changed_at']);
		$content = (string)json_encode($rows);
		$zip->addFromString($name, $content);
		$manifest['sha256'][$name] = hash('sha256', $content);
		$manifest['app']['version'] = $version;
		$manifest['createdAt'] = '2026-12-20T10:00:00Z';
		$zip->addFromString('manifest.json', (string)json_encode($manifest));
		$zip->close();
		return $path;
	}

	public function testRestoredCashBookIsCompleteAndIntact(): void {
		$cashBook = Server::get(CashBookService::class);
		$last = (new \DateTimeImmutable('first day of last month'))->format('Y-m');
		$cashBook->start(self::USER, $this->companyId, ['startDate' => $last . '-01', 'openingBalance' => '100']);
		$invoice = $this->finalizedInvoice();
		$payment = Server::get(PaymentService::class)->record($this->companyId, $invoice->getId(), 5000, $last . '-10', 'cash', null, null, self::USER);
		Server::get(PaymentService::class)->reverse(self::USER, $this->companyId, $invoice->getId(), (int)$payment->getId(), null, 'Tippfehler');
		$cashBook->count(self::USER, $this->companyId, ['date' => $last . '-11', 'counted' => '90', 'bookAs' => 'difference']);
		$before = $cashBook->close(self::USER, $this->companyId, $last);

		$newId = $this->restore($this->backup(), self::OTHER)['companyId'];
		$after = $cashBook->month(self::OTHER, $newId, $last);
		self::assertTrue($after['intact']);
		self::assertTrue($after['complete']);
		self::assertSame(9000, $after['closingBalance']);
		foreach (['number', 'amount', 'balance', 'reversed', 'text'] as $column) {
			self::assertSame(array_column($before['entries'], $column), array_column($after['entries'], $column));
		}
		// Reversal and payment point to the new rows
		self::assertSame($after['entries'][0]['id'], $after['entries'][1]['reversesId']);
		self::assertNotSame($before['entries'][0]['documentId'], $after['entries'][0]['documentId']);
		self::assertSame($cashBook->pdf(self::USER, $this->companyId, $last)['content'], $cashBook->pdf(self::OTHER, $newId, $last)['content']);
		$cashBook->add(self::OTHER, $newId, ['type' => 'private_deposit', 'amount' => '1']);
	}

	/** A restored folder source must never read the files of the user it belonged to. */
	public function testRestoredInboxSourcesBelongToTheRestoringUser(): void {
		$this->files->newFolder('Faktura-Privat')->newFile('privat.pdf', '%PDF-1.4 private');
		$inbox = Server::get(InboxService::class);
		$inbox->create(self::USER, $this->companyId, ['type' => 'folder', 'name' => 'Belege', 'settings' => ['path' => 'Faktura-Privat']]);

		$newId = $this->restore($this->backup(), self::OTHER)['companyId'];
		$sources = Server::get(InboxSourceMapper::class)->findAllInCompany($newId);
		self::assertCount(1, $sources);
		$inbox->runNow(self::OTHER, $newId, (int)$sources[0]->getId());

		self::assertCount(0, Server::get(ExpenseMapper::class)->findAllInCompany($newId));
		self::assertSame(self::OTHER, $sources[0]->getUserId());
		self::assertFalse((bool)$sources[0]->getEnabled());
	}

	public function testDamagedBackupIsRejectedAndNothingIsCreated(): void {
		$this->finalizedInvoice();
		$zip = $this->backup();
		$z = new ZipArchive();
		$z->open($zip);
		$z->addFromString('data/documents.json', '[]');
		$z->close();
		$before = count(Server::get(CompanyMapper::class)->findAllIds());
		try {
			$this->restore($zip, self::OTHER);
			self::fail('Damaged backup restored');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('file', $e->errors);
		}
		self::assertSame($before, count(Server::get(CompanyMapper::class)->findAllIds()));
		self::assertFalse(Server::get(IRootFolder::class)->getUserFolder(self::OTHER)->nodeExists('Faktura'));
	}

	public function testRestoreFromUserFilesViaService(): void {
		$this->finalizedInvoice();
		$zip = $this->backup();
		$this->files->newFolder('Faktura-Upload')->newFile('backup.zip', (string)file_get_contents($zip));
		$service = Server::get(BackupService::class);
		$check = $service->inspectRestore(self::USER, 'Faktura-Upload/backup.zip');
		self::assertTrue($check['ok']);
		// The original company still uses "Faktura"
		self::assertSame('Faktura (wiederhergestellt)', $check['folder']);
		$result = $service->restore(self::USER, 'Faktura-Upload/backup.zip');
		$this->restored[] = $result['companyId'];
		self::assertSame('Faktura (wiederhergestellt)', Server::get(CompanyMapper::class)->find($result['companyId'])->getReceiptsFolder());
		self::assertTrue($this->files->nodeExists('Faktura (wiederhergestellt)/Rechnungen'));

		$this->expectException(ValidationException::class);
		$service->inspectRestore(self::USER, 'Faktura-Upload/missing.zip');
	}
}
