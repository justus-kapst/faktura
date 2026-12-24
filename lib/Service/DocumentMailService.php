<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\EInvoice\InvoiceData;
use OCA\Faktura\EInvoice\InvoiceDataFactory;
use OCA\Faktura\EInvoice\PdfTexts;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Mail\CompanyMailer;
use OCA\Faktura\Mail\MailAccountSettings;
use OCA\Faktura\Mail\MailServerStatus;
use OCA\Faktura\Mail\MailTexts;
use OCA\Faktura\Mail\Smtp\SmtpException;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\Mail\IMailer;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * Sends finalized invoices, credit notes and quotes by e-mail.
 *
 * Nextcloud concept: IMailer sends through the mail server the admin set up
 * under Administration settings > Basic settings (SMTP or sendmail). The
 * sender address is the instance's; the company's address is set as
 * Reply-To so answers reach the company.
 *
 * Invoices are sent with exactly the archived files (same bytes, same hash
 * as recorded at export). Every sending is written to the audit log.
 */
class DocumentMailService {
	use TTransactional;

	private const MAX_RECIPIENTS = 10;

	public function __construct(
		private DocumentMapper $documents,
		private CompanyMapper $companies,
		private CustomerMapper $customers,
		private CompanyAccess $access,
		private DocumentService $documentService,
		private DocumentExportService $export,
		private DocumentPreviewService $preview,
		private InvoiceDataFactory $dataFactory,
		private IMailer $mailer,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private LoggerInterface $logger,
		private ?MailServerStatus $mailServer = null,
		private ?MailAccountService $accounts = null,
		private ?CompanyMailer $companyMailer = null,
	) {
	}

	/**
	 * Suggested recipient, subject and text.
	 *
	 * @return array{to: string, cc: string, subject: string, body: string, attachments: list<string>, replyTo: ?string, mailServer: ?array{state: string, canConfigure: bool, settingsUrl: ?string}}
	 */
	public function suggestion(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		$document = $this->sendable($companyId, $id);
		$company = $this->companies->find($companyId);
		$data = $this->invoiceData($document, $company);
		$texts = MailTexts::suggest($data, $this->isXrechnung($document, $data), DocumentTexts::of($company)[$document->getType() . 'Mail'] ?? '');
		return [
			'to' => (string)($data->buyer['email'] ?? ''),
			'cc' => '',
			'subject' => $texts['subject'],
			'body' => $texts['body'],
			'attachments' => $this->attachmentNames($document, $data),
			'replyTo' => $company->getEmail(),
			'mailServer' => $this->mailServerStatus($userId, $company),
		];
	}

	/**
	 * Whether e-mail can be sent, for the hint in the send dialogs: state
	 * "company" when the company sends through its own account.
	 *
	 * @return ?array{state: string, canConfigure: bool, settingsUrl: ?string, from?: string}
	 */
	public function mailServerStatus(string $userId, Company $company): ?array {
		if ($this->accounts !== null && MailAccountService::enabled($company)) {
			$account = MailAccountSettings::fromJson($company->getMailAccount());
			return ['state' => 'company', 'canConfigure' => false, 'settingsUrl' => null, 'from' => (string)$account['fromAddress']];
		}
		return $this->mailServer?->forUser($userId);
	}

	/** @return ?array{state: string, canConfigure: bool, settingsUrl: ?string, from?: string} */
	public function mailServerStatusOf(string $userId, int $companyId): ?array {
		$this->access->requireMember($userId, $companyId);
		return $this->mailServerStatus($userId, $this->companies->find($companyId));
	}

	/**
	 * @param array<string, mixed> $input to, cc (comma separated), subject, body, copyToCompany
	 */
	public function send(string $userId, int $companyId, int $id, array $input): Document {
		$this->access->requireEditor($userId, $companyId);
		$v = new Validator($input);
		$to = $this->addresses($v, 'to', $input['to'] ?? null, true);
		$cc = $this->addresses($v, 'cc', $input['cc'] ?? null, false);
		$subject = $v->string('subject', true, 255);
		$body = $v->string('body', true, 20000);
		$copy = $v->bool('copyToCompany', false);
		$v->throwIfInvalid();

		$document = $this->sendable($companyId, $id);
		if ($document->getType() === 'quote' && $document->getStatus() === 'draft') {
			// A quote gets its number when it is sent
			$document = $this->documentService->setQuoteStatus($userId, $companyId, $id, 'sent');
		}
		$company = $this->companies->find($companyId);
		$attachments = $this->attachments($userId, $companyId, $document);

		$this->deliver($company, $to, $cc, (string)$subject, (string)$body, $copy, $attachments, $id);

		return $this->atomic(function () use ($userId, $companyId, $id, $to, $cc, $subject, $attachments, $copy): Document {
			$this->audit->lock($companyId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $id);
			$document->setSentAt($this->time->getTime());
			$document->setSentTo(mb_substr(implode(', ', $to), 0, 255));
			$this->documents->update($document);
			$this->audit->record($companyId, $userId, 'document', $id, 'send', [
				'to' => $to,
				'cc' => $cc,
				'bcc_company' => $copy,
				'subject' => $subject,
				'attachments' => array_map(static fn (array $a): array => [
					'name' => $a['name'], 'sha256' => hash('sha256', $a['content']),
				], $attachments),
			]);
			return $document;
		}, $this->db);
	}

