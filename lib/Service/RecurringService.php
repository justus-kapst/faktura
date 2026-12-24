<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\Recurring;
use OCA\Faktura\Db\RecurringMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Recurring\Schedule;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Recurring invoices: a template document plus a schedule. A background job
 * (RecurringInvoiceJob) calls runDue() and creates one invoice per period,
 * optionally finalizes it and sends it to the customer.
 *
 * Texts of the template may contain {period}, {month}, {quarter} and {year};
 * they are filled in with the service period of each invoice.
 */
class RecurringService {
	use TTransactional;

	public const MODES = ['draft', 'finalize', 'send'];
	/** Periods caught up per profile and run, if the job did not run for a while */
	private const MAX_CATCH_UP = 12;

	public function __construct(
		private RecurringMapper $recurring,
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private DocumentTaxMapper $taxes,
		private DocumentService $documentService,
		private DocumentExportService $export,
		private DocumentMailService $mail,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private LoggerInterface $logger,
	) {
	}

	/** @return list<array<string, mixed>> profiles with their template */
	public function list(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$result = [];
		foreach ($this->recurring->findAllInCompany($companyId) as $profile) {
			$result[] = $this->present($profile);
		}
		return $result;
	}

	/** @return array<string, mixed> */
	public function get(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		return $this->present($this->recurring->findInCompany($companyId, $id));
	}

	/**
	 * Copies a document into a new template and creates the schedule.
	 *
	 * @param array<string, mixed> $input frequency, startDate, endDate, mode
	 */
	public function createFromDocument(string $userId, int $companyId, int $documentId, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		$source = $this->documentService->get($userId, $companyId, $documentId);
		if (!in_array($source['document']->getType(), ['invoice', 'quote'], true) || $source['document']->getPrepayment()) {
			throw new FinalizationException('type', 'Only invoices and quotes can be used for recurring invoices.');
		}
		$settings = $this->validate($input, null);
		$copy = DocumentService::copyInput($source['document'], DocumentService::ownLines($source['lines']));
		// The service period is set for each invoice
		unset($copy['serviceDateFrom'], $copy['serviceDateTo']);
		$template = $this->documentService->create($userId, $companyId, ['type' => 'invoice'] + $copy, 'template');

		return $this->atomic(function () use ($userId, $companyId, $template, $settings): array {
			$now = $this->time->getTime();
			$profile = new Recurring();
			$profile->setCompanyId($companyId);
			$profile->setTemplateId($template->getId());
			$profile->setRunAs($userId);
			$profile->setActive(true);
			$profile->setCreatedAt($now);
			$profile->setUpdatedAt($now);
			$this->apply($profile, $settings);
			$profile = $this->recurring->insert($profile);
			$this->audit->record($companyId, $userId, 'recurring', $profile->getId(), 'create', $settings);
			return $this->present($profile);
		}, $this->db);
	}

