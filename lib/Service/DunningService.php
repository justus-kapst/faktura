<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\BankEntry;
use OCA\Faktura\Db\BankEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\Dunning;
use OCA\Faktura\Db\DunningMapper;
use OCA\Faktura\Dunning\AutoPolicy;
use OCA\Faktura\Dunning\DunningTexts;
use OCA\Faktura\Dunning\Interest;
use OCA\Faktura\EInvoice\Formatter;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\EInvoice\PdfTexts;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Payment\Matching\PaymentMatcher;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Payment reminders for overdue invoices.
 *
 * Levels (name, waiting days, fee, payment deadline, text) and an optional
 * interest rate are set per company. A reminder is a letter, not an
 * invoice: fees and interest are damages and carry no VAT (AT and DE).
 * Every reminder is stored with a snapshot of what it says, archived as PDF
 * in the user's files and recorded in the audit log.
 *
 * Automatic dunning (settings "auto", off by default) is run by
 * DunningAutoService; the rules for a single invoice are in AutoPolicy.
 */
class DunningService {
	use TTransactional;

	public const MAX_LEVELS = 5;
	/** Highest limit for small rests: 100.00 */
	private const MAX_SMALL_REST_E6 = 100_000_000;
	public const FAILED = 'The reminder could not be completed. Please check the invoice; details are in the Nextcloud log.';

	public function __construct(
		private DunningMapper $dunnings,
		private DocumentMapper $documents,
		private CompanyMapper $companies,
		private CustomerMapper $customers,
		private CompanyAccess $access,
		private DesignService $design,
		private InvoicePdfRenderer $renderer,
		private DocumentExportService $export,
		private DocumentMailService $mail,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private BankEntryMapper $bankEntries,
		private OpenItems $openItems,
		private LoggerInterface $logger,
	) {
	}

	/** @return array{levels: list<array<string, mixed>>, interestRate: ?string, smallRest: string, auto: array<string, mixed>} */
	public function settings(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return self::settingsOf($this->companies->find($companyId));
	}

	/**
	 * @param array<string, mixed> $input levels, interestRate, smallRest, auto (mode, maxLevel, hour);
	 *                                    without smallRest or auto these settings stay as they are
	 */
	public function updateSettings(string $userId, int $companyId, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$current = self::settingsOf($this->companies->find($companyId));
		$settings = self::validateSettings($input, $current);
		if ($settings['auto']['mode'] !== 'off' && ($current['auto']['mode'] === 'off' || $settings['auto']['runAs'] === null || array_key_exists('auto', $input))) {
			// The automatic run acts in the name of the owner who switched it on or last changed it
			$settings['auto']['runAs'] = $userId;
		}
		$this->atomic(function () use ($userId, $companyId, $settings): void {
			$company = $this->companies->find($companyId);
			$company->setDunningSettings(json_encode($settings, JSON_THROW_ON_ERROR));
			$company->setUpdatedAt($this->time->getTime());
			$this->companies->update($company);
			$this->audit->record($companyId, $userId, 'company', $companyId, 'dunning_settings', $settings);
		}, $this->db);
		return $settings;
	}

