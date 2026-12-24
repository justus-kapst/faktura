<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Command\AuditVerify;
use OCA\Faktura\Service\AuditAnchorService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class AuditAnchorTest extends TestCase {
	private const USER = 'faktura-anchor-test';
	private int $companyId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
		])->getId();
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (['faktura_customers', 'faktura_audit_log', 'faktura_company_users'] as $table) {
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

	public function testAnchorsDetectARewrittenChain(): void {
		$anchors = Server::get(AuditAnchorService::class);
		$file = $anchors->anchor($this->companyId);
		self::assertNotNull($file);
		self::assertStringStartsWith('Faktura/Audit/', ltrim(Server::get(IRootFolder::class)->getUserFolder(self::USER)->getRelativePath($file->getPath()), '/'));
		// nothing new: no second file
		self::assertNull($anchors->anchor($this->companyId));

		Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => 'AT']);
		self::assertNotNull($anchors->anchor($this->companyId));
		self::assertSame(['brokenEntry' => null, 'anchors' => 2, 'mismatches' => [], 'archiveError' => null], $anchors->verify($this->companyId));

		// Anchors of another company in the same folder, one of them newer, are none of ours
		$year = $file->getParent();
		$other = json_encode(['company_id' => $this->companyId + 100000, 'entry_id' => 999999999, 'hash' => str_repeat('a', 64)]);
		$foreign = $year->newFile('audit-2026-12-31-999999999.json', $other);
		self::assertSame(['brokenEntry' => null, 'anchors' => 2, 'mismatches' => [], 'archiveError' => null], $anchors->verify($this->companyId));
		Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Zweite GmbH', 'countryCode' => 'AT']);
		$third = $anchors->anchor($this->companyId);
		self::assertNotNull($third);
		$third->delete();
		$foreign->delete();

		// Rewrite the anchored entry's hash, as someone with database access could
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('faktura_audit_log')->set('hash', $qb->createNamedParameter(str_repeat('0', 64)))
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		$result = $anchors->verify($this->companyId);
		self::assertNotNull($result['brokenEntry']);
		self::assertCount(2, $result['mismatches']);
	}

	/** The chain is in the database: it is checked even if the archive's user was deleted. */
	public function testVerifiesTheChainWithoutTheArchive(): void {
		$this->setArchiveUser('faktura-deleted-user');
		$result = Server::get(AuditAnchorService::class)->verify($this->companyId);
		self::assertNull($result['brokenEntry']);
		self::assertSame(0, $result['anchors']);
		self::assertNotNull($result['archiveError']);
	}

	public function testCommandChecksTheCompaniesAfterADeletedUser(): void {
		$deleted = $this->companyId;
		$this->setArchiveUser('faktura-deleted-user');
		$next = Server::get(CompanyService::class)->create(self::USER, ['name' => 'Zweite Firma', 'countryCode' => 'AT'])->getId();
		try {
			foreach ([[], ['--anchor' => true]] as $options) {
				$output = new BufferedOutput();
				$status = Server::get(AuditVerify::class)->run(new ArrayInput($options), $output);
				$text = $output->fetch();
				self::assertSame(Command::FAILURE, $status);
				self::assertStringContainsString($deleted . ' Muster IT e.U.: chain intact, but anchor files not compared', $text);
				self::assertStringContainsString($next . ' Zweite Firma: chain intact, ' . ($options === [] ? 0 : 1) . ' anchor file(s) match', $text);
			}
		} finally {
			$this->companyId = $next;
			$this->tearDown();
			$this->companyId = $deleted;
		}
	}

	private function setArchiveUser(string $userId): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_companies')->set('archive_user_id', $qb->createNamedParameter($userId))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
	}
}
