<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\RecurringMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Recurring\Schedule;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\LocalDate;
use OCA\Faktura\Service\RecurringService;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Notification\IManager as INotificationManager;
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
		Server::get(IAppManager::class)->loadApp('notifications');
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
		$manager = Server::get(INotificationManager::class);
		$manager->markProcessed($manager->createNotification()->setApp('faktura')->setUser(self::USER));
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

	/** The list names the fields in the language of the user, see RecurringList.vue */
	public function testMissingDataIsStoredWithTheNamesOfTheFields(): void {
		$this->customerId = Server::get(CustomerService::class)->create(self::USER, $this->companyId, ['name' => 'Ohne Adresse GmbH', 'countryCode' => 'AT'])->getId();
		$source = $this->documents->create(self::USER, $this->companyId, ['type' => 'invoice', 'customerId' => $this->customerId, 'lines' => [['name' => 'Wartung', 'quantity' => '1', 'unitPrice' => '1000']]]);
		$profile = $this->recurring->createFromDocument(self::USER, $this->companyId, $source->getId(), ['frequency' => 'monthly', 'startDate' => '2027-01-01', 'mode' => 'finalize']);
		$this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId);
		self::assertMatchesRegularExpression('/^Missing data: buyer\.street(, buyer\.[a-z_]+)+$/', (string)$this->recurring->get(self::USER, $this->companyId, $profile['id'])['lastError']);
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

	private static function day(string $modify): string {
		return (new DateTimeImmutable('now', new \DateTimeZone(LocalDate::TIMEZONE)))->modify($modify)->format('Y-m-d');
	}

	/** The first due day of a monthly schedule from today on */
	private static function upcoming(string $start): string {
		return Schedule::firstFrom(new DateTimeImmutable($start), 'monthly', new DateTimeImmutable(self::day('now')))->format('Y-m-d');
	}

	/** @return list<string> subjects of notifications about the schedules, with their object ids */
	private function notifications(): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$result = $qb->select('subject', 'object_id')->from('notifications')
			->where($qb->expr()->eq('app', $qb->createNamedParameter('faktura')))
			->andWhere($qb->expr()->eq('user', $qb->createNamedParameter(self::USER)))
			->andWhere($qb->expr()->eq('object_type', $qb->createNamedParameter('recurring')))
			->executeQuery();
		return array_map(static fn (array $r): string => $r['subject'] . ' ' . $r['object_id'], $result->fetchAll());
	}

	public function testAPauseIsNeverBilled(): void {
		$start = self::day('-200 days');
		$profile = $this->schedule(['frequency' => 'monthly', 'startDate' => $start]);
		$settings = ['frequency' => 'monthly', 'startDate' => $start];
		$this->recurring->update(self::USER, $this->companyId, $profile['id'], $settings + ['active' => false]);
		$resumed = $this->recurring->update(self::USER, $this->companyId, $profile['id'], $settings + ['active' => true]);
		self::assertSame(self::upcoming($start), $resumed['nextDate']);
		self::assertLessThanOrEqual(1, $this->recurring->runDue(null, $this->companyId));
	}

	public function testANewFrequencyDoesNotBillPastPeriodsAgain(): void {
		$start = self::day('-100 days');
		$profile = $this->schedule(['frequency' => 'monthly', 'startDate' => $start]);
		self::assertGreaterThanOrEqual(3, $this->recurring->runDue(null, $this->companyId));
		$changed = $this->recurring->update(self::USER, $this->companyId, $profile['id'], ['frequency' => 'quarterly', 'startDate' => $start]);
		self::assertGreaterThan(self::day('now'), $changed['nextDate']);
		self::assertSame(0, $this->recurring->runDue(null, $this->companyId));
	}

	public function testALaterEndContinuesAnEndedSchedule(): void {
		$start = self::day('-20 days');
		$profile = $this->schedule(['frequency' => 'monthly', 'startDate' => $start, 'endDate' => self::day('-1 day')]);
		self::assertSame(1, $this->recurring->runDue(null, $this->companyId));
		self::assertNull($this->recurring->get(self::USER, $this->companyId, $profile['id'])['nextDate']);
		$extended = $this->recurring->update(self::USER, $this->companyId, $profile['id'], ['frequency' => 'monthly', 'startDate' => $start, 'endDate' => self::day('+90 days')]);
		self::assertSame(self::upcoming($start), $extended['nextDate']);
		$unlimited = $this->recurring->update(self::USER, $this->companyId, $profile['id'], ['frequency' => 'monthly', 'startDate' => $start]);
		self::assertSame(self::upcoming($start), $unlimited['nextDate']);
	}

	public function testAnUnsentInvoiceIsReportedUntilItIsSortedOut(): void {
		$profile = $this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01', 'mode' => 'send']);
		$id = $profile['id'];
		self::assertSame(1, $this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId));
		$first = $this->invoices()[0];
		self::assertSame(['recurring_failed ' . $id . '-' . $first->getId()], $this->notifications());
		// Nothing new: no second notification
		$this->recurring->runDue(new DateTimeImmutable('2027-01-02'), $this->companyId);
		self::assertCount(1, $this->notifications());

		$shown = $this->recurring->get(self::USER, $this->companyId, $id);
		self::assertSame('The customer has no e-mail address; the invoice was finalized but not sent.', $shown['lastError']);
		$documents = Server::get(DocumentMapper::class);
		$sent = $documents->findInCompany($this->companyId, (int)$first->getId());
		$sent->setSentAt(time());
		$documents->update($sent);
		self::assertNull($this->recurring->get(self::USER, $this->companyId, $id)['lastError'], 'sent by hand: sorted out');
	}

	public function testTheErrorSurvivesTheNextPeriod(): void {
		$profile = $this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01', 'mode' => 'send']);
		self::assertSame(1, $this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId));
		// The next period works (a draft only)
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_recurring')->set('mode', $qb->createNamedParameter('draft'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($profile['id'])))->executeStatement();
		self::assertSame(1, $this->recurring->runDue(new DateTimeImmutable('2027-02-01'), $this->companyId));
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_recurring')->set('mode', $qb->createNamedParameter('send'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($profile['id'])))->executeStatement();
		self::assertStringContainsString('no e-mail address', (string)$this->recurring->get(self::USER, $this->companyId, $profile['id'])['lastError']);
	}

	private function change(int $id, string $column, mixed $value): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_recurring')->set($column, $qb->createNamedParameter($value))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
	}

	/** An old error about an invoice must not hide that nothing is created any more. */
	public function testANewErrorIsShownAfterAnOldOneWasSortedOut(): void {
		$id = $this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01', 'mode' => 'send'])['id'];
		$this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId);
		$documents = Server::get(DocumentMapper::class);
		$this->change($id, 'frequency', 'daily');
		$this->recurring->runDue(new DateTimeImmutable('2027-02-01'), $this->companyId);
		$shown = $this->recurring->get(self::USER, $this->companyId, $id)['errors'];
		self::assertCount(2, $shown);
		self::assertStringContainsString('could not be created', $shown[0]);

		$sent = $documents->findInCompany($this->companyId, (int)$this->invoices()[0]->getId());
		$sent->setSentAt(time());
		$documents->update($sent);
		self::assertSame([$shown[0]], $this->recurring->get(self::USER, $this->companyId, $id)['errors']);

		// It works again, then fails again: told again
		$this->change($id, 'frequency', 'monthly');
		$this->change($id, 'mode', 'draft');
		self::assertSame(1, $this->recurring->runDue(new DateTimeImmutable('2027-02-01'), $this->companyId));
		self::assertSame([], $this->recurring->get(self::USER, $this->companyId, $id)['errors']);
		$count = count($this->notifications());
		$this->change($id, 'frequency', 'daily');
		$this->recurring->runDue(new DateTimeImmutable('2027-03-01'), $this->companyId);
		self::assertCount($count + 1, $this->notifications());
	}

	/** The process may die after the draft was stored, before it is finalized. */
	public function testAnInvoiceThatWasCutOffIsReported(): void {
		$id = $this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01'])['id'];
		$this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId);
		$invoice = $this->invoices()[0]->getId();
		$this->change($id, 'last_error', '[' . $invoice . 's?] The invoice was created but could not be completed. Please check it.');
		self::assertSame([], $this->recurring->get(self::USER, $this->companyId, $id)['errors'], 'still at it');
		$this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId);
		self::assertSame([], $this->notifications());

		$this->change($id, 'last_run_at', time() - 3600);
		$this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId);
		$this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId);
		self::assertSame(['recurring_failed ' . $id . '-' . $invoice], $this->notifications(), 'told once');
		self::assertStringContainsString('could not be completed', (string)$this->recurring->get(self::USER, $this->companyId, $id)['lastError']);
		// Saving the schedule does not sort out the invoice
		$saved = $this->recurring->update(self::USER, $this->companyId, $id, ['frequency' => 'monthly', 'startDate' => '2027-01-01']);
		self::assertCount(1, $saved['errors']);
		$this->documents->delete(self::USER, $this->companyId, $invoice);
		self::assertSame([], $this->recurring->get(self::USER, $this->companyId, $id)['errors']);
	}

	public function testAFinishedInvoiceLeavesNoError(): void {
		$id = $this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01', 'mode' => 'finalize'])['id'];
		$this->recurring->runDue(new DateTimeImmutable('2027-01-01'), $this->companyId);
		self::assertNull(Server::get(RecurringMapper::class)->findInCompany($this->companyId, $id)->getLastError());
	}

	/** What was left out by a pause must not come back with a later change. */
	public function testAPauseBeforeTheFirstRunStaysLeftOut(): void {
		$settings = ['frequency' => 'monthly', 'startDate' => self::day('-40 days'), 'mode' => 'finalize'];
		$id = $this->schedule($settings)['id'];
		$this->recurring->update(self::USER, $this->companyId, $id, $settings + ['active' => false]);
		$resumed = $this->recurring->update(self::USER, $this->companyId, $id, $settings + ['active' => true]);
		self::assertSame(self::day('-40 days'), $resumed['skipped']['from']);
		$changed = $this->recurring->update(self::USER, $this->companyId, $id, ['frequency' => 'quarterly'] + $settings);
		self::assertSame($resumed['nextDate'], $changed['nextDate']);
		self::assertNull($changed['skipped']);
		$this->recurring->runDue(null, $this->companyId);
		self::assertLessThanOrEqual(1, count($this->invoices()), 'only if it is due today');
	}

	public function testAScheduleThatEndedCanBeSavedAndExtended(): void {
		$settings = ['frequency' => 'monthly', 'startDate' => '2027-01-01', 'endDate' => null];
		$id = $this->schedule($settings)['id'];
		foreach (range(1, 5) as $month) {
			$this->recurring->runDue(new DateTimeImmutable(sprintf('2027-%02d-01', $month)), $this->companyId);
		}
		$this->change($id, 'last_run_at', (new DateTimeImmutable('2027-05-01 12:00'))->getTimestamp());
		$ended = $this->recurring->update(self::USER, $this->companyId, $id, ['frequency' => 'quarterly', 'endDate' => '2027-05-31'] + $settings);
		self::assertNull($ended['nextDate']);
		self::assertSame(0, $this->recurring->runDue(new DateTimeImmutable('2027-08-01'), $this->companyId));
		$quarterly = ['frequency' => 'quarterly', 'startDate' => '2027-01-01'];
		$this->recurring->update(self::USER, $this->companyId, $id, $quarterly + ['endDate' => '2027-05-31']);
		$extended = $this->recurring->update(self::USER, $this->companyId, $id, $quarterly + ['endDate' => null]);
		self::assertSame('2027-06-01', substr((string)$extended['nextDate'], 0, 10));
	}

	/** The year is billed already, also when it is monthly now and had an end in between. */
	public function testAnEndThatIsRemovedAgainBillsNothingTwice(): void {
		$settings = ['frequency' => 'yearly', 'startDate' => self::day('-40 days')];
		$id = $this->schedule($settings)['id'];
		self::assertSame(1, $this->recurring->runDue(null, $this->companyId));
		$monthly = ['frequency' => 'monthly'] + $settings;
		self::assertNull($this->recurring->update(self::USER, $this->companyId, $id, $monthly + ['endDate' => self::day('+5 days')])['nextDate']);
		$again = $this->recurring->update(self::USER, $this->companyId, $id, $monthly + ['endDate' => null]);
		self::assertSame((new DateTimeImmutable($settings['startDate']))->modify('+1 year')->format('Y-m-d'), $again['nextDate']);
		self::assertNull($again['skipped']);
	}

	public function testResumingJustBeforeTheEndSaysWhatIsLeftOut(): void {
		$settings = ['frequency' => 'monthly', 'startDate' => self::day('-100 days'), 'endDate' => self::day('+1 day')];
		$id = $this->schedule($settings)['id'];
		$this->recurring->update(self::USER, $this->companyId, $id, $settings + ['active' => false]);
		$resumed = $this->recurring->update(self::USER, $this->companyId, $id, $settings + ['active' => true]);
		self::assertSame($settings['startDate'], $resumed['skipped']['from']);
	}

	public function testAPauseByTheJobIsMadeUpFor(): void {
		$start = self::day('-1 day');
		$settings = ['frequency' => 'monthly', 'startDate' => $start];
		$id = $this->schedule($settings)['id'];
		$this->change($id, 'run_as', 'somebody-who-left');
		self::assertSame(0, $this->recurring->runDue(null, $this->companyId));
		$paused = $this->recurring->get(self::USER, $this->companyId, $id);
		self::assertFalse($paused['active']);
		self::assertStringContainsString('no longer a member', (string)$paused['lastError']);
		// Saved without resuming it: still known as paused by the job
		$this->recurring->update(self::USER, $this->companyId, $id, $settings + ['mode' => 'finalize', 'active' => false]);
		$resumed = $this->recurring->update(self::USER, $this->companyId, $id, $settings + ['active' => true]);
		self::assertSame([$start, null], [$resumed['nextDate'], $resumed['lastError']]);
		self::assertSame(1, $this->recurring->runDue(null, $this->companyId));
	}

	public function testOneBrokenScheduleDoesNotStopTheOthers(): void {
		$broken = $this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-01']);
		$this->schedule(['frequency' => 'monthly', 'startDate' => '2027-01-02']);
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_recurring')->set('frequency', $qb->createNamedParameter('daily'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($broken['id'])))->executeStatement();
		self::assertSame(1, $this->recurring->runDue(new DateTimeImmutable('2027-01-02'), $this->companyId));
		$this->recurring->runDue(new DateTimeImmutable('2027-01-02'), $this->companyId);
		$shown = $this->recurring->get(self::USER, $this->companyId, $broken['id']);
		self::assertStringContainsString('could not be created', (string)$shown['lastError']);
		self::assertTrue($shown['active']);
		self::assertCount(1, $this->notifications(), 'told once, not every hour');
	}
}