	/**
	 * Overdue invoices with the reminder that would be next.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function overdue(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return $this->overdueRows($companyId);
	}

	/**
	 * overdue() without the access check (also used by the automatic run).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function overdueRows(int $companyId): array {
		$today = $this->today();
		$settings = self::settingsOf($this->companies->find($companyId));
		$maxLevel = self::autoMaxLevel($settings);
		$smallRestBelow = intdiv(ScaledDecimal::toInt($settings['smallRest']), 10_000);
		$rows = [];
		$ready = [];
		foreach ($this->documents->findOverdue($companyId, $today->format('Y-m-d')) as $document) {
			$history = $this->dunnings->findByDocument($companyId, (int)$document->getId());
			$last = $history === [] ? null : $history[count($history) - 1];
			$nextLevel = min(count($settings['levels']), ($last?->getLevel() ?? 0) + 1);
			$level = $settings['levels'][$nextLevel - 1];
			// Level 1 is due some days after the due date, later levels some days after the previous reminder
			$since = $last !== null ? substr($last->getIssueDate(), 0, 10) : substr((string)$document->getDueDate(), 0, 10);
			$dueOn = (new DateTimeImmutable($since))->modify(sprintf('+%d days', $level['days']));
			$snapshot = json_decode((string)$document->getCustomerSnapshot(), true) ?: [];
			$open = PaymentService::openAmount($document);
			// A down payment has to be paid in full to be deducted from the final invoice
			$smallRest = !$document->getPrepayment() && $open < $smallRestBelow && $this->paidByCustomer($document) > $open;
			$reminderDue = !$smallRest && $dueOn <= $today && ($last === null || $last->getLevel() < count($settings['levels']));
			$blocked = (bool)$document->getDunningBlocked();
			$directDebit = is_array($snapshot['sepa_direct_debit'] ?? null);
			$reason = AutoPolicy::reason(
				$blocked, $directDebit, $smallRest, $last?->getLevel() ?? 0, $last?->getSentAt() !== null,
				$last !== null ? substr($last->getDeadline(), 0, 10) : null, $reminderDue,
				trim((string)($snapshot['email'] ?? '')) !== '', $maxLevel, $today,
			);
			if ($reason === null || $reason === AutoPolicy::NO_EMAIL) {
				$ready[] = $document;
			}
			$rows[(int)$document->getId()] = [
				'documentId' => $document->getId(),
				'number' => $document->getNumber(),
				'customerName' => $snapshot['name'] ?? '',
				'customerEmail' => $snapshot['email'] ?? null,
				'dueDate' => substr((string)$document->getDueDate(), 0, 10),
				'daysOverdue' => Interest::days(new DateTimeImmutable(substr((string)$document->getDueDate(), 0, 10)), $today),
				'grossTotal' => $document->getGrossTotal(),
				'openAmount' => $open,
				'currency' => $document->getCurrency(),
				'level' => $last?->getLevel() ?? 0,
				'lastReminder' => $last?->jsonSerialize(),
				'nextLevel' => $nextLevel,
				'nextLevelName' => $level['name'],
				'nextDueOn' => $dueOn->format('Y-m-d'),
				'reminderDue' => $reminderDue,
				'smallRest' => $smallRest,
				'blocked' => $blocked,
				'directDebit' => $directDebit,
				// null: the automatic run would issue the next reminder now
				'autoReason' => $reason,
				// The bank transaction that may pay the invoice, for the reason "payment_to_assign"
				'waitingPayment' => null,
				'history' => array_map(static fn (Dunning $d): array => $d->jsonSerialize(), $history),
			];
		}
		foreach ($this->waitingPayments($companyId, $ready) as $documentId => $payment) {
			$rows[$documentId]['autoReason'] = AutoPolicy::PAYMENT_TO_ASSIGN;
			$rows[$documentId]['waitingPayment'] = $payment;
		}
		return array_values($rows);
	}

	/** Payments in cents, without the credit notes that count as paid as well. */
	private function paidByCustomer(Document $document): int {
		return $document->getPaidTotal() === 0 ? 0 : $document->getPaidTotal() - array_sum(array_map(
			static fn (Document $c): int => $c->getGrossTotal(),
			$this->documents->findCorrections($document->getCompanyId(), (int)$document->getId()),
		));
	}

	/**
	 * The unassigned incoming payment that fits each of the invoices best.
	 * Money that arrived before an invoice was issued counts only if it names the invoice.
	 *
	 * @param list<Document> $documents
	 * @return array<int, array{id: int, bookingDate: string, amount: int, currency: string, counterpartyName: ?string}> keyed by document id
	 */
	private function waitingPayments(int $companyId, array $documents): array {
		$entries = $documents === [] ? [] : array_filter(
			$this->bankEntries->findByStatus($companyId, BankEntry::STATUS_OPEN),
			static fn (BankEntry $e): bool => $e->getAmount() > 0,
		);
		if ($entries === []) {
			return [];
		}
		$items = array_values($this->openItems->find($companyId, $documents));
		$issued = [];
		foreach ($documents as $document) {
			$issued[(int)$document->getId()] = substr((string)$document->getIssueDate(), 0, 10);
		}
		$matcher = new PaymentMatcher();
		$found = $score = [];
		foreach ($entries as $entry) {
			$tx = $entry->toTransaction();
			foreach ($matcher->match($tx, $items)->proposals as $proposal) {
				foreach ($proposal->allocations as $allocation) {
					$id = $allocation->item->documentId;
					$fits = $tx->bookingDate >= $issued[$id] || in_array('number', $proposal->reasons, true);
					if ($fits && $proposal->score > ($score[$id] ?? 0)) {
						$score[$id] = $proposal->score;
						$found[$id] = [
							'id' => (int)$entry->getId(), 'bookingDate' => $tx->bookingDate, 'amount' => $entry->getAmount(),
							'currency' => $entry->getCurrency(), 'counterpartyName' => $entry->getCounterpartyName(),
						];
					}
				}
			}
		}
		return $found;
	}

