<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\CashBook\CashTypes;
use OCA\Faktura\CashBook\VatSplit;
use OCA\Faktura\Db\CashBook;
use OCA\Faktura\Db\CashBookMapper;
use OCA\Faktura\Db\CashClosingMapper;
use OCA\Faktura\Db\CashEntry;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentTax;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\Payment;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * The entries of the cash book and the rules that hold for each of them:
 *
 * - entries are only added, never changed or deleted
 * - closed months take no more entries
 * - no entry is dated in the future or before the start of the book
 * - the balance is never negative, after no entry
 *
 * Payments and expenses use it to put their cash movements into the book
 * inside their own transaction, so neither exists without the other.
 * CashBookService holds everything a user does with the book.
 */
class CashLedger {
	public const NUMBER_RANGE = 'cash';

	public function __construct(
		private CashBookMapper $books,
		private CashEntryMapper $entries,
		private CashClosingMapper $closings,
		private DocumentTaxMapper $taxes,
		private NumberRangeService $numbers,
		private AuditLogService $audit,
		private ITimeFactory $time,
	) {
	}

	public function today(): string {
		return LocalDate::today($this->time);
	}

	/** First day of the cash book, null if none is kept. */
	public function startDate(int $companyId): ?string {
		$book = $this->books->findOfCompany($companyId);
		return $book === null ? null : substr($book->getStartDate(), 0, 10);
	}

	/** Whether cash movements of that day belong into the cash book. */
	public function covers(int $companyId, string $date): bool {
		$book = $this->books->findOfCompany($companyId);
		return $book !== null && $date >= $book->getStartDate();
	}

	/**
	 * Call before the transaction of a cash movement: checks what can be
	 * checked early (append() checks again) and creates the number range.
	 */
	public function prepare(int $companyId, string $date, int $amount): void {
		if (!$this->covers($companyId, $date)) {
			return;
		}
		$this->assertOpen($companyId, $date);
		$this->assertBalance($companyId, $date, $amount);
		$this->numbers->prepare($companyId, self::NUMBER_RANGE, new DateTimeImmutable($date));
	}

	/**
	 * Call before the transaction of a reversal of a payment or expense that
	 * is in the book. Checks here and not by the day: a day before the start
	 * of the book must not take the reversal past the book.
	 */
	public function prepareReversal(CashEntry $original, string $date, ?string $reason): void {
		$this->assertReversal($original, $date, $reason);
		$this->prepare($original->getCompanyId(), $date, -$original->getAmount());
	}

	private function assertReversal(CashEntry $original, string $date, ?string $reason): void {
		if (trim((string)$reason) === '') {
			throw new ValidationException(['reason' => 'Required']);
		}
		if ($date < $original->getEntryDate()) {
			throw new FinalizationException('cash_date', 'A reversal cannot be dated before the entry it reverses.');
		}
		if ($this->entries->findReversalOf($original->getCompanyId(), (int)$original->getId()) !== null) {
			throw new FinalizationException('cash_reversed', 'This entry has already been reversed.');
		}
	}

	/** Puts a cash payment into the book; other payments and earlier days are ignored. */
	public function recordPayment(Payment $payment, Document $document, ?string $userId, bool $checkBalance = true, ?string $reason = null): ?CashEntry {
		$companyId = $payment->getCompanyId();
		$date = substr($payment->getPaidOn(), 0, 10);
		if ($payment->getMethod() !== 'cash' || $payment->getAmount() === 0 || !$this->covers($companyId, $date)) {
			return null;
		}
		$amount = self::paymentAmount($payment, $document);
		$breakdown = array_map(static fn (DocumentTax $t): array => [
			'rate_e6' => $t->getVatRateE6(), 'net' => $t->getBaseAmount(), 'tax' => $t->getTaxAmount(),
		], $this->taxes->findByDocument($companyId, (int)$document->getId()));
		$customer = json_decode((string)$document->getCustomerSnapshot(), true);
		$reverses = $payment->getReversesId() !== null ? $this->entries->findByPayment($companyId, $payment->getReversesId()) : null;

		$entry = $this->entry($companyId, $date, CashTypes::PAYMENT, $amount,
			($reverses !== null ? 'Storno ' . $reverses->getNumber() . ' ' : '') . ($document->getType() === 'credit_note' ? 'Gutschrift ' : ($amount < 0 && $reverses === null ? 'Rückzahlung Rechnung ' : 'Rechnung '))
			. $document->getNumber() . ' ' . (is_array($customer) ? (string)($customer['name'] ?? '') : ''));
		$entry->setReceiptNumber($document->getNumber());
		$entry->setTaxes(self::encodeTaxes(VatSplit::byRate(VatSplit::ofPayment($breakdown, $amount))));
		$entry->setDocumentId((int)$document->getId());
		$entry->setPaymentId((int)$payment->getId());
		$entry->setReason($reason);
		$entry->setReversesId($reverses?->getId());
		return $this->append($entry, $userId, $checkBalance);
	}

