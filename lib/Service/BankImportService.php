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
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\Payment;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\Db\SepaRunItem;
use OCA\Faktura\Db\SepaRunItemMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\MappingRequiredException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\SupplierMemory;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Payment\CashDiscount;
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
		private OpenItems $openItems,
		private ExpenseLineMapper $expenseLines,
	) {
	}

	/**
	 * @param ?array<string, mixed> $mapping CSV column mapping; null = use the stored one
	 * @param ?list<int> $skip indexes of transactions (as in preview()) not to import; null = leave out possible
	 *                         duplicates (callers that did not show a preview)
	 * @return array{import: BankImport, open: int, preset: ?string, possibleDuplicates: list<array<string, mixed>>} preset: name of the bank format recognised; possibleDuplicates: transactions left out as such
	 * @throws ImportException|MappingRequiredException|ValidationException
	 */
	public function import(string $userId, int $companyId, string $filename, string $content, ?array $mapping = null, bool $saveMapping = false, ?int $bankAccountId = null, ?array $skip = null): array {
		$this->access->requireEditor($userId, $companyId);
		[$source, $statement, $presetId, $chosen] = $this->read($companyId, $content, $mapping, $saveMapping, $bankAccountId);
		$result = $this->atomic(fn (): array => $this->store($userId, $companyId, $filename, $source, $statement, $presetId, $chosen, $skip ?? [], $skip === null), $this->db);
		$skipped = $skip === null ? array_filter($result['rows'], static fn (array $r) => $r['status'] === 'possible_duplicate') : [];
		$result['possibleDuplicates'] = array_values(array_map(static fn (array $r) => array_intersect_key($r, array_flip(
			['index', 'bookingDate', 'amount', 'currency', 'counterpartyName', 'remittance'],
		)), $skipped));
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
			return $this->store($userId, $companyId, 'preview', $source, $statement, $presetId, $chosen, [], preview: true);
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
	 * @return array{import: BankImport, open: int, openIncoming: int, preset: ?string} openIncoming: new incoming payments and return debits left for review
	 */
	public function importSynced(string $userId, int $companyId, string $label, BankStatement $statement, BankAccount $account, bool $autoBook): array {
		$result = $this->atomic(fn (): array => $this->store(
			$userId, $companyId, $label, 'enablebanking', $statement, null, $account, [], true, $autoBook ? 'policy' : 'off',
		), $this->db);
		$result['openIncoming'] = count(array_filter($result['rows'], static fn (array $r) => $r['status'] === 'new' && !$r['booked'] && ($r['amount'] > 0 || $r['return'])));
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
	 * @param bool $preview the caller rolls back: nothing may happen outside the database
	 * @return array{import: BankImport, open: int, preset: ?string, rows: list<array<string, mixed>>}
	 */
	private function store(string $userId, int $companyId, string $filename, string $source, BankStatement $statement, ?string $presetId, ?BankAccount $chosen, array $skip, bool $skipSimilar = false, string $autoBook = 'matcher', bool $preview = false): array {
		$this->audit->lock($companyId);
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
		// The same fingerprint on another own account (the monthly fee of two
		// accounts) is another transaction
		$other = array_filter($fingerprints, static fn (string $f, int $i) => ($known[$f] ?? 0) !== 0 && ($accountIds[$i] ?? null) !== null && $known[$f] !== $accountIds[$i], ARRAY_FILTER_USE_BOTH);
		if ($other !== []) {
			foreach ($other as $i => $f) {
				$fingerprints[$i] = hash('sha256', $f . "\n" . $accountIds[$i]);
			}
			$known = $this->entries->existingFingerprints($companyId, array_values($fingerprints));
		}
		$similar = $this->possibleDuplicates($companyId, $statement, $fingerprints, $known, $accountIds);
		$skip = array_flip($skip);
		$openItems = $this->openItems->find($companyId);
		$settled = $this->openItems->settled($companyId);
		$collected = $this->runItems->findCollectedByEndToEndId($companyId);
		$matcher = new PaymentMatcher();
		$new = 0;
		$duplicates = 0;
		$booked = 0;
		$rows = [];
		// Oldest first and money in before money out, whatever the order in the
		// file: a return debit needs the payment that it takes back
		$order = array_keys($statement->transactions);
		usort($order, static function (int $a, int $b) use ($statement): int {
			[$x, $y] = [$statement->transactions[$a], $statement->transactions[$b]];
			return [$x->bookingDate, !$x->isIncoming(), $a] <=> [$y->bookingDate, !$y->isIncoming(), $b];
		});
		foreach ($order as $i) {
			$tx = $statement->transactions[$i];
			$fingerprint = $fingerprints[$i];
			$row = [
				'index' => $i, 'bookingDate' => $tx->bookingDate, 'amount' => $tx->amount->getMinor(), 'currency' => $tx->amount->getCurrency(),
				'counterpartyName' => $tx->counterpartyName, 'remittance' => $tx->remittanceInfo, 'bankAccountId' => $accountIds[$i] ?? null,
				'status' => isset($known[$fingerprint]) ? 'duplicate' : (isset($similar[$i]) ? 'possible_duplicate' : 'new'),
				'booked' => false, 'return' => false,
			];
			if (isset($known[$fingerprint]) || isset($skip[$i]) || ($skipSimilar && isset($similar[$i]))) {
				$duplicates++;
				$rows[$i] = $row;
				continue;
			}
			$entry = BankEntry::fromTransaction($tx, $companyId, (int)$import->getId(), $fingerprint, $now);
			$entry->setBankAccountId($accountIds[$i] ?? null);
			$entry = $this->entries->insert($entry);
			$new++;
			$row['return'] = $this->returnedItems($entry, $collected, 'manual') !== null;
			// Review everything by hand
			if ($autoBook === 'off') {
				$rows[$i] = $row;
				continue;
			}
			// A return debit (R-transaction) of one of our direct debits
			$returned = $this->returnedItems($entry, $collected, 'auto');
			if ($returned !== null) {
				$this->bookReturn($entry, $returned, null);
				$booked++;
				$row['booked'] = true;
				$rows[$i] = $row;
				$openItems = $this->openItems->find($companyId);
				$settled = $this->openItems->settled($companyId);
				continue;
			}
			// A debit of a fixed cost (phone contract, rent): linked to its expense
			if ($entry->getAmount() < 0 && $this->fixedCosts->matchDebit($entry, book: !$preview)) {
				$booked++;
				$row['booked'] = true;
				$rows[$i] = $row;
				continue;
			}
			$result = $matcher->match($tx, array_values($openItems), $settled);
			$best = null;
			if ($autoBook === 'policy') {
				$best = AutoBookPolicy::decide($result)['proposal'] ?? null;
			} elseif ($result->status === MatchResult::AUTO) {
				$best = $result->best();
			}
			// The credit of a collection whose return is known already (older
			// statement imported later): booking it would mark the invoice as paid
			if ($best !== null && $this->returnedAfter($best->allocations, $collected, $tx->bookingDate) !== null) {
				$best = null;
			}
			if ($best !== null) {
				$this->book($entry, $best->allocations, null);
				$booked++;
				$row['booked'] = true;
				foreach ($best->allocations as $allocation) {
					$openItems = $this->reduce($openItems, $allocation);
					if (!isset($openItems[$allocation->item->documentId]) && $allocation->item->type !== OpenItem::TYPE_OVERPAID) {
						$settled->add($allocation->item);
					}
				}
			}
			$rows[$i] = $row;
		}
		ksort($rows);
		$rows = array_values($rows);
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
	 * @param array<string, int> $known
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
		$openItems = $status === BankEntry::STATUS_OPEN ? array_values($this->openItems->find($companyId)) : [];
		$settled = $status === BankEntry::STATUS_OPEN && $entries !== [] ? $this->openItems->settled($companyId) : null;
		$matcher = new PaymentMatcher();
		$collected = null;
		$rows = [];
		foreach ($entries as $entry) {
			$row = $entry->jsonSerialize();
			if ($status === BankEntry::STATUS_OPEN) {
				$result = $matcher->match($entry->toTransaction(), $openItems, $settled);
				$row['matchStatus'] = $result->status;
				$row['proposals'] = array_map(fn (MatchProposal $p) => $this->proposalJson($p), array_slice($result->proposals, 0, 5));
				// Named, but paid or corrected already: the customer may have paid twice
				$row['settled'] = array_map(static fn (OpenItem $i): array => ['documentId' => $i->documentId, 'number' => $i->documentNumber], array_slice($result->settled, 0, 5));
				$collected ??= $this->runItems->findCollectedByEndToEndId($companyId);
				$row['returnedOn'] = $result->proposals !== [] && $entry->getAmount() > 0
					? $this->returnedAfter($result->proposals[0]->allocations, $collected, $row['bookingDate']) : null;
				$items = $this->returnedItems($entry, $collected, 'manual');
				$row['returnOf'] = $items === null ? null : ['documents' => $this->returnDocuments($companyId, $items), 'fee' => self::returnFee($entry, $items)];
			} elseif ($status === BankEntry::STATUS_BOOKED) {
				$payments = $this->payments->findByFingerprint($companyId, $entry->getFingerprint());
				$returned = $entry->getAmount() < 0 ? $this->bookedReturn($entry, $payments, $collected ??= $this->runItems->findCollectedByEndToEndId($companyId)) : null;
				if ($returned !== null) {
					$row['sepaReturn'] = [
						'endToEndId' => $returned[0]->getEndToEndId(),
						'reason' => $returned[0]->getReturnReason(),
						'fee' => self::returnFee($entry, $returned),
						'documents' => $this->returnDocuments($companyId, $returned),
						'revokeMandates' => $this->mandatesToRevoke($companyId, $returned),
					];
				}
				if ($entry->getExpenseId() !== null) {
					$row['expense'] = $this->expenseSummary($companyId, $entry->getExpenseId());
				}
				$row['payments'] = array_map(fn ($p) => $p->jsonSerialize() + ['documentNumber' => $this->documentNumber($companyId, $p->getDocumentId())], $payments);
				// Rest of a receipt that is on no document
				$row['unassigned'] = $returned === null && $entry->getExpenseId() === null
					? max(0, abs($entry->getAmount()) - array_sum(array_map(static fn (Payment $p) => abs($p->getAmount()), $payments))) : 0;
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Unpaid and written off documents, and invoices paid too much, for assigning an entry by hand.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function openDocuments(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return array_map(function (Document $d): array {
			$refund = $d->getOverpaid() > 0;
			$snapshot = json_decode((string)$d->getCustomerSnapshot(), true) ?: [];
			return [
				'id' => $d->getId(), 'type' => $d->getType(), 'number' => $d->getNumber(),
				'customerName' => $snapshot['name'] ?? '', 'issueDate' => substr((string)$d->getIssueDate(), 0, 10),
				'dueDate' => $d->getDueDate() !== null ? substr($d->getDueDate(), 0, 10) : null,
				'grossTotal' => $d->getGrossTotal(), 'openAmount' => $refund ? $d->getOverpaid() : OpenItems::claim($d), 'currency' => $d->getCurrency(),
				// Paid too much: the amount can be paid back
				'refund' => $refund,
				'writtenOff' => $d->getWrittenOff(),
				'discountAmount' => $d->getWrittenOff() > 0 ? 0 : CashDiscount::amount($d), 'discountUntil' => CashDiscount::until($d),
			];
		}, [...$this->documents->findUnpaid($companyId), ...$this->documents->findWrittenOff($companyId), ...$this->documents->findOverpaid($companyId)]);
	}

	/**
	 * Books an open entry on one or more documents, as chosen by the user.
	 *
	 * @param list<array{documentId?: mixed, amount?: mixed, withDiscount?: mixed}> $allocations amount as decimal string; withDiscount: the rest is the agreed cash discount
	 */
	public function confirm(string $userId, int $companyId, int $entryId, array $allocations): BankEntry {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $entryId, $allocations): BankEntry {
			$this->audit->lock($companyId);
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
				$cents = $v->cents('amount', 1);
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
				$refund = !$incoming && $document->getType() === 'invoice';
				if ($refund ? $document->getOverpaid() === 0 : $document->getType() !== ($incoming ? 'invoice' : 'credit_note')) {
					throw new ValidationException(["allocations.$i.documentId" => $incoming
						? 'Incoming money can only be booked on invoices'
						: 'Outgoing money can only be booked on credit notes and on invoices that were paid too much']);
				}
				if ($document->getCurrency() !== $entry->getCurrency()) {
					throw new ValidationException(["allocations.$i.documentId" => 'Currency does not match']);
				}
				$sum += $cents;
				$item = OpenItems::of($document, [], $refund ? $document->getOverpaid() : null);
				$discount = ($input['withDiscount'] ?? false) === true ? PaymentService::discountFor($document, $cents, "allocations.$i.withDiscount") : 0;
				$items[] = new Allocation($item, Money::ofMinor($cents, $entry->getCurrency()), $discount > 0 ? Money::ofMinor($discount, $entry->getCurrency()) : null);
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
		return $this->atomic(function () use ($userId, $companyId, $entryId): BankEntry {
			$this->audit->lock($companyId);
			/** @var BankEntry $entry */
			$entry = $this->entries->findInCompany($companyId, $entryId);
			if ($entry->getStatus() !== BankEntry::STATUS_OPEN) {
				throw new FinalizationException('bank_entry_status', 'Only open transactions can be ignored.');
			}
			$entry->setStatus(BankEntry::STATUS_IGNORED);
			$entry->setResolvedBy($userId);
			$entry->setResolvedAt($this->time->getTime());
			return $this->entries->update($entry);
		}, $this->db);
	}

	/** Days between a debit and the payment day or date of the expense it paid */
	private const EXPENSE_DAYS = 60;
	/** Highest cash discount to look for, in percent of the invoice */
	private const DISCOUNT_PERCENT = 5;

	/**
	 * Expenses already recorded that an open debit may have paid: same
	 * amount, around the same time, without a bank transaction yet.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function expensesFor(string $userId, int $companyId, int $entryId): array {
		$this->access->requireMember($userId, $companyId);
		/** @var BankEntry $entry */
		$entry = $this->entries->findInCompany($companyId, $entryId);
		return array_map(static fn (Expense $e): array => [
			'id' => (int)$e->getId(), 'number' => $e->getNumber(), 'status' => $e->getStatus(), 'supplierName' => $e->getSupplierName(),
			'receiptNumber' => $e->getReceiptNumber(), 'receiptDate' => self::day($e->getReceiptDate()), 'paidOn' => self::day($e->getPaidOn()),
			'grossTotal' => $e->getGrossTotal(), 'currency' => $e->getCurrency(),
			'unpaid' => $e->open !== null,
			// Paid with this debit. If less is paid: a cash discount, or a part payment that leaves this open
			'discount' => $e->open !== null && !self::isPartOf($entry, $e) ? $e->open + $entry->getAmount() : 0,
			'leavesOpen' => $e->open !== null && self::isPartOf($entry, $e) ? $e->open + $entry->getAmount() : 0,
		], $this->unlinkedExpenses($entry));
	}

	/** @return list<Expense> */
	private function unlinkedExpenses(BankEntry $entry): array {
		if ($entry->getAmount() >= 0) {
			return [];
		}
		$day = new \DateTimeImmutable((string)self::day($entry->getBookingDate()));
		$found = $this->expenseMapper->findByGross($entry->getCompanyId(), -$entry->getAmount(),
			$day->modify('-' . self::EXPENSE_DAYS . ' days')->format('Y-m-d'), $day->modify('+' . self::EXPENSE_DAYS . ' days')->format('Y-m-d'));
		// Booked before they were paid: whenever the invoice came
		$unpaid = array_filter($this->expenses->withOpen($entry->getCompanyId(), $this->expenseMapper->findUnpaid($entry->getCompanyId())),
			static fn (Expense $e): bool => $e->open >= -$entry->getAmount() && (!self::isPartOf($entry, $e) || self::names($entry, $e)));
		usort($unpaid, static fn (Expense $a, Expense $b): int => $a->open <=> $b->open);
		$found = [...$unpaid, ...array_filter($found, static fn (Expense $e): bool => $e->getStatus() !== 'booked' || $e->getPaidOn() !== null)];
		$linked = array_flip($this->entries->linkedExpenseIds($entry->getCompanyId(), array_map(static fn (Expense $e): int => (int)$e->getId(), $found)));
		return array_values(array_filter($found, fn (Expense $e): bool => ($e->open !== null || !isset($linked[(int)$e->getId()])) && $e->getCurrency() === $entry->getCurrency()
			&& $this->expenseMapper->countReversals($entry->getCompanyId(), (int)$e->getId()) === 0));
	}

	/** Whether a debit is too low to have paid what is open less a cash discount. */
	private static function isPartOf(BankEntry $entry, Expense $expense): bool {
		return $expense->open > intdiv(-$entry->getAmount() * 100, 100 - self::DISCOUNT_PERCENT);
	}

	/** Whether a debit names the supplier or the invoice. */
	private static function names(BankEntry $entry, Expense $expense): bool {
		$payee = mb_strtolower(trim((string)$entry->getCounterpartyName()));
		$supplier = mb_strtolower(trim($expense->getSupplierName()));
		$receipt = mb_strtolower(trim((string)$expense->getReceiptNumber()));
		return ($payee !== '' && $supplier !== '' && (str_contains($payee, $supplier) || str_contains($supplier, $payee)))
			|| (mb_strlen($receipt) >= 3 && str_contains(mb_strtolower((string)$entry->getRemittance()), $receipt));
	}

	/**
	 * Assigns an open debit to an expense: to a recorded one, or to a new
	 * draft with what the bank and the last receipt of the supplier tell.
	 *
	 * @param ?int $expenseId one of expensesFor(); null = new draft
	 */
	public function assignExpense(string $userId, int $companyId, int $entryId, ?int $expenseId = null): BankEntry {
		$this->access->requireEditor($userId, $companyId);
		$this->expenses->preparePayment($companyId);
		return $this->atomic(function () use ($userId, $companyId, $entryId, $expenseId): BankEntry {
			$this->audit->lock($companyId);
			/** @var BankEntry $entry */
			$entry = $this->entries->findInCompany($companyId, $entryId);
			if ($entry->getStatus() !== BankEntry::STATUS_OPEN) {
				throw new FinalizationException('bank_entry_status', 'This transaction has already been booked or ignored.');
			}
			if ($entry->getAmount() >= 0) {
				throw new FinalizationException('no_debit', 'Only outgoing money can be an expense.');
			}
			$date = (string)self::day($entry->getBookingDate());
			if ($expenseId === null) {
				$expense = $this->expenses->createDraft($companyId, $userId, $this->expenseInput($entry, $date));
			} else {
				$expense = array_values(array_filter($this->unlinkedExpenses($entry), static fn (Expense $e): bool => (int)$e->getId() === $expenseId))[0]
					?? throw new ValidationException(['expenseId' => 'This expense does not fit the transaction']);
				if ($expense->getStatus() === 'draft') {
					$expense->setPaidOn($date);
					$expense->setPaymentMethod($expense->getPaymentMethod() ?? 'transfer');
					$expense->setUpdatedAt($this->time->getTime());
					$expense = $this->expenseMapper->update($expense);
				} elseif ($expense->getPaidOn() === null) {
					$expense = $this->expenses->recordPayment($userId, $companyId, $expenseId, $date, 'transfer', -$entry->getAmount(), !self::isPartOf($entry, $expense), $entryId);
				}
			}
			$entry->setExpenseId((int)$expense->getId());
			$entry->setStatus(BankEntry::STATUS_BOOKED);
			$entry->setResolvedBy($userId);
			$entry->setResolvedAt($this->time->getTime());
			$entry = $this->entries->update($entry);
			$this->audit->record($companyId, $userId, 'expense', (int)$expense->getId(), 'bank_link', ['bank_entry_id' => $entryId, 'paid_on' => $date]);
			return $entry;
		}, $this->db);
	}

	/** @return array<string, mixed> as for ExpenseService::createDraft() */
	private function expenseInput(BankEntry $entry, string $date): array {
		$company = $this->companies->find($entry->getCompanyId());
		if (($company->getCurrency() ?: 'EUR') !== $entry->getCurrency()) {
			throw new FinalizationException('currency', 'The transaction is in another currency. Please enter the expense by hand.');
		}
		$name = mb_substr(trim((string)$entry->getCounterpartyName()), 0, 255);
		$amount = Money::ofMinor(-$entry->getAmount(), $entry->getCurrency())->toDecimalString();
		// No VAT without a receipt that shows it: contributions, insurance and rent often have none.
		// Only the last checked receipt of the supplier says better.
		$input = ['supplierName' => $name, 'warnings' => ['guessed'], 'lines' => [['category' => 'other', 'amount' => $amount, 'vatRate' => '0']]];
		$checked = $name === '' ? null : $this->expenseMapper->findLatestChecked($entry->getCompanyId(), null, $name);
		if ($checked !== null) {
			$input = SupplierMemory::apply($input, $checked, $this->expenseLines->findByExpense($entry->getCompanyId(), (int)$checked->getId()));
		}
		unset($input['warnings']);
		if (($input['paymentMethod'] ?? 'cash') === 'cash') {
			$input['paymentMethod'] = 'transfer';
		}
		$note = trim((string)$entry->getRemittance());
		return $input + ['paidOn' => $date, 'note' => $note !== '' ? mb_substr($note, 0, 4000) : null, 'amountsAreGross' => true];
	}

	private static function day(?string $date): ?string {
		return $date === null ? null : substr($date, 0, 10);
	}

	/** Books an open entry as the return of the direct debit it names ("returnOf" in entries()). */
	public function bookReturnDebit(string $userId, int $companyId, int $entryId): BankEntry {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $entryId): BankEntry {
			$this->audit->lock($companyId);
			/** @var BankEntry $entry */
			$entry = $this->entries->findInCompany($companyId, $entryId);
			if ($entry->getStatus() !== BankEntry::STATUS_OPEN) {
				throw new FinalizationException('bank_entry_status', 'This transaction has already been booked or ignored.');
			}
			$items = $this->returnedItems($entry, $this->runItems->findCollectedByEndToEndId($companyId), 'manual');
			if ($items === null) {
				throw new FinalizationException('no_return', 'No collected direct debit fits this transaction.');
			}
			$this->bookReturn($entry, $items, $userId);
			return $entry;
		}, $this->db);
	}

	/**
	 * Puts an ignored or booked entry back to open. For a booked entry, the
	 * payments recorded from it are deleted (and audited) first.
	 */
	public function reopen(string $userId, int $companyId, int $entryId): BankEntry {
		$this->access->requireEditor($userId, $companyId);
		$this->expenses->preparePayment($companyId);
		return $this->atomic(function () use ($userId, $companyId, $entryId): BankEntry {
			$this->audit->lock($companyId);
			/** @var BankEntry $entry */
			$entry = $this->entries->findInCompany($companyId, $entryId);
			$payments = $this->payments->findByFingerprint($companyId, $entry->getFingerprint());
			foreach ($payments as $payment) {
				$this->paymentService->delete($userId, $companyId, (int)$payment->getId(), true);
			}
			if ($entry->getStatus() === BankEntry::STATUS_BOOKED && $entry->getAmount() < 0) {
				foreach ($this->bookedReturn($entry, $payments, $this->runItems->findCollectedByEndToEndId($companyId)) ?? [] as $item) {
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
				/** @var Expense $expense */
				$expense = $this->expenseMapper->findInCompany($companyId, $entry->getExpenseId());
				// Paid with this assignment, not by hand before it
				if ($this->expenses->unpayPartFromBank($userId, $companyId, (int)$expense->getId(), $entryId)) {
					// a part payment
				} elseif ($expense->isPaidLater() && $expense->getPaidOn() !== null && $expense->getPaidAt() >= $entry->getResolvedAt()
					&& $this->expenseMapper->countReversals($companyId, (int)$expense->getId()) === 0) {
					$this->expenses->unpay($userId, $companyId, (int)$expense->getId(), true);
				}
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
	 * CSV exports without it, by the EndToEndId (= invoice number) in the
	 * text. The amount must cover the collected amount (a return fee may be
	 * included). The text alone is weak, as refunds and suppliers name
	 * numbers too: the fee must be plausible, and to book without asking the
	 * text has to say that it is a return.
	 *
	 * @param array<string, list<SepaRunItem>> $collected by EndToEndId
	 * @param 'auto'|'manual'|'undo' $for book without asking, offer to the user, or items this entry already returned
	 * @return ?non-empty-list<SepaRunItem>
	 */
	private function returnedItems(BankEntry $entry, array $collected, string $for): ?array {
		if ($entry->getAmount() >= 0 || $entry->getCurrency() !== 'EUR' || $collected === []) {
			return null;
		}
		$candidates = [];
		$e2e = $entry->getEndToEndId();
		$maxFee = PHP_INT_MAX;
		if ($e2e !== null && isset($collected[$e2e])) {
			$candidates[] = $collected[$e2e];
		} else {
			$text = (string)$entry->getRemittance();
			if ($for === 'auto' && !self::saysReturn($text)) {
				return null;
			}
			if ($for !== 'undo') {
				$maxFee = self::MAX_RETURN_FEE;
			}
			foreach ($collected as $id => $items) {
				// "RE-1+2": first number of a combined collection
				$number = (string)preg_replace('/\+\d+$/', '', (string)$id);
				if ($text !== '' && preg_match('/(^|[^A-Za-z0-9])' . preg_quote($number, '/') . '($|[^A-Za-z0-9])/', $text) === 1) {
					$candidates[] = $items;
				}
			}
		}
		$date = substr($entry->getBookingDate(), 0, 10);
		foreach ($candidates as $items) {
			$items = array_values(array_filter($items, static fn (SepaRunItem $i) => $for === 'undo'
				? $i->getReturnedOn() !== null && substr($i->getReturnedOn(), 0, 10) === $date
				: $i->getReturnedOn() === null));
			$total = array_sum(array_map(static fn (SepaRunItem $i) => $i->getAmount(), $items));
			if ($items !== [] && abs($entry->getAmount()) >= $total && abs($entry->getAmount()) - $total <= $maxFee) {
				return $items;
			}
		}
		return null;
	}

	/** Highest fee in cents for a return that is recognised by its text only. */
	private const MAX_RETURN_FEE = 5000;

	/** Whether the text of an outgoing entry says that it is a return debit: by words or an ISO code like MD06. */
	private static function saysReturn(string $text): bool {
		if (preg_match('/R(Ü|UE|U)CK(LAST|GABEGRUND)|(LASTSCHRIFT|DEBIT).*(RETOURE|RETURN|R(Ü|UE|U)CKGABE)|(RETOURE|RETURN|R(Ü|UE|U)CKGABE).*(LASTSCHRIFT|DEBIT)/iu', $text) === 1) {
			return true;
		}
		// Not the codes that are words ("TECH", "DUPL")
		preg_match_all('/(?<![A-Z0-9])[A-Z]{2}\d{2}(?![A-Z0-9])/', strtoupper($text), $m);
		return array_intersect($m[0], self::RETURN_REASONS) !== [];
	}

	/**
	 * Items an entry booked as a return gave back; null for a fixed cost or
	 * a paid out credit note, whose text may name an invoice as well.
	 *
	 * @param list<Payment> $payments of the entry
	 * @param array<string, list<SepaRunItem>> $collected by EndToEndId
	 * @return ?non-empty-list<SepaRunItem>
	 */
	private function bookedReturn(BankEntry $entry, array $payments, array $collected): ?array {
		if ($entry->getExpenseId() !== null || array_filter($payments, static fn (Payment $p) => $p->getAmount() > 0) !== []) {
			return null;
		}
		return $this->returnedItems($entry, $collected, 'undo');
	}

	/**
	 * Day on or after $date on which a direct debit of one of the documents was returned.
	 *
	 * @param list<Allocation> $allocations
	 * @param array<string, list<SepaRunItem>> $collected by EndToEndId
	 */
	private function returnedAfter(array $allocations, array $collected, string $date): ?string {
		$ids = array_map(static fn (Allocation $a) => $a->item->documentId, $allocations);
		foreach ($collected as $items) {
			foreach ($items as $item) {
				$returnedOn = $item->getReturnedOn() !== null ? substr($item->getReturnedOn(), 0, 10) : '';
				if ($returnedOn >= $date && in_array($item->getDocumentId(), $ids, true)) {
					return $returnedOn;
				}
			}
		}
		return null;
	}

	/**
	 * @param non-empty-list<SepaRunItem> $items
	 * @return list<array{documentId: int, number: ?string}>
	 */
	private function returnDocuments(int $companyId, array $items): array {
		return array_map(fn (SepaRunItem $i) => ['documentId' => $i->getDocumentId(), 'number' => $this->documentNumber($companyId, $i->getDocumentId())], $items);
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
			$amount = min($item->getAmount(), max(0, $this->paymentService->received($document)));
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
			$refund = $allocation->item->type === OpenItem::TYPE_OVERPAID;
			$this->paymentService->record(
				(int)$entry->getCompanyId(), $allocation->item->documentId, ($refund ? -1 : 1) * $allocation->amount->getMinor(),
				$paidOn, $method, $reference, $entry->getFingerprint(), $userId, $entry->getBankAccountId(), discount: $allocation->discount?->getMinor() ?? 0, refund: $refund,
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
	 * @param array<int, OpenItem> $items
	 * @return array<int, OpenItem>
	 */
	private function reduce(array $items, Allocation $allocation): array {
		$item = $items[$allocation->item->documentId] ?? null;
		if ($item === null) {
			return $items;
		}
		$left = $item->openAmount->minus($allocation->amount);
		if ($allocation->discount !== null) {
			$left = $left->minus($allocation->discount);
		}
		if ($left->getMinor() <= 0) {
			unset($items[$item->documentId]);
			return $items;
		}
		$items[$item->documentId] = new OpenItem($item->documentId, $item->documentNumber, $left, $item->type, $item->customerNames, $item->customerIbans, $item->dueDate, $item->discount, $item->discountUntil);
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
				'discount' => $a->discount?->getMinor() ?? 0,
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