	/** @return list<Dunning> */
	public function history(string $userId, int $companyId, int $documentId): array {
		$this->access->requireMember($userId, $companyId);
		return $this->dunnings->findByDocument($companyId, $documentId);
	}

	/**
	 * Issues the next reminder for an invoice and archives its PDF.
	 *
	 * @param bool $automatic issued by the automatic run or its approval: fees
	 *                        and interest only for business customers (AT § 1333 ABGB,
	 *                        DE § 286 Abs. 3 / § 288 BGB, see ROADMAP.md)
	 */
	public function create(string $userId, int $companyId, int $documentId, bool $automatic = false): Dunning {
		$this->access->requireEditor($userId, $companyId);
		$company = $this->companies->find($companyId);
		$settings = self::settingsOf($company);
		$today = $this->today();

		$dunning = $this->atomic(function () use ($userId, $companyId, $documentId, $company, $settings, $today, $automatic): Dunning {
			// Two requests at once (a retry, two users, the automatic run) must not issue two levels
			$this->audit->lock($companyId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			$dunning = $this->draft($userId, $company, $document, $settings, $today, $automatic);
			$level = $dunning->getLevel();
			$dunning = $this->dunnings->insert($dunning);

			$document->setDunningLevel(max($document->getDunningLevel(), $level));
			$this->documents->update($document);
			$this->audit->record($companyId, $userId, 'document', $documentId, 'dunning', [
				'dunning_id' => $dunning->getId(), 'level' => $level, 'open' => $dunning->getOpenAmount(),
				'fee' => $dunning->getFee(), 'interest' => $dunning->getInterest(), 'deadline' => $dunning->getDeadline(),
			] + ($automatic ? ['automatic' => true] : []));
			return $dunning;
		}, $this->db);

		try {
			$this->archive($userId, $companyId, $dunning);
		} catch (LockedException $e) {
			// The reminder is issued, trying again would be refused; pdf() creates the letter from it
			$this->logger->error('Could not store the PDF of a payment reminder', ['exception' => $e, 'documentId' => $documentId]);
		}
		return $dunning;
	}

	/**
	 * The letter create() would issue now, without issuing it.
	 *
	 * @return array{pdf: string, filename: string}
	 */
	public function preview(string $userId, int $companyId, int $documentId): array {
		$this->access->requireEditor($userId, $companyId);
		$company = $this->companies->find($companyId);
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $documentId);
		$dunning = $this->draft($userId, $company, $document, self::settingsOf($company), $this->today(), false);
		return ['pdf' => $this->render($companyId, $dunning), 'filename' => $this->fileName($dunning)];
	}

