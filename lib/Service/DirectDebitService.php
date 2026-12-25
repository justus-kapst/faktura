<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\Faktura\Db\BankAccount;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\SepaMandate;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\Db\SepaRun;
use OCA\Faktura\Db\SepaRunItem;
use OCA\Faktura\Db\SepaRunItemMapper;
use OCA\Faktura\Db\SepaRunMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Sepa\DirectDebitItem;
use OCA\Faktura\Payment\Sepa\DirectDebitMandate;
use OCA\Faktura\Payment\Sepa\MandateLifecycle;
use OCA\Faktura\Payment\Sepa\Pain008Generator;
use OCA\Faktura\Payment\Sepa\Pain008Version;
use OCA\Faktura\Payment\Sepa\SepaCreditor;
use OCA\Faktura\Payment\Sepa\SepaText;
use OCA\Faktura\Payment\Sepa\SepaValidationException;
use OCA\Faktura\Payment\Sepa\SequenceType;
use OCA\Faktura\Payment\Sepa\TargetCalendar;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * SEPA direct debit files (pain.008) for open invoices of customers with a
 * mandate.
 *
 * Creating a file advances the mandates (FRST -> RCUR, last use date), as
 * the file is meant to be uploaded to the bank right away. A file that was
 * not sent can be cancelled, which resets the mandates. Payments are booked
 * by the bank statement import (the remittance information contains the
 * invoice number) or, for banks that book the whole file as one amount,
 * with markPaid().
 */
class DirectDebitService {
	use TTransactional;

	private const MAX_ITEMS = 500;

	public function __construct(
		private CompanyMapper $companies,
		private DocumentMapper $documents,
		private SepaMandateMapper $mandates,
		private SepaRunMapper $runs,
		private SepaRunItemMapper $runItems,
		private PaymentService $payments,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private BankAccountService $bankAccounts,
	) {
	}

	/**
	 * Open invoices of customers that have a mandate, with the mandate that
	 * would be used on $collectionDate (or why none can be used).
	 *
	 * @return array{creditorMissing: list<string>, bankAccountId: ?int, collectionDate: string, items: list<array<string, mixed>>}
	 */
	public function candidates(string $userId, int $companyId, ?string $collectionDate): array {
		$this->access->requireMember($userId, $companyId);
		$date = $collectionDate !== null && self::isDate($collectionDate) ? $collectionDate : $this->defaultCollectionDate();
		$pending = $this->runItems->findByDocumentInRunStatus($companyId, [SepaRun::STATUS_CREATED]);
		$byCustomer = [];
		$items = [];
		foreach ($this->documents->findUnpaid($companyId) as $document) {
			$customerId = $document->getCustomerId();
			if ($document->getType() !== 'invoice' || $customerId === null || PaymentService::openAmount($document) <= 0) {
				continue;
			}
			$byCustomer[$customerId] ??= $this->mandates->findByCompany($companyId, $customerId);
			if ($byCustomer[$customerId] === []) {
				continue;
			}
			[$mandate, $reason] = $this->pickMandate($byCustomer[$customerId], $date);
			$snapshot = json_decode((string)$document->getCustomerSnapshot(), true) ?: [];
			$pendingItem = $pending[$document->getId()] ?? null;
			if ($document->getPaymentMeans() === 'transfer') {
				$reason = 'transfer';
			} elseif ($document->getCurrency() !== 'EUR') {
				$reason = 'currency';
			} elseif ($pendingItem !== null) {
				$reason = 'pending';
			}
			$items[] = [
				'documentId' => $document->getId(),
				'number' => $document->getNumber(),
				'customerId' => $customerId,
				'customerName' => $snapshot['name'] ?? '',
				'issueDate' => substr((string)$document->getIssueDate(), 0, 10),
				'dueDate' => $document->getDueDate() !== null ? substr($document->getDueDate(), 0, 10) : null,
				// The day in the file; later than the chosen one if the invoice announced a later day
				'collectionDate' => self::collectionDateFor([$document], $date),
				'openAmount' => PaymentService::openAmount($document),
				'currency' => $document->getCurrency(),
				'mandate' => $mandate === null ? null : [
					'id' => $mandate->getId(),
					'reference' => $mandate->getMandateReference(),
					'scheme' => $mandate->getScheme(),
					'sequenceType' => MandateLifecycle::nextSequenceType($mandate->getMandateType(), $mandate->getSequenceState())->value,
				],
				'blockedReason' => $mandate === null || $reason !== null ? ($reason ?? 'no_mandate') : null,
				'pendingRunId' => $pendingItem?->getRunId(),
			];
		}
		$company = $this->companies->find($companyId);
		return [
			'creditorMissing' => $this->creditorMissing($company),
			'bankAccountId' => $this->defaultAccount($company)?->getId(),
			'collectionDate' => $date,
			'items' => $items,
		];
	}

