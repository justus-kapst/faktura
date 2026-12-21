<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use InvalidArgumentException;
use OCA\Faktura\Db\BankAccount;
use OCA\Faktura\Db\BankAccountMapper;
use OCA\Faktura\Db\BankEntry;
use OCA\Faktura\Db\BankEntryMapper;
use OCA\Faktura\Db\BankImport;
use OCA\Faktura\Db\BankImportMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\Db\SepaRunItem;
use OCA\Faktura\Db\SepaRunItemMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\MappingRequiredException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\Import\BankStatement;
use OCA\Faktura\Payment\Import\BankTransaction;
use OCA\Faktura\Payment\Import\CamtArchive;
use OCA\Faktura\Payment\Import\CamtParser;
use OCA\Faktura\Payment\Import\CsvColumnMapping;
use OCA\Faktura\Payment\Import\CsvPresets;
use OCA\Faktura\Payment\Import\CsvStatementParser;
use OCA\Faktura\Payment\Import\ImportException;
use OCA\Faktura\Payment\Import\ImportMessage;
use OCA\Faktura\Payment\Import\PayPalCsvParser;
use OCA\Faktura\Payment\Matching\Allocation;
use OCA\Faktura\Payment\Matching\AutoBookPolicy;
use OCA\Faktura\Payment\Matching\MatchProposal;
use OCA\Faktura\Payment\Matching\MatchResult;
use OCA\Faktura\Payment\Matching\OpenItem;
use OCA\Faktura\Payment\Matching\PaymentMatcher;
use OCA\Faktura\Payment\Sepa\Iban;
use OCA\Faktura\Payment\Sepa\MandateState;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Imports bank statements (CAMT, CSV, PayPal), books payments that the
 * matcher is sure about and keeps everything else as open entries for the
 * user to confirm, assign by hand or ignore.
 *
 * All payments go through PaymentService::record() with the entry's
 * fingerprint, so the invoice status and audit log stay consistent with
 * manually entered payments.
 */
class BankImportService {
	use TTransactional;

	public const MAX_FILE_SIZE = 10 * 1024 * 1024;

	public function __construct(
		private BankImportMapper $imports,
		private BankAccountMapper $accounts,
		private BankEntryMapper $entries,
		private DocumentMapper $documents,
		private PaymentMapper $payments,
		private SepaMandateMapper $mandates,
		private CompanyMapper $companies,
		private PaymentService $paymentService,
		private CompanyAccess $access,
		private ITimeFactory $time,
		private IDBConnection $db,
		private ImportMessageTranslator $translator,
		private SepaRunItemMapper $runItems,
		private BankAccountService $bankAccounts,
		private ExpenseService $expenses,
		private FixedCostService $fixedCosts,
		private ExpenseMapper $expenseMapper,
		private AuditLogService $audit,
	) {
	}

	/**
	 * @param ?array<string, mixed> $mapping CSV column mapping; null = use the stored one
	 * @param list<int> $skip indexes of transactions (as in preview()) not to import, e.g. possible duplicates
	 * @return array{import: BankImport, open: int, preset: ?string} preset: name of the bank format recognised
	 * @throws ImportException|MappingRequiredException|ValidationException
	 */
	public function import(string $userId, int $companyId, string $filename, string $content, ?array $mapping = null, bool $saveMapping = false, ?int $bankAccountId = null, array $skip = []): array {
		$this->access->requireEditor($userId, $companyId);
		[$source, $statement, $presetId, $chosen] = $this->read($companyId, $content, $mapping, $saveMapping, $bankAccountId);
		$result = $this->atomic(fn (): array => $this->store($userId, $companyId, $filename, $source, $statement, $presetId, $chosen, $skip), $this->db);
		unset($result['rows']);
		return $result;
	}

	/**
	 * What import() would do, without storing anything: per transaction
	 * whether it is new, already imported (same bank reference or
	 * fingerprint) or possibly imported before in another format (same
	 * account, day, amount and counterparty), and whether it would be booked
	 * automatically. Runs the import in a transaction that is rolled back.
	 *
	 * @param ?array<string, mixed> $mapping
	 * @return array{import: BankImport, open: int, preset: ?string, rows: list<array<string, mixed>>}
	 * @throws ImportException|MappingRequiredException|ValidationException
	 */
	public function preview(string $userId, int $companyId, string $content, ?array $mapping = null, ?int $bankAccountId = null): array {
		$this->access->requireEditor($userId, $companyId);
		[$source, $statement, $presetId, $chosen] = $this->read($companyId, $content, $mapping, false, $bankAccountId);
		$this->db->beginTransaction();
		try {
			return $this->store($userId, $companyId, 'preview', $source, $statement, $presetId, $chosen, []);
		} finally {
			$this->db->rollBack();
		}
	}

	/**
	 * Imports transactions fetched by the automatic bank sync into one of
	 * the company's accounts. Like a file import, but:
	 * - transactions that look like ones imported before from a file
	 *   (same account, day, amount and counterparty) are skipped, since
	 *   nobody looks at a preview;
	 * - with $autoBook, payments are booked by the stricter AutoBookPolicy;
	 *   without, everything stays open for review.
	 *
	 * Access is checked by the caller (BankSyncService).
	 *
	 * @return array{import: BankImport, open: int, openIncoming: int, preset: ?string} openIncoming: new incoming payments left for review
	 */
	public function importSynced(string $userId, int $companyId, string $label, BankStatement $statement, BankAccount $account, bool $autoBook): array {
		$result = $this->atomic(fn (): array => $this->store(
			$userId, $companyId, $label, 'enablebanking', $statement, null, $account, [], true, $autoBook ? 'policy' : 'off',
		), $this->db);
		$result['openIncoming'] = count(array_filter($result['rows'], static fn (array $r) => $r['status'] === 'new' && !$r['booked'] && $r['amount'] > 0));
		unset($result['rows']);
		return $result;
	}