	/**
	 * The next reminder of an invoice, not stored yet.
	 *
	 * @param array<string, mixed> $settings see settingsOf()
	 * @throws FinalizationException if no reminder is possible now
	 */
	private function draft(string $userId, Company $company, Document $document, array $settings, DateTimeImmutable $today, bool $automatic): Dunning {
		$companyId = (int)$company->getId();
		$documentId = (int)$document->getId();
		if ($document->getType() !== 'invoice' || $document->getStatus() !== 'final') {
			throw new FinalizationException('dunning', 'Reminders can only be created for issued invoices.');
		}
		$openCents = PaymentService::openAmount($document);
		if ($openCents <= 0) {
			throw new FinalizationException('dunning', 'The invoice is paid.');
		}
		if ($document->getDueDate() !== null && substr($document->getDueDate(), 0, 10) >= $today->format('Y-m-d')) {
			throw new FinalizationException('dunning', 'The invoice is not due yet.');
		}
		$history = $this->dunnings->findByDocument($companyId, $documentId);
		foreach ($history as $earlier) {
			if (substr($earlier->getIssueDate(), 0, 10) === $today->format('Y-m-d')) {
				throw new FinalizationException('dunning', 'This invoice already got a reminder today. The next one is possible from tomorrow.');
			}
		}
		$level = min(count($settings['levels']), count($history) === 0 ? 1 : $history[count($history) - 1]->getLevel() + 1);
		$config = $settings['levels'][$level - 1];

		$currency = $document->getCurrency();
		$open = Money::ofMinor($openCents, $currency);
		$charges = !$automatic || self::isBusiness($document);
		$fee = $charges ? Money::of($config['fee'], $currency) : Money::zero($currency);
		$previousFees = array_sum(array_map(static fn (Dunning $d): int => $d->getFee(), $history));
		$rateE6 = $charges && $settings['interestRate'] !== null ? ScaledDecimal::toInt($settings['interestRate']) : 0;
		$due = new DateTimeImmutable(substr((string)$document->getDueDate(), 0, 10));
		$days = Interest::days($due, $today);
		$interest = Interest::amount($open, $rateE6, $days);
		$deadline = $today->modify(sprintf('+%d days', $config['deadlineDays']));

		$snapshot = $this->letter($company, $document, $level, $config, $open, Money::ofMinor($previousFees + $fee->getMinor(), $currency), $interest, $rateE6, $days, $today, $deadline);

		$dunning = new Dunning();
		$dunning->setCompanyId($companyId);
		$dunning->setDocumentId($documentId);
		$dunning->setLevel($level);
		$dunning->setIssueDate($today->format('Y-m-d'));
		$dunning->setDeadline($deadline->format('Y-m-d'));
		$dunning->setOpenAmount($openCents);
		$dunning->setFee($fee->getMinor());
		$dunning->setInterest($interest->getMinor());
		$dunning->setInterestRateE6($rateE6);
		$dunning->setSnapshot(json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
		$dunning->setCreatedBy($userId);
		$dunning->setCreatedAt($this->time->getTime());
		return $dunning;
	}

	/** @return array{pdf: string, filename: string} */
	public function pdf(string $userId, int $companyId, int $dunningId): array {
		$this->access->requireMember($userId, $companyId);
		/** @var Dunning $dunning */
		$dunning = $this->dunnings->findInCompany($companyId, $dunningId);
		$file = $this->export->archivedFile($companyId, $dunning->getPdfFileId());
		if ($file !== null) {
			return ['pdf' => $file->getContent(), 'filename' => $file->getName()];
		}
		return ['pdf' => $this->render($companyId, $dunning), 'filename' => $this->fileName($dunning)];
	}

	/** @return array{to: string, cc: string, subject: string, body: string, attachments: list<string>, replyTo: ?string, mailServer: ?array{state: string, canConfigure: bool, settingsUrl: ?string}} */
	public function mailSuggestion(string $userId, int $companyId, int $dunningId): array {
		$this->access->requireMember($userId, $companyId);
		/** @var Dunning $dunning */
		$dunning = $this->dunnings->findInCompany($companyId, $dunningId);
		$snapshot = json_decode($dunning->getSnapshot(), true);
		$company = $this->companies->find($companyId);
		$d = DunningTexts::texts($snapshot['lang']);
		return [
			'to' => (string)($snapshot['buyer']['email'] ?? ''),
			'cc' => '',
			'subject' => sprintf($d['subject'], $snapshot['title'], $snapshot['invoiceNumber']) . ' – ' . $company->getName(),
			'body' => $d['greeting'] . "\n\n" . $snapshot['letter'] . "\n\n" . $d['closing'] . "\n" . $company->getName(),
			'attachments' => [$this->fileName($dunning), DocumentExportService::fileBase((string)$snapshot['invoiceNumber']) . '.pdf'],
			'replyTo' => $company->getEmail(),
			'mailServer' => $this->mail->mailServerStatus($userId, $company),
		];
	}

	/** Sends the reminder with the invoice attached. */
	public function send(string $userId, int $companyId, int $dunningId, array $input, bool $automatic = false): Dunning {
		$this->access->requireEditor($userId, $companyId);
		[$to, $cc] = $this->mail->recipients($input['to'] ?? null, $input['cc'] ?? null);
		$v = new Validator($input);
		$subject = (string)$v->string('subject', true, 255);
		$body = (string)$v->string('body', true, 20000);
		$copy = $v->bool('copyToCompany', false);
		$v->throwIfInvalid();

		/** @var Dunning $dunning */
		$dunning = $this->dunnings->findInCompany($companyId, $dunningId);
		$letter = $this->pdf($userId, $companyId, $dunningId);
		$file = $this->export->archivedFile($companyId, $dunning->getPdfFileId());
		if ($file !== null && !$this->export->isAsRecorded($companyId, $dunning->getDocumentId(), 'dunning_export', 'pdf_sha256', $file)) {
			throw new EInvoiceException('file_changed', 'The stored reminder letter was changed after it was issued, so it is not sent. Please restore the original version in Files, or delete the changed file: the letter is then created again.');
		}
		$invoice = $this->export->exportUnchanged($companyId, $dunning->getDocumentId(), $userId)['pdf'];
		$attachments = [
			['name' => $letter['filename'], 'content' => $letter['pdf'], 'mime' => 'application/pdf'],
			['name' => $invoice->getName(), 'content' => $invoice->getContent(), 'mime' => 'application/pdf'],
		];
		$this->mail->deliver($this->companies->find($companyId), $to, $cc, $subject, $body, $copy, $attachments, $dunning->getDocumentId());

		return $this->atomic(function () use ($userId, $companyId, $dunningId, $to, $attachments, $automatic): Dunning {
			/** @var Dunning $dunning */
			$dunning = $this->dunnings->findInCompany($companyId, $dunningId);
			$dunning->setSentAt($this->time->getTime());
			$this->dunnings->update($dunning);
			$this->audit->record($companyId, $userId, 'document', $dunning->getDocumentId(), 'dunning_send', [
				'dunning_id' => $dunningId, 'to' => $to,
				'attachments' => array_map(static fn (array $a): array => ['name' => $a['name'], 'sha256' => hash('sha256', $a['content'])], $attachments),
			] + ($automatic ? ['automatic' => true] : []));
			return $dunning;
		}, $this->db);
	}

	/**
	 * Issues the next reminder and sends it with the suggested text to the
	 * customer's address (copy to the company address, if there is one).
	 * When sending fails, the issued reminder stays and is reported unsent.
	 *
	 * @return array{dunning: Dunning, sent: bool, error: ?string}
	 */
	public function remindAndSend(string $userId, int $companyId, int $documentId, bool $automatic = false): array {
		$this->access->requireEditor($userId, $companyId);
		try {
			// Before the reminder is issued: without the invoice it could not be sent
			$this->export->exportUnchanged($companyId, $documentId, $userId);
		} catch (EInvoiceException $e) {
			throw new FinalizationException($e->reason, $e->getMessage());
		} catch (LockedException) {
			throw new FinalizationException('locked', LockService::LOCKED);
		}
		$dunning = $this->create($userId, $companyId, $documentId, $automatic);
		try {
			$suggestion = $this->mailSuggestion($userId, $companyId, (int)$dunning->getId());
			$company = $this->companies->find($companyId);
			$sent = $this->send($userId, $companyId, (int)$dunning->getId(), [
				'to' => $suggestion['to'], 'cc' => '', 'subject' => $suggestion['subject'], 'body' => $suggestion['body'],
				'copyToCompany' => ($company->getEmail() ?? '') !== '',
			], $automatic);
			return ['dunning' => $sent, 'sent' => true, 'error' => null];
		} catch (EInvoiceException|FinalizationException|ValidationException $e) {
			return ['dunning' => $dunning, 'sent' => false, 'error' => $e->getMessage()];
		} catch (LockedException) {
			return ['dunning' => $dunning, 'sent' => false, 'error' => LockService::LOCKED];
		}
	}

	/** The customer of the invoice is a business (snapshot kind), not a consumer or unknown. */
	public static function isBusiness(Document $document): bool {
		$snapshot = json_decode((string)$document->getCustomerSnapshot(), true) ?: [];
		return ($snapshot['kind'] ?? null) === 'business';
	}

	/**
	 * Approval of the automatic run: issues and sends the next reminder of
	 * each invoice that the automatic rules would remind now.
	 *
	 * @param list<int> $documentIds
	 * @return list<array{documentId: int, number: ?string, dunningId: ?int, sent: bool, error: ?string}>
	 */
	public function approve(string $userId, int $companyId, array $documentIds): array {
		$this->access->requireEditor($userId, $companyId);
		$rows = array_column($this->overdueRows($companyId), null, 'documentId');
		$results = [];
		foreach (array_values(array_unique(array_map('intval', $documentIds))) as $id) {
			$row = $rows[$id] ?? null;
			if ($row === null || $row['autoReason'] !== null) {
				$results[] = ['documentId' => $id, 'number' => $row['number'] ?? null, 'dunningId' => null, 'sent' => false,
					'error' => 'This invoice is not waiting for an automatic reminder (any more).'];
				continue;
			}
			try {
				$r = $this->remindAndSend($userId, $companyId, $id, true);
				$results[] = ['documentId' => $id, 'number' => $row['number'], 'dunningId' => (int)$r['dunning']->getId(), 'sent' => $r['sent'], 'error' => $r['error']];
			} catch (FinalizationException $e) {
				$results[] = ['documentId' => $id, 'number' => $row['number'], 'dunningId' => null, 'sent' => false, 'error' => $e->getMessage()];
			} catch (\Throwable $e) {
				// The others are still sent, and the user sees which one was not
				$this->logger->error('Payment reminder failed', ['exception' => $e, 'documentId' => $id]);
				$results[] = ['documentId' => $id, 'number' => $row['number'], 'dunningId' => null, 'sent' => false, 'error' => self::FAILED];
			}
		}
		return $results;
	}

	/** Keeps an invoice out of the automatic run (manual reminders stay possible). */
	public function setBlocked(string $userId, int $companyId, int $documentId, bool $blocked): array {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $documentId, $blocked): array {
			$this->audit->lock($companyId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			if ($document->getType() !== 'invoice') {
				throw new FinalizationException('dunning', 'Only invoices are reminded.');
			}
			if ((bool)$document->getDunningBlocked() !== $blocked) {
				$document->setDunningBlocked($blocked);
				$document->setUpdatedAt($this->time->getTime());
				$this->documents->update($document);
				$this->audit->record($companyId, $userId, 'document', $documentId, 'dunning_block', ['blocked' => $blocked]);
			}
			return ['documentId' => $documentId, 'blocked' => $blocked];
		}, $this->db);
	}

