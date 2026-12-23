<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Inbox\Imap\ImapClient;
use OCA\Faktura\Inbox\Mime\MailHeaders;
use OCA\Faktura\Inbox\Mime\MimeParser;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\CompanyAccess;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentMailService;
use OCA\Faktura\Service\DocumentPreviewService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\MailAccountService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DocumentMailServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_articles',
		'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-mail-test';

	private DocumentService $documents;
	private DocumentMailService $mail;
	/** @var list<IMessage> */
	private array $sent = [];
	/** @var list<string> */
	private array $failFor = [];
	/** @var list<int> */
	private array $companyIds = [];

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->documents = Server::get(DocumentService::class);

		// Real messages, recorded instead of delivered
		$real = Server::get(IMailer::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturnCallback(fn () => $real->createMessage());
		$mailer->method('createAttachment')->willReturnCallback(fn (...$a) => $real->createAttachment(...$a));
		$mailer->method('validateMailAddress')->willReturnCallback(fn (string $e) => $real->validateMailAddress($e));
		$mailer->method('send')->willReturnCallback(function (IMessage $m): array {
			$this->sent[] = $m;
			return $this->failFor;
		});
		$this->mail = new DocumentMailService(
			Server::get(DocumentMapper::class), Server::get(CompanyMapper::class), Server::get(CustomerMapper::class),
			Server::get(CompanyAccess::class), $this->documents, Server::get(DocumentExportService::class),
			Server::get(DocumentPreviewService::class), Server::get(InvoiceDataFactory::class), $mailer,
			Server::get(AuditLogService::class), Server::get(ITimeFactory::class), Server::get(IDBConnection::class), new NullLogger(),
		);
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach ($this->companyIds as $id) {
			foreach (self::TABLES as $table) {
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

	/** @return array{0: int, 1: int} company id, customer id */
	private function setUpCompany(string $kind = 'business'): array {
		$company = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'email' => 'office@muster.example',
			'phone' => '+43 1 234567', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'iban' => 'AT611904300234573201',
		]);
		$this->companyIds[] = $company->getId();
		$customer = Server::get(CustomerService::class)->create(self::USER, $company->getId(), [
			'name' => 'Beispiel GmbH', 'kind' => $kind, 'countryCode' => 'DE', 'city' => 'Berlin', 'postalCode' => '10115',
			'email' => 'rechnung@beispiel.example',
		]);
		return [$company->getId(), $customer->getId()];
	}

	private function document(int $companyId, int $customerId, string $type = 'invoice', array $extra = []): int {
		return $this->documents->create(self::USER, $companyId, [
			'type' => $type, 'customerId' => $customerId, 'issueDate' => '2026-12-09',
			'lines' => [['name' => 'Beratung', 'quantity' => '2', 'unitCode' => 'HUR', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		] + $extra)->getId();
	}

	public function testSendsThroughOwnAccountAndStoresSentCopy(): void {
		$host = getenv('FAKTURA_TEST_IMAP_HOST');
		if (!is_string($host) || $host === '') {
			$this->markTestSkipped('No mail test server (FAKTURA_TEST_IMAP_HOST)');
		}
		[$companyId, $customerId] = $this->setUpCompany();
		$id = $this->document($companyId, $customerId);
		$this->documents->finalize(self::USER, $companyId, $id);
		$sender = 'rechnung-' . bin2hex(random_bytes(4)) . '@muster.example';
		$accounts = Server::get(MailAccountService::class);
		$settings = [
			'enabled' => true, 'host' => $host, 'port' => 3025, 'security' => 'none', 'username' => $sender, 'password' => 'secret',
			'fromAddress' => $sender, 'saveSent' => true, 'imapHost' => $host, 'imapPort' => 3143, 'imapSecurity' => 'none', 'sentFolder' => 'Gesendet',
		];
		$check = $accounts->test(self::USER, $companyId, $settings);
		self::assertTrue($check['ok'], (string)$check['message']);
		self::assertSame('office@muster.example', $check['sentTo']);
		$saved = $accounts->save(self::USER, $companyId, $settings);
		self::assertTrue($saved['hasPassword']);
		self::assertArrayNotHasKey('password', $saved);

		$mail = Server::get(DocumentMailService::class);
		$suggestion = $mail->suggestion(self::USER, $companyId, $id);
		self::assertSame('company', $suggestion['mailServer']['state']);
		$customer = 'kunde-' . bin2hex(random_bytes(4)) . '@beispiel.example';
		$mail->send(self::USER, $companyId, $id, ['to' => $customer] + $suggestion);

		$inbox = ImapClient::connect($host, 3143, 'none', false, $customer, 'secret');
		$inbox->select('INBOX');
		$uids = $inbox->search([]);
		self::assertCount(1, $uids);
		$raw = $inbox->fetchMessage($uids[0]);
		$inbox->logout();
		self::assertSame($sender, MailHeaders::fromRaw($raw)->fromAddress());
		self::assertStringContainsString('Reply-To: "Muster IT e.U." <office@muster.example>', $raw);
		self::assertSame('RE-2026-0001.pdf', MimeParser::attachments($raw)[0]->name);

		// Test e-mail and invoice are in the sent folder
		$own = ImapClient::connect($host, 3143, 'none', false, $sender, 'secret');
		$own->select('Gesendet');
		self::assertCount(2, $own->search([]));
		$own->logout();
	}

	public function testDraftInvoicesCannotBeSent(): void {
		[$companyId, $customerId] = $this->setUpCompany();
		$id = $this->document($companyId, $customerId);
		$this->expectException(FinalizationException::class);
		$this->mail->suggestion(self::USER, $companyId, $id);
	}

	public function testInvoiceIsSentWithArchivedPdfAndAudited(): void {
		[$companyId, $customerId] = $this->setUpCompany();
		$id = $this->document($companyId, $customerId);
		$this->documents->finalize(self::USER, $companyId, $id);

		$suggestion = $this->mail->suggestion(self::USER, $companyId, $id);
		self::assertSame('rechnung@beispiel.example', $suggestion['to']);
		self::assertSame('Rechnung RE-2026-0001 von Muster IT e.U.', $suggestion['subject']);
		self::assertSame(['RE-2026-0001.pdf'], $suggestion['attachments']);

		$doc = $this->mail->send(self::USER, $companyId, $id, $suggestion + ['copyToCompany' => true]);
		self::assertNotNull($doc->getSentAt());
		self::assertSame('rechnung@beispiel.example', $doc->getSentTo());

		self::assertCount(1, $this->sent);
		$message = $this->sent[0];
		self::assertSame(['rechnung@beispiel.example'], $message->getTo());
		self::assertSame(['office@muster.example'], $message->getBcc());

		// The attachment is the archived file
		$pdf = Server::get(DocumentExportService::class)->export($companyId, $id, self::USER)['pdf'];
		$entries = Server::get(AuditLogEntryMapper::class)->findByEntity($companyId, 'document', $id);
		$send = array_values(array_filter($entries, static fn ($e) => $e->getAction() === 'send'));
		self::assertCount(1, $send);
		$payload = json_decode($send[0]->getPayload(), true);
		self::assertSame(hash('sha256', $pdf->getContent()), $payload['attachments'][0]['sha256']);
		self::assertSame(['rechnung@beispiel.example'], $payload['to']);
	}

	public function testPublicSectorBuyerGetsXrechnungAttachment(): void {
		[$companyId, $customerId] = $this->setUpCompany('public');
		$id = $this->document($companyId, $customerId, 'invoice', ['buyerReference' => '04011000-12345-67']);
		$this->documents->finalize(self::USER, $companyId, $id);
		self::assertSame(['RE-2026-0001.pdf', 'RE-2026-0001-xrechnung.xml'], $this->mail->suggestion(self::USER, $companyId, $id)['attachments']);
	}

	public function testDraftQuoteGetsNumberWhenSent(): void {
		[$companyId, $customerId] = $this->setUpCompany();
		$id = $this->document($companyId, $customerId, 'quote');
		$suggestion = $this->mail->suggestion(self::USER, $companyId, $id);
		self::assertSame('Angebot von Muster IT e.U.', $suggestion['subject']);

		$doc = $this->mail->send(self::USER, $companyId, $id, $suggestion);
		self::assertSame('sent', $doc->getStatus());
		self::assertMatchesRegularExpression('/^AN-2026-0001$/', (string)$doc->getNumber());
	}

	public function testInvalidRecipientsAndFailedDelivery(): void {
		[$companyId, $customerId] = $this->setUpCompany();
		$id = $this->document($companyId, $customerId);
		$this->documents->finalize(self::USER, $companyId, $id);
		try {
			$this->mail->send(self::USER, $companyId, $id, ['to' => 'a@b.example, kaputt', 'subject' => '', 'body' => 'x']);
			self::fail('expected validation error');
		} catch (ValidationException $e) {
			self::assertSame(['to', 'subject'], array_keys($e->errors));
		}
		self::assertSame([], $this->sent);

		$this->failFor = ['a@b.example'];
		try {
			$this->mail->send(self::USER, $companyId, $id, ['to' => 'a@b.example', 'subject' => 's', 'body' => 'b']);
			self::fail('expected delivery error');
		} catch (FinalizationException $e) {
			self::assertSame('mail', $e->reason);
		}
		$doc = $this->documents->get(self::USER, $companyId, $id)['document'];
		self::assertNull($doc->getSentAt());
	}
}