	/**
	 * Sends one e-mail in the name of the company (also used for reminders).
	 *
	 * @param list<string> $to
	 * @param list<string> $cc
	 * @param list<array{name: string, content: string, mime: string}> $attachments
	 * @throws FinalizationException reason "mail"
	 */
	public function deliver(Company $company, array $to, array $cc, string $subject, string $body, bool $copyToCompany, array $attachments, int $documentId): void {
		if ($this->accounts !== null && $this->companyMailer !== null && MailAccountService::enabled($company)) {
			$this->deliverOwn($company, $to, $cc, $subject, $body, $copyToCompany, $attachments, $documentId);
			return;
		}
		$message = $this->mailer->createMessage();
		$message->setFrom([Util::getDefaultEmailAddress('noreply') => $company->getName()]);
		if ($company->getEmail() !== null && $company->getEmail() !== '') {
			$message->setReplyTo([$company->getEmail() => $company->getName()]);
			if ($copyToCompany) {
				$message->setBcc([$company->getEmail()]);
			}
		}
		$message->setTo($to);
		if ($cc !== []) {
			$message->setCc($cc);
		}
		$message->setSubject($subject);
		$message->setPlainBody($body);
		foreach ($attachments as $a) {
			$message->attach($this->mailer->createAttachment($a['content'], $a['name'], $a['mime']));
		}

		try {
			$failed = $this->mailer->send($message);
		} catch (\Throwable $e) {
			$this->logger->error('Sending document by e-mail failed', ['exception' => $e, 'documentId' => $documentId]);
			$this->throwIfNoMailServer();
			throw new FinalizationException('mail', 'The e-mail could not be sent. Please check the mail server settings of Nextcloud (Administration settings > Basic settings > Email server).');
		}
		if ($failed !== []) {
			// Nextcloud reports a missing mail server as "all recipients failed"
			$this->throwIfNoMailServer();
			throw new FinalizationException('mail', 'The e-mail could not be delivered to: ' . implode(', ', $failed));
		}
	}

	/** @throws FinalizationException when Nextcloud has no mail server */
	private function throwIfNoMailServer(): void {
		if (MailServerStatus::blocks($this->mailServer?->state() ?? MailServerStatus::OK)) {
			throw new FinalizationException('mail_not_configured', 'The e-mail could not be sent: no mail server is set up in Nextcloud yet. An administrator can set it up under Administration settings > Basic settings > Email server. Or set up an own sender account under Company settings > E-mail.');
		}
	}

	/**
	 * Sends through the company's own SMTP account.
	 *
	 * @param list<string> $to
	 * @param list<string> $cc
	 * @param list<array{name: string, content: string, mime: string}> $attachments
	 */
	private function deliverOwn(Company $company, array $to, array $cc, string $subject, string $body, bool $copyToCompany, array $attachments, int $documentId): void {
		try {
			$account = $this->accounts?->account($company);
		} catch (ValidationException) {
			throw new FinalizationException('mail_account', 'The password of the sender account cannot be read. Please enter it again under Company settings > E-mail.');
		}
		if ($account === null || $this->companyMailer === null) {
			throw new FinalizationException('mail_account', 'The sender account of the company is not complete. Please check it under Company settings > E-mail.');
		}
		$email = (string)$company->getEmail();
		$replyTo = $email !== '' ? ['address' => $email, 'name' => $company->getName()] : null;
		$bcc = $copyToCompany && $email !== '' ? [$email] : [];
		try {
			$result = $this->companyMailer->send($account['settings'], $account['password'], $company->getName(), $replyTo, $to, $cc, $bcc, $subject, $body, $attachments);
		} catch (SmtpException $e) {
			$this->logger->error('Sending document through the company mail account failed', ['exception' => $e, 'documentId' => $documentId]);
			throw new FinalizationException('mail_account', match ($e->kind()) {
				'login' => 'The e-mail could not be sent: the mail server of the sender account refused the user name or password. Please check them under Company settings > E-mail.',
				'connect', 'tls' => 'The e-mail could not be sent: the mail server of the sender account cannot be reached. Please check server name, port and encryption under Company settings > E-mail.',
				'rejected' => 'The e-mail could not be sent: the mail server of the sender account did not accept it. Often the sender address does not belong to the account.',
				default => 'The e-mail could not be sent through the sender account of the company. Please check it under Company settings > E-mail.',
			});
		}
		if ($result['sentFolderError'] !== null) {
			$this->logger->warning('The sent e-mail could not be stored in the sent folder: ' . $result['sentFolderError'], ['documentId' => $documentId]);
		}
		if ($result['refused'] !== []) {
			throw new FinalizationException('mail', 'The e-mail could not be delivered to: ' . implode(', ', $result['refused']));
		}
	}

