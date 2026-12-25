<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\AssetMapper;
use OCA\Faktura\Db\BankEntry;
use OCA\Faktura\Db\BankEntryMapper;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\ExpensePart;
use OCA\Faktura\Db\ExpensePartMapper;
use OCA\Faktura\Db\Payment;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\ExpenseCalculator;
use OCA\Faktura\Expense\ExpenseCategories;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IDBConnection;

/**
 * Expense receipts: drafts are edited freely; booking assigns the receipt
 * number, archives the receipt file and freezes the content (hash + audit
 * entry). Booked expenses are corrected by a reversal, never changed.
 */
class ExpenseService {
	use TTransactional;

	public const MAX_LINES = 50;

	public function __construct(
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $lines,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private NumberRangeService $numbers,
		private DocumentExportService $export,
		private AuditLogService $audit,
		private IRootFolder $rootFolder,
		private ITimeFactory $time,
		private IDBConnection $db,
		private CountryRegistry $countries,
		private CashLedger $cash,
		private VehicleService $vehicles,
		private AssetMapper $assets,
		private AssetService $register,
		private BankEntryMapper $bankEntries,
		private TurnOfYearService $turnOfYear,
		private ExpensePartMapper $parts,
	) {
	}

	/** @return list<Expense> */
	public function search(string $userId, int $companyId, ?string $status = null, ?int $year = null): array {
		$this->access->requireMember($userId, $companyId);
		return $this->withOpen($companyId, $this->expenses->search($companyId, $status, $year));
	}

	/** @return array{expense: Expense, lines: list<ExpenseLine>, fileName: ?string, duplicate: bool, cashEntry: ?array{number: string, date: string, closed: bool}, reversedBy: ?array{id: int, number: ?string}, reversibleFrom: ?string, cashBookStart: ?string, turnOfYear: ?array<string, mixed>, discount: ?array{id: int, number: ?string, amount: int}, payable: bool, parts: list<ExpensePart>, open: int, unpayable: bool, revision: string} */
	public function get(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		/** @var Expense $expense */
		$expense = $this->expenses->findInCompany($companyId, $id);
		$fileName = null;
		if ($expense->getFileId() !== null) {
			try {
				$fileName = $this->receiptFile($userId, $companyId, $id)->getName();
			} catch (DoesNotExistException|EInvoiceException) {
				// Deleted, or its storage cannot be reached: the expense itself can still be read
				$fileName = null;
			}
		}
		$entry = $this->cash->entryOfExpense($companyId, $id);
		$original = $expense->getStatus() === 'booked' && $expense->getReversesId() === null;
		$reversal = $original ? $this->expenses->findReversalOf($companyId, $id) : null;
		$lines = $this->lines->findByExpense($companyId, $id);
		$discount = $original ? $this->expenses->findDiscountOf($companyId, $id) : null;
		$parts = $original ? $this->parts->findByExpense($companyId, $id) : [];
		return [
			'expense' => $expense, 'lines' => $lines, 'fileName' => $fileName,
			// Looked up each time: the other expense may have come or gone since the import
			'duplicate' => $expense->getStatus() === 'draft' && (string)$expense->getReceiptNumber() !== ''
				&& $this->expenses->existsReceipt($companyId, (string)$expense->getReceiptNumber(), $expense->getSupplierVatId(), $expense->getSupplierName(), $id),
			'cashEntry' => $entry === null ? null : [
				'number' => $entry->getNumber(), 'date' => $entry->getEntryDate(), 'closed' => $this->cash->isClosed($companyId, $entry->getEntryDate()),
			],
			'reversedBy' => $reversal === null ? null : ['id' => (int)$reversal->getId(), 'number' => $reversal->getNumber()],
			// First day a reversal may have, null if it cannot be reversed (any more)
			'reversibleFrom' => $original && $reversal === null && ($parts === [] || $expense->getPaidOn() !== null) ? self::reversibleFrom($expense, LocalDate::today($this->time)) : null,
			// Paid in cash before this day, the expense gets no entry in the cash book
			'cashBookStart' => $this->cash->startDate($companyId),
			// Years to choose from when it was paid around the turn of the year, null if there is no choice
			'turnOfYear' => $this->turnOfYear->ofExpense($expense, $lines),
			'discount' => $discount === null ? null : ['id' => (int)$discount->getId(), 'number' => $discount->getNumber(), 'amount' => -$discount->getGrossTotal()],
			// Booked, but not paid yet
			'payable' => $original && $expense->getPaidOn() === null,
			// Payments that left something open; the last one is that of the expense itself
			'parts' => $parts,
			// Still to pay if "payable", otherwise what the last payment was over
			'open' => $expense->getGrossTotal() - self::paidInParts($parts) - ($discount === null ? 0 : -$discount->getGrossTotal()),
			// The (last) payment was added later and can be taken back
			'unpayable' => $original && $reversal === null && $entry === null && $this->undoable($expense, $parts),
			// Sent back with a change, it prevents overwriting somebody else's
			'revision' => self::revision($expense, $lines),
		];
	}

	/** @param array<string, mixed> $input */
	public function create(string $userId, int $companyId, array $input): Expense {
		$this->access->requireEditor($userId, $companyId);
		return $this->insertDraft($companyId, $userId, $input);
	}

	/**
	 * Draft expense created by the app itself (e.g. a return debit fee from
	 * the bank import). No access check: the caller has checked the role.
	 *
	 * @param array<string, mixed> $input as for create(), without a file
	 */
	public function createDraft(int $companyId, ?string $userId, array $input): Expense {
		unset($input['filePath']);
		return $this->insertDraft($companyId, $userId, $input);
	}

	/** @param array<string, mixed> $input */
	private function insertDraft(int $companyId, ?string $userId, array $input): Expense {
		$company = $this->companies->find($companyId);
		$expense = new Expense();
		$expense->setCompanyId($companyId);
		$expense->setCurrency($company->getCurrency() ?: 'EUR');
		$expense->setCreatedBy($userId);
		$expense->setCreatedAt($this->time->getTime());
		$lines = $this->apply((string)$userId, $expense, $input, $company);
		return $this->atomic(function () use ($userId, $companyId, $expense, $lines): Expense {
			$expense->setUpdatedAt($this->time->getTime());
			$expense = $this->expenses->insert($expense);
			$this->storeLines($companyId, (int)$expense->getId(), $lines);
			$this->audit->record($companyId, $userId, 'expense', (int)$expense->getId(), 'create', ['gross' => $expense->getGrossTotal()]);
			return $expense;
		}, $this->db);
	}