	/**
	 * Puts a booked expense paid in cash into the book. The reversal of one
	 * that is not in the book (paid before its start) moves no cash: the
	 * opening balance was counted, so it has the mistake corrected already.
	 *
	 * @param list<ExpenseLine> $lines with those of a cash discount, which lower the amount paid
	 * @param ?string $requestId see append()
	 */
	public function recordExpense(Expense $expense, array $lines, ?string $userId, bool $checkBalance = true, ?string $reason = null, ?string $requestId = null): ?CashEntry {
		$companyId = $expense->getCompanyId();
		$date = substr((string)$expense->getPaidOn(), 0, 10);
		if ($expense->getPaymentMethod() !== 'cash' || $expense->getGrossTotal() === 0 || !$this->covers($companyId, $date)) {
			return null;
		}
		$paid = array_sum(array_map(static fn (ExpenseLine $l): int => $l->getNet() + $l->getTax(), $lines));
		$rows = array_map(static fn (ExpenseLine $l): array => ['rate_e6' => $l->getVatRateE6(), 'net' => $l->getNet(), 'tax' => $l->getTax()], $lines);
		$reverses = $expense->getReversesId() !== null ? $this->entries->findByExpense($companyId, $expense->getReversesId()) : null;

		if ($expense->getReversesId() !== null && $reverses === null) {
			return null;
		}

		// What was bought, as far as it was entered: a cash book has to say what the money was for
		$bought = implode(', ', array_unique(array_filter(array_map(static fn (ExpenseLine $l): string => trim((string)$l->getDescription()), $lines))));
		// Before the goods, so that a long text never cuts it off
		$vehicles = implode(', ', array_unique(array_filter(array_map(static fn (ExpenseLine $l): string => (string)$l->getVehicle(), $lines))));
		$entry = $this->entry($companyId, $date, CashTypes::EXPENSE, -$paid,
			($reverses !== null ? 'Storno ' . $reverses->getNumber() . ' ' : ($expense->getGrossTotal() < 0 ? 'Erstattung ' : '')) . $expense->getSupplierName()
			. ((string)$expense->getReceiptNumber() !== '' ? ' ' . $expense->getReceiptNumber() : '') . ($vehicles !== '' ? ', ' . $vehicles : '') . ($bought !== '' ? ': ' . $bought : ''));
		$entry->setRequestKey($requestId);
		$entry->setReceiptNumber($expense->getNumber());
		$entry->setTaxes(self::encodeTaxes(VatSplit::negate(VatSplit::byRate($rows))));
		$entry->setExpenseId((int)$expense->getId());
		$entry->setReason($reason);
		$entry->setReversesId($reverses?->getId());
		return $this->append($entry, $userId, $checkBalance);
	}

	/** Entry of an expense, or null if it is not in the book. */
	public function entryOfExpense(int $companyId, int $expenseId): ?CashEntry {
		return $this->entries->findByExpense($companyId, $expenseId);
	}

	/** A new entry that is not in the book yet. */
	public function entry(int $companyId, string $date, string $type, int $amount, string $text): CashEntry {
		$entry = new CashEntry();
		$entry->setCompanyId($companyId);
		$entry->setEntryDate($date);
		$entry->setType($type);
		$entry->setAmount($amount);
		$entry->setText(mb_substr(trim($text), 0, 255));
		return $entry;
	}