	/**
	 * Parses and validates recipient lists (comma or semicolon separated).
	 *
	 * @return array{0: list<string>, 1: list<string>}
	 * @throws \OCA\Faktura\Exception\ValidationException
	 */
	public function recipients(mixed $to, mixed $cc): array {
		$v = new Validator(['to' => $to, 'cc' => $cc]);
		$result = [$this->addresses($v, 'to', $to, true), $this->addresses($v, 'cc', $cc, false)];
		$v->throwIfInvalid();
		return $result;
	}

	private function sendable(int $companyId, int $id): Document {
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $id);
		if ($document->getType() !== 'quote' && $document->getStatus() !== 'final') {
			throw new FinalizationException('not_final', 'Only finalized invoices and credit notes can be sent.');
		}
		return $document;
	}

	private function invoiceData(Document $document, Company $company): InvoiceData {
		if ($document->getStatus() === 'final') {
			return $this->dataFactory->fromDocument($document);
		}
		$customer = null;
		if ($document->getCustomerId() !== null) {
			try {
				$customer = $this->customers->findInCompany($company->getId(), $document->getCustomerId());
			} catch (DoesNotExistException) {
			}
		}
		// A draft quote gets its number only when it is sent
		return $this->dataFactory->fromDraft($document, $company, $customer, '');
	}

	private function isXrechnung(Document $document, InvoiceData $data): bool {
		return $document->getStatus() === 'final' && $data->needsXrechnung();
	}

	/** @return list<string> */
	private function attachmentNames(Document $document, InvoiceData $data): array {
		$base = DocumentExportService::fileBase($data->number !== '' ? $data->number : PdfTexts::texts($data->language)[$data->type] ?? 'document');
		$names = [$base . '.pdf'];
		if ($this->isXrechnung($document, $data)) {
			$names[] = $base . '-xrechnung.xml';
		}
		return $names;
	}

	/**
	 * Finalized documents: the archived PDF (with embedded ZUGFeRD XML) and,
	 * for public sector buyers, the separate XRechnung file. Quotes: a PDF
	 * rendered from current data.
	 *
	 * @return list<array{name: string, content: string, mime: string}>
	 */
	private function attachments(string $userId, int $companyId, Document $document): array {
		if ($document->getStatus() !== 'final') {
			$rendered = $this->preview->pdf($userId, $companyId, (int)$document->getId());
			return [['name' => $rendered['filename'], 'content' => $rendered['pdf'], 'mime' => 'application/pdf']];
		}
		$files = $this->export->export($companyId, (int)$document->getId(), $userId);
		$list = [['name' => $files['pdf']->getName(), 'content' => $files['pdf']->getContent(), 'mime' => 'application/pdf']];
		if (str_ends_with($files['xml']->getName(), '-xrechnung.xml')) {
			$list[] = ['name' => $files['xml']->getName(), 'content' => $files['xml']->getContent(), 'mime' => 'application/xml'];
		}
		return $list;
	}

	/** @return list<string> */
	private function addresses(Validator $v, string $field, mixed $value, bool $required): array {
		if (is_array($value)) {
			$value = implode(',', array_filter($value, 'is_string'));
		}
		$list = array_values(array_filter(array_map('trim', preg_split('/[,;]/', (string)$value) ?: [])));
		if ($list === []) {
			if ($required) {
				$v->addError($field, 'Required');
			}
			return [];
		}
		if (count($list) > self::MAX_RECIPIENTS) {
			$v->addError($field, sprintf('At most %d recipients', self::MAX_RECIPIENTS));
			return [];
		}
		foreach ($list as $address) {
			if (!$this->mailer->validateMailAddress($address)) {
				$v->addError($field, 'Invalid e-mail address');
				return [];
			}
		}
		return array_values(array_unique($list));
	}
}