	/** @param array<string, mixed> $input frequency, startDate, endDate, mode, active */
	public function update(string $userId, int $companyId, int $id, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $id, $input): array {
			/** @var Recurring $profile */
			$profile = $this->recurring->findInCompany($companyId, $id);
			$settings = $this->validate($input, $profile);
			$before = $this->settingsOf($profile);
			$this->apply($profile, $settings);
			// The user who last saved the schedule receives the files
			$profile->setRunAs($userId);
			$profile->setLastError(null);
			$profile->setUpdatedAt($this->time->getTime());
			$this->recurring->update($profile);
			$changes = AuditDiff::changes($before, $this->settingsOf($profile));
			if ($changes !== []) {
				$this->audit->record($companyId, $userId, 'recurring', $id, 'update', $changes);
			}
			return $this->present($profile);
		}, $this->db);
	}

	/** Deletes the schedule and its template; invoices already created stay. */
	public function delete(string $userId, int $companyId, int $id): void {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($userId, $companyId, $id): void {
			/** @var Recurring $profile */
			$profile = $this->recurring->findInCompany($companyId, $id);
			$templateId = $profile->getTemplateId();
			$this->lines->deleteByDocument($companyId, $templateId);
			$this->taxes->deleteByDocument($companyId, $templateId);
			try {
				$this->documents->delete($this->documents->findInCompany($companyId, $templateId));
			} catch (DoesNotExistException) {
			}
			$this->recurring->delete($profile);
			$this->audit->record($companyId, $userId, 'recurring', $id, 'delete', ['template_id' => $templateId]);
		}, $this->db);
	}

	/**
	 * Creates the invoices of all due periods. Called by the background job.
	 *
	 * @param ?int $companyId only this company (tests); null for all
	 * @return int number of invoices created
	 */
	public function runDue(?DateTimeImmutable $today = null, ?int $companyId = null): int {
		$today ??= new DateTimeImmutable('@' . $this->time->getTime());
		$created = 0;
		foreach ($this->recurring->findDue($today->format('Y-m-d'), $companyId) as $profile) {
			for ($i = 0; $i < self::MAX_CATCH_UP; $i++) {
				$document = $this->runOnce($profile->getCompanyId(), (int)$profile->getId(), $today);
				if ($document === null) {
					break;
				}
				$created++;
			}
		}
		return $created;
	}

	/**
	 * Creates the invoice for the next due period of one profile, if any.
	 * The profile row is advanced in the same transaction as the draft is
	 * created, so a period is never billed twice.
	 */
	public function runOnce(int $companyId, int $id, DateTimeImmutable $today): ?Document {
		try {
			$result = $this->atomic(function () use ($companyId, $id, $today): ?array {
				/** @var Recurring $profile */
				$profile = $this->recurring->findInCompany($companyId, $id);
				$next = $profile->getNextDate() !== null ? new DateTimeImmutable(substr($profile->getNextDate(), 0, 10)) : null;
				if (!$profile->getActive() || $next === null || $next > $today) {
					return null;
				}
				$userId = $profile->getRunAs();
				$this->access->requireEditor($userId, $companyId);

				$start = new DateTimeImmutable(substr($profile->getStartDate(), 0, 10));
				[$from, $to] = Schedule::period($start, $profile->getFrequency(), $next);
				$template = $this->documentService->get($userId, $companyId, $profile->getTemplateId());
				$input = $this->invoiceInput($template['document'], $template['lines'], $from, $to, $today);
				$document = $this->documentService->create($userId, $companyId, $input);

				$following = Schedule::next($start, $profile->getFrequency(), $next);
				$end = $profile->getEndDate() !== null ? new DateTimeImmutable(substr($profile->getEndDate(), 0, 10)) : null;
				$profile->setNextDate($end !== null && $following > $end ? null : $following->format('Y-m-d'));
				$profile->setLastDocumentId($document->getId());
				$profile->setLastRunAt($this->time->getTime());
				$profile->setLastError(null);
				$this->recurring->update($profile);
				$this->audit->record($companyId, $userId, 'recurring', $id, 'run', [
					'document_id' => $document->getId(), 'period_from' => $from->format('Y-m-d'), 'period_to' => $to->format('Y-m-d'),
				]);
				return ['document' => $document, 'mode' => $profile->getMode(), 'userId' => $userId];
			}, $this->db);
		} catch (ForbiddenException|DoesNotExistException $e) {
			$this->fail($companyId, $id, 'The schedule was paused: its owner is no longer a member of the company or the template is missing.', true);
			return null;
		}
		if ($result === null) {
			return null;
		}

		/** @var Document $document */
		$document = $result['document'];
		if ($result['mode'] !== 'draft') {
			$this->finish($companyId, $id, $document, $result['mode'], $result['userId']);
		}
		return $document;
	}

	/** Finalizes, archives and optionally sends; problems leave a draft and a note. */
	private function finish(int $companyId, int $id, Document $document, string $mode, string $userId): void {
		try {
			$this->documentService->finalize($userId, $companyId, (int)$document->getId());
			$this->export->export($companyId, (int)$document->getId(), $userId);
			if ($mode === 'send') {
				$suggestion = $this->mail->suggestion($userId, $companyId, (int)$document->getId());
				if ($suggestion['to'] === '') {
					throw new FinalizationException('mail', 'The customer has no e-mail address; the invoice was finalized but not sent.');
				}
				$this->mail->send($userId, $companyId, (int)$document->getId(), $suggestion);
			}
		} catch (FinalizationException|ValidationException $e) {
			$this->fail($companyId, $id, $e->getMessage(), false);
		} catch (\Throwable $e) {
			$this->logger->error('Recurring invoice could not be completed', ['exception' => $e, 'recurringId' => $id]);
			$this->fail($companyId, $id, 'The invoice was created but could not be completed. Please check it.', false);
		}
	}

	private function fail(int $companyId, int $id, string $message, bool $pause): void {
		try {
			/** @var Recurring $profile */
			$profile = $this->recurring->findInCompany($companyId, $id);
			$profile->setLastError(mb_substr($message, 0, 1000));
			if ($pause) {
				$profile->setActive(false);
			}
			$this->recurring->update($profile);
		} catch (DoesNotExistException) {
		}
	}

	/**
	 * @param list<\OCA\Faktura\Db\DocumentLine> $lines
	 * @return array<string, mixed>
	 */
	private function invoiceInput(Document $template, array $lines, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $today): array {
		$input = ['type' => 'invoice'] + DocumentService::copyInput($template, $lines);
		$language = $template->getLanguage() ?: 'de';
		$country = $template->getCountryCode();
		$fill = static fn (?string $text): ?string => Schedule::fill($text, $from, $to, $language, $country);
		$input['title'] = $fill($input['title']);
		$input['introText'] = $fill($input['introText']);
		$input['outroText'] = $fill($input['outroText']);
		foreach ($input['lines'] as &$line) {
			$line['name'] = $fill($line['name']);
			$line['description'] = $fill($line['description']);
		}
		unset($line);
		// Issued on the day it is created (normally the first day of the period;
		// later if the job could not run on that day)
		$input['issueDate'] = $today->format('Y-m-d');
		$input['serviceDateFrom'] = $from->format('Y-m-d');
		$input['serviceDateTo'] = $to->format('Y-m-d');
		return $input;
	}

	/** @return array{frequency: string, startDate: string, endDate: ?string, mode: string, active: bool} */
	private function validate(array $input, ?Recurring $existing): array {
		$v = new Validator($input);
		$frequency = $v->oneOf('frequency', array_keys(Schedule::FREQUENCIES), $existing?->getFrequency() ?? 'monthly');
		$mode = $v->oneOf('mode', self::MODES, $existing?->getMode() ?? 'draft');
		$start = self::date($v, 'startDate', true);
		$end = self::date($v, 'endDate', false);
		if ($start !== null && $end !== null && $end < $start) {
			$v->addError('endDate', 'Must not be before the start date');
		}
		$active = $v->bool('active', $existing === null ? true : (bool)$existing->getActive());
		$v->throwIfInvalid();
		return ['frequency' => (string)$frequency, 'startDate' => (string)$start, 'endDate' => $end, 'mode' => (string)$mode, 'active' => $active];
	}

	private static function date(Validator $v, string $field, bool $required): ?string {
		$value = $v->string($field, $required, 10);
		if ($value === null) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
		if ($date === false || $date->format('Y-m-d') !== $value) {
			$v->addError($field, 'Invalid date');
			return null;
		}
		return $value;
	}

	/** @param array{frequency: string, startDate: string, endDate: ?string, mode: string, active: bool} $settings */
	private function apply(Recurring $profile, array $settings): void {
		$scheduleChanged = $profile->getId() === null
			|| $profile->getFrequency() !== $settings['frequency']
			|| substr($profile->getStartDate(), 0, 10) !== $settings['startDate'];
		$profile->setFrequency($settings['frequency']);
		$profile->setStartDate($settings['startDate']);
		$profile->setEndDate($settings['endDate']);
		$profile->setMode($settings['mode']);
		$profile->setActive($settings['active']);
		if ($scheduleChanged) {
			// Start over: the first invoice is the one on the start date
			$profile->setNextDate($settings['startDate']);
		}
		$next = $profile->getNextDate();
		if ($next !== null && $settings['endDate'] !== null && substr($next, 0, 10) > $settings['endDate']) {
			$profile->setNextDate(null);
		}
	}

	/** @return array{frequency: string, startDate: string, endDate: ?string, mode: string, active: bool} */
	private function settingsOf(Recurring $p): array {
		return [
			'frequency' => $p->getFrequency(), 'startDate' => substr($p->getStartDate(), 0, 10),
			'endDate' => $p->getEndDate() === null ? null : substr($p->getEndDate(), 0, 10),
			'mode' => $p->getMode(), 'active' => (bool)$p->getActive(),
		];
	}

	/** @return array<string, mixed> */
	private function present(Recurring $profile): array {
		$data = $profile->jsonSerialize();
		try {
			/** @var Document $template */
			$template = $this->documents->findInCompany($profile->getCompanyId(), $profile->getTemplateId());
			$data['template'] = [
				'id' => $template->getId(), 'customerId' => $template->getCustomerId(), 'title' => $template->getTitle(),
				'netTotal' => $template->getNetTotal(), 'grossTotal' => $template->getGrossTotal(), 'currency' => $template->getCurrency(),
			];
		} catch (DoesNotExistException) {
			$data['template'] = null;
		}
		return $data;
	}
}