	/**
	 * Deletes an expense created with createDraft() if it is still a draft.
	 *
	 * @return bool false when it was booked meanwhile (it stays)
	 */
	public function deleteDraftIfUnbooked(int $companyId, ?string $userId, int $id): bool {
		return $this->atomic(function () use ($userId, $companyId, $id): bool {
			$this->audit->lock($companyId);
			try {
				$expense = $this->draft($companyId, $id);
			} catch (DoesNotExistException) {
				return true;
			} catch (FinalizationException) {
				return false;
			}
			$this->remove($companyId, $userId, $expense);
			return true;
		}, $this->db);
	}

	/**
	 * @param array<string, mixed> $input as for create(); without "lines" the lines stay; with "revision", only if the draft is still in that state
	 * @throws FinalizationException reason "changed" for another revision
	 */
	public function update(string $userId, int $companyId, int $id, array $input): Expense {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $id, $input): Expense {
			// Nobody books the draft while it is changed
			$this->audit->lock($companyId);
			$expense = $this->draft($companyId, $id);
			$stored = $this->lines->findByExpense($companyId, $id);
			$current = self::revision($expense, $stored);
			$revision = (new Validator($input))->string('revision') ?? $current;
			// Filled in by the receipt recognition (ReceiptAiListener) while somebody typed: no person's input gets lost
			$untouched = $expense->getUpdatedAt() === $expense->getCreatedAt();
			if (!isset($input['lines'])) {
				// Splitting net + tax again gives the same cents, however the line was entered
				$input['amountsAreGross'] = true;
				$input['lines'] = array_map(static fn (ExpenseLine $l): array => [
					'category' => $l->getCategory(), 'description' => $l->getDescription(), 'vehicle' => $l->getVehicle(),
					'amount' => ScaledDecimal::toString(($l->getNet() + $l->getTax()) * 10000), 'vatRate' => ScaledDecimal::toString($l->getVatRateE6()),
					'deductible' => $l->getDeductible(), 'privatePercent' => ScaledDecimal::toString($l->getPrivatePercentE6()),
				], $stored);
			}
			$lines = $this->apply($userId, $expense, $input, $this->companies->find($companyId));
			// Nothing to overwrite when it is stored like this already: the answer to the first try was lost
			if ($revision !== $current && !$untouched && self::revision($expense, $lines) !== $current) {
				throw self::changed();
			}
			$expense->setUpdatedAt($this->time->getTime());
			$expense = $this->expenses->update($expense);
			$this->lines->deleteByExpense($companyId, $id);
			$this->storeLines($companyId, $id, $lines);
			$this->audit->record($companyId, $userId, 'expense', $id, 'update', ['gross' => $expense->getGrossTotal()]);
			return $expense;
		}, $this->db);
	}

	public function delete(string $userId, int $companyId, int $id, ?string $revision = null): void {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($userId, $companyId, $id, $revision): void {
			$this->audit->lock($companyId);
			$draft = $this->draft($companyId, $id);
			self::assertRevision($draft, $this->lines->findByExpense($companyId, $id), $revision);
			$this->remove($companyId, $userId, $draft);
		}, $this->db);
	}

	private function remove(int $companyId, ?string $userId, Expense $draft): void {
		$id = (int)$draft->getId();
		$this->lines->deleteByExpense($companyId, $id);
		$this->expenses->delete($draft);
		foreach ($this->bankEntries->findByExpense($companyId, $id) as $entry) {
			// The bank transaction it was for waits for an assignment again
			$entry->setExpenseId(null);
			$entry->setStatus(BankEntry::STATUS_OPEN);
			$entry->setResolvedBy(null);
			$entry->setResolvedAt(null);
			$this->bankEntries->update($entry);
		}
		$this->audit->record($companyId, $userId, 'expense', $id, 'delete', []);
	}

	/**
	 * A draft with everything booking needs.
	 *
	 * @return array{Expense, list<ExpenseLine>}
	 */
	private function bookable(int $companyId, int $id, ?string $revision, bool $unpaid): array {
		$expense = $this->draft($companyId, $id);
		$lines = $this->lines->findByExpense($companyId, $id);
		self::assertRevision($expense, $lines, $revision);
		$missing = [];
		if (trim($expense->getSupplierName()) === '') {
			$missing[] = 'supplierName';
		}
		if ($expense->getReceiptDate() === null) {
			$missing[] = 'receiptDate';
		}
		if ($expense->getPaidOn() === null && !$unpaid) {
			$missing[] = 'paidOn';
		}
		if ($lines === []) {
			$missing[] = 'lines';
		}
		if ($missing !== []) {
			throw new FinalizationException('missing_data', 'Missing data: ' . implode(', ', $missing), $missing);
		}
		return [$expense, $lines];
	}

	/**
	 * Books a draft: checks the data, assigns the receipt number, copies the
	 * receipt file into the archive and freezes the content.
	 *
	 * @param ?string $revision state the user has seen, see revision()
	 * @param bool $unpaid book it although it has no payment date: it is paid later, see pay()
	 */
	public function book(string $userId, int $companyId, int $id, ?string $requestId = null, ?string $revision = null, bool $unpaid = false): Expense {
		$this->access->requireEditor($userId, $companyId);
		[$expense, $lines] = $this->bookable($companyId, $id, $revision, $unpaid);
		$checked = self::bookedContent($expense, $lines);
		$today = new DateTimeImmutable(LocalDate::today($this->time));
		$this->numbers->prepare($companyId, 'expense', $today);

		if ($expense->getPaymentMethod() === 'cash' && $expense->getPaidOn() !== null) {
			$this->cash->prepare($companyId, substr((string)$expense->getPaidOn(), 0, 10), -$expense->getGrossTotal());
		}

		// The receipt file is copied before the transaction (file system is not transactional)
		$archived = $this->archiveReceipt($userId, $companyId, $expense, $today);

		return $this->atomic(function () use ($userId, $companyId, $id, $checked, $today, $archived, $requestId, $revision, $unpaid): Expense {
			// Read again: it may have been booked or changed since
			$this->audit->lock($companyId);
			[$expense, $lines] = $this->bookable($companyId, $id, $revision, $unpaid);
			if (self::bookedContent($expense, $lines) !== $checked) {
				throw self::changed();
			}
			$expense->setNumber($this->numbers->next($companyId, 'expense', $today));
			$expense->setStatus('booked');
			$expense->setBookedAt($this->time->getTime());
			$expense->setBookedBy($userId);
			$expense->setInputTaxRule(InputTax::RULE);
			if ($expense->getPaidOn() === null) {
				// Known when it is paid
				$expense->setPaymentMethod(null);
			}
			if ($archived !== null) {
				$expense->setFileId($archived->getId());
			}
			$expense->setContentHash(hash('sha256', CanonicalJson::encode(self::hashedContent($expense, $lines))));
			$expense = $this->expenses->update($expense);
			$this->audit->record($companyId, $userId, 'expense', $id, 'book', [
				'number' => $expense->getNumber(), 'gross' => $expense->getGrossTotal(), 'paid_on' => $expense->getPaidOn(),
				'content_hash' => $expense->getContentHash(), 'file_id' => $expense->getFileId(),
				'file_sha256' => $archived !== null ? hash('sha256', $archived->getContent()) : null,
			]);
			$this->cash->recordExpense($expense, $lines, $userId, requestId: $requestId);
			return $expense;
		}, $this->db);
	}

	/**
	 * Cancels a booked expense with a booked reversal (negative amounts),
	 * dated on the given day: not before the receipt or the payment and not
	 * in the future, see reversibleFrom(). Default: today,
	 * in the cash book the first possible day while its month is open. The
	 * reason is required when the expense is in the cash book.
	 */
	public function reverse(string $userId, int $companyId, int $id, ?string $date = null, ?string $reason = null): Expense {
		$this->access->requireEditor($userId, $companyId);
		$original = $this->reversible($companyId, $id);
		$cashEntry = $this->cash->entryOfExpense($companyId, $id);
		$today = LocalDate::today($this->time);
		if ($date !== null && !LocalDate::isDate($date)) {
			throw new ValidationException(['date' => 'Invalid date']);
		}
		$from = self::reversibleFrom($original, $today);
		if ($date !== null && $date < $from) {
			throw new ValidationException(['date' => 'A reversal cannot be dated before the receipt date or the payment of the expense.']);
		}
		if ($date !== null && $date > $today) {
			throw new ValidationException(['date' => 'Must not be in the future']);
		}
		// In the cash book the mistake is taken back on its own day, if that is still open
		$date ??= $cashEntry !== null && !$this->cash->isClosed($companyId, $from) ? $from : $today;
		$this->numbers->prepare($companyId, 'expense', new DateTimeImmutable($today));
		if ($cashEntry !== null) {
			$this->cash->prepareReversal($cashEntry, $date, $reason);
		}

		return $this->atomic(function () use ($userId, $companyId, $id, $date, $today, $reason): Expense {
			// Checked again: somebody else may have reversed it since
			$this->audit->lock($companyId);
			$original = $this->reversible($companyId, $id);
			if ($original->getPaidOn() === null) {
				// Nothing was paid: both count on the same day and no money moves
				$original->setPaidOn($date);
				$original->setPaidAt($this->time->getTime());
				$original->setPaymentMethod(Payment::OFFSET);
				$original->setUpdatedAt($this->time->getTime());
				$original = $this->expenses->update($original);
			}
			$discount = $this->expenses->findDiscountOf($companyId, $id);
			[$reversal, $lines] = $this->insertReversal($original, $userId, $date, $today, $reason);
			if ($discount !== null) {
				[$taken, $less] = $this->insertReversal($discount, $userId, $date, $today, $reason);
				// The cash book moved only what was really paid
				array_push($lines, ...$less);
				$taken->setDiscountOfId((int)$reversal->getId());
				$this->expenses->update($taken);
			}
			$this->audit->record($companyId, $userId, 'expense', (int)$reversal->getId(), 'reverse', [
				'reverses' => $id, 'number' => $reversal->getNumber(), 'gross' => $reversal->getGrossTotal(), 'paid_on' => $date,
			]);
			$this->cash->recordExpense($reversal, $lines, $userId, true, $reason);
			return $reversal;
		}, $this->db);
	}

	/** @return list<Expense> booked expenses that are not paid yet, the first due first */
	public function unpaid(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return $this->withOpen($companyId, $this->expenses->findUnpaid($companyId));
	}

	/**
	 * Notes what is still to pay on unpaid expenses.
	 *
	 * @param list<Expense> $expenses
	 * @return list<Expense>
	 */
	public function withOpen(int $companyId, array $expenses): array {
		$unpaid = array_filter($expenses, static fn (Expense $e): bool => $e->getStatus() === 'booked' && $e->getPaidOn() === null);
		$parts = $this->parts->findByExpenses($companyId, array_values(array_map(static fn (Expense $e): int => (int)$e->getId(), $unpaid)));
		foreach ($unpaid as $e) {
			$e->open = $e->getGrossTotal() - self::paidInParts($parts[(int)$e->getId()] ?? []);
		}
		return $expenses;
	}

	/** @param list<ExpensePart> $parts */
	private static function paidInParts(array $parts): int {
		return array_sum(array_map(static fn (ExpensePart $p): int => $p->getAmount(), $parts));
	}

	/**
	 * Adds the payment to an expense that was booked before it was paid.
	 *
	 * @param array<string, mixed> $input paidOn, paymentMethod, optional amount (default: all that is open; less is a part payment) and discount (true: the rest is a cash discount)
	 */
	public function pay(string $userId, int $companyId, int $id, array $input): Expense {
		$this->access->requireEditor($userId, $companyId);
		$v = new Validator($input);
		$paidOn = $v->date('paidOn');
		if ($paidOn === null && !isset($v->errors()['paidOn'])) {
			$v->addError('paidOn', 'Required');
		} elseif ($paidOn !== null && $paidOn > LocalDate::today($this->time)) {
			$v->addError('paidOn', 'Must not be in the future');
		}
		$method = $v->oneOf('paymentMethod', Payment::METHODS) ?? 'transfer';
		$amount = isset($input['amount']) && $input['amount'] !== '' ? $v->cents('amount', PHP_INT_MIN) : null;
		$discount = $v->bool('discount');
		$v->throwIfInvalid();
		$expense = $this->payable($companyId, $id);
		$this->preparePayment($companyId);
		if ($method === 'cash') {
			$this->cash->prepare($companyId, (string)$paidOn, -($discount ? $amount ?? $expense->getGrossTotal() : $expense->getGrossTotal()));
		}
		return $this->atomic(function () use ($userId, $companyId, $id, $paidOn, $method, $amount, $discount): Expense {
			$this->audit->lock($companyId);
			return $this->recordPayment($userId, $companyId, $id, (string)$paidOn, $method, $amount, $discount);
		}, $this->db);
	}

	/** Creates the number range of a cash discount; call before the transaction of recordPayment(). */
	public function preparePayment(int $companyId): void {
		$this->numbers->prepare($companyId, 'expense', new DateTimeImmutable(LocalDate::today($this->time)));
	}

	/**
	 * Adds a payment. Within a transaction, after locking and preparePayment();
	 * no access check: the caller has checked the role.
	 *
	 * @param ?int $amount cents, null: all that is open
	 * @param bool $discount whether the rest is a cash discount; otherwise it stays open
	 * @param ?int $bankEntryId bank transaction that paid it
	 */
	public function recordPayment(string $userId, int $companyId, int $id, string $paidOn, string $method, ?int $amount, bool $discount, ?int $bankEntryId = null): Expense {
		$expense = $this->payable($companyId, $id);
		$lines = $this->lines->findByExpense($companyId, $id);
		$gross = $expense->getGrossTotal();
		$parts = $this->parts->findByExpense($companyId, $id);
		$open = $gross - self::paidInParts($parts);
		$rest = $open - ($amount ?? $open);
		if ($method === 'cash' && ($parts !== [] || ($rest !== 0 && !$discount))) {
			throw new FinalizationException('expense_payment', 'An expense paid in parts cannot be paid in cash. Please choose another payment method.');
		}
		if ($parts !== [] && $paidOn < end($parts)->getPaidOn() && ($rest === 0 || $discount)) {
			throw new ValidationException(['paidOn' => 'The last payment cannot be before a part payment.']);
		}
		if ($rest !== 0) {
			if ($gross <= 0 || $rest < 0 || $rest >= $open) {
				throw new ValidationException(['amount' => 'Out of range']);
			}
			if (!$discount) {
				return $this->recordPart($userId, $expense, $paidOn, $method, $open - $rest, $bankEntryId);
			}
			$this->register->assertDiscount($expense, $lines, $paidOn);
		}
		$expense->setPaidOn($paidOn);
		$expense->setPaymentMethod($method);
		$expense->setPaidAt($this->time->getTime());
		$expense->setUpdatedAt($this->time->getTime());
		$expense->setContentHash(hash('sha256', CanonicalJson::encode(self::hashedContent($expense, $lines))));
		$expense = $this->expenses->update($expense);
		$taken = $rest !== 0 ? $this->insertDiscount($expense, $lines, $rest, $userId) : null;
		$less = $taken !== null ? $this->lines->findByExpense($companyId, (int)$taken->getId()) : [];
		if ($taken !== null) {
			$this->register->applyDiscount($userId, $expense, $lines, $less);
		}
		$this->audit->record($companyId, $userId, 'expense', $id, 'pay', [
			'number' => $expense->getNumber(), 'paid_on' => $paidOn, 'method' => $method, 'amount' => $open - $rest,
			'discount' => $taken?->getNumber(), 'content_hash' => $expense->getContentHash(),
		]);
		$this->cash->recordExpense($expense, [...$lines, ...$less], $userId);
		return $expense;
	}

	/** A payment that leaves something open. The booked expense itself does not change. */
	private function recordPart(string $userId, Expense $expense, string $paidOn, string $method, int $amount, ?int $bankEntryId): Expense {
		$part = new ExpensePart();
		$part->setCompanyId($expense->getCompanyId());
		$part->setExpenseId((int)$expense->getId());
		$part->setPaidOn($paidOn);
		$part->setMethod($method);
		$part->setAmount($amount);
		$part->setBankEntryId($bankEntryId);
		$part->setCreatedBy($userId);
		$part->setCreatedAt($this->time->getTime());
		$part = $this->parts->insert($part);
		$this->audit->record($expense->getCompanyId(), $userId, 'expense', (int)$expense->getId(), 'pay_part', [
			'part_id' => (int)$part->getId(), 'number' => $expense->getNumber(), 'paid_on' => $paidOn, 'method' => $method, 'amount' => $amount,
		]);
		return $expense;
	}

	/** Deletes a part payment; within a transaction, after locking. */
	private function deletePart(string $userId, Expense $expense, ExpensePart $part): void {
		$this->parts->delete($part);
		$this->audit->record($expense->getCompanyId(), $userId, 'expense', (int)$expense->getId(), 'unpay', [
			'part_id' => (int)$part->getId(), 'number' => $expense->getNumber(), 'paid_on' => $part->getPaidOn(), 'paid_at' => $part->getCreatedAt(),
			'method' => $part->getMethod(), 'amount' => $part->getAmount(),
		]);
	}

	/**
	 * Whether the last payment was added by hand after booking.
	 *
	 * @param list<ExpensePart> $parts
	 */
	private function undoable(Expense $expense, array $parts): bool {
		if ($expense->getPaidOn() === null) {
			return $parts !== [] && end($parts)->getBankEntryId() === null;
		}
		return $expense->getPaidAt() !== null && !$this->paidFromBank($expense, $parts);
	}

	/**
	 * Whether a bank transaction made the last payment, not only parts.
	 *
	 * @param list<ExpensePart> $parts
	 */
	private function paidFromBank(Expense $expense, array $parts): bool {
		$ofParts = array_map(static fn (ExpensePart $p): ?int => $p->getBankEntryId(), $parts);
		return array_filter($this->bankEntries->findByExpense($expense->getCompanyId(), (int)$expense->getId()),
			static fn (BankEntry $b): bool => !in_array((int)$b->getId(), $ofParts, true)) !== [];
	}

	/**
	 * Takes back the part payment a bank transaction made.
	 *
	 * @return bool false if it made none
	 */
	public function unpayPartFromBank(string $userId, int $companyId, int $id, int $bankEntryId): bool {
		$part = array_values(array_filter($this->parts->findByExpense($companyId, $id), static fn (ExpensePart $p): bool => $p->getBankEntryId() === $bankEntryId))[0] ?? null;
		if ($part === null) {
			return false;
		}
		/** @var Expense $expense */
		$expense = $this->expenses->findInCompany($companyId, $id);
		if ($expense->getPaidOn() !== null) {
			throw new FinalizationException('expense_payment', 'The expense was paid in full after this part payment. Take back the last payment first.');
		}
		$this->deletePart($userId, $expense, $part);
		return true;
	}

	/**
	 * Takes back the last payment if it was added by mistake. A cash discount is
	 * reversed on its own day.
	 *
	 * @param bool $fromBank the bank transaction that paid it is reopened
	 */
	public function unpay(string $userId, int $companyId, int $id, bool $fromBank = false): Expense {
		$this->access->requireEditor($userId, $companyId);
		$today = LocalDate::today($this->time);
		$this->preparePayment($companyId);
		return $this->atomic(function () use ($userId, $companyId, $id, $fromBank, $today): Expense {
			$this->audit->lock($companyId);
			/** @var Expense $expense */
			$expense = $this->expenses->findInCompany($companyId, $id);
			$parts = $this->parts->findByExpense($companyId, $id);
			if (!$fromBank && $expense->getPaidOn() === null && $parts !== []) {
				$last = end($parts);
				if ($last->getBankEntryId() !== null) {
					throw new FinalizationException('expense_payment', 'This payment comes from a bank transaction. Please reopen it in the bank view.');
				}
				$this->deletePart($userId, $expense, $last);
				return $expense;
			}
			if (!$expense->isPaidLater() || $expense->getPaidOn() === null || $expense->getReversesId() !== null || $expense->getDiscountOfId() !== null
				|| $this->expenses->countReversals($companyId, $id) > 0) {
				throw new FinalizationException('expense_payment', 'Only the payment of an expense that was booked unpaid can be taken back.');
			}
			if ($this->cash->entryOfExpense($companyId, $id) !== null) {
				throw new FinalizationException('expense_payment', 'This payment is in the cash book. Please reverse the expense instead.');
			}
			if (!$fromBank && $this->paidFromBank($expense, $parts)) {
				throw new FinalizationException('expense_payment', 'This payment comes from a bank transaction. Please reopen it in the bank view.');
			}
			$payload = ['number' => $expense->getNumber(), 'paid_on' => substr((string)$expense->getPaidOn(), 0, 10), 'paid_at' => $expense->getPaidAt(), 'method' => $expense->getPaymentMethod(), 'amount' => $expense->getGrossTotal() - self::paidInParts($parts)];
			$discount = $this->expenses->findDiscountOf($companyId, $id);
			if ($discount !== null) {
				$this->insertReversal($discount, $userId, substr((string)$discount->getPaidOn(), 0, 10), $today, null);
				$this->register->applyDiscount($userId, $expense, $this->lines->findByExpense($companyId, $id), $this->lines->findByExpense($companyId, (int)$discount->getId()), true);
				// The expense may get another one with its next payment
				$discount->setDiscountOfId(null);
				$discount->setUpdatedAt($this->time->getTime());
				$this->expenses->update($discount);
				$payload['amount'] += $discount->getGrossTotal();
			}
			$expense->setPaidOn(null);
			$expense->setPaidAt(null);
			$expense->setPaymentMethod(null);
			$expense->setCountYear(null);
			$expense->setUpdatedAt($this->time->getTime());
			$expense->setContentHash(hash('sha256', CanonicalJson::encode(self::hashedContent($expense, $this->lines->findByExpense($companyId, $id)))));
			$expense = $this->expenses->update($expense);
			$this->audit->record($companyId, $userId, 'expense', $id, 'unpay', $payload + ['content_hash' => $expense->getContentHash()]);
			return $expense;
		}, $this->db);
	}

	private function payable(int $companyId, int $id): Expense {
		/** @var Expense $expense */
		$expense = $this->expenses->findInCompany($companyId, $id);
		if ($expense->getStatus() !== 'booked') {
			throw new FinalizationException('expense_payment', 'This expense is still a draft. Enter the payment date there.');
		}
		if ($expense->getPaidOn() !== null) {
			throw new FinalizationException('expense_payment', 'This expense is already paid.');
		}
		return $expense;
	}

	/**
	 * The cash discount as an expense with negative amounts, split like the
	 * expense: it lowers cost and input tax on the day of the payment (AT
	 * § 16, DE § 17 UStG).
	 *
	 * @param list<ExpenseLine> $lines of the expense
	 * @param int $rest cents, above 0
	 */
	private function insertDiscount(Expense $expense, array $lines, int $rest, string $userId): Expense {
		$companyId = $expense->getCompanyId();
		$withoutInputTax = ExpenseCalculator::withoutInputTax($expense, $lines, (bool)$this->companies->find($companyId)->getSmallBusiness());
		$discount = new Expense();
		foreach (['supplierName', 'supplierVatId', 'supplierCountry', 'receiptNumber', 'currency', 'fileId', 'paidOn', 'paidAt', 'inputTaxRule'] as $field) {
			$discount->{'set' . ucfirst($field)}($expense->{'get' . ucfirst($field)}());
		}
		$copies = [];
		$net = $tax = $deductible = $covered = $given = 0;
		foreach ($lines as $line) {
			// Rounded so that the parts add up to the discount
			$covered += $line->getNet() + $line->getTax();
			$part = (int)round($rest * $covered / $expense->getGrossTotal()) - $given;
			$given += $part;
			$split = ExpenseCalculator::split(-$part, $line->getVatRateE6(), true);
			$copy = new ExpenseLine();
			$copy->setCategory($line->getCategory());
			$copy->setDescription($line->getDescription());
			$copy->setNet($split['net']);
			$copy->setVatRateE6($line->getVatRateE6());
			$copy->setTax($split['tax']);
			$copy->setDeductible($line->getDeductible());
			$copy->setPrivatePercentE6($line->getPrivatePercentE6());
			$copy->setVehicle($line->getVehicle());
			$copies[] = $copy;
			$net += $split['net'];
			$tax += $split['tax'];
			$deductible += ExpenseCalculator::deductibleTax($split['tax'], (bool)$line->getDeductible(), $line->getPrivatePercentE6(), $withoutInputTax);
		}
		$discount->setCompanyId($companyId);
		$discount->setReceiptDate($expense->getPaidOn());
		$discount->setPaymentMethod(Payment::DISCOUNT);
		$discount->setDiscountOfId((int)$expense->getId());
		$discount->setNetTotal($net);
		$discount->setTaxTotal($tax);
		$discount->setGrossTotal($net + $tax);
		$discount->setDeductibleTax($deductible);
		$discount->setNote('Skonto ' . $expense->getNumber());
		$discount->setNumber($this->numbers->next($companyId, 'expense', new DateTimeImmutable(LocalDate::today($this->time))));
		$discount->setStatus('booked');
		$discount->setBookedAt($this->time->getTime());
		$discount->setBookedBy($userId);
		$discount->setCreatedBy($userId);
		$discount->setCreatedAt($this->time->getTime());
		$discount->setUpdatedAt($this->time->getTime());
		$discount = $this->expenses->insert($discount);
		$this->storeLines($companyId, (int)$discount->getId(), $copies);
		$discount->setContentHash(hash('sha256', CanonicalJson::encode(self::hashedContent($discount, $this->lines->findByExpense($companyId, (int)$discount->getId())))));
		$discount = $this->expenses->update($discount);
		$this->audit->record($companyId, $userId, 'expense', (int)$discount->getId(), 'discount', [
			'of' => (int)$expense->getId(), 'number' => $discount->getNumber(), 'gross' => $discount->getGrossTotal(), 'content_hash' => $discount->getContentHash(),
		]);
		return $discount;
	}

	/**
	 * Books the counter-entry of an expense. Within the transaction.
	 *
	 * @return array{Expense, list<ExpenseLine>}
	 */
	private function insertReversal(Expense $original, ?string $userId, string $date, string $today, ?string $reason): array {
		$companyId = $original->getCompanyId();
		$id = (int)$original->getId();
		$reversal = new Expense();
		foreach (['supplierName', 'supplierVatId', 'supplierCountry', 'receiptNumber', 'receiptDate', 'paymentMethod', 'currency', 'fileId', 'inputTaxRule'] as $field) {
			$reversal->{'set' . ucfirst($field)}($original->{'get' . ucfirst($field)}());
		}
		$reversal->setCompanyId($companyId);
		$reversal->setPaidOn($date);
		$reversal->setPaidAt($original->getPaidAt() !== null ? $this->time->getTime() : null);
		if ($original->getCountYear() !== null && substr($date, 0, 4) === substr((string)$original->getPaidOn(), 0, 4)) {
			// Taken back in the year it was paid: both have to count in the same year
			$reversal->setCountYear($original->getCountYear());
		}
		$reversal->setNetTotal(-$original->getNetTotal());
		$reversal->setTaxTotal(-$original->getTaxTotal());
		$reversal->setGrossTotal(-$original->getGrossTotal());
		$reversal->setDeductibleTax(-$original->getDeductibleTax());
		$reversal->setReversesId($id);
		$reversal->setNote('Storno ' . $original->getNumber() . ($reason !== null ? ': ' . $reason : ''));
		$reversal->setNumber($this->numbers->next($companyId, 'expense', new DateTimeImmutable($today)));
		$reversal->setStatus('booked');
		$reversal->setBookedAt($this->time->getTime());
		$reversal->setBookedBy($userId);
		$reversal->setCreatedBy($userId);
		$reversal->setCreatedAt($this->time->getTime());
		$reversal->setUpdatedAt($this->time->getTime());
		$reversal = $this->expenses->insert($reversal);
		$lines = [];
		foreach ($this->lines->findByExpense($companyId, $id) as $line) {
			$copy = new ExpenseLine();
			$copy->setCategory($line->getCategory());
			$copy->setDescription($line->getDescription());
			$copy->setNet(-$line->getNet());
			$copy->setVatRateE6($line->getVatRateE6());
			$copy->setTax(-$line->getTax());
			$copy->setDeductible($line->getDeductible());
			$copy->setPrivatePercentE6($line->getPrivatePercentE6());
			$copy->setVehicle($line->getVehicle());
			$lines[] = $copy;
		}
		$this->storeLines($companyId, (int)$reversal->getId(), $lines);
		$reversal->setContentHash(hash('sha256', CanonicalJson::encode(self::hashedContent($reversal, $this->lines->findByExpense($companyId, (int)$reversal->getId())))));
		$reversal = $this->expenses->update($reversal);
		return [$reversal, $lines];
	}

	/**
	 * First day a reversal may have: the later one of receipt date and
	 * payment. A day in the future is no limit: a mistyped date has to be
	 * reversed today as well, see Expense::taxDate().
	 */
	public static function reversibleFrom(Expense $original, string $today): string {
		$days = array_filter([substr((string)$original->getReceiptDate(), 0, 10), substr((string)$original->getPaidOn(), 0, 10)],
			static fn (string $day): bool => $day !== '' && $day <= $today);
		return $days === [] ? $today : max($days);
	}

	private function reversible(int $companyId, int $id): Expense {
		/** @var Expense $original */
		$original = $this->expenses->findInCompany($companyId, $id);
		if ($original->getStatus() !== 'booked' || $original->getReversesId() !== null) {
			throw new FinalizationException('expense', 'Only booked expenses can be reversed.');
		}
		if ($this->expenses->countReversals($companyId, $id) > 0) {
			throw new FinalizationException('expense', 'This expense has already been reversed.');
		}
		if ($original->getPaidOn() === null && $this->parts->findByExpense($companyId, $id) !== []) {
			throw new FinalizationException('expense_parts', 'Part of this expense is paid. Take back the part payments first, then reverse the expense.');
		}
		if ($original->getDiscountOfId() !== null) {
			throw new FinalizationException('expense_discount', 'This is the cash discount of another expense. Take back the payment of that expense, or reverse it.');
		}
		$lineIds = array_map(static fn (ExpenseLine $l): int => (int)$l->getId(), $this->lines->findByExpense($companyId, $id));
		if (array_intersect($this->assets->linkedLineIds($companyId), $lineIds) !== []) {
			// Its depreciation would stay, and the purchase would be taken back on top
			throw new FinalizationException('expense_asset', 'This expense belongs to a fixed asset. Delete the asset in the register first, then reverse the expense.');
		}
		return $original;
	}

	/** The receipt file: archived copy once booked, the user's file while a draft. */
	public function receiptFile(string $userId, int $companyId, int $id): File {
		$this->access->requireMember($userId, $companyId);
		/** @var Expense $expense */
		$expense = $this->expenses->findInCompany($companyId, $id);
		$file = $expense->getFileId() === null ? null : (
			$this->export->archivedFile($companyId, $expense->getFileId())
			?? $this->rootFolder->getUserFolder($userId)->getFirstNodeById($expense->getFileId())
		);
		if (!$file instanceof File) {
			throw new DoesNotExistException('No receipt file');
		}
		return $file;
	}

	/**
	 * Categories with the tax form field of the company's country.
	 *
	 * @return list<array{key: string, label: string, formField: string, deductiblePercent: ?int, law: ?string, noInputTaxLaw: ?string}>
	 */
	public function categories(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$country = $this->countries->get($this->companies->find($companyId)->getCountryCode());
		$fields = $country->getExpenseFormFields();
		$limited = $country->getLimitedExpenseShares();
		$noInputTax = $country->getNoInputTaxCategories();
		$out = [];
		foreach (ExpenseCategories::LABELS as $key => $label) {
			$out[] = [
				'key' => $key, 'label' => ExpenseCategories::label($key), 'formField' => $fields[$key] ?? '',
				// Share deductible for income tax when only part counts (entertainment)
				'deductiblePercent' => $limited[$key]['percent'] ?? null, 'law' => $limited[$key]['law'] ?? null,
				// Input tax usually not deductible: preselect that, and say why
				'noInputTaxLaw' => $noInputTax[$key] ?? null,
			];
		}
		return $out;
	}

	/**
	 * Mileage and per diem for a business trip, as expense lines (category
	 * travel, no VAT) the editor adds to a draft.
	 *
	 * @return array{lines: list<array{category: string, description: string, amount: string, vatRate: string, deductible: bool}>, note: string}
	 */
	public function travelAllowance(string $userId, int $companyId, string $start, string $end, int $km, string $route, string $purpose): array {
		$this->access->requireMember($userId, $companyId);
		$v = new Validator(['start' => $start, 'end' => $end]);
		$from = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $start) ?: null;
		$to = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $end) ?: null;
		if ($from === null || !LocalDate::isPossibleYear($start)) {
			$v->addError('start', 'Invalid date');
		}
		if ($to === null || !LocalDate::isPossibleYear($end) || ($from !== null && $to < $from)) {
			$v->addError('end', 'Invalid date');
		}
		if ($km < 0 || $km > 100000) {
			$v->addError('km', 'Out of range');
		}
		$v->throwIfInvalid();
		/** @var DateTimeImmutable $from */
		/** @var DateTimeImmutable $to */
		$rules = $this->countries->get($this->companies->find($companyId)->getCountryCode())->getTravelAllowance($from, $to);
		$label = trim(implode(', ', array_filter([$route, $purpose])));
		$period = $from->format('d.m.Y H:i') . ' – ' . $to->format($from->format('Y-m-d') === $to->format('Y-m-d') ? 'H:i' : 'd.m.Y H:i');
		$lines = [];
		if ($km > 0) {
			$lines[] = ['category' => 'travel', 'description' => mb_substr(sprintf('%s: %d km × %s', $label !== '' ? $label : 'Fahrt', $km, self::cents($rules['kmRateCents'])), 0, 255),
				'amount' => self::decimal($km * $rules['kmRateCents']), 'vatRate' => '0', 'deductible' => false];
		}
		if ($rules['perDiemCents'] > 0) {
			$lines[] = ['category' => 'travel', 'description' => mb_substr('Tagesgeld/Verpflegung ' . $period . ($label !== '' ? ' (' . $label . ')' : ''), 0, 255),
				'amount' => self::decimal($rules['perDiemCents']), 'vatRate' => '0', 'deductible' => false];
		}
		return ['lines' => $lines, 'note' => $rules['note']];
	}

	private static function decimal(int $cents): string {
		return intdiv($cents, 100) . '.' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
	}

	private static function cents(int $cents): string {
		return str_replace('.', ',', self::decimal($cents));
	}

	/**
	 * Short hash of the stored state of an expense, see
	 * DocumentFinalizer::revision(). Without what the app notes about a fixed
	 * cost by itself: that changes nothing the user has entered.
	 *
	 * @param list<ExpenseLine> $lines
	 */
	public static function revision(Expense $expense, array $lines): string {
		$header = $expense->jsonSerialize();
		unset($header['updatedAt'], $header['fixedCostState']);
		$rows = array_map(static fn (ExpenseLine $l): array => array_diff_key($l->jsonSerialize(), ['id' => 0, 'companyId' => 0, 'expenseId' => 0]), $lines);
		return substr(CanonicalJson::hash(['expense' => $header, 'lines' => $rows]), 0, 16);
	}

	/**
	 * Call after locking.
	 *
	 * @param list<ExpenseLine> $lines
	 * @throws FinalizationException reason "changed"
	 */
	private static function assertRevision(Expense $expense, array $lines, ?string $revision): void {
		if ($revision !== null && $revision !== '' && !hash_equals(self::revision($expense, $lines), $revision)) {
			throw self::changed();
		}
	}

	private static function changed(): FinalizationException {
		return new FinalizationException('changed', 'This expense was changed in the meantime. Please reload and check it.');
	}

	private function draft(int $companyId, int $id): Expense {
		/** @var Expense $expense */
		$expense = $this->expenses->findInCompany($companyId, $id);
		if ($expense->getStatus() !== 'draft') {
			throw new FinalizationException('booked', 'Booked expenses cannot be changed. Reverse it instead.');
		}
		return $expense;
	}

	/**
	 * Full replacement of the draft's fields from the input.
	 *
	 * @param array<string, mixed> $input
	 * @return list<ExpenseLine>
	 */
	private function apply(string $userId, Expense $e, array $input, Company $company): array {
		$v = new Validator($input);
		$e->setSupplierName((string)($v->string('supplierName', false, 255) ?? ''));
		$e->setSupplierVatId($v->string('supplierVatId', false, 32));
		$country = $v->string('supplierCountry', false, 2);
		$e->setSupplierCountry($country !== null ? strtoupper($country) : null);
		$e->setReceiptNumber($v->string('receiptNumber', false, 64));
		foreach (['receiptDate', 'paidOn', 'dueOn'] as $field) {
			$e->{'set' . ucfirst($field)}($v->date($field));
		}
		$e->setPaymentMethod($v->oneOf('paymentMethod', Payment::METHODS));
		$e->setNote($v->string('note', false, 4000));
		$gross = $v->bool('amountsAreGross', true);

		$path = $v->string('filePath', false, 4096);
		if ($path !== null) {
			try {
				$node = $this->rootFolder->getUserFolder($userId)->get($path);
				if ($node instanceof File) {
					$e->setFileId($node->getId());
					$e->setSourceFileId($node->getId());
				} else {
					$v->addError('filePath', 'Not a file');
				}
			} catch (NotFoundException|NotPermittedException) {
				$v->addError('filePath', 'File not found');
			}
		} elseif (array_key_exists('fileId', $input) && $input['fileId'] === null) {
			$e->setFileId(null);
		}

		$raw = $input['lines'] ?? [];
		if (!is_array($raw) || count($raw) > self::MAX_LINES) {
			$v->addError('lines', 'Invalid value');
			$raw = [];
		}
		$lines = [];
		$net = $tax = $total = $deductible = 0;
		$noInputTax = $this->countries->get($company->getCountryCode())->getNoInputTaxCategories();
		// Bought while no VAT was charged: no input tax, also when it is entered later
		$smallBusiness = $e->getReceiptDate() === null ? (bool)$company->getSmallBusiness() : TaxHistory::smallBusinessOn($company, substr($e->getReceiptDate(), 0, 10));
		foreach (array_values($raw) as $i => $rawLine) {
			$lv = new Validator(is_array($rawLine) ? $rawLine : []);
			$category = (string)$lv->string('category', true, 32);
			if ($category !== '' && !ExpenseCategories::has($category)) {
				$lv->addError('category', 'Invalid value');
			}
			$amount = $lv->cents('amount', PHP_INT_MIN);
			$rate = $lv->decimalE6('vatRate') ?? 0;
			if ($rate < 0 || $rate > 100_000_000) {
				$lv->addError('vatRate', 'Out of range');
			}
			$private = $lv->decimalE6('privatePercent') ?? 0;
			if ($private < 0 || $private > 100_000_000) {
				$lv->addError('privatePercent', 'Out of range');
			}
			$vehicle = $lv->string('vehicle', false, VehicleService::MAX_PLATE);
			if ($vehicle !== null && ($vehicle = $this->vehicles->plate($e->getCompanyId(), $vehicle)) === null) {
				$lv->addError('vehicle', 'This vehicle is not in the list. Please add it first.');
			}
			$line = new ExpenseLine();
			$line->setPosition($i + 1);
			$line->setCategory($category);
			$line->setDescription($lv->string('description', false, 255));
			$line->setDeductible($lv->bool('deductible', !isset($noInputTax[$category])));
			$line->setPrivatePercentE6($private);
			$line->setVatRateE6($rate);
			$line->setVehicle($vehicle);
			foreach ($lv->errors() as $field => $message) {
				$v->addError('lines.' . $i . '.' . $field, $message);
			}
			if ($lv->errors() !== []) {
				continue;
			}
			$split = ExpenseCalculator::split($amount, $rate, $gross);
			$line->setNet($split['net']);
			$line->setTax($split['tax']);
			$net += $split['net'];
			$tax += $split['tax'];
			$total += $split['gross'];
			$deductible += ExpenseCalculator::deductibleTax($split['tax'], (bool)$line->getDeductible(), $private, $smallBusiness);
			$lines[] = $line;
		}
		$v->throwIfInvalid();
		$e->setNetTotal($net);
		$e->setTaxTotal($tax);
		$e->setGrossTotal($total);
		$e->setDeductibleTax($deductible);
		return $lines;
	}

	/** @param list<ExpenseLine> $lines */
	private function storeLines(int $companyId, int $expenseId, array $lines): void {
		foreach ($lines as $i => $line) {
			$line->setCompanyId($companyId);
			$line->setExpenseId($expenseId);
			$line->setPosition($i + 1);
			$this->lines->insert($line);
		}
	}

	/** Copies the receipt into <archive>/Belege/<year>/ named after the booking. */
	private function archiveReceipt(string $userId, int $companyId, Expense $expense, DateTimeImmutable $today): ?File {
		if ($expense->getFileId() === null) {
			return null;
		}
		$source = $this->rootFolder->getUserFolder($userId)->getFirstNodeById($expense->getFileId())
			?? $this->export->archivedFile($companyId, $expense->getFileId());
		if (!$source instanceof File) {
			throw new FinalizationException('file', 'The receipt file was not found.');
		}
		$extension = pathinfo($source->getName(), PATHINFO_EXTENSION);
		$name = sprintf('%s %s%s', substr((string)($expense->getPaidOn() ?? $expense->getReceiptDate()), 0, 10), DocumentExportService::fileBase($expense->getSupplierName()), $extension !== '' ? '.' . strtolower($extension) : '');
		return $this->export->storeNew($companyId, 'Belege', $today->format('Y'), $name, $source->getContent());
	}

	/**
	 * What the user books: must not change while the receipt is copied.
	 *
	 * @param list<ExpenseLine> $lines
	 * @return array<string, mixed>
	 */
	private static function bookedContent(Expense $e, array $lines): array {
		return self::hashedContent($e, $lines) + ['file_id' => $e->getFileId(), 'payment_method' => $e->getPaymentMethod()];
	}

	/**
	 * @param list<ExpenseLine> $lines
	 * @return array<string, mixed>
	 */
	private static function hashedContent(Expense $e, array $lines): array {
		return [
			'number' => $e->getNumber(), 'supplier_name' => $e->getSupplierName(), 'supplier_vat_id' => $e->getSupplierVatId(),
			'receipt_number' => $e->getReceiptNumber(), 'receipt_date' => $e->getReceiptDate(), 'paid_on' => $e->getPaidOn(),
			'currency' => $e->getCurrency(), 'net' => $e->getNetTotal(), 'tax' => $e->getTaxTotal(), 'gross' => $e->getGrossTotal(),
			'deductible_tax' => $e->getDeductibleTax(), 'reverses_id' => $e->getReversesId(),
			'lines' => array_map(static fn (ExpenseLine $l): array => [
				$l->getCategory(), $l->getDescription(), $l->getNet(), $l->getVatRateE6(), $l->getTax(), (bool)$l->getDeductible(), $l->getPrivatePercentE6(),
				// Only where there is one: hashes from before the vehicles stay valid
				...($l->getVehicle() !== null ? [$l->getVehicle()] : []),
			], $lines),
		];
	}
}
