<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Backup\BackupTables;
use OCA\Faktura\Backup\BackupVerifier;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Customer;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\BackupService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentFinalizer;
use OCA\Faktura\Service\LockService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** Backup export against the real database and files. */
final class BackupServiceTest extends TestCase {
	private const USER = 'faktura-backup-test';
	private const OTHER = 'faktura-backup-other';

	private BackupService $backups;
	private int $companyId;
	private Folder $files;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::USER, self::OTHER] as $user) {
			if (!$users->userExists($user)) {
				$users->createUser($user, 'Test-Password-' . bin2hex(random_bytes(8)));
			}
		}
		$this->backups = Server::get(BackupService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Backup Test e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'iban' => 'AT611904300234573201',
			'email' => 'office@backup.example', 'phone' => '+43 1 234567', 'currency' => 'EUR',
		])->getId();
		$this->files = Server::get(IRootFolder::class)->getUserFolder(self::USER);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (array_keys(BackupTables::TABLES) as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($table === 'faktura_companies' ? 'id' : 'company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		foreach (['Faktura', 'Elsewhere'] as $name) {
			if ($this->files->nodeExists($name)) {
				$this->files->get($name)->delete();
			}
		}
	}

	private function finalizedInvoice(): Document {
		$cu = new Customer();
		$cu->setCompanyId($this->companyId);
		$cu->setCustomerNumber('K-1');
		$cu->setKind('business');
		$cu->setName('=Beispiel GmbH');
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

	public function testSettingsDefaultsAndValidation(): void {
		$view = $this->backups->get(self::USER, $this->companyId);
		self::assertSame(['enabled' => false, 'interval' => 'weekly', 'folder' => '', 'keep' => 12], $view['settings']);
		self::assertSame('Faktura/Sicherungen', $view['targetFolder']);
		self::assertSame([], $view['backups']);

		$view = $this->backups->save(self::USER, $this->companyId, ['enabled' => true, 'interval' => 'daily', 'folder' => '/Elsewhere/Backups/', 'keep' => '3']);
		self::assertSame(['enabled' => true, 'interval' => 'daily', 'folder' => 'Elsewhere/Backups', 'keep' => 3], $view['settings']);
		self::assertSame('Elsewhere/Backups', $view['targetFolder']);
		self::assertNotNull($view['nextRunAt']);

		try {
			$this->backups->save(self::USER, $this->companyId, ['folder' => '../other-user', 'interval' => 'hourly']);
			self::fail('Invalid settings accepted');
		} catch (ValidationException $e) {
			self::assertSame(['interval', 'folder'], array_keys($e->errors));
		}
	}

	public function testOnlyOwnersSeeBackups(): void {
		$this->expectException(ForbiddenException::class);
		$this->backups->get(self::OTHER, $this->companyId);
	}

	/** The file id comes from the request, so it must not reach any other file. */
	public function testOnlyListedBackupsAreVerified(): void {
		$own = $this->files->newFile('private.zip', 'PK');
		$foreign = Server::get(IRootFolder::class)->getUserFolder(self::OTHER)->newFile('private-other.zip', 'PK');
		try {
			foreach ([$own, $foreign] as $file) {
				try {
					$this->backups->verify(self::USER, $this->companyId, $file->getId());
					self::fail('Opened ' . $file->getName());
				} catch (DoesNotExistException) {
					self::addToAssertionCount(1);
				}
			}
		} finally {
			$own->delete();
			$foreign->delete();
		}
	}

	public function testBackupHoldsDataAndFilesAndVerifies(): void {
		$doc = $this->finalizedInvoice();
		$view = $this->backups->runNow(self::USER, $this->companyId);

		self::assertTrue($view['ok'], (string)$view['state']['lastError']);
		self::assertCount(1, $view['backups']);
		self::assertMatchesRegularExpression('#^Faktura/Sicherungen/Faktura-Sicherung-F' . $this->companyId . '-\d{4}-\d{2}-\d{2}_\d{6}\.zip$#', $view['state']['lastFile']);

		$check = $this->backups->verify(self::USER, $this->companyId, $view['backups'][0]['fileId']);
		self::assertTrue($check['ok'], implode(', ', $check['errors']));
		self::assertSame($this->companyId, $check['company']['id']);
		self::assertSame(2, $check['files']);

		$path = tempnam(sys_get_temp_dir(), 'fkb');
		file_put_contents($path, $this->files->get($view['state']['lastFile'])->getContent());
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path));
		$documents = json_decode((string)$zip->getFromName('data/documents.json'), true);
		self::assertSame($doc->getId(), $documents[0]['id']);
		self::assertSame('invoice', $documents[0]['type']);
		self::assertIsInt($documents[0]['gross_total']);
		$company = json_decode((string)$zip->getFromName('data/companies.json'), true);
		self::assertSame('Backup Test e.U.', $company[0]['name']);
		self::assertArrayHasKey('mail_secret', $company[0]);
		self::assertNull($company[0]['mail_secret']);
		self::assertStringContainsString("'=Beispiel GmbH", (string)$zip->getFromName('csv/customers.csv'));
		$index = json_decode((string)$zip->getFromName('files.json'), true);
		$pdf = array_values(array_filter($index, static fn ($f) => str_ends_with((string)($f['path'] ?? ''), '.pdf')));
		self::assertCount(1, $pdf);
		self::assertStringStartsWith('files/Faktura/Rechnungen/2026/', $pdf[0]['path']);
		self::assertSame(['faktura_documents#' . $doc->getId() . '.pdf_file_id'], $pdf[0]['references']);
		self::assertSame($pdf[0]['sha256'], hash('sha256', (string)$zip->getFromName($pdf[0]['path'])));
		$zip->close();

		// A changed file is detected
		$broken = tempnam(sys_get_temp_dir(), 'fkb');
		copy($path, $broken);
		$zip = new ZipArchive();
		$zip->open($broken);
		$zip->addFromString('data/customers.json', '[]');
		$zip->close();
		$result = BackupVerifier::verify($broken);
		self::assertFalse($result['ok']);
		self::assertContains('Checksum does not match: data/customers.json', $result['errors']);
		unlink($path);
		unlink($broken);
	}

	public function testOldBackupsArePrunedOnlyOwnOnes(): void {
		$this->backups->save(self::USER, $this->companyId, ['keep' => 2]);
		$folder = $this->files->newFolder('Faktura')->newFolder('Sicherungen');
		$prefix = BackupService::FILE_PREFIX . $this->companyId;
		$folder->newFile($prefix . '-2020-01-01_120000.zip', 'old');
		$folder->newFile($prefix . '-2021-01-01_120000.zip', 'newer');
		$folder->newFile('Faktura-Sicherung-F999999-2019-01-01_120000.zip', 'other company');
		$folder->newFile('notes.zip', 'not ours');

		$view = $this->backups->runNow(self::USER, $this->companyId);
		self::assertTrue($view['ok'], (string)$view['state']['lastError']);
		$names = array_column($view['backups'], 'name');
		self::assertCount(2, $names);
		self::assertSame($prefix . '-2021-01-01_120000.zip', $names[1]);
		self::assertFalse($folder->nodeExists($prefix . '-2020-01-01_120000.zip'));
		self::assertTrue($folder->nodeExists('Faktura-Sicherung-F999999-2019-01-01_120000.zip'));
		self::assertTrue($folder->nodeExists('notes.zip'));
	}

	public function testScheduledRunAndFailureState(): void {
		$this->backups->save(self::USER, $this->companyId, ['enabled' => true]);
		$this->backups->runDue();
		$state = $this->backups->get(self::USER, $this->companyId)['state'];
		self::assertNull($state['lastError']);
		self::assertNotNull($state['lastSuccessAt']);

		// Not due again right away
		$this->backups->runDue();
		self::assertCount(1, $this->backups->list(self::USER, $this->companyId));

		// A file where the folder should be: the run fails and says why
		$this->files->newFile('Elsewhere', 'blocks the folder');
		$view = $this->backups->save(self::USER, $this->companyId, ['folder' => 'Elsewhere/Backups']);
		$view = $this->backups->runNow(self::USER, $this->companyId);
		self::assertFalse($view['ok']);
		self::assertStringContainsString('is not a folder', (string)$view['state']['lastError']);
		self::assertNotNull(Server::get(CompanyMapper::class)->find($this->companyId)->getBackupState());
	}

	public function testNoSecondBackupWhileOneIsRunning(): void {
		$locks = Server::get(LockService::class);
		self::assertTrue($locks->acquire('backup/' . $this->companyId));
		try {
			$this->backups->runNow(self::USER, $this->companyId);
			self::fail('Two backups at the same time');
		} catch (ValidationException $e) {
			self::assertStringContainsString('is running right now', $e->errors['backup']);
		} finally {
			$locks->release('backup/' . $this->companyId);
		}
		$this->backups->runDue();
		self::assertTrue($this->backups->runNow(self::USER, $this->companyId)['ok']);
	}
}