	private function archive(string $userId, int $companyId, Dunning $dunning): void {
		$pdf = $this->render($companyId, $dunning);
		$file = $this->export->storeNew($companyId, 'Mahnungen', substr($dunning->getIssueDate(), 0, 4), $this->fileName($dunning), $pdf);
		$this->atomic(function () use ($userId, $companyId, $dunning, $file, $pdf): void {
			$dunning->setPdfFileId($file->getId());
			$this->dunnings->update($dunning);
			$this->audit->record($companyId, $userId, 'document', $dunning->getDocumentId(), 'dunning_export', [
				'dunning_id' => $dunning->getId(), 'pdf_file_id' => $file->getId(), 'pdf_sha256' => hash('sha256', $pdf),
			]);
		}, $this->db);
	}

	private function render(int $companyId, Dunning $dunning): string {
		$vm = json_decode($dunning->getSnapshot(), true);
		return $this->renderer->renderDunning($vm, $this->design->renderOptions($companyId));
	}

	private function fileName(Dunning $dunning): string {
		$snapshot = json_decode($dunning->getSnapshot(), true);
		return DocumentExportService::fileBase((string)$snapshot['invoiceNumber']) . '-Mahnstufe-' . $dunning->getLevel() . '.pdf';
	}

	/**
	 * Everything printed on the letter, pre-formatted (stored as snapshot).
	 *
	 * @param array{name: string, days: int, fee: string, deadlineDays: int, text: ?string} $config
	 * @return array<string, mixed>
	 */
	private function letter(Company $company, Document $document, int $level, array $config, Money $open, Money $fees, Money $interest, int $rateE6, int $days, DateTimeImmutable $today, DateTimeImmutable $deadline): array {
		$language = $document->getLanguage() === 'en' ? 'en' : 'de';
		$f = new Formatter($language);
		$d = DunningTexts::texts($language);
		$seller = json_decode((string)$document->getCompanySnapshot(), true) ?: DocumentFinalizer::companySnapshot($company);
		$buyer = json_decode((string)$document->getCustomerSnapshot(), true) ?: [];
		$currency = $document->getCurrency();
		$gross = Money::ofMinor($document->getGrossTotal(), $currency);
		$paid = Money::ofMinor($document->getPaidTotal(), $currency);
		$total = $open->plus($fees)->plus($interest);
		$name = $config['name'];
		if ($language === 'en') {
			$name = self::englishName($level, $name);
		}
		$invoiceDate = $f->date(new DateTimeImmutable(substr((string)$document->getIssueDate(), 0, 10)));
		$text = DunningTexts::fill($config['text'] ?? DunningTexts::letter($level, $language), [
			'number' => (string)$document->getNumber(),
			'date' => $invoiceDate,
			'amount' => $f->money($gross),
			'open' => $f->money($open),
			'total' => $f->money($total),
			'deadline' => $f->date($deadline),
		]);
		$iban = (string)($seller['iban'] ?? '');
		return [
			't' => $this->renderer->texts($language, (string)($seller['country_code'] ?? '')),
			'd' => $d,
			'lang' => $language,
			'title' => $name,
			'number' => '',
			'seller' => $seller + ['vat_id' => null, 'tax_number' => null, 'iban' => null, 'iban_formatted' => trim(chunk_split(strtoupper(str_replace(' ', '', $iban)), 4, ' '))],
			'buyer' => $buyer + ['street' => null, 'postal_code' => null, 'city' => null, 'vat_id' => null, 'country_code' => ''],
			'buyerCountry' => PdfTexts::country((string)($buyer['country_code'] ?? ''), $language),
			'issueDate' => $f->date($today),
			'invoiceNumber' => (string)$document->getNumber(),
			'invoiceDate' => $invoiceDate,
			'dueDate' => $f->date(new DateTimeImmutable(substr((string)$document->getDueDate(), 0, 10))),
			'invoiceTotal' => $f->money($gross),
			'paid' => $paid->getMinor() > 0 ? $f->money($paid) : null,
			'paidLabel' => $language === 'en' ? 'Paid / credited' : 'Bezahlt bzw. gutgeschrieben',
			'open' => $f->money($open),
			'fees' => $fees->getMinor() > 0 ? $f->money($fees) : null,
			'interest' => $interest->getMinor() > 0 ? $f->money($interest) : null,
			'interestLabel' => sprintf($d['interest'], $f->number(ScaledDecimal::toString($rateE6), 0, 4), $days),
			'total' => $f->money($total),
			'deadline' => $f->date($deadline),
			'letter' => $text,
			'payment' => $iban !== '' ? sprintf($d['payment'], $document->getNumber()) : null,
		];
	}