	/**
	 * @param ?array<string, mixed> $mapping
	 * @return array{0: string, 1: BankStatement, 2: ?string, 3: ?BankAccount}
	 */
	private function read(int $companyId, string $content, ?array $mapping, bool $saveMapping, ?int $bankAccountId): array {
		if (strlen($content) > self::MAX_FILE_SIZE) {
			throw new ImportException('The file is larger than 10 MB.');
		}
		$chosen = $bankAccountId !== null ? $this->chosenAccount($companyId, $bankAccountId) : null;
		[$source, $statement, $presetId] = $this->parse($companyId, $content, $mapping, $saveMapping, $chosen);
		return [$source, $statement, $presetId, $chosen];
	}

	/**
	 * @param list<int> $skip
	 * @param bool $skipSimilar skip possible duplicates of earlier imports
	 * @param 'matcher'|'policy'|'off' $autoBook how payments are booked without asking: by the matcher's
	 *                                           score (file import), by AutoBookPolicy (bank sync) or not at all
	 * @return array{import: BankImport, open: int, preset: ?string, rows: list<array<string, mixed>>}
	 */
	private function store(string $userId, int $companyId, string $filename, string $source, BankStatement $statement, ?string $presetId, ?BankAccount $chosen, array $skip, bool $skipSimilar = false, string $autoBook = 'matcher'): array {
		$now = $this->time->getTime();
		[$accountIds, $accountWarnings] = $this->assignAccounts($companyId, $statement, $source, $chosen, $now);
		$distinct = array_values(array_unique(array_filter($accountIds, static fn ($id) => $id !== null)));
		$import = new BankImport();
		$import->setBankAccountId(count($distinct) === 1 && !in_array(null, $accountIds, true) ? $distinct[0] : null);
		$import->setCompanyId($companyId);
		$import->setSource($source);
		$import->setFilename(mb_substr($filename, 0, 255));
		$import->setAccountIban($statement->accountIban);
		$import->setCreatedBy($userId);
		$import->setCreatedAt($now);
		$import = $this->imports->insert($import);

		$fingerprints = self::fingerprints($statement);
		$known = $this->entries->existingFingerprints($companyId, array_values($fingerprints));
		$similar = $this->possibleDuplicates($companyId, $statement, $fingerprints, $known, $accountIds);
		$skip = array_flip($skip);
		$openItems = $this->openItems($companyId);
		$collected = $this->runItems->findCollectedByEndToEndId($companyId);
		$matcher = new PaymentMatcher();
		$new = 0;
		$duplicates = 0;
		$booked = 0;
		$rows = [];
		foreach ($statement->transactions as $i => $tx) {
			$fingerprint = $fingerprints[$i];
			$row = [
				'index' => $i, 'bookingDate' => $tx->bookingDate, 'amount' => $tx->amount->getMinor(), 'currency' => $tx->amount->getCurrency(),
				'counterpartyName' => $tx->counterpartyName, 'remittance' => $tx->remittanceInfo, 'bankAccountId' => $accountIds[$i] ?? null,
				'status' => isset($known[$fingerprint]) ? 'duplicate' : (isset($similar[$i]) ? 'possible_duplicate' : 'new'),
				'booked' => false,
			];
			if (isset($known[$fingerprint]) || isset($skip[$i]) || ($skipSimilar && isset($similar[$i]))) {
				$duplicates++;
				$rows[] = $row;
				continue;
			}
			$entry = BankEntry::fromTransaction($tx, $companyId, (int)$import->getId(), $fingerprint, $now);
			$entry->setBankAccountId($accountIds[$i] ?? null);
			$entry = $this->entries->insert($entry);
			$new++;
			// Review everything by hand
			if ($autoBook === 'off') {
				$rows[] = $row;
				continue;
			}
			// A return debit (R-transaction) of one of our direct debits
			$returned = $this->returnedItems($entry, $collected);
			if ($returned !== null) {
				$this->bookReturn($entry, $returned, null);
				$booked++;
				$row['booked'] = true;
				$rows[] = $row;
				$openItems = $this->openItems($companyId);
				continue;
			}
			// A debit of a fixed cost (phone contract, rent): linked to its expense
			if ($entry->getAmount() < 0 && $this->fixedCosts->matchDebit($entry)) {
				$booked++;
				$row['booked'] = true;
				$rows[] = $row;
				continue;
			}
			$result = $matcher->match($tx, array_values($openItems));
			$best = null;
			if ($autoBook === 'policy') {
				$best = AutoBookPolicy::decide($result)['proposal'] ?? null;
			} elseif ($result->status === MatchResult::AUTO) {
				$best = $result->best();
			}
			if ($best !== null) {
				$this->book($entry, $best->allocations, null);
				$booked++;
				$row['booked'] = true;
				foreach ($best->allocations as $allocation) {
					$openItems = $this->reduce($openItems, $allocation);
				}
			}
			$rows[] = $row;
		}
		$import->setEntryCount($new);
		$import->setDuplicateCount($duplicates);
		$import->setBookedCount($booked);
		$warnings = array_slice([...$accountWarnings, ...$statement->warnings], 0, 200);
		$import->setWarnings($warnings === [] ? null : json_encode(array_map(static fn (ImportMessage $w) => $w->toArray(), $warnings), JSON_THROW_ON_ERROR));
		$this->imports->update($import);
		$import->setWarningTexts($this->translator->translateAll($warnings));
		return ['import' => $import, 'open' => $new - $booked, 'preset' => $presetId !== null ? CsvPresets::name($presetId) : null, 'rows' => $rows];
	}

