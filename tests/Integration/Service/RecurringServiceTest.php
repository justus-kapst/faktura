<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\RecurringService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class RecurringServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_recurring',
		'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-recurring-test';

	private DocumentService $documents;
	private RecurringService $recurring;
	private int $companyId;
	private int $customerId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->documents = Server::get(DocumentService::class);
		$this->recurring = Server::get(RecurringService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
		$this->customerId = Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020',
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
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	private function schedule(array $settings): array {
		$source = $this->documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $this->customerId, 'title' => 'Wartung {month}',
			'lines' => [['name' => 'Wartungspauschale {period}', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		]);
		return $this->recurring->createFromDocument(self::USER, $this->companyId, $source->getId(), $settings);
	}

	/** @return list<\OCA\Faktura\Db\Document> invoices (not templates), oldest first */
	private function invoices(): array {
		return array_reverse(array_values(array_filter(
			$this->documents->search(self::USER, $this->companyId, ['invoice']),
			static fn ($d) => $d->getTitle() !== null && !str_contains($d->getTitle(), '{'),
		)));
	}

	public function testTemplateIsHiddenAndProtected(): void {
		$profile = $this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01']);
		self::assertSame('2027-01-01', $profile['nextDate']);
		$template = Server::get(DocumentMapper::class)->findInCompany($this->companyId, $profile['template']['id']);
		self::assertSame('template', $template->getStatus());
		self::assertNotContains($template->getId(), array_map(static fn ($d) => $d->getId(), $this->documents->search(self::USER, $this->companyId)));

		$this->expectException(FinalizationException::class);
		$this->documents->delete(self::USER, $this->companyId, $template->getId());
	}

	public function testCreatesOneDraftPerPeriodWithFilledTexts(): void {
		$profile = $this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01', 'endDate' => '2027-02-28']);

		self::assertSame(0, $this->recurring->runDue(new DateTimeImmutable('2026-12-31'), $this->companyId));
		self::assertSame(1, $this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId));
		self::assertSame(0, $this->recurring->runDue(new DateTimeImmutable('2027-01-15'), $this->companyId), 'same period is not billed twice');
		self::assertSame(1, $this->recurring->runDue(new DateTimeImmutable('2027-02-03'), $this->companyId));
		self::assertSame(0, $this->recurring->runDue(new DateTimeImmutable('2027-03-01'), $this->companyId), 'end date reached');

		$invoices = $this->invoices();
		self::assertCount(2, $invoices);
		self::assertSame('Wartung Jänner 2027', $invoices[0]->getTitle());
		self::assertSame('2027-01-01', substr((string)$invoices[0]->getServiceDateFrom(), 0, 10));
		self::assertSame('2027-01-31', substr((string)$invoices[0]->getServiceDateTo(), 0, 10));
		self::assertSame('2027-02-03', substr((string)$invoices[1]->getIssueDate(), 0, 10), 'late run: issued on the day it was created');
		self::assertSame('draft', $invoices[1]->getStatus());
		$line = $this->documents->get(self::USER, $this->companyId, $invoices[1]->getId())['lines'][0];
		self::assertSame('Wartungspauschale 01.02.2027 – 28.02.2027', $line->getName());

		$profile = $this->recurring->get(self::USER, $this->companyId, $profile['id']);
		self::assertNull($profile['nextDate']);
		self::assertSame($invoices[1]->getId(), $profile['lastDocumentId']);
	}

	public function testCatchUpAndFinalizeMode(): void {
		$this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01', 'mode' => 'finalize']);
		self::assertSame(3, $this->recurring->runDue(new DateTimeImmutable('2027-03-10'), $this->companyId));
		$invoices = $this->invoices();
		self::assertSame(['final', 'final', 'final'], array_map(static fn ($d) => $d->getStatus(), $invoices));
		self::assertSame(['RE-2027-0001', 'RE-2027-0002', 'RE-2027-0003'], array_map(static fn ($d) => $d->getNumber(), $invoices));
		self::assertNotNull($invoices[0]->getPdfFileId());
	}

	public function testSendModeWithoutCustomerEmailKeepsInvoiceAndReportsError(): void {
		$profile = $this->schedule(['frequency' => 'yearly', 'startDate' => '2027-01-01', 'mode' => 'send']);
		self::assertSame(1, $this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId));
		self::assertSame('final', $this->invoices()[0]->getStatus());
		$profile = $this->recurring->get(self::USER, $this->companyId, $profile['id']);
		self::assertStringContainsString('no e-mail address', (string)$profile['lastError']);
		self::assertTrue($profile['active']);
	}

	public function testChangingTheScheduleRestartsAtTheNewStart(): void {
		$profile = $this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01']);
		$this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId);
		$updated = $this->recurring->update(self::USER, $this->companyId, $profile['id'], ['frequency' => 'quarterly', 'startDate' => '2027-04-01']);
		self::assertSame('2027-04-01', $updated['nextDate']);
		$paused = $this->recurring->update(self::USER, $this->companyId, $profile['id'], ['frequency' => 'quarterly', 'startDate' => '2027-04-01', 'active' => false]);
		self::assertFalse($paused['active']);
		self::assertSame(0, $this->recurring->runDue(new DateTimeImmutable('2027-05-01'), $this->companyId));

		$this->recurring->delete(self::USER, $this->companyId, $profile['id']);
		self::assertSame([], $this->recurring->list(self::USER, $this->companyId));
		self::assertCount(1, $this->invoices(), 'created invoices stay');
	}
}