	private static function englishName(int $level, string $name): string {
		$german = array_column(DunningTexts::defaultLevels(), 'name');
		$english = ['Payment reminder', 'First reminder', 'Final reminder'];
		$index = array_search($name, $german, true);
		return $index === false ? $name : $english[$index];
	}

	/**
	 * @return array{levels: list<array{name: string, days: int, fee: string, deadlineDays: int, text: ?string}>, interestRate: ?string,
	 *               smallRest: string, auto: array{mode: string, maxLevel: int, hour: int, runAs: ?string}}
	 */
	public static function settingsOf(Company $company): array {
		$stored = json_decode((string)$company->getDunningSettings(), true);
		$auto = self::autoOf(is_array($stored) && is_array($stored['auto'] ?? null) ? $stored['auto'] : []);
		if (!is_array($stored) || !is_array($stored['levels'] ?? null) || $stored['levels'] === []) {
			return ['levels' => DunningTexts::defaultLevels(), 'interestRate' => null, 'smallRest' => AutoPolicy::SMALL_REST_BELOW, 'auto' => $auto];
		}
		return [
			'levels' => $stored['levels'], 'interestRate' => $stored['interestRate'] ?? null,
			// Settings saved earlier do not have it
			'smallRest' => (string)($stored['smallRest'] ?? AutoPolicy::SMALL_REST_BELOW), 'auto' => $auto,
		];
	}