	/**
	 * New transactions that look like an entry imported before under another
	 * fingerprint (typically the same period as CAMT and as CSV): same bank
	 * account, booking day and amount, and the same counterparty IBAN (or
	 * name, when an IBAN is missing). Each stored entry explains at most one
	 * transaction, so genuine repeated payments are not all flagged.
	 *
	 * @param array<int, string> $fingerprints
	 * @param array<string, true> $known
	 * @param array<int, ?int> $accountIds
	 * @return array<int, true> indexes of possible duplicates
	 */
	private function possibleDuplicates(int $companyId, BankStatement $statement, array $fingerprints, array $known, array $accountIds): array {
		$dates = array_map(static fn (BankTransaction $tx) => $tx->bookingDate, $statement->transactions);
		if ($dates === []) {
			return [];
		}
		$byKey = [];
		foreach ($this->entries->findBookedBetween($companyId, min($dates), max($dates)) as $entry) {
			if (isset($known[$entry->getFingerprint()])) {
				continue; // explains an exact duplicate of this file
			}
			$byKey[substr($entry->getBookingDate(), 0, 10) . '|' . $entry->getAmount()][] = $entry;
		}
		$result = [];
		foreach ($statement->transactions as $i => $tx) {
			if (isset($known[$fingerprints[$i]])) {
				continue;
			}
			$key = $tx->bookingDate . '|' . $tx->amount->getMinor();
			foreach ($byKey[$key] ?? [] as $n => $entry) {
				$account = $accountIds[$i] ?? null;
				if ($account !== null && $entry->getBankAccountId() !== null && $account !== $entry->getBankAccountId()) {
					continue;
				}
				if (!self::sameCounterparty($tx, $entry)) {
					continue;
				}
				$result[$i] = true;
				unset($byKey[$key][$n]);
				break;
			}
		}
		return $result;
	}

	private static function sameCounterparty(BankTransaction $tx, BankEntry $entry): bool {
		$a = $tx->counterpartyIban;
		$b = $entry->getCounterpartyIban();
		if ($a !== null && $a !== '' && $b !== null && $b !== '') {
			return Iban::normalize($a) === Iban::normalize($b);
		}
		$name = static fn (?string $n): string => (string)preg_replace('/[^a-z0-9]/', '', mb_strtolower((string)$n));
		if ($name($tx->counterpartyName) !== '' && $name($entry->getCounterpartyName()) !== '') {
			return $name($tx->counterpartyName) === $name($entry->getCounterpartyName());
		}
		return true;
	}

	/** @return list<BankImport> */
	public function history(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$imports = $this->imports->findRecent($companyId);
		foreach ($imports as $import) {
			$import->setWarningTexts($this->translator->translateAll($import->warningMessages()));
		}
		return $imports;
	}

