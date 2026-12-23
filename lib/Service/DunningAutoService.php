<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Db\BankConnection;
use OCA\Faktura\Db\BankConnectionMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Dunning\AutoPolicy;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * The automatic dunning run (docs/dunning.md), once a day per company from
 * the configured hour in the time zone of the owner who switched it on.
 *
 * - mode "approve": nothing is issued; the invoices that would be reminded
 *   are listed under "Overdue" for approval, with a notification when the
 *   list changes.
 * - mode "send": the reminders are issued and sent by e-mail in the name of
 *   that owner, with a summary notification.
 *
 * Sending is held back for the whole company when the mail server is not
 * set up, or when the bank sync is set up but has not fetched for two days
 * (a payment might already be there).
 */
class DunningAutoService {
	private const CONFIG_STATE = 'dunning_auto_state_';
	/** Bank data older than this holds the automatic sending back. */
	public const BANK_MAX_AGE = 2 * 86400;

	public function __construct(
		private DunningService $dunning,
		private CompanyMapper $companies,
		private CompanyUserMapper $memberships,
		private CompanyAccess $access,
		private BankConnectionMapper $bankConnections,
		private DocumentMailService $mail,
		private INotificationManager $notifications,
		private IAppConfig $appConfig,
		private IConfig $config,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Runs every company whose automatic dunning is on and due now.
	 *
	 * @param bool $force run now, even before the hour or a second time today
	 * @return list<array<string, mixed>> the state of each company that ran
	 */
	public function runAll(?int $companyId = null, bool $force = false): array {
		$runs = [];
		foreach ($companyId !== null ? [$companyId] : $this->companies->findAllIds() as $id) {
			try {
				$company = $this->companies->find((int)$id);
			} catch (DoesNotExistException) {
				continue;
			}
			$settings = DunningService::settingsOf($company);
			if ($settings['auto']['mode'] === 'off') {
				continue;
			}
			$localNow = $this->localNow($settings['auto']['runAs']);
			$state = $this->state((int)$id);
			if (!$force && ((int)$localNow->format('G') < $settings['auto']['hour'] || ($state['day'] ?? null) === $localNow->format('Y-m-d'))) {
				continue;
			}
			try {
				$runs[] = $this->runCompany($company, $settings, $localNow->format('Y-m-d'));
			} catch (\Throwable $e) {
				$this->logger->error('Automatic dunning failed', ['exception' => $e, 'companyId' => $id]);
			}
		}
		return $runs;
	}

	/** Last run of a company, for the settings page. */
	public function lastRun(string $userId, int $companyId): ?array {
		$this->access->requireMember($userId, $companyId);
		$state = $this->state($companyId);
		return $state === [] ? null : $state;
	}

	/**
	 * @param array{levels: list<array<string, mixed>>, interestRate: ?string, auto: array{mode: string, maxLevel: int, hour: int, runAs: ?string}} $settings
	 * @return array<string, mixed>
	 */
	private function runCompany(Company $company, array $settings, string $day): array {
		$companyId = (int)$company->getId();
		$mode = $settings['auto']['mode'];
		$runAs = (string)$settings['auto']['runAs'];
		$previous = $this->state($companyId);
		$state = ['day' => $day, 'at' => $this->time->getTime(), 'mode' => $mode, 'sent' => [], 'failed' => [], 'pending' => [], 'attention' => [], 'held' => null];

		try {
			if ($runAs === '') {
				throw new ForbiddenException('No user');
			}
			$this->access->requireEditor($runAs, $companyId);
		} catch (ForbiddenException) {
			$state['held'] = 'run_as';
			$this->save($companyId, $state);
			if (($previous['held'] ?? null) !== 'run_as') {
				foreach ($this->owners($companyId) as $owner) {
					$this->notify($owner, 'dunning_auto_held', $companyId . '-run_as', ['reason' => 'run_as', 'company' => $company->getName()]);
				}
			}
			return ['id' => $companyId, 'name' => $company->getName()] + $state;
		}

		$due = [];
		foreach ($this->dunning->overdueRows($companyId) as $row) {
			if ($row['autoReason'] === null) {
				$due[] = $row;
			} elseif (AutoPolicy::needsAttention($row['autoReason']) && ($row['autoReason'] !== AutoPolicy::NO_EMAIL || $row['reminderDue'])) {
				$state['attention'][] = ['documentId' => $row['documentId'], 'number' => $row['number'], 'reason' => $row['autoReason']];
			}
		}

		// Told once per invoice, not at every run
		$blocked = static fn (array $s): array => array_column(array_filter($s['attention'] ?? [], static fn (array $a): bool => $a['reason'] === AutoPolicy::PAYMENT_TO_ASSIGN), 'documentId');
		if (array_diff($blocked($state), $blocked($previous)) !== []) {
			$this->notify($runAs, 'dunning_auto_payment', $companyId . '-payment', ['count' => count($blocked($state)), 'company' => $company->getName()]);
		}

		if ($mode === 'approve') {
			$state['pending'] = array_map(static fn (array $r): array => ['documentId' => $r['documentId'], 'number' => $r['number']], $due);
			$ids = array_column($state['pending'], 'documentId');
			sort($ids);
			$before = array_column($previous['pending'] ?? [], 'documentId');
			sort($before);
			if ($ids !== [] && $ids !== $before) {
				$this->notify($runAs, 'dunning_auto_pending', $companyId . '-' . $day, ['count' => count($ids), 'company' => $company->getName()]);
			}
			$this->save($companyId, $state);
			return ['id' => $companyId, 'name' => $company->getName()] + $state;
		}

		if ($due !== []) {
			$held = $this->holdReason($runAs, $company);
			if ($held !== null) {
				$state['held'] = $held;
				$state['pending'] = array_map(static fn (array $r): array => ['documentId' => $r['documentId'], 'number' => $r['number']], $due);
				$this->save($companyId, $state);
				if (($previous['held'] ?? null) !== $held) {
					$this->notify($runAs, 'dunning_auto_held', $companyId . '-' . $held, ['reason' => $held, 'company' => $company->getName(), 'count' => count($due)]);
				}
				return ['id' => $companyId, 'name' => $company->getName()] + $state;
			}
		}

		foreach (array_slice($due, 0, AutoPolicy::MAX_PER_RUN) as $row) {
			try {
				$result = $this->dunning->remindAndSend($runAs, $companyId, (int)$row['documentId'], true);
				if ($result['sent']) {
					$state['sent'][] = ['documentId' => $row['documentId'], 'number' => $row['number'], 'level' => $result['dunning']->getLevel()];
				} else {
					$state['failed'][] = ['documentId' => $row['documentId'], 'number' => $row['number'], 'error' => $result['error']];
				}
			} catch (FinalizationException|ForbiddenException|DoesNotExistException $e) {
				$state['failed'][] = ['documentId' => $row['documentId'], 'number' => $row['number'], 'error' => $e->getMessage()];
			} catch (\Throwable $e) {
				// One broken invoice must not stop the others
				$this->logger->error('Automatic dunning: reminder failed', ['exception' => $e, 'documentId' => $row['documentId']]);
				$state['failed'][] = ['documentId' => $row['documentId'], 'number' => $row['number'], 'error' => DunningService::FAILED];
			}
		}
		$state['pending'] = array_map(static fn (array $r): array => ['documentId' => $r['documentId'], 'number' => $r['number']], array_slice($due, AutoPolicy::MAX_PER_RUN));
		$this->save($companyId, $state);
		if ($state['sent'] !== [] || $state['failed'] !== []) {
			$this->notify($runAs, 'dunning_auto_sent', $companyId . '-' . $day, [
				'sent' => count($state['sent']), 'failed' => count($state['failed']), 'attention' => count($state['attention']),
				'company' => $company->getName(),
			]);
		}
		return ['id' => $companyId, 'name' => $company->getName()] + $state;
	}

	/** Why nothing may be sent automatically for the company right now, or null. */
	private function holdReason(string $runAs, Company $company): ?string {
		$server = $this->mail->mailServerStatus($runAs, $company);
		if ($server !== null && in_array($server['state'], ['missing', 'disabled'], true)) {
			return 'mail_server';
		}
		// Every connection counts: one that works says nothing about the account of another
		$accounts = static fn (BankConnection $c): array => array_filter(array_column($c->accountList(), 'bankAccountId'));
		$covered = [];
		$connections = $this->bankConnections->findByCompany((int)$company->getId());
		foreach ($connections as $c) {
			if ($c->getStatus() === BankConnection::STATUS_ACTIVE) {
				$covered = [...$covered, ...$accounts($c)];
			}
		}
		foreach ($connections as $c) {
			$inUse = $c->getStatus() === BankConnection::STATUS_ACTIVE
				// Expired: payments are missing, unless another connection fetches the same accounts
				|| ($c->getStatus() === BankConnection::STATUS_EXPIRED && array_diff($accounts($c), $covered) !== []);
			if ($inUse && (int)$c->lastSuccessAt() < $this->time->getTime() - self::BANK_MAX_AGE) {
				return 'bank_stale';
			}
		}
		return null;
	}

	private function localNow(?string $userId): DateTimeImmutable {
		$zone = $userId !== null ? $this->config->getUserValue($userId, 'core', 'timezone', '') : '';
		if ($zone === '') {
			$zone = (string)$this->config->getSystemValueString('default_timezone', 'UTC');
		}
		try {
			$tz = new DateTimeZone($zone !== '' ? $zone : 'UTC');
		} catch (\Exception) {
			$tz = new DateTimeZone('UTC');
		}
		return (new DateTimeImmutable('@' . $this->time->getTime()))->setTimezone($tz);
	}

	/** @return list<string> */
	private function owners(int $companyId): array {
		$owners = [];
		foreach ($this->memberships->findByCompany($companyId) as $m) {
			if ($m->getRole() === CompanyAccess::ROLE_OWNER) {
				$owners[] = $m->getUserId();
			}
		}
		return $owners;
	}

	/** @return array<string, mixed> */
	private function state(int $companyId): array {
		$state = json_decode($this->appConfig->getValueString(Application::APP_ID, self::CONFIG_STATE . $companyId, ''), true);
		return is_array($state) ? $state : [];
	}

	private function save(int $companyId, array $state): void {
		$this->appConfig->setValueString(Application::APP_ID, self::CONFIG_STATE . $companyId, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
	}

	/** @param array<string, mixed> $params */
	private function notify(string $userId, string $subject, string $objectId, array $params): void {
		if ($userId === '') {
			return;
		}
		try {
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)
				->setUser($userId)
				->setDateTime(new \DateTime('@' . $this->time->getTime()))
				->setObject('dunning_auto', $objectId)
				->setSubject($subject, $params);
			$this->notifications->notify($n);
		} catch (\Throwable $e) {
			$this->logger->warning('Automatic dunning: notification failed', ['exception' => $e]);
		}
	}
}