	/**
	 * Adds an entry. Must run inside the transaction of the change it belongs
	 * to, after prepare() for the same day. An entry with a request id that
	 * is in the book already is refused: the request was sent twice.
	 */
	public function append(CashEntry $entry, ?string $userId, bool $checkBalance = true): CashEntry {
		$companyId = $entry->getCompanyId();
		$date = $entry->getEntryDate();
		// From here on no other request can close a month or spend the same cash
		$this->audit->lock($companyId);
		if ($entry->getRequestKey() !== null && $this->entries->findByRequest($companyId, $entry->getRequestKey()) !== null) {
			throw new FinalizationException('cash_duplicate', 'This entry has already been recorded.');
		}
		$this->assertOpen($companyId, $date);
		if ($entry->getReversesId() !== null) {
			/** @var CashEntry $original */
			$original = $this->entries->findInCompany($companyId, $entry->getReversesId());
			$this->assertReversal($original, $date, $entry->getReason());
		}
		if ($checkBalance) {
			$this->assertBalance($companyId, $date, $entry->getAmount());
		}
		$entry->setNumber($this->numbers->next($companyId, self::NUMBER_RANGE, new DateTimeImmutable($date)));
		$entry->setCreatedBy($userId);
		$entry->setCreatedAt($this->time->getTime());
		$entry->setContentHash(self::contentHash($entry));
		/** @var CashEntry $entry */
		$entry = $this->entries->insert($entry);
		$this->audit->record($companyId, $userId, 'cash_entry', (int)$entry->getId(), $entry->getReversesId() !== null ? 'reverse' : 'create', [
			'number' => $entry->getNumber(), 'date' => $date, 'type' => $entry->getType(), 'amount' => $entry->getAmount(),
			'content_hash' => $entry->getContentHash(),
		] + ($entry->getFileSha256() !== null ? ['file_sha256' => $entry->getFileSha256()] : []));
		return $entry;
	}

	/** Balance at the end of the day, in cents. */
	public function balance(CashBook $book, string $date): int {
		return $book->getOpeningBalance() + $this->entries->sumBefore($book->getCompanyId(), LocalDate::dayAfter($date));
	}

	public function isClosed(int $companyId, string $date): bool {
		$last = $this->closings->findLast($companyId);
		return $last !== null && substr($date, 0, 7) <= $last->getMonth();
	}

	public function assertOpen(int $companyId, string $date): void {
		if ($date > $this->today()) {
			throw new FinalizationException('cash_date', 'The cash book takes no entries dated in the future.');
		}
		if ($this->isClosed($companyId, $date)) {
			throw new FinalizationException('cash_closed', 'This month of the cash book is closed. Use a date in an open month.');
		}
	}

	/** Checks that the balance stays at zero or above when the amount is added at the end of the day. */
	public function assertBalance(int $companyId, string $date, int $amount): void {
		$book = $this->books->findOfCompany($companyId);
		if ($book === null || $amount >= 0) {
			return;
		}
		$balance = $this->balance($book, $date) + $amount;
		$lowest = $balance;
		foreach ($this->entries->findBetween($companyId, LocalDate::dayAfter($date)) as $later) {
			$balance += $later->getAmount();
			$lowest = min($lowest, $balance);
		}
		if ($lowest < 0) {
			throw new FinalizationException('cash_negative', 'Not enough cash: the balance of the cash book would become negative. Record missing cash income or deposits first, or check date and amount.');
		}
	}

	/** Whether every number given out still has its entry: a gap means that rows were removed. */
	public function isComplete(int $companyId): bool {
		return $this->entries->countAll($companyId) === $this->numbers->assigned($companyId, self::NUMBER_RANGE);
	}

	/** Movement of a payment as seen from the cash box. */
	public static function paymentAmount(Payment $payment, Document $document): int {
		return $document->getType() === 'credit_note' ? -$payment->getAmount() : $payment->getAmount();
	}

	/** Hash of what the entry says; ids are left out, they change when a backup is restored. */
	public static function contentHash(CashEntry $entry): string {
		return CanonicalJson::hash([
			'number' => $entry->getNumber(), 'date' => $entry->getEntryDate(), 'type' => $entry->getType(), 'amount' => $entry->getAmount(),
			'text' => $entry->getText(), 'receipt_number' => $entry->getReceiptNumber(), 'taxes' => $entry->getTaxes(),
			'reversal' => $entry->getReversesId() !== null, 'reason' => $entry->getReason(), 'file_sha256' => $entry->getFileSha256(),
			'created_by' => $entry->getCreatedBy(), 'created_at' => $entry->getCreatedAt(),
		]);
	}

	/** @param list<array{rate_e6: int, net: int, tax: int, category?: string}> $rows */
	public static function encodeTaxes(array $rows): ?string {
		return $rows === [] ? null : CanonicalJson::encode($rows);
	}
}