	/** @return list<array<string, mixed>> newest first, each with its items */
	public function runs(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$numbers = [];
		return array_map(function (SepaRun $run) use ($companyId, &$numbers): array {
			$items = array_map(function (SepaRunItem $item) use ($companyId, &$numbers): array {
				$docId = $item->getDocumentId();
				if (!array_key_exists($docId, $numbers)) {
					try {
						$numbers[$docId] = $this->documents->findInCompany($companyId, $docId)->getNumber();
					} catch (\Throwable) {
						$numbers[$docId] = null;
					}
				}
				return $item->jsonSerialize() + ['documentNumber' => $numbers[$docId]];
			}, $this->runItems->findByRun($companyId, $run->getId()));
			return $run->jsonSerialize() + ['items' => $items];
		}, $this->runs->findRecent($companyId));
	}

	/**
	 * @param array<string, mixed> $input documentIds (list of int), collectionDate "Y-m-d", painVersion
	 * @return array<string, mixed> the run with its items
	 */
	public function create(string $userId, int $companyId, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		$v = new Validator($input);
		$collectionDate = $v->string('collectionDate', true, 10);
		$today = $this->today();
		if ($collectionDate !== null && !self::isDate($collectionDate)) {
			$v->addError('collectionDate', 'Invalid date');
		} elseif ($collectionDate !== null && $collectionDate < TargetCalendar::addBusinessDays($today, 1)) {
			$v->addError('collectionDate', 'Must be at least one bank business day after today');
		} elseif ($collectionDate !== null && !TargetCalendar::isBusinessDay($collectionDate)) {
			$v->addError('collectionDate', 'Not a bank business day (weekend or TARGET holiday)');
		}
		$version = Pain008Version::tryFrom((string)$v->oneOf('painVersion', array_map(static fn (Pain008Version $p) => $p->value, Pain008Version::cases()), Pain008Version::V08->value)) ?? Pain008Version::V08;
		$ids = $input['documentIds'] ?? null;
		if (!is_array($ids) || $ids === []) {
			$v->addError('documentIds', 'Choose at least one invoice');
		} elseif (count($ids) > self::MAX_ITEMS) {
			$v->addError('documentIds', sprintf('At most %d invoices per file', self::MAX_ITEMS));
		}
		$bankAccountId = $v->int('bankAccountId', 1);
		$v->throwIfInvalid();
		$ids = array_values(array_unique(array_map('intval', (array)$ids)));

		return $this->atomic(function () use ($userId, $companyId, $collectionDate, $version, $ids, $bankAccountId): array {
			$this->audit->lock($companyId);
			$company = $this->companies->find($companyId);
			$account = $bankAccountId !== null ? $this->bankAccounts->activeAccount($companyId, $bankAccountId) : $this->defaultAccount($company);
			if ($account !== null && ($account->getIban() ?? '') === '') {
				throw new ValidationException(['bankAccountId' => 'The bank account has no IBAN']);
			}
			$creditor = $this->creditor($company, $account);
			$pending = $this->runItems->findByDocumentInRunStatus($companyId, [SepaRun::STATUS_CREATED]);

			/** @var array<int, array{mandate: SepaMandate, documents: list<Document>}> $byMandate */
			$byMandate = [];
			$errors = [];
			$mandatesByCustomer = [];
			foreach ($ids as $i => $id) {
				try {
					/** @var Document $document */
					$document = $this->documents->findInCompany($companyId, $id);
				} catch (\OCP\AppFramework\Db\DoesNotExistException) {
					$errors["documentIds.$i"] = 'Unknown invoice';
					continue;
				}
				$customerId = $document->getCustomerId();
				$error = match (true) {
					$document->getType() !== 'invoice' || $document->getStatus() !== 'final' || $document->getNumber() === null => 'Not an issued invoice',
					$document->getCurrency() !== 'EUR' => 'SEPA direct debits are only possible in EUR',
					$document->getPaymentMeans() === 'transfer' => 'Invoice to be paid by transfer',
					PaymentService::openAmount($document) <= 0 => 'Already paid',
					isset($pending[$id]) => 'Already in a direct debit file that was not cancelled',
					$customerId === null => 'No customer',
					default => null,
				};
				if ($error === null) {
					$mandatesByCustomer[$customerId] ??= $this->mandates->findByCompany($companyId, $customerId);
					[$mandate, $reason] = $this->pickMandate($mandatesByCustomer[$customerId], (string)$collectionDate);
					if ($mandate === null) {
						// The same texts as in blockedReasonLabel() of src/sepa.js
						$error = match ($reason) {
							null => 'The customer has no mandate',
							'revoked' => 'Mandate revoked',
							'expired' => 'Mandate expired (not used for 36 months)',
							'final' => 'One-off mandate already used',
							'not_yet_signed' => 'Mandate signed after the collection date',
							default => 'Mandate cannot be used',
						};
					}
				}
				if ($error !== null) {
					$errors["documentIds.$i"] = (string)$document->getNumber() !== '' ? $document->getNumber() . ': ' . $error : $error;
					continue;
				}
				/** @var SepaMandate $mandate */
				$byMandate[$mandate->getId()] ??= ['mandate' => $mandate, 'documents' => []];
				$byMandate[$mandate->getId()]['documents'][] = $document;
			}
			if ($errors !== []) {
				throw new ValidationException($errors);
			}

			// A new (FRST) or one-off mandate is collected once per file: its
			// invoices are combined into one collection. Recurring mandates
			// get one collection per invoice, which is easier to match.
			$collections = [];
			$usedE2e = [];
			foreach ($byMandate as $group) {
				$mandate = $group['mandate'];
				$sequenceType = MandateLifecycle::nextSequenceType($mandate->getMandateType(), $mandate->getSequenceState());
				$chunks = $sequenceType === SequenceType::Recurring
					? array_map(static fn (Document $d) => [$d], $group['documents'])
					: [$group['documents']];
				foreach ($chunks as $documents) {
					$collections[] = [
						'mandate' => $mandate,
						'sequenceType' => $sequenceType,
						'documents' => $documents,
						'endToEndId' => self::endToEndId($documents, $usedE2e),
						'date' => self::collectionDateFor($documents, (string)$collectionDate),
					];
				}
			}

			$items = [];
			$total = 0;
			foreach ($collections as $c) {
				$amount = array_sum(array_map(static fn (Document $d) => PaymentService::openAmount($d), $c['documents']));
				$total += $amount;
				$items[] = new DirectDebitItem(
					mandate: DirectDebitMandate::fromEntity($c['mandate']),
					amount: Money::ofMinor($amount, 'EUR'),
					endToEndId: $c['endToEndId'],
					remittanceInfo: self::remittance($c['documents']),
					sequenceType: $c['sequenceType'],
					collectionDate: $c['date'],
				);
			}

			$messageId = 'FAKTURA-' . $this->time->getDateTime('now', new DateTimeZone('UTC'))->format('YmdHis') . '-' . bin2hex(random_bytes(4));
			try {
				$xml = (new Pain008Generator($version))->generate(
					$creditor, $messageId, (string)$collectionDate, $items,
					(new DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new DateTimeZone('Europe/Vienna')),
				);
			} catch (SepaValidationException $e) {
				throw new FinalizationException('sepa_invalid', 'The direct debit file could not be created: ' . $e->getMessage());
			}

			$now = $this->time->getTime();
			$run = new SepaRun();
			$run->setCompanyId($companyId);
			$run->setMessageId($messageId);
			$run->setCollectionDate((string)$collectionDate);
			$run->setPainVersion($version->value);
			$run->setBankAccountId($account?->getId());
			$run->setStatus(SepaRun::STATUS_CREATED);
			$run->setItemCount(count($items));
			$run->setTotal($total);
			$run->setCurrency('EUR');
			$run->setXml($xml);
			$run->setCreatedBy($userId);
			$run->setCreatedAt($now);
			$run->setUpdatedAt($now);
			$run = $this->runs->insert($run);

			foreach ($collections as $c) {
				/** @var SepaMandate $mandate */
				$mandate = $c['mandate'];
				$prevState = $mandate->getSequenceState();
				$prevLastUsed = $mandate->getLastUsedOn() === null ? null : substr($mandate->getLastUsedOn(), 0, 10);
				foreach ($c['documents'] as $document) {
					$item = new SepaRunItem();
					$item->setCompanyId($companyId);
					$item->setRunId($run->getId());
					$item->setDocumentId($document->getId());
					$item->setMandateId($mandate->getId());
					$item->setAmount(PaymentService::openAmount($document));
					$item->setEndToEndId($c['endToEndId']);
					$item->setCollectionDate($c['date']);
					$item->setSequenceType($c['sequenceType']->value);
					$item->setPrevSequenceState($prevState);
					$item->setPrevLastUsedOn($prevLastUsed);
					$item->setAmendedFromIban($mandate->getAmendedFromIban());
					$item->setAmendedFromReference($mandate->getAmendedFromReference());
					$item->setAmendedFromCreditorId($mandate->getAmendedFromCreditorId());
					$item->setAmendedFromBic($mandate->getAmendedFromBic());
					$this->runItems->insert($item);
				}
			}
			$lastUse = [];
			foreach ($collections as $c) {
				$id = $c['mandate']->getId();
				$lastUse[$id] = max($lastUse[$id] ?? '', $c['date']);
			}
			foreach ($byMandate as $mandateId => $group) {
				$mandate = $group['mandate'];
				$type = MandateLifecycle::nextSequenceType($mandate->getMandateType(), $mandate->getSequenceState());
				$mandate->setSequenceState(MandateLifecycle::stateAfterCollection($type));
				$mandate->setLastUsedOn($lastUse[$mandateId]);
				// the amendment is reported with this collection
				$mandate->setAmendedFromIban(null);
				$mandate->setAmendedFromBic(null);
				$mandate->setAmendedFromReference(null);
				$mandate->setAmendedFromCreditorId(null);
				$mandate->setUpdatedAt($now);
				$this->mandates->update($mandate);
			}

			$this->audit->record($companyId, $userId, 'sepa_run', $run->getId(), 'create', [
				'message_id' => $messageId, 'collection_date' => $collectionDate, 'items' => count($items), 'total' => $total,
				'document_ids' => $ids,
			]);
			return $this->runJson($companyId, $run);
		}, $this->db);
	}