	/**
	 * Entries with the given status; open entries come with fresh proposals,
	 * since open amounts change whenever a payment is recorded.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function entries(string $userId, int $companyId, string $status): array {
		$this->access->requireMember($userId, $companyId);
		if (!in_array($status, [BankEntry::STATUS_OPEN, BankEntry::STATUS_BOOKED, BankEntry::STATUS_IGNORED], true)) {
			throw new ValidationException(['status' => 'Invalid value']);
		}
		$entries = $this->entries->findByStatus($companyId, $status);
		$openItems = $status === BankEntry::STATUS_OPEN ? array_values($this->openItems($companyId)) : [];
		$matcher = new PaymentMatcher();
		$collected = null;
		$rows = [];
		foreach ($entries as $entry) {
			$row = $entry->jsonSerialize();
			if ($status === BankEntry::STATUS_OPEN) {
				$result = $matcher->match($entry->toTransaction(), $openItems);
				$row['matchStatus'] = $result->status;
				$row['proposals'] = array_map(fn (MatchProposal $p) => $this->proposalJson($p), array_slice($result->proposals, 0, 5));
			} elseif ($status === BankEntry::STATUS_BOOKED) {
				$returned = $entry->getAmount() < 0 ? $this->returnedItems($entry, $collected ??= $this->runItems->findCollectedByEndToEndId($companyId), true) : null;
				if ($returned !== null) {
					$row['sepaReturn'] = [
						'endToEndId' => $returned[0]->getEndToEndId(),
						'reason' => $returned[0]->getReturnReason(),
						'fee' => self::returnFee($entry, $returned),
						'documents' => array_map(fn (SepaRunItem $i) => ['documentId' => $i->getDocumentId(), 'number' => $this->documentNumber($companyId, $i->getDocumentId())], $returned),
						'revokeMandates' => $this->mandatesToRevoke($companyId, $returned),
					];
				}
				if ($entry->getExpenseId() !== null) {
					$row['expense'] = $this->expenseSummary($companyId, $entry->getExpenseId());
				}
				$row['payments'] = array_map(fn ($p) => $p->jsonSerialize() + ['documentNumber' => $this->documentNumber($companyId, $p->getDocumentId())],
					$this->payments->findByFingerprint($companyId, $entry->getFingerprint()));
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Unpaid documents for assigning an entry by hand.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function openDocuments(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return array_map(function (Document $d): array {
			$snapshot = json_decode((string)$d->getCustomerSnapshot(), true) ?: [];
			return [
				'id' => $d->getId(), 'type' => $d->getType(), 'number' => $d->getNumber(),
				'customerName' => $snapshot['name'] ?? '', 'issueDate' => substr((string)$d->getIssueDate(), 0, 10),
				'dueDate' => $d->getDueDate() !== null ? substr($d->getDueDate(), 0, 10) : null,
				'grossTotal' => $d->getGrossTotal(), 'openAmount' => PaymentService::openAmount($d), 'currency' => $d->getCurrency(),
			];
		}, $this->documents->findUnpaid($companyId));
	}

	/**
	 * Books an open entry on one or more documents, as chosen by the user.
	 *
	 * @param list<array{documentId?: mixed, amount?: mixed}> $allocations amount as decimal string
	 */
	public function confirm(string $userId, int $companyId, int $entryId, array $allocations): BankEntry {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $entryId, $allocations): BankEntry {
			/** @var BankEntry $entry */
			$entry = $this->entries->findInCompany($companyId, $entryId);
			if ($entry->getStatus() !== BankEntry::STATUS_OPEN) {
				throw new FinalizationException('bank_entry_status', 'This transaction has already been booked or ignored.');
			}
			if ($allocations === [] || count($allocations) > 20) {
				throw new ValidationException(['allocations' => 'Choose at least one document']);
			}
			$available = abs($entry->getAmount());
			$incoming = $entry->getAmount() > 0;
			$items = [];
			$sum = 0;
			foreach ($allocations as $i => $input) {
				$v = new Validator(is_array($input) ? $input : []);
				$documentId = $v->int('documentId', 1);
				$amountE6 = $v->decimalE6('amount', true);
				if ($amountE6 !== null && ($amountE6 <= 0 || $amountE6 % 10000 !== 0)) {
					$v->addError('amount', 'Must be greater than zero with at most 2 decimal places');
				}
				if ($documentId === null) {
					$v->addError('documentId', 'Required');
				}
				if ($v->errors() !== []) {
					throw new ValidationException(array_combine(
						array_map(static fn ($k) => "allocations.$i.$k", array_keys($v->errors())),
						array_values($v->errors()),
					));
				}
				/** @var Document $document */
				$document = $this->documents->findInCompany($companyId, (int)$documentId);
				if ($document->getType() !== ($incoming ? 'invoice' : 'credit_note')) {
					throw new ValidationException(["allocations.$i.documentId" => $incoming
						? 'Incoming money can only be booked on invoices'
						: 'Outgoing money can only be booked on credit notes']);
				}
				if ($document->getCurrency() !== $entry->getCurrency()) {
					throw new ValidationException(["allocations.$i.documentId" => 'Currency does not match']);
				}
				$cents = intdiv((int)$amountE6, 10000);
				$sum += $cents;
				$item = $this->openItem($document, [], []);
				$items[] = new Allocation($item, Money::ofMinor($cents, $entry->getCurrency()));
			}
			if ($sum > $available) {
				throw new ValidationException(['allocations' => 'The amounts exceed the transaction']);
			}
			$this->book($entry, $items, $userId);
			return $entry;
		}, $this->db);
	}

	public function ignore(string $userId, int $companyId, int $entryId): BankEntry {
		$this->access->requireEditor($userId, $companyId);
		/** @var BankEntry $entry */
		$entry = $this->entries->findInCompany($companyId, $entryId);
		if ($entry->getStatus() !== BankEntry::STATUS_OPEN) {
			throw new FinalizationException('bank_entry_status', 'Only open transactions can be ignored.');
		}
		$entry->setStatus(BankEntry::STATUS_IGNORED);
		$entry->setResolvedBy($userId);
		$entry->setResolvedAt($this->time->getTime());
		return $this->entries->update($entry);
	}

	/**
	 * Puts an ignored or booked entry back to open. For a booked entry, the
	 * payments recorded from it are deleted (and audited) first.
	 */
	public function reopen(string $userId, int $companyId, int $entryId): BankEntry {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $entryId): BankEntry {
			/** @var BankEntry $entry */
			$entry = $this->entries->findInCompany($companyId, $entryId);
			foreach ($this->payments->findByFingerprint($companyId, $entry->getFingerprint()) as $payment) {
				$this->paymentService->delete($userId, $companyId, (int)$payment->getId());
			}
			if ($entry->getStatus() === BankEntry::STATUS_BOOKED && $entry->getAmount() < 0) {
				foreach ($this->returnedItems($entry, $this->runItems->findCollectedByEndToEndId($companyId), true) ?? [] as $item) {
					$item->setReturnedOn(null);
					$item->setReturnReason(null);
					$this->runItems->update($item);
				}
			}
			if ($entry->getFeeExpenseId() !== null) {
				if (!$this->expenses->deleteDraftIfUnbooked($companyId, $userId, $entry->getFeeExpenseId())) {
					throw new FinalizationException('fee_expense_booked', 'The return fee of this transaction was already booked as an expense. Reverse the expense first.');
				}
				$entry->setFeeExpenseId(null);
			}
			if ($entry->getExpenseId() !== null) {
				$this->audit->record($companyId, $userId, 'expense', $entry->getExpenseId(), 'bank_unlink', ['bank_entry_id' => $entryId]);
				$entry->setExpenseId(null);
			}
			$entry->setStatus(BankEntry::STATUS_OPEN);
			$entry->setCustomerId(null);
			$entry->setResolvedBy(null);
			$entry->setResolvedAt(null);
			return $this->entries->update($entry);
		}, $this->db);
	}

	/**
	 * Stored CSV mapping of a bank account (or of the only account; the
	 * company-wide mapping of older versions as fallback).
	 *
	 * @return ?array<string, mixed>
	 */
	public function csvMapping(string $userId, int $companyId, ?int $bankAccountId = null): ?array {
		$this->access->requireMember($userId, $companyId);
		$account = $bankAccountId !== null ? $this->chosenAccount($companyId, $bankAccountId) : $this->singleAccount($companyId);
		$json = $account?->getCsvMapping() ?? $this->companies->find($companyId)->getBankCsvMapping();
		return $json === null ? null : (json_decode($json, true) ?: null);
	}

	/** @param array<string, mixed> $input */
	public function saveCsvMapping(string $userId, int $companyId, array $input, ?int $bankAccountId = null): CsvColumnMapping {
		$this->access->requireEditor($userId, $companyId);
		$mapping = $this->mappingFromInput($input);
		$account = $bankAccountId !== null ? $this->chosenAccount($companyId, $bankAccountId) : $this->singleAccount($companyId);
		$this->storeMapping($companyId, $account, $mapping);
		return $mapping;
	}

	private function storeMapping(int $companyId, ?BankAccount $account, CsvColumnMapping $mapping): void {
		$json = json_encode($mapping->toArray(), JSON_THROW_ON_ERROR);
		if ($account === null) {
			if ($this->accounts->findByCompany($companyId, false) !== []) {
				// several accounts and none chosen: the import asks for the account first
				return;
			}
			$account = $this->createAccount($companyId, 'Bankkonto', null, $this->time->getTime());
		}
		$account->setCsvMapping($json);
		$account->setUpdatedAt($this->time->getTime());
		$this->accounts->update($account);
	}

	private function chosenAccount(int $companyId, int $bankAccountId): BankAccount {
		return $this->bankAccounts->activeAccount($companyId, $bankAccountId);
	}

	/** The company's bank account when it has exactly one active account. */
	private function singleAccount(int $companyId): ?BankAccount {
		$active = $this->accounts->findByCompany($companyId, false);
		return count($active) === 1 ? $active[0] : null;
	}

	/**
	 * Own bank account of every transaction: by the account IBAN in the file
	 * (CAMT), otherwise the account chosen for the upload or the only one.
	 * An IBAN that no account has yet is learnt by the chosen (or only)
	 * account if that has none, or becomes a new account.
	 *
	 * @return array{0: array<int, ?int>, 1: list<ImportMessage>} account id per transaction index, warnings
	 */
	private function assignAccounts(int $companyId, BankStatement $statement, string $source, ?BankAccount $chosen, int $now): array {
		$all = $this->accounts->findByCompany($companyId);
		$byIban = [];
		foreach ($all as $account) {
			if ($account->getIban() !== null) {
				$byIban[$account->getIban()] = $account;
			}
		}
		$active = array_values(array_filter($all, static fn (BankAccount $a) => !$a->getArchived()));
		$fallback = $chosen ?? (count($active) === 1 ? $active[0] : null);
		$warnings = [];
		$ids = [];
		$warnedOther = false;
		foreach ($statement->transactions as $i => $tx) {
			$iban = $tx->accountIban ?? $statement->accountIban;
			$iban = $iban !== null ? Iban::normalize($iban) : null;
			if ($iban === null) {
				if ($fallback === null && $source !== 'paypal') {
					if ($active !== []) {
						throw new ValidationException(['bankAccountId' => 'Choose the bank account of this statement']);
					}
					$fallback = $this->createAccount($companyId, 'Bankkonto', null, $now);
					$active[] = $fallback;
				}
				$ids[$i] = $fallback?->getId();
				continue;
			}
			if (!isset($byIban[$iban])) {
				if ($fallback !== null && $fallback->getIban() === null) {
					$fallback->setIban($iban);
					$fallback->setUpdatedAt($now);
					$this->accounts->update($fallback);
					$byIban[$iban] = $fallback;
				} elseif ($all === [] && $byIban === []) {
					// First import of the company: its first account
					$byIban[$iban] = $this->createAccount($companyId, 'Bankkonto', $iban, $now);
				} else {
					$byIban[$iban] = $this->createAccount($companyId, 'Konto ' . Iban::mask($iban), $iban, $now);
					$warnings[] = new ImportMessage('New bank account %1$s was created for the statement.', [Iban::format($iban)]);
				}
			} elseif ($chosen !== null && $byIban[$iban]->getId() !== $chosen->getId() && !$warnedOther) {
				$warnings[] = new ImportMessage('The statement belongs to bank account %1$s and was assigned to it.', [$byIban[$iban]->getName()]);
				$warnedOther = true;
			}
			$ids[$i] = $byIban[$iban]->getId();
		}
		return [$ids, $warnings];
	}

	private function createAccount(int $companyId, string $name, ?string $iban, int $now): BankAccount {
		$account = new BankAccount();
		$account->setCompanyId($companyId);
		$account->setName($name);
		$account->setIban($iban);
		$account->setArchived(false);
		$account->setCreatedAt($now);
		$account->setUpdatedAt($now);
		return $this->accounts->insert($account);
	}

	/**
	 * @param ?array<string, mixed> $mapping
	 * @return array{0: string, 1: BankStatement, 2: ?string} source, statement, id of the detected bank preset
	 */
	private function parse(int $companyId, string $content, ?array $mapping, bool $saveMapping, ?BankAccount $chosen = null): array {
		if (CamtArchive::isZip($content)) {
			return ['camt053', (new CamtArchive())->parse($content), null];
		}
		$trimmed = ltrim($content, "\xEF\xBB\xBF \t\r\n");
		if (str_starts_with($trimmed, '<')) {
			return ['camt053', (new CamtParser())->parse($content), null];
		}
		if ($mapping === null) {
			try {
				return ['paypal', (new PayPalCsvParser())->parse($content), null];
			} catch (ImportException) {
				// not a PayPal export: generic CSV below
			}
			// The company's own mapping first, as long as it fits the file; then the bank presets.
			$parser = new CsvStatementParser();
			$account = $chosen ?? $this->singleAccount($companyId);
			$stored = $account?->getCsvMapping() ?? $this->companies->find($companyId)->getBankCsvMapping();
			$csvMapping = null;
			if ($stored !== null) {
				try {
					$csvMapping = CsvColumnMapping::fromArray(json_decode($stored, true) ?: []);
				} catch (InvalidArgumentException) {
					// outdated stored mapping: ask again
				}
			}
			if ($csvMapping === null || !$parser->fits($content, $csvMapping)) {
				$preset = CsvPresets::detect($content);
				if ($preset === null) {
					throw self::mappingRequired($content);
				}
				return ['csv', $parser->parse($content, $preset['mapping']), $preset['id']];
			}
		} else {
			$csvMapping = $this->mappingFromInput($mapping);
		}
		$statement = (new CsvStatementParser())->parse($content, $csvMapping);
		if ($mapping !== null && $saveMapping) {
			$this->storeMapping($companyId, $chosen ?? $this->singleAccount($companyId), $csvMapping);
		}
		return ['csv', $statement, null];
	}

	/** @param array<string, mixed> $input */
	private function mappingFromInput(array $input): CsvColumnMapping {
		try {
			return CsvColumnMapping::fromArray($input);
		} catch (InvalidArgumentException $e) {
			throw new ValidationException(['mapping' => $this->translator->exception($e)]);
		}
	}

	private static function mappingRequired(string $content): MappingRequiredException {
		// The line with the most separators is usually the header row, which is not
		// always the first line (account details on top), so look at the first lines.
		$lines = array_slice(preg_split('/\r\n|\r|\n/', substr((new CsvStatementParser())->decode($content, 'UTF-8'), 0, 16384)) ?: [], 0, 20);
		$counts = [];
		foreach ([';', ',', "\t"] as $candidate) {
			$counts[$candidate] = max(array_map(static fn (string $line) => substr_count($line, $candidate), $lines ?: ['']));
		}
		arsort($counts);
		$delimiter = (string)array_key_first($counts);
		$warnings = [];
		[, $rows] = (new CsvStatementParser())->readRows($content, new CsvColumnMapping(['bookingDate' => 0, 'amount' => 0], $delimiter, hasHeader: false), $warnings);
		// One preview row per line (empty lines as []), so a row's index is the skipLines value of a header there.
		$preview = [];
		foreach ($rows as $lineNo => $row) {
			if ($lineNo > 30) {
				break;
			}
			while (count($preview) < $lineNo - 1) {
				$preview[] = [];
			}
			$preview[] = $row;
		}
		return new MappingRequiredException($delimiter, $preview);
	}

	/**
	 * Fingerprints per transaction. Identical transactions within one file
	 * (same day, amount and text, no bank reference) get a running number,
	 * so both are imported, and importing the same file again still finds
	 * both as duplicates.
	 *
	 * @return array<int, string>
	 */
	private static function fingerprints(BankStatement $statement): array {
		$seen = [];
		$result = [];
		foreach ($statement->transactions as $i => $tx) {
			$base = $tx->fingerprint();
			$n = $seen[$base] = ($seen[$base] ?? 0) + 1;
			$result[$i] = $n === 1 ? $base : hash('sha256', $base . '#' . $n);
		}
		return $result;
	}

	/**
	 * Direct debit items that an outgoing entry gives back (return debit):
	 * matched by the EndToEndId the bank reports for the return, or, in
	 * CSV exports without it, by the EndToEndId in the text. The amount must
	 * cover the collected amount (a return fee may be included).
	 *
	 * @param array<string, list<SepaRunItem>> $collected by EndToEndId
	 * @param bool $alreadyReturned look for items this entry already returned
	 * @return ?non-empty-list<SepaRunItem>
	 */
	private function returnedItems(BankEntry $entry, array $collected, bool $alreadyReturned = false): ?array {
		if ($entry->getAmount() >= 0 || $collected === []) {
			return null;
		}
		$candidates = [];
		$e2e = $entry->getEndToEndId();
		if ($e2e !== null && isset($collected[$e2e])) {
			$candidates[] = $collected[$e2e];
		} else {
			$text = (string)$entry->getRemittance();
			foreach ($collected as $id => $items) {
				if ($text !== '' && preg_match('/(^|[^A-Za-z0-9])' . preg_quote((string)$id, '/') . '($|[^A-Za-z0-9])/', $text) === 1) {
					$candidates[] = $items;
				}
			}
		}
		$date = substr($entry->getBookingDate(), 0, 10);
		foreach ($candidates as $items) {
			$items = array_values(array_filter($items, static fn (SepaRunItem $i) => $alreadyReturned
				? $i->getReturnedOn() !== null && substr($i->getReturnedOn(), 0, 10) === $date
				: $i->getReturnedOn() === null));
			$total = array_sum(array_map(static fn (SepaRunItem $i) => $i->getAmount(), $items));
			if ($items !== [] && abs($entry->getAmount()) >= $total) {
				return $items;
			}
		}
		return null;
	}

	/**
	 * ISO 20022 return reason codes as some banks write them only into the
	 * text of a return (CSV exports): "Rückgabegrund MD06", "Reason: AM04".
	 */
	public const RETURN_REASONS = ['AC01', 'AC04', 'AC06', 'AC13', 'AG01', 'AG02', 'AM04', 'AM05', 'BE05', 'CNOR', 'DNOR',
		'FF01', 'MD01', 'MD02', 'MD06', 'MD07', 'MS02', 'MS03', 'RC01', 'RR01', 'RR02', 'RR03', 'RR04', 'SL01', 'FOCR', 'DUPL', 'TECH', 'FRAD'];

	/** Reasons after which the mandate should not be used again (see mandatesToRevoke()). */
	public const REVOKE_REASONS = ['AC04', 'AC06', 'AG01', 'MD01', 'MD07'];

	public static function reasonFromText(string $text): ?string {
		if (preg_match('/(?<![A-Z0-9])(' . implode('|', self::RETURN_REASONS) . ')(?![A-Z0-9])/', strtoupper($text), $m) === 1) {
			return $m[1];
		}
		return null;
	}

	/**
	 * Fee of a return debit in cents: what the bank debited on top of the
	 * collected amount, or the charges it reported separately.
	 *
	 * @param non-empty-list<SepaRunItem> $items
	 */
	private static function returnFee(BankEntry $entry, array $items): int {
		$collected = array_sum(array_map(static fn (SepaRunItem $i) => $i->getAmount(), $items));
		$fee = abs($entry->getAmount()) - $collected;
		return $fee > 0 ? $fee : abs((int)$entry->getFee());
	}

	private function accountName(BankEntry $entry): string {
		if ($entry->getBankAccountId() !== null) {
			try {
				return $this->accounts->findInCompany((int)$entry->getCompanyId(), $entry->getBankAccountId())->getName();
			} catch (DoesNotExistException) {
			}
		}
		return 'Bank';
	}

	/**
	 * Active mandates of returned items whose reason means that collecting
	 * again only produces the next return (mandate missing or cancelled,
	 * account closed or blocked for direct debits, debtor deceased).
	 *
	 * @param non-empty-list<SepaRunItem> $items
	 * @return list<array{id: int, reference: string}>
	 */
	private function mandatesToRevoke(int $companyId, array $items): array {
		if (!in_array($items[0]->getReturnReason(), self::REVOKE_REASONS, true)) {
			return [];
		}
		$result = [];
		foreach (array_unique(array_map(static fn (SepaRunItem $i) => $i->getMandateId(), $items)) as $mandateId) {
			try {
				$mandate = $this->mandates->findInCompany($companyId, $mandateId);
			} catch (DoesNotExistException) {
				continue;
			}
			if ($mandate->getStatus() === MandateState::STATUS_ACTIVE) {
				$result[] = ['id' => (int)$mandate->getId(), 'reference' => $mandate->getMandateReference()];
			}
		}
		return $result;
	}

	/**
	 * Books a return debit: a negative payment per invoice (at most what was
	 * paid), so the invoice is open again and the history stays complete.
	 * Undoing the entry deletes these payments like any other booking.
	 *
	 * @param non-empty-list<SepaRunItem> $items
	 */
	private function bookReturn(BankEntry $entry, array $items, ?string $userId): void {
		$companyId = (int)$entry->getCompanyId();
		$date = substr($entry->getBookingDate(), 0, 10);
		$reason = $entry->getReturnReason() ?? self::reasonFromText((string)$entry->getRemittance());
		$customerId = null;
		$numbers = [];
		foreach ($items as $item) {
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $item->getDocumentId());
			$amount = min($item->getAmount(), max(0, $document->getPaidTotal()));
			if ($amount > 0) {
				$this->paymentService->record($companyId, $document->getId(), -$amount, $date, 'direct_debit',
					'SEPA return ' . $item->getEndToEndId(), $entry->getFingerprint(), $userId, $entry->getBankAccountId());
			}
			$item->setReturnedOn($date);
			$item->setReturnReason($reason);
			$this->runItems->update($item);
			$customerId ??= $document->getCustomerId();
			$numbers[] = (string)$document->getNumber();
		}
		$entry->setReturnReason($reason);

		// Return fee: what the bank debited on top of the collected amount,
		// or the charges it reported separately. It becomes a draft expense
		// that the user checks and books.
		$fee = self::returnFee($entry, $items);
		if ($fee > 0 && $entry->getFeeExpenseId() === null) {
			$expense = $this->expenses->createDraft($companyId, $userId, [
				'supplierName' => $this->accountName($entry),
				'receiptDate' => $date,
				'paidOn' => $date,
				'paymentMethod' => 'transfer',
				'note' => sprintf('Rücklastschrift %s (%s)', $items[0]->getEndToEndId(), implode(', ', $numbers)) . ($reason !== null ? ', Grund ' . $reason : ''),
				'amountsAreGross' => true,
				'lines' => [['category' => 'fees', 'description' => 'Rücklastschriftgebühr', 'amount' => number_format($fee / 100, 2, '.', ''), 'vatRate' => '0']],
			]);
			$entry->setFeeExpenseId($expense->getId());
		}
		$entry->setStatus(BankEntry::STATUS_BOOKED);
		$entry->setCustomerId($customerId);
		$entry->setResolvedBy($userId);
		$entry->setResolvedAt($this->time->getTime());
		$this->entries->update($entry);
	}
	/**
	 * @param list<Allocation> $allocations
	 */
	private function book(BankEntry $entry, array $allocations, ?string $userId): void {
		$method = $entry->getSource() === 'paypal' ? 'paypal' : 'transfer';
		$reference = mb_substr($entry->getRemittance() ?? $entry->getBankReference() ?? '', 0, 255) ?: null;
		$paidOn = substr($entry->getBookingDate(), 0, 10);
		$customerId = null;
		foreach ($allocations as $allocation) {
			$this->paymentService->record(
				(int)$entry->getCompanyId(), $allocation->item->documentId, $allocation->amount->getMinor(),
				$paidOn, $method, $reference, $entry->getFingerprint(), $userId, $entry->getBankAccountId(),
			);
			$customerId ??= $this->documents->findInCompany($entry->getCompanyId(), $allocation->item->documentId)->getCustomerId();
		}
		$entry->setStatus(BankEntry::STATUS_BOOKED);
		$entry->setCustomerId($customerId);
		$entry->setResolvedBy($userId);
		$entry->setResolvedAt($this->time->getTime());
		$this->entries->update($entry);
	}

	/**
	 * @return array<int, OpenItem> keyed by document id
	 */
	private function openItems(int $companyId): array {
		$ibans = $this->entries->knownIbansByCustomer($companyId);
		foreach ($this->mandates->findAllInCompany($companyId, 5000) as $mandate) {
			if ($mandate->getStatus() === MandateState::STATUS_ACTIVE) {
				$ibans[$mandate->getCustomerId()][] = $mandate->getDebtorIban();
			}
		}
		$items = [];
		foreach ($this->documents->findUnpaid($companyId) as $document) {
			if (PaymentService::openAmount($document) <= 0 || $document->getNumber() === null) {
				continue;
			}
			$items[(int)$document->getId()] = $this->openItem($document, $ibans[(int)$document->getCustomerId()] ?? [], []);
		}
		return $items;
	}

	/**
	 * @param list<string> $ibans
	 * @param list<string> $extraNames
	 */
	private function openItem(Document $document, array $ibans, array $extraNames): OpenItem {
		$snapshot = json_decode((string)$document->getCustomerSnapshot(), true) ?: [];
		$names = array_values(array_filter(array_merge([$snapshot['name'] ?? null, $snapshot['contact_name'] ?? null], $extraNames)));
		$open = PaymentService::openAmount($document);
		return new OpenItem(
			documentId: (int)$document->getId(),
			documentNumber: (string)$document->getNumber(),
			// confirm() books on fully paid documents too (overpayment); the matcher needs a positive amount
			openAmount: Money::ofMinor(max(1, $open), $document->getCurrency()),
			type: $document->getType() === 'credit_note' ? OpenItem::TYPE_CREDIT_NOTE : OpenItem::TYPE_INVOICE,
			customerNames: $names,
			customerIbans: array_values(array_unique($ibans)),
			dueDate: $document->getDueDate() !== null ? substr($document->getDueDate(), 0, 10) : null,
		);
	}

	/**
	 * @param array<int, OpenItem> $items
	 * @return array<int, OpenItem>
	 */
	private function reduce(array $items, Allocation $allocation): array {
		$item = $items[$allocation->item->documentId] ?? null;
		if ($item === null) {
			return $items;
		}
		$left = $item->openAmount->minus($allocation->amount);
		if ($left->getMinor() <= 0) {
			unset($items[$item->documentId]);
			return $items;
		}
		$items[$item->documentId] = new OpenItem($item->documentId, $item->documentNumber, $left, $item->type, $item->customerNames, $item->customerIbans, $item->dueDate);
		return $items;
	}

	/** @return array<string, mixed> */
	private function proposalJson(MatchProposal $p): array {
		return [
			'score' => $p->score,
			'reasons' => $p->reasons,
			'allocations' => array_map(static fn (Allocation $a): array => [
				'documentId' => $a->item->documentId,
				'number' => $a->item->documentNumber,
				'customerName' => $a->item->customerNames[0] ?? '',
				'amount' => $a->amount->getMinor(),
				'openAmount' => $a->item->openAmount->getMinor(),
			], $p->allocations),
		];
	}

	/** @return ?array{id: int, number: ?string, supplierName: string, status: string} */
	private function expenseSummary(int $companyId, int $expenseId): ?array {
		try {
			$e = $this->expenseMapper->findInCompany($companyId, $expenseId);
		} catch (DoesNotExistException) {
			return null;
		}
		return ['id' => (int)$e->getId(), 'number' => $e->getNumber(), 'supplierName' => $e->getSupplierName(), 'status' => $e->getStatus()];
	}

	private function documentNumber(int $companyId, int $documentId): ?string {
		return $this->documents->findInCompany($companyId, $documentId)->getNumber();
	}
}
