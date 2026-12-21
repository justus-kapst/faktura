<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\AuditLogEntryMapper;
use OCA\Faktura\Db\BankConnectionMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DunningMapper;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\CompanyAccess;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DesignService;
use OCA\Faktura\Service\DocumentExportService;
use OCA\Faktura\Service\DocumentMailService;
use OCA\Faktura\Service\DocumentPreviewService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\DunningAutoService;
use OCA\Faktura\Service\DunningService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Mail\IMessage;
use OCP\Notification\IManager as INotificationManager;
use OCP\Notification\INotification;
use OCP\Server;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class DunningAutoServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments',
		'faktura_dunnings', 'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-dunning-auto-test';

	private DocumentService $documents;
	private DunningService $dunning;
	private DunningAutoService $auto;
	private int $companyId;
	private int $customerId;
	/** @var list<IMessage> */
	private array $sent = [];
	/** @var list<string> subjects of notifications */
	private array $notified = [];

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->documents = Server::get(DocumentService::class);

		$real = Server::get(IMailer::class);
		$mailer = $this->createMock(IMailer::class);
		$mailer->method('createMessage')->willReturnCallback(fn () => $real->createMessage());
		$mailer->method('createAttachment')->willReturnCallback(fn (...$a) => $real->createAttachment(...$a));
		$mailer->method('validateMailAddress')->willReturnCallback(fn (string $e) => $real->validateMailAddress($e));
		$mailer->method('send')->willReturnCallback(function (IMessage $m): array {
			$this->sent[] = $m;
			return [];
		});
		$mail = new DocumentMailService(
			Server::get(DocumentMapper::class), Server::get(CompanyMapper::class), Server::get(CustomerMapper::class),
			Server::get(CompanyAccess::class), $this->documents, Server::get(DocumentExportService::class),
			Server::get(DocumentPreviewService::class), Server::get(InvoiceDataFactory::class), $mailer,
			Server::get(AuditLogService::class), Server::get(ITimeFactory::class), Server::get(IDBConnection::class), new NullLogger(),
		);
		$this->dunning = new DunningService(
			Server::get(DunningMapper::class), Server::get(DocumentMapper::class), Server::get(CompanyMapper::class),
			Server::get(CustomerMapper::class), Server::get(CompanyAccess::class), Server::get(DesignService::class),
			Server::get(InvoicePdfRenderer::class), Server::get(DocumentExportService::class), $mail,
			Server::get(AuditLogService::class), Server::get(ITimeFactory::class), Server::get(IDBConnection::class),
		);
		$realNotifications = Server::get(INotificationManager::class);
		$notifications = $this->createMock(INotificationManager::class);
		$notifications->method('createNotification')->willReturnCallback(fn () => $realNotifications->createNotification());
		$notifications->method('notify')->willReturnCallback(function (INotification $n): void {
			$this->notified[] = $n->getSubject();
		});
		$this->auto = new DunningAutoService(
			$this->dunning, Server::get(CompanyMapper::class), Server::get(CompanyUserMapper::class), Server::get(CompanyAccess::class),
			Server::get(BankConnectionMapper::class), $mail, $notifications, Server::get(IAppConfig::class), Server::get(IConfig::class),
			Server::get(ITimeFactory::class), new NullLogger(),
		);

		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'iban' => 'AT611904300234573201',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'email' => 'office@example.org',
		])->getId();
		$this->customerId = $this->customer('buchhaltung@example.org');
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		Server::get(IAppConfig::class)->deleteKey('faktura', 'dunning_auto_state_' . $this->companyId);
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	private function customer(?string $email, string $kind = 'business'): int {
		return Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'city' => 'Linz', 'postalCode' => '4020', 'email' => $email, 'kind' => $kind,
		])->getId();
	}

	private function invoice(int $overdueDays = 40, ?int $customerId = null): Document {
		$due = (new DateTimeImmutable('today'))->modify(sprintf('-%d days', $overdueDays))->format('Y-m-d');
		$draft = $this->documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $customerId ?? $this->customerId, 'dueDate' => $due,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		]);
		return $this->documents->finalize(self::USER, $this->companyId, $draft->getId());
	}

	private function mode(string $mode, int $maxLevel = 0): void {
		$settings = $this->dunning->settings(self::USER, $this->companyId);
		$saved = $this->dunning->updateSettings(self::USER, $this->companyId, [
			'levels' => $settings['levels'], 'interestRate' => null, 'auto' => ['mode' => $mode, 'maxLevel' => $maxLevel, 'hour' => 0],
		]);
		self::assertSame($mode === 'off' ? null : self::USER, $saved['auto']['runAs']);
	}

	public function testOffByDefault(): void {
		self::assertSame('off', $this->dunning->settings(self::USER, $this->companyId)['auto']['mode']);
		$this->invoice();
		self::assertSame([], $this->auto->runAll($this->companyId, true));
		self::assertSame([], $this->sent);
	}

	public function testApprovalModeOnlyProposes(): void {
		$this->mode('approve');
		$invoice = $this->invoice(40);
		$this->invoice(3); // level 1 waits 7 days

		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertSame([['documentId' => $invoice->getId(), 'number' => $invoice->getNumber()]], $run['pending']);
		self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $invoice->getId()));
		self::assertSame([], $this->sent);
		self::assertSame(['dunning_auto_pending'], $this->notified);

		// Same list again: no second notification
		$this->auto->runAll($this->companyId, true);
		self::assertSame(['dunning_auto_pending'], $this->notified);

		$results = $this->dunning->approve(self::USER, $this->companyId, [$invoice->getId()]);
		self::assertTrue($results[0]['sent'], (string)$results[0]['error']);
		self::assertCount(1, $this->sent);
		self::assertStringContainsString('buchhaltung@example.org', json_encode($this->sent[0]->getTo(), JSON_THROW_ON_ERROR));
		$history = $this->dunning->history(self::USER, $this->companyId, $invoice->getId());
		self::assertCount(1, $history);
		self::assertNotNull($history[0]->getSentAt());

		// Approving again does not issue a second reminder
		self::assertFalse($this->dunning->approve(self::USER, $this->companyId, [$invoice->getId()])[0]['sent']);
		self::assertCount(1, $this->dunning->history(self::USER, $this->companyId, $invoice->getId()));
	}

	public function testSendModeRemindsAndRespectsBlocksAndDeadlines(): void {
		$this->mode('send');
		$invoice = $this->invoice(40);
		$blocked = $this->invoice(40);
		$this->dunning->setBlocked(self::USER, $this->companyId, $blocked->getId(), true);
		$noMail = $this->invoice(40, $this->customer(null));

		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertSame([$invoice->getId()], array_column($run['sent'], 'documentId'));
		self::assertSame([['documentId' => $noMail->getId(), 'number' => $noMail->getNumber(), 'reason' => 'no_email']], $run['attention']);
		self::assertCount(1, $this->sent);
		self::assertSame(['dunning_auto_sent'], $this->notified);
		self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $blocked->getId()));
		self::assertSame([], $this->dunning->history(self::USER, $this->companyId, $noMail->getId()));

		$rows = array_column($this->dunning->overdue(self::USER, $this->companyId), null, 'documentId');
		self::assertSame('blocked', $rows[$blocked->getId()]['autoReason']);
		self::assertTrue($rows[$blocked->getId()]['blocked']);
		self::assertSame('not_due', $rows[$invoice->getId()]['autoReason']);

		$details = array_values(array_filter(
			Server::get(AuditLogEntryMapper::class)->findByEntity($this->companyId, 'document', $invoice->getId()),
			static fn ($e) => $e->getAction() === 'dunning_send',
		));
		self::assertStringContainsString('"automatic":true', (string)$details[0]->getPayload());

		// The next level waits: nothing more today
		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertSame([], $run['sent']);
		self::assertCount(1, $this->sent);

		// Not forced: only once a day
		self::assertSame([], $this->auto->runAll($this->companyId));
	}

	public function testHighestAutomaticLevel(): void {
		$settings = $this->dunning->settings(self::USER, $this->companyId);
		$this->dunning->updateSettings(self::USER, $this->companyId, [
			'interestRate' => null,
			'levels' => [
				['name' => 'Erinnerung', 'days' => 0, 'fee' => '0', 'deadlineDays' => 1],
				['name' => 'Mahnung', 'days' => 0, 'fee' => '0', 'deadlineDays' => 1],
			],
			'auto' => ['mode' => 'send', 'maxLevel' => 1, 'hour' => 0],
		]);
		$invoice = $this->invoice(40);
		$this->auto->runAll($this->companyId, true);
		self::assertCount(1, $this->sent);
		$row = array_column($this->dunning->overdue(self::USER, $this->companyId), null, 'documentId')[$invoice->getId()];
		self::assertSame('max_level', $row['autoReason']);
		self::assertCount(3, $settings['levels']);
	}

	public function testFeesAndInterestOnlyForBusinessCustomers(): void {
		$this->dunning->updateSettings(self::USER, $this->companyId, [
			'interestRate' => '9.2',
			'levels' => [['name' => 'Mahnung', 'days' => 0, 'fee' => '5', 'deadlineDays' => 7]],
			'auto' => ['mode' => 'send', 'hour' => 0],
		]);
		$business = $this->invoice(40);
		$consumer = $this->invoice(40, $this->customer('privat@example.org', 'consumer'));
		$run = $this->auto->runAll($this->companyId, true)[0];
		self::assertCount(2, $run['sent']);

		$b = $this->dunning->history(self::USER, $this->companyId, $business->getId())[0];
		self::assertSame(500, $b->getFee());
		self::assertGreaterThan(0, $b->getInterest());
		$c = $this->dunning->history(self::USER, $this->companyId, $consumer->getId())[0];
		self::assertSame(0, $c->getFee());
		self::assertSame(0, $c->getInterest());

		// By hand the configured fee applies to everybody
		$manual = $this->dunning->create(self::USER, $this->companyId, $this->invoice(40, $this->customer('privat@example.org', 'consumer'))->getId());
		self::assertSame(500, $manual->getFee());
	}

	public function testSettingsWithoutAutoKeepIt(): void {
		$this->mode('approve');
		$settings = $this->dunning->settings(self::USER, $this->companyId);
		$saved = $this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => $settings['levels'], 'interestRate' => '4']);
		self::assertSame('approve', $saved['auto']['mode']);
		self::assertSame(self::USER, $saved['auto']['runAs']);

		$this->expectException(ValidationException::class);
		$this->dunning->updateSettings(self::USER, $this->companyId, ['levels' => $settings['levels'], 'auto' => ['mode' => 'always']]);
	}
}