	/**
	 * @return array{xml: string, filename: string}
	 */
	public function xml(string $userId, int $companyId, int $runId): array {
		$this->access->requireMember($userId, $companyId);
		/** @var SepaRun $run */
		$run = $this->runs->findInCompany($companyId, $runId);
		return [
			'xml' => (string)$run->getXml(),
			'filename' => 'Lastschrift-' . substr($run->getCollectionDate(), 0, 10) . '-' . $run->getMessageId() . '.xml',
		];
	}

	/**
	 * Cancels a file that was not (or not successfully) submitted to the
	 * bank and resets the mandates to their state before it.
	 *
	 * @return array<string, mixed>
	 */
	public function cancel(string $userId, int $companyId, int $runId): array {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $runId): array {
			$this->audit->lock($companyId);
			/** @var SepaRun $run */
			$run = $this->runs->findInCompany($companyId, $runId);
			if ($run->getStatus() !== SepaRun::STATUS_CREATED) {
				throw new FinalizationException('sepa_run_status', 'Only a file that is not booked as paid can be cancelled.');
			}
			$restore = [];
			foreach ($this->runItems->findByRun($companyId, $runId) as $item) {
				if ($item->getReturnedOn() !== null) {
					throw new FinalizationException('sepa_run_returned', 'The bank has returned a direct debit of this file, so it was collected and cannot be cancelled.');
				}
				if ($item->getBookedOn() !== null) {
					throw new FinalizationException('sepa_run_status', 'Part of this file is booked as paid already, so it was collected and cannot be cancelled.');
				}
				$restore[$item->getMandateId()] ??= $item;
			}
			foreach ($restore as $mandateId => $item) {
				$later = $this->runItems->latestActiveRunForMandate($companyId, $mandateId, $runId);
				if ($later !== null && $later > $runId) {
					throw new FinalizationException('sepa_run_later', 'A later direct debit file uses the same mandate. Cancel that file first.');
				}
			}
			foreach ($restore as $mandateId => $item) {
				try {
					/** @var SepaMandate $mandate */
					$mandate = $this->mandates->findInCompany($companyId, $mandateId);
				} catch (\OCP\AppFramework\Db\DoesNotExistException) {
					continue;
				}
				$mandate->setSequenceState($item->getPrevSequenceState());
				$mandate->setLastUsedOn($item->getPrevLastUsedOn() === null ? null : substr($item->getPrevLastUsedOn(), 0, 10));
				if ($item->getAmendedFromIban() !== null && $mandate->getAmendedFromIban() === null && $item->getAmendedFromIban() !== $mandate->getDebtorIban()) {
					$mandate->setAmendedFromIban($item->getAmendedFromIban());
					$mandate->setAmendedFromBic($item->getAmendedFromBic());
				}
				if ($item->getAmendedFromReference() !== null && $mandate->getAmendedFromReference() === null && $item->getAmendedFromReference() !== $mandate->getMandateReference()) {
					$mandate->setAmendedFromReference($item->getAmendedFromReference());
				}
				if ($item->getAmendedFromCreditorId() !== null && $mandate->getAmendedFromCreditorId() === null) {
					$mandate->setAmendedFromCreditorId($item->getAmendedFromCreditorId());
				}
				$mandate->setUpdatedAt($this->time->getTime());
				$this->mandates->update($mandate);
			}
			$run->setStatus(SepaRun::STATUS_CANCELLED);
			$run->setUpdatedAt($this->time->getTime());
			$run = $this->runs->update($run);
			$this->audit->record($companyId, $userId, 'sepa_run', $runId, 'cancel', ['message_id' => $run->getMessageId()]);
			return $this->runJson($companyId, $run);
		}, $this->db);
	}

	/**
	 * Books the collected amounts as payments (for banks that show the whole
	 * file as one booking, which the statement import cannot split).
	 * Returned items are left out. Invoices the bank collects later stay open;
	 * the file is booked again when they are collected.
	 *
	 * @param array<string, mixed> $input paidOn "Y-m-d" (default: collection date of each invoice)
	 * @return array<string, mixed>
	 */
	public function markPaid(string $userId, int $companyId, int $runId, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $runId, $input): array {
			$this->audit->lock($companyId);
			/** @var SepaRun $run */
			$run = $this->runs->findInCompany($companyId, $runId);
			if ($run->getStatus() !== SepaRun::STATUS_CREATED) {
				throw new FinalizationException('sepa_run_status', 'This file is already booked or cancelled.');
			}
			$v = new Validator($input);
			$explicit = $v->string('paidOn', false, 10);
			$paidOn = $explicit ?? substr($run->getCollectionDate(), 0, 10);
			if (!self::isDate($paidOn)) {
				$v->addError('paidOn', 'Invalid date');
			} elseif ($explicit !== null && $paidOn > $this->today()) {
				$v->addError('paidOn', 'Must not be in the future');
			}
			$v->throwIfInvalid();
			$until = $explicit ?? $this->today();
			$collected = $returned = $later = 0;
			foreach ($this->runItems->findByRun($companyId, $runId) as $item) {
				if ($item->getBookedOn() !== null) {
					continue; // also if its payment was deleted since: somebody knew better
				}
				if (substr($item->getCollectionDate() ?? $run->getCollectionDate(), 0, 10) > $until) {
					$later++;
					continue;
				}
				if ($item->getReturnedOn() !== null) {
					$returned++;
					continue; // the bank took the money back: the invoice stays open
				}
				$collected++;
				$item->setBookedOn($this->today());
				$this->runItems->update($item);
				/** @var Document $document */
				$document = $this->documents->findInCompany($companyId, $item->getDocumentId());
				// A correction made in the meantime does not stop the bank: the excess is paid back
				$amount = min($item->getAmount(), $this->payments->openWithoutCorrectionsSince($document, $run->getCreatedAt()));
				if ($amount > 0) {
					$itemDate = $item->getCollectionDate() !== null ? substr($item->getCollectionDate(), 0, 10) : null;
					$this->payments->record($companyId, $document->getId(), $amount, $explicit !== null ? $paidOn : ($itemDate ?? $paidOn), 'direct_debit', $item->getEndToEndId(), null, $userId, $run->getBankAccountId());
				}
			}
			if ($collected === 0 && ($returned === 0 || $later > 0)) {
				throw new FinalizationException('sepa_run_status', 'The bank has not collected any more invoices of this file by this day. Please book it as paid on or after the collection date.');
			}
			if ($later === 0) {
				$run->setStatus(SepaRun::STATUS_PAID);
			}
			$run->setUpdatedAt($this->time->getTime());
			$run = $this->runs->update($run);
			$this->audit->record($companyId, $userId, 'sepa_run', $runId, 'paid', ['message_id' => $run->getMessageId(), 'paid_on' => $paidOn, 'collected_later' => $later]);
			return $this->runJson($companyId, $run);
		}, $this->db);
	}

	/** @return list<string> missing company fields for direct debits */
	public function creditorMissing(Company $company): array {
		$missing = [];
		if ((string)$company->getIban() === '' && $this->defaultAccount($company) === null) {
			$missing[] = 'iban';
		}
		if ((string)$company->getSepaCreditorId() === '') {
			$missing[] = 'sepaCreditorId';
		}
		return $missing;
	}

	/**
	 * The account a direct debit is collected to when none is chosen: the
	 * account with the IBAN printed on invoices, else the only active
	 * account with an IBAN.
	 */
	private function defaultAccount(Company $company): ?BankAccount {
		$account = $this->bankAccounts->findByIban((int)$company->getId(), $company->getIban());
		if ($account !== null) {
			return $account;
		}
		$withIban = array_values(array_filter(
			$this->bankAccounts->listActive((int)$company->getId()),
			static fn (BankAccount $a) => ($a->getIban() ?? '') !== '',
		));
		return count($withIban) === 1 ? $withIban[0] : null;
	}

	private function creditor(Company $company, ?BankAccount $account): SepaCreditor {
		$missing = $this->creditorMissing($company);
		if ($account !== null) {
			$missing = array_values(array_diff($missing, ['iban']));
		}
		if ($missing !== []) {
			throw new FinalizationException('sepa_creditor', 'IBAN and creditor ID of the company are required for direct debits.', $missing);
		}
		$iban = $account !== null ? (string)$account->getIban() : (string)$company->getIban();
		$bic = $account !== null ? $account->getBic() : $company->getBic();
		try {
			return new SepaCreditor($company->getName(), $iban, $bic, (string)$company->getSepaCreditorId());
		} catch (InvalidArgumentException $e) {
			throw new FinalizationException('sepa_creditor', $e->getMessage(), ['iban', 'bic', 'sepaCreditorId']);
		}
	}

	/**
	 * First mandate (newest first) that can be used on $date; otherwise null
	 * and the reason code of the newest active one.
	 *
	 * @param list<SepaMandate> $mandates
	 * @return array{0: ?SepaMandate, 1: ?string}
	 */
	private function pickMandate(array $mandates, string $date): array {
		$reason = null;
		foreach ($mandates as $mandate) {
			$unusable = MandateLifecycle::unusableReason(DirectDebitMandate::fromEntity($mandate), $date);
			if ($unusable === null) {
				return [$mandate, null];
			}
			$reason ??= SepaMandateService::reasonCode($mandate, $unusable);
		}
		return [null, $reason];
	}

	/** @return array<string, mixed> */
	private function runJson(int $companyId, SepaRun $run): array {
		return $run->jsonSerialize() + ['items' => array_map(
			static fn (SepaRunItem $i) => $i->jsonSerialize(),
			$this->runItems->findByRun($companyId, $run->getId()),
		)];
	}

	/**
	 * EndToEndId from the invoice number (shown on the debtor's statement
	 * by most banks), unique within the file.
	 *
	 * @param non-empty-list<Document> $documents
	 * @param array<string, true> $used
	 */
	private static function endToEndId(array $documents, array &$used): string {
		$base = (string)preg_replace("/[^A-Za-z0-9\\-?:().,'+]/", '-', SepaText::convert((string)$documents[0]->getNumber(), 35));
		$base = trim((string)preg_replace('/-{2,}/', '-', $base), '-');
		if ($base === '') {
			$base = 'INV' . $documents[0]->getId();
		}
		if (count($documents) > 1) {
			$base = substr($base, 0, 30) . '+' . (count($documents) - 1);
		}
		$candidate = substr($base, 0, 35);
		for ($n = 2; isset($used[$candidate]); $n++) {
			$candidate = substr($base, 0, 35 - strlen((string)$n) - 1) . '-' . $n;
		}
		$used[$candidate] = true;
		return $candidate;
	}

	/**
	 * Collection date of one transaction: the file's date, but never before
	 * the date announced on the invoice (pre-notification, see
	 * DirectDebitTerms), nor before the due date.
	 *
	 * @param non-empty-list<Document> $documents
	 */
	private static function collectionDateFor(array $documents, string $fileDate): string {
		$date = $fileDate;
		foreach ($documents as $document) {
			$snapshot = json_decode((string)$document->getCustomerSnapshot(), true) ?: [];
			$announced = $snapshot['sepa_direct_debit']['collection_date'] ?? null;
			$due = $document->getDueDate() !== null ? substr($document->getDueDate(), 0, 10) : null;
			foreach ([$announced, $due] as $candidate) {
				if (is_string($candidate) && $candidate !== '' && $candidate > $date) {
					$date = TargetCalendar::onOrAfter($candidate);
				}
			}
		}
		return $date;
	}

	/** @param non-empty-list<Document> $documents */
	private static function remittance(array $documents): string {
		$english = $documents[0]->getLanguage() === 'en';
		$numbers = array_map(static fn (Document $d) => (string)$d->getNumber(), $documents);
		$label = count($numbers) === 1
			? ($english ? 'Invoice ' : 'Rechnung ')
			: ($english ? 'Invoices ' : 'Rechnungen ');
		return SepaText::remittance($label . implode(', ', $numbers));
	}

	private function today(): string {
		return $this->time->getDateTime('now', new DateTimeZone('Europe/Vienna'))->format('Y-m-d');
	}

	/**
	 * Second TARGET business day from today: the bank needs the file one
	 * business day before the collection (D-1), plus a day for its cut-off.
	 */
	private function defaultCollectionDate(): string {
		return TargetCalendar::addBusinessDays($this->today(), 2);
	}

	private static function isDate(string $value): bool {
		$d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
		return $d !== false && $d->format('Y-m-d') === $value;
	}
}
