<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\MemberService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class MemberServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents',
		'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const OWNER = 'faktura-member-owner';
	private const OTHER = 'faktura-member-other';

	private MemberService $members;
	private int $companyId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		foreach ([self::OWNER, self::OTHER] as $uid) {
			if (!$users->userExists($uid)) {
				$users->createUser($uid, 'Test-Password-' . bin2hex(random_bytes(8)));
			}
		}
		$this->members = Server::get(MemberService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::OWNER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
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
		foreach ([self::OWNER, self::OTHER] as $uid) {
			$folder = Server::get(IRootFolder::class)->getUserFolder($uid);
			if ($folder->nodeExists('Faktura')) {
				$folder->get('Faktura')->delete();
			}
		}
	}

	public function testAddChangeAndRemoveMembers(): void {
		$list = $this->members->add(self::OWNER, $this->companyId, self::OTHER, 'member');
		self::assertSame([self::OWNER, self::OTHER], array_column($list, 'userId'));
		self::assertTrue($list[0]['archive']);

		// Members work with documents but cannot manage members
		Server::get(CompanyService::class)->get(self::OTHER, $this->companyId);
		try {
			$this->members->add(self::OTHER, $this->companyId, 'admin', 'member');
			self::fail('Member could add members');
		} catch (ForbiddenException) {
		}

		try {
			$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'member');
			self::fail('Added twice');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('userId', $e->errors);
		}

		$this->members->setRole(self::OWNER, $this->companyId, self::OTHER, 'owner');
		$this->members->setRole(self::OTHER, $this->companyId, self::OTHER, 'member');
		$this->members->remove(self::OTHER, $this->companyId, self::OTHER);
		self::assertCount(1, $this->members->list(self::OWNER, $this->companyId));
		$this->expectException(ForbiddenException::class);
		Server::get(CompanyService::class)->get(self::OTHER, $this->companyId);
	}

	public function testViewerCanReadButNotWrite(): void {
		$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'viewer');
		$customers = Server::get(CustomerService::class);
		$customer = $customers->create(self::OWNER, $this->companyId, ['name' => 'Beispiel GmbH', 'countryCode' => 'AT']);
		self::assertCount(1, $customers->search(self::OTHER, $this->companyId));
		self::assertCount(0, Server::get(DocumentService::class)->search(self::OTHER, $this->companyId));
		$this->expectException(ForbiddenException::class);
		$customers->update(self::OTHER, $this->companyId, $customer->getId(), ['name' => 'Geändert', 'countryCode' => 'AT']);
	}

	public function testLastOwnerAndArchiveUserStay(): void {
		try {
			$this->members->remove(self::OWNER, $this->companyId, self::OWNER);
			self::fail('Last owner removed');
		} catch (FinalizationException) {
		}
		$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'owner');
		try {
			$this->members->setRole(self::OTHER, $this->companyId, self::OWNER, 'member');
			self::fail('Archive user demoted');
		} catch (FinalizationException $e) {
			self::assertSame('archive', $e->reason);
		}
		$list = $this->members->setArchiveUser(self::OWNER, $this->companyId, self::OTHER);
		self::assertSame([false, true], array_column($list, 'archive'));
		$this->members->remove(self::OTHER, $this->companyId, self::OWNER);
		self::assertSame([self::OTHER], array_column($this->members->list(self::OTHER, $this->companyId), 'userId'));
	}

	public function testExportsOfMembersGoToTheArchiveUser(): void {
		$this->members->add(self::OWNER, $this->companyId, self::OTHER, 'member');
		$customerId = Server::get(CustomerService::class)->create(self::OTHER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020',
		])->getId();
		$documents = Server::get(DocumentService::class);
		$draft = $documents->create(self::OTHER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customerId,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		]);
		$invoice = $documents->finalize(self::OTHER, $this->companyId, $draft->getId());
		$files = Server::get(DocumentExportService::class)->export($this->companyId, $invoice->getId(), self::OTHER);
		$root = Server::get(IRootFolder::class);
		self::assertNotNull($root->getUserFolder(self::OWNER)->getFirstNodeById($files['pdf']->getId()));
		self::assertFalse($root->getUserFolder(self::OTHER)->nodeExists('Faktura'));
		// Exporting again as the owner finds the same files
		self::assertSame($files['pdf']->getId(), Server::get(DocumentExportService::class)->export($this->companyId, $invoice->getId(), self::OWNER)['pdf']->getId());
	}

	public function testSecondCompanyGetsItsOwnArchiveFolder(): void {
		$second = Server::get(CompanyService::class)->create(self::OWNER, ['name' => 'Zweite: Firma/GmbH', 'countryCode' => 'DE']);
		try {
			self::assertSame('Faktura/Zweite Firma GmbH', $second->getReceiptsFolder());
			self::assertNull(Server::get(CompanyService::class)->get(self::OWNER, $this->companyId)->getReceiptsFolder());
		} finally {
			$db = Server::get(IDBConnection::class);
			foreach (['faktura_audit_log', 'faktura_company_users'] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($second->getId())))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($second->getId())))->executeStatement();
		}
	}
}