	/** Highest level the automatic run issues: the configured one, at most the number of levels. */
	public static function autoMaxLevel(array $settings): int {
		$count = count($settings['levels']);
		$max = (int)($settings['auto']['maxLevel'] ?? 0);
		return $max < 1 ? $count : min($max, $count);
	}

	/** @return array{mode: string, maxLevel: int, hour: int, runAs: ?string} */
	private static function autoOf(array $auto): array {
		$mode = in_array($auto['mode'] ?? null, AutoPolicy::MODES, true) ? $auto['mode'] : 'off';
		return [
			'mode' => $mode,
			// 0 = up to the last level
			'maxLevel' => max(0, min(self::MAX_LEVELS, (int)($auto['maxLevel'] ?? 0))),
			'hour' => max(0, min(23, (int)($auto['hour'] ?? 9))),
			'runAs' => is_string($auto['runAs'] ?? null) && $auto['runAs'] !== '' ? $auto['runAs'] : null,
		];
	}

	/**
	 * @param array{smallRest: string, auto: array{mode: string, maxLevel: int, hour: int, runAs: ?string}} $current
	 * @return array{levels: list<array{name: string, days: int, fee: string, deadlineDays: int, text: ?string}>, interestRate: ?string,
	 *               smallRest: string, auto: array{mode: string, maxLevel: int, hour: int, runAs: ?string}}
	 */
	private static function validateSettings(array $input, array $current): array {
		$errors = [];
		$levels = [];
		$rawLevels = is_array($input['levels'] ?? null) ? array_values($input['levels']) : [];
		if ($rawLevels === [] || count($rawLevels) > self::MAX_LEVELS) {
			$errors['levels'] = sprintf('Between 1 and %d levels', self::MAX_LEVELS);
		}
		foreach (array_slice($rawLevels, 0, self::MAX_LEVELS) as $i => $raw) {
			$v = new Validator(is_array($raw) ? $raw : []);
			$name = $v->string('name', true, 64);
			$days = $v->int('days', 0, 365);
			$deadlineDays = $v->int('deadlineDays', 1, 90);
			$fee = ($raw['fee'] ?? '') === '' ? 0 : $v->cents('fee');
			$text = $v->string('text', false, 4000);
			foreach ($v->errors() as $field => $message) {
				$errors['levels.' . $i . '.' . $field] = $message;
			}
			$levels[] = [
				'name' => (string)$name, 'days' => $days ?? 0, 'fee' => ScaledDecimal::toString($fee * 10000),
				'deadlineDays' => $deadlineDays ?? 7, 'text' => $text,
			];
		}
		$v = new Validator($input);
		$rate = $v->decimalE6('interestRate');
		if ($rate !== null && ($rate < 0 || $rate > 30_000_000)) {
			$v->addError('interestRate', 'Out of range');
		}
		$smallRest = array_key_exists('smallRest', $input) ? $v->cents('smallRest') * 10_000 : ScaledDecimal::toInt($current['smallRest']);
		if ($smallRest > self::MAX_SMALL_REST_E6) {
			$v->addError('smallRest', 'Between 0 and 100');
		}
		$errors += $v->errors();

		$auto = $current['auto'];
		if (is_array($input['auto'] ?? null)) {
			$a = new Validator($input['auto']);
			$mode = $a->string('mode', true, 16);
			if ($mode !== null && !in_array($mode, AutoPolicy::MODES, true)) {
				$a->addError('mode', 'Unknown mode');
			}
			$maxLevel = $a->int('maxLevel', 0, self::MAX_LEVELS);
			$hour = $a->int('hour', 0, 23);
			foreach ($a->errors() as $field => $message) {
				$errors['auto.' . $field] = $message;
			}
			$auto = self::autoOf(['mode' => $mode, 'maxLevel' => $maxLevel ?? 0, 'hour' => $hour ?? 9, 'runAs' => $current['auto']['runAs']]);
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
		if ($auto['mode'] === 'off') {
			$auto['runAs'] = null;
		}
		return [
			'levels' => $levels, 'interestRate' => $rate === null || $rate === 0 ? null : ScaledDecimal::toString($rate),
			'smallRest' => ScaledDecimal::toString($smallRest), 'auto' => $auto,
		];
	}

	private function today(): DateTimeImmutable {
		return new DateTimeImmutable(LocalDate::today($this->time));
	}
}
