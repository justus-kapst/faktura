<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\BankEntryMapper;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\Payment;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Db\SepaRun;
use OCA\Faktura\Db\SepaRunItemMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Payment\CashDiscount;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Throwable;

/**
 * Payments received for invoices (or paid out for credit notes) and the
 * resulting payment status.
 *
 * The amount still open on an invoice is its total minus payments minus
 * finalized credit notes that correct it. Bank imports (Phase 3) record
 * payments through record() with a transaction fingerprint.
 */
class PaymentService {
	use TTransactional;

	public function __construct(
		private PaymentMapper $payments,
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private DocumentTaxMapper $taxes,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private BankAccountService $bankAccounts,
		private CashLedger $cash,
		private CashEntryMapper $cashEntries,
		private BankEntryMapper $bankEntries,
		private SepaRunItemMapper $runItems,
	) {
	}

	/** Money that goes back in the year it was received counts in the year chosen for it. */
	private function countYearOf(int $companyId, int $documentId, int $amount, string $paidOn): ?int {
		foreach ($this->payments->findByDocument($companyId, $documentId) as $p) {
			if ($p->getCountYear() !== null && $p->getAmount() === $amount && substr($p->getPaidOn(), 0, 4) === substr($paidOn, 0, 4)) {
				return $p->getCountYear();
			}
		}
		return null;
	}

	/** @return list<Payment> */
	public function list(string $userId, int $companyId, int $documentId): array {
		$this->access->requireMember($userId, $companyId);
		$this->documents->findInCompany($companyId, $documentId);
		return $this->payments->findByDocument($companyId, $documentId);
	}

	/**
	 * @param array<string, mixed> $input amount (decimal string), paidOn, method, reference, bankAccountId, withDiscount (the rest is the agreed cash discount),
	 *                                    refund (true: money paid back to the customer who paid too much on the invoice; amount stays positive),
	 *                                    requestId (optional, chosen by the client: sending the same request again returns the payment of the first time)
	 */
	public function add(string $userId, int $companyId, int $documentId, array $input): Payment {
		$this->access->requireEditor($userId, $companyId);
		$v = new Validator($input);
		$amount = $v->cents('amount', 1);
		$paidOn = $v->date('paidOn', true);
		$method = (string)$v->oneOf('method', Payment::METHODS, 'transfer');
		$reference = $v->string('reference');
		$bankAccountId = $v->int('bankAccountId', 1);
		if ($bankAccountId !== null && $method === 'cash') {
			$v->addError('bankAccountId', 'Cash payments have no bank account');
		}
		$requestId = $v->string('requestId', false, 64);
		$v->throwIfInvalid();
		$withDiscount = in_array($input['withDiscount'] ?? false, [true, 1, '1', 'true'], true);
		$refund = in_array($input['refund'] ?? false, [true, 1, '1', 'true'], true);
		if ($refund && $this->documents->findInCompany($companyId, $documentId)->getType() !== 'invoice') {
			// Everything recorded on a credit note is a refund
			$refund = false;
		}
		$amount = $refund ? -(int)$amount : (int)$amount;
		$repeated = fn (): ?Payment => $this->repeated($companyId, $documentId, $amount, (string)$paidOn, $method, $withDiscount, $requestId);
		$first = $repeated();
		if ($first !== null) {
			return $first;
		}
		if ($bankAccountId !== null) {
			$this->bankAccounts->activeAccount($companyId, $bankAccountId);
		}
		$discount = 0;
		if ($withDiscount && !$refund) {
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			$discount = self::discountFor($document, $amount);
		}
		try {
			return $this->record($companyId, $documentId, $amount, (string)$paidOn, $method, $reference, null, $userId, $bankAccountId, discount: $discount, requestId: $requestId, withDiscount: $withDiscount, refund: $refund);
		} catch (Throwable $e) {
			// Both arrived at the same time and the other one was faster
			return $repeated() ?? throw $e;
		}
	}

	/** The payment the same request has made before: when the answer got lost on the way, clients send it again. */
	private function repeated(int $companyId, int $documentId, int $amount, string $paidOn, string $method, bool $withDiscount, ?string $requestId): ?Payment {
		$first = $requestId !== null ? $this->payments->findByRequest($companyId, $requestId) : null;
		if ($first === null) {
			return null;
		}
		if ([$first->getDocumentId(), $first->getAmount(), substr($first->getPaidOn(), 0, 10), $first->getMethod(), (bool)$first->getWithDiscount()] !== [$documentId, $amount, $paidOn, $method, $withDiscount]) {
			// Returning the first one would silently lose this payment
			throw new ValidationException(['requestId' => 'Already used for another payment']);
		}
		return $first;
	}

	/**
	 * Records a payment and updates the document's payment status. A cash
	 * payment is entered in the cash book as well, if the company keeps one.
	 *
	 * @param int $amount cents; negative for return debits and reversals
	 * @param ?int $reversesId cash payment taken back by this one
	 * @param int $discount cash discount in cents granted with this payment
	 * @param bool $refund the negative amount is paid back to the customer, who had paid too much
	 */
	public function record(int $companyId, int $documentId, int $amount, string $paidOn, string $method, ?string $reference, ?string $fingerprint, ?string $userId, ?int $bankAccountId = null, ?int $reversesId = null, ?string $reason = null, int $discount = 0, ?string $requestId = null, bool $withDiscount = false, bool $refund = false): Payment {
		if ($method === 'cash') {
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			$this->cash->prepare($companyId, $paidOn, $document->getType() === 'credit_note' ? -$amount : $amount);
		}
		return $this->atomic(function () use ($companyId, $documentId, $amount, $paidOn, $method, $reference, $fingerprint, $userId, $bankAccountId, $reversesId, $reason, $discount, $requestId, $withDiscount, $refund): Payment {
			$this->audit->lock($companyId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			if ($document->getStatus() !== 'final' || !in_array($document->getType(), ['invoice', 'credit_note'], true)) {
				throw new FinalizationException('payment', 'Payments can only be recorded for issued invoices and credit notes.');
			}
			if ($refund && -$amount > ($left = $this->refundable($document))) {
				throw new ValidationException(['amount' => $left > 0 ? 'More than was paid too much' : 'Nothing was paid too much on this invoice']);
			}
			$open = self::openAmount($document);
			$payment = new Payment();
			$payment->setCompanyId($companyId);
			$payment->setDocumentId($documentId);
			$payment->setAmount($amount);
			$payment->setPaidOn($paidOn);
			$payment->setMethod($method);
			$payment->setReference($reference);
			$payment->setTransactionFingerprint($fingerprint);
			$payment->setBankAccountId($bankAccountId);
			$payment->setReversesId($reversesId);
			$payment->setCountYear($amount < 0 ? $this->countYearOf($companyId, $documentId, -$amount, $paidOn) : null);
			$payment->setRequestKey($requestId);
			$payment->setWithDiscount($requestId !== null ? $withDiscount : null);
			$payment->setCreatedBy($userId);
			$payment->setCreatedAt($this->time->getTime());
			$payment = $this->payments->insert($payment);
			$this->audit->record($companyId, $userId, 'document', $documentId, $reversesId !== null ? 'payment_reverse' : 'payment', [
				'payment_id' => $payment->getId(), 'amount' => $amount, 'paid_on' => $paidOn, 'method' => $method,
			] + ($reversesId !== null ? ['reverses' => $reversesId] : []));
			$this->cash->recordPayment($payment, $document, $userId, true, $reason);
			if ($amount < 0 && !$refund && $document->getType() === 'invoice') {
				// The money went back (returned debit, reversal): so does the discount it earned
				$discount = -$this->discounted($document);
			}
			if ($discount !== 0) {
				$this->recordDiscount($payment, $discount, $userId);
			}
			if (!$refund && $document->getType() === 'invoice') {
				$this->adjustWriteOff($payment, $document, $amount > 0 ? min($document->getWrittenOff(), max(0, $amount + $discount - $open)) : $amount, $userId);
			}
			$this->recalculate($companyId, $documentId);
			return $payment;
		}, $this->db);
	}

	/**
	 * Open invoices of the same customer that a surplus can be set off against, oldest first
	 *
	 * @return list<array{id: int, number: string, issueDate: ?string, openAmount: int}>
	 */
	public function offsetTargets(Document $document): array {
		if ($document->getOverpaid() <= 0 || $document->getCustomerId() === null) {
			return [];
		}
		$targets = array_filter($this->documents->findUnpaid($document->getCompanyId()), static fn (Document $d): bool => self::canOffset($document, $d));
		usort($targets, static fn (Document $a, Document $b): int => [$a->getIssueDate(), $a->getId()] <=> [$b->getIssueDate(), $b->getId()]);
		return array_map(static fn (Document $d): array => [
			'id' => (int)$d->getId(), 'number' => (string)$d->getNumber(), 'issueDate' => $d->getIssueDate() !== null ? substr($d->getIssueDate(), 0, 10) : null, 'openAmount' => self::openAmount($d),
		], $targets);
	}

	private static function canOffset(Document $from, Document $to): bool {
		return $to->getType() === 'invoice' && $to->getStatus() === 'final' && $to->getId() !== $from->getId() && self::openAmount($to) > 0
			&& $from->getCustomerId() !== null && $to->getCustomerId() === $from->getCustomerId() && $to->getCurrency() === $from->getCurrency();
	}

	/**
	 * Settles another invoice of the customer with what was paid too much on
	 * this one. For the VAT and the profit the money is paid back on the day of
	 * the set-off and paid again for the other invoice.
	 *
	 * @param array<string, mixed> $input targetId, paidOn, amount (decimal string; default: as much as possible)
	 */
	public function offset(string $userId, int $companyId, int $documentId, array $input): void {
		$this->access->requireEditor($userId, $companyId);
		$v = new Validator($input);
		$targetId = (int)$v->int('targetId', 1);
		if ($targetId === 0) {
			$v->addError('targetId', 'Required');
		}
		$paidOn = (string)$v->date('paidOn', true);
		$amount = ($input['amount'] ?? '') !== '' ? $v->cents('amount', 1) : null;
		$v->throwIfInvalid();
		$this->atomic(function () use ($userId, $companyId, $documentId, $targetId, $paidOn, $amount): void {
			$this->audit->lock($companyId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			/** @var Document $target */
			$target = $this->documents->findInCompany($companyId, $targetId);
			$surplus = $this->overpaid($document)['surplus'];
			if ($surplus <= 0) {
				throw new ValidationException(['amount' => 'Nothing was paid too much on this invoice']);
			}
			if (!self::canOffset($document, $target)) {
				throw new ValidationException(['targetId' => 'Only an open invoice of the same customer in the same currency']);
			}
			$amount ??= min($surplus, self::openAmount($target));
			if ($amount > $surplus) {
				throw new ValidationException(['amount' => 'More than was paid too much']);
			}
			if ($amount > self::openAmount($target)) {
				throw new ValidationException(['amount' => 'More than is open on the other invoice']);
			}
			$later = array_sum(array_map(
				static fn (Payment $p): int => substr($p->getPaidOn(), 0, 10) > $paidOn ? $p->getAmount() : 0,
				$this->payments->findByDocument($companyId, $documentId),
			));
			if ($amount > $surplus - max(0, $later)) {
				throw new ValidationException(['paidOn' => 'On this day it was not yet paid too much']);
			}
			$from = $this->record($companyId, $documentId, -$amount, $paidOn, Payment::OFFSET, $target->getNumber(), null, $userId, refund: true);
			$to = $this->record($companyId, $targetId, $amount, $paidOn, Payment::OFFSET, $document->getNumber(), null, $userId);
			$to->setOffsetOf((int)$from->getId());
			$this->payments->update($to);
		}, $this->db);
	}

	/**
	 * Writes an invoice off, or the part of it that is still open, because the
	 * customer will not pay it. Lowers turnover and VAT on that day where the VAT
	 * goes by the invoice (AT § 16 Abs. 3 Z 1, DE § 17 Abs. 2 Nr. 1 UStG).
	 *
	 * @param array<string, mixed> $input writtenOffOn, reason, amount (decimal string; default: all that is open)
	 */
	public function writeOff(string $userId, int $companyId, int $documentId, array $input): Payment {
		$this->access->requireEditor($userId, $companyId);
		$v = new Validator($input);
		$day = (string)$v->date('writtenOffOn', true);
		$reason = (string)$v->string('reason', true, 255);
		$amount = ($input['amount'] ?? '') !== '' ? $v->cents('amount', 1) : null;
		if ($day > LocalDate::today($this->time)) {
			$v->addError('writtenOffOn', 'Must not be in the future');
		}
		$v->throwIfInvalid();
		return $this->atomic(function () use ($userId, $companyId, $documentId, $day, $reason, $amount): Payment {
			$this->audit->lock($companyId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			$open = self::openAmount($document);
			if ($document->getType() !== 'invoice' || $document->getStatus() !== 'final' || $open <= 0) {
				throw new FinalizationException('write_off', 'Only issued invoices with an open amount can be written off.');
			}
			if ($document->getPrepayment()) {
				// Its VAT is only due when it is paid, and nothing was supplied for it yet
				throw new FinalizationException('write_off', 'A down payment invoice cannot be written off. Correct it with a credit note if it will not be paid.');
			}
			if (isset($this->runItems->findByDocumentInRunStatus($companyId, [SepaRun::STATUS_CREATED])[$documentId])) {
				throw new FinalizationException('write_off', 'This invoice is in a direct debit file that is not completed yet. Mark the file as collected or cancel it first.');
			}
			if ($day < substr((string)$document->getIssueDate(), 0, 10)) {
				throw new ValidationException(['writtenOffOn' => 'Must not be before the issue date']);
			}
			if ($amount !== null && $amount > $open) {
				throw new ValidationException(['amount' => 'More than is still open']);
			}
			$payment = $this->recordWithoutMoney($document, Payment::WRITE_OFF, $amount ?? $open, $day, null, $userId, $reason);
			$this->recalculate($companyId, $documentId);
			return $payment;
		}, $this->db);
	}

	/**
	 * The customer has paid what was written off: turnover and VAT come back on
	 * the day of the payment, and go again if the money is taken back.
	 *
	 * @param int $amount cents paid of what is written off, or (negative) the payment that went back
	 */
	private function adjustWriteOff(Payment $payment, Document $document, int $amount, ?string $userId): void {
		$entries = $amount === 0 ? [] : $this->writeOffs($document);
		if ($entries === []) {
			return;
		}
		if ($amount < 0) {
			// Only what earlier payments had brought back
			$back = -array_sum(array_map(static fn (Payment $p): int => $p->getDiscountOf() !== null ? $p->getAmount() : 0, $entries));
			$amount = -max(0, min(-$amount, $back));
		}
		if ($amount !== 0) {
			// A payment from before the write-off that was recorded late cannot bring back what was not written off yet
			$first = substr($entries[0]->getPaidOn(), 0, 10);
			$this->recordWithoutMoney($document, Payment::WRITE_OFF, -$amount, max($first, substr($payment->getPaidOn(), 0, 10)), (int)$payment->getId(), $userId);
		}
	}

	/** @return list<Payment> what was written off and paid after all, by day */
	private function writeOffs(Document $document): array {
		$entries = array_values(array_filter(
			$this->payments->findByDocument($document->getCompanyId(), (int)$document->getId()),
			static fn (Payment $p): bool => $p->getMethod() === Payment::WRITE_OFF,
		));
		usort($entries, static fn (Payment $a, Payment $b): int => [$a->getPaidOn(), $a->getId()] <=> [$b->getPaidOn(), $b->getId()]);
		return $entries;
	}

	private function recordDiscount(Payment $payment, int $amount, ?string $userId): void {
		/** @var Document $document */
		$document = $this->documents->findInCompany($payment->getCompanyId(), $payment->getDocumentId());
		$this->recordWithoutMoney($document, Payment::DISCOUNT, $amount, $payment->getPaidOn(), (int)$payment->getId(), $userId);
	}

	/** @param ?int $of payment it belongs to and is deleted with */
	private function recordWithoutMoney(Document $document, string $method, int $amount, string $day, ?int $of, ?string $userId, ?string $reason = null): Payment {
		$discount = new Payment();
		$discount->setCompanyId($document->getCompanyId());
		$discount->setDocumentId((int)$document->getId());
		$discount->setAmount($amount);
		$discount->setPaidOn($day);
		$discount->setMethod($method);
		$discount->setReference($reason);
		$discount->setDiscountOf($of);
		$discount->setCreatedBy($userId);
		$discount->setCreatedAt($this->time->getTime());
		$discount = $this->payments->insert($discount);
		$this->audit->record($document->getCompanyId(), $userId, 'document', (int)$document->getId(), 'payment', [
			'payment_id' => $discount->getId(), 'amount' => $amount, 'paid_on' => $day, 'method' => $method,
		] + ($reason !== null ? ['reason' => $reason] : []));
		return $discount;
	}

	/**
	 * Cash discounts granted on a document so far, in cents
	 *
	 * @param list<string> $methods with Payment::NO_MONEY also what was written off
	 */
	private function discounted(Document $document, array $methods = [Payment::DISCOUNT]): int {
		return array_sum(array_map(
			static fn (Payment $p): int => in_array($p->getMethod(), $methods, true) ? $p->getAmount() : 0,
			$this->payments->findByDocument($document->getCompanyId(), (int)$document->getId()),
		));
	}

	/**
	 * Discount that settles the rest of an invoice after a payment.
	 *
	 * @return int cents, 0 if nothing is left
	 * @throws ValidationException if more would be left than was agreed
	 */
	public static function discountFor(Document $document, int $amount, string $field = 'withDiscount'): int {
		$rest = self::openAmount($document) - $amount;
		if ($rest <= 0) {
			return 0;
		}
		if ($rest > CashDiscount::amount($document)) {
			throw new ValidationException([$field => 'The rest is more than the agreed cash discount']);
		}
		return $rest;
	}

	/**
	 * Takes back a cash payment that is in the cash book: both the payment and
	 * its reversal stay visible there and in the booking export.
	 *
	 * @param ?string $date default: the day of the payment, or today if its month is closed
	 * @param ?string $reason why; required, as for every reversal in the cash book
	 */
	public function reverse(string $userId, int $companyId, int $documentId, int $paymentId, ?string $date = null, ?string $reason = null): Payment {
		$this->access->requireEditor($userId, $companyId);
		/** @var Payment $payment */
		$payment = $this->payments->findInCompany($companyId, $paymentId);
		$entry = $this->cashEntries->findByPayment($companyId, $paymentId);
		if ($entry === null || $payment->getDocumentId() !== $documentId) {
			throw new FinalizationException('payment', 'Only payments in the cash book are reversed. Delete the payment instead.');
		}
		if ($payment->getReversesId() !== null) {
			throw new FinalizationException('payment', 'A reversal cannot be reversed. Record the payment again.');
		}
		if ($this->cashEntries->findReversalOf($companyId, (int)$entry->getId()) !== null) {
			throw new FinalizationException('payment', 'This payment has already been reversed.');
		}
		$paidOn = substr($payment->getPaidOn(), 0, 10);
		if ($date !== null && !LocalDate::isDate($date)) {
			throw new ValidationException(['date' => 'Invalid date']);
		}
		$date ??= $this->cash->isClosed($companyId, $paidOn) ? $this->cash->today() : $paidOn;
		$this->cash->prepareReversal($entry, $date, $reason);
		return $this->record($companyId, $documentId, -$payment->getAmount(), $date, 'cash', 'Storno', null, $userId, null, $paymentId, $reason);
	}

	/** @return list<int> payments of the document that are in the cash book (reversed instead of deleted) */
	public function cashBookIds(string $userId, int $companyId, int $documentId): array {
		$this->access->requireMember($userId, $companyId);
		return $this->cashEntries->paymentIdsOfDocument($companyId, $documentId);
	}

	/** First day of the cash book, null if none is kept: a cash payment before that gets no entry there */
	public function cashBookStart(string $userId, int $companyId): ?string {
		$this->access->requireMember($userId, $companyId);
		return $this->cash->startDate($companyId);
	}

	/**
	 * @param bool $undoBank called while the booking of the bank transaction is undone (BankImportService::reopen())
	 * @param ?int $documentId when given, the payment must belong to this document
	 */
	public function delete(string $userId, int $companyId, int $paymentId, bool $undoBank = false, ?int $documentId = null): void {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($userId, $companyId, $paymentId, $undoBank, $documentId): void {
			$this->audit->lock($companyId);
			/** @var Payment $payment */
			$payment = $this->payments->findInCompany($companyId, $paymentId);
			if ($documentId !== null && $payment->getDocumentId() !== $documentId) {
				throw new DoesNotExistException('No such payment of this document');
			}
			if ($this->cashEntries->findByPayment($companyId, $paymentId) !== null) {
				throw new FinalizationException('cash_book', 'This payment is in the cash book and cannot be deleted. Reverse it instead.');
			}
			if ($payment->getMethod() === Payment::DISCOUNT && $payment->getAmount() < 0) {
				throw new FinalizationException('payment', 'This entry belongs to a payment that was taken back.');
			}
			if ($payment->getMethod() === Payment::WRITE_OFF) {
				if ($payment->getDiscountOf() !== null) {
					throw new FinalizationException('payment', 'This entry belongs to a payment. Delete the payment instead.');
				}
				$this->releaseWriteOff($payment, $userId);
			}
			$fingerprint = $payment->getTransactionFingerprint();
			// The transaction goes back to "To assign", or the money would be nowhere.
			// Returns and transactions split over several documents are undone as a whole.
			if (!$undoBank && $fingerprint !== null && $this->bankEntries->isBooked($companyId, $fingerprint)) {
				if ($payment->getAmount() > 0 && count($this->payments->findByFingerprint($companyId, $fingerprint)) === 1) {
					$this->bankEntries->reopenBooked($companyId, $fingerprint);
				} else {
					throw new FinalizationException('bank_payment', 'This payment comes from a bank transaction. Undo it in the bank view: Booked, Undo booking.');
				}
			}
			foreach ($this->payments->findDiscountsOf($companyId, $paymentId) as $discount) {
				$this->deleteRow($discount, $userId);
			}
			// A set-off is undone on both invoices, or money would appear or vanish
			$partner = $payment->getMethod() === Payment::OFFSET ? $this->payments->findOffsetPartner($payment) : null;
			foreach (array_filter([$payment, $partner]) as $deleted) {
				$this->deleteRow($deleted, $userId);
				$this->recalculate($companyId, $deleted->getDocumentId());
			}
		}, $this->db);
	}

	private function deleteRow(Payment $payment, string $userId): void {
		$this->payments->delete($payment);
		$this->audit->record($payment->getCompanyId(), $userId, 'document', $payment->getDocumentId(), 'payment_delete', [
			'payment_id' => $payment->getId(), 'amount' => $payment->getAmount(), 'paid_on' => substr($payment->getPaidOn(), 0, 10),
			'method' => $payment->getMethod(), 'created_at' => $payment->getCreatedAt(),
		]);
	}

	/**
	 * Before a write-off is undone: payments that had brought it back are then
	 * ordinary ones, so their entries go as well, unless another write-off of
	 * the invoice still needs them.
	 */
	private function releaseWriteOff(Payment $writeOff, string $userId): void {
		/** @var Document $document */
		$document = $this->documents->findInCompany($writeOff->getCompanyId(), $writeOff->getDocumentId());
		$entries = $this->writeOffs($document);
		$left = array_sum(array_map(static fn (Payment $p): int => $p->getAmount(), $entries)) - $writeOff->getAmount();
		foreach (array_reverse($entries) as $entry) {
			if ($left >= 0) {
				return;
			}
			if ($entry->getAmount() < 0) {
				$left -= $entry->getAmount();
				$this->deleteRow($entry, $userId);
				if ($left > 0) {
					// Only a part of it belonged to this one
					$this->recordWithoutMoney($document, Payment::WRITE_OFF, -$left, substr($entry->getPaidOn(), 0, 10), $entry->getDiscountOf(), $userId);
					$left = 0;
				}
			}
		}
	}

	/**
	 * Updates paid_total and payment_status of a document. Credit notes that
	 * correct an invoice count as settled on that invoice; they stay open
	 * only as far as the customer has paid too much and gets money back, see
	 * refund().
	 */
	public function recalculate(int $companyId, int $documentId): Document {
		/** @var Document $document */
		$document = $this->documents->findInCompany($companyId, $documentId);
		if ($document->getType() === 'credit_note' && $document->getReferencedDocumentId() !== null) {
			$this->recalculate($companyId, $document->getReferencedDocumentId());
			return $this->documents->findInCompany($companyId, $documentId);
		}
		$paid = $this->received($document);
		$credits = $document->getType() === 'invoice' ? $this->documents->findCorrections($companyId, $documentId) : [];
		$credited = array_sum(array_map(static fn (Document $c): int => $c->getGrossTotal(), $credits));
		// Each credit note is settled as far as it adds nothing to the refund of those before it
		$settled = [];
		$room = [];
		$refund = 0;
		foreach ($credits as $i => $credit) {
			$before = $refund;
			$refund = $this->refund($document, array_slice($credits, 0, $i + 1));
			$room[$i] = max(0, $credit->getGrossTotal() - $this->received($credit));
			$settled[$i] = min($room[$i], $credit->getGrossTotal() - ($refund - $before));
		}
		// Paid back with more than that already: the others have less left
		$offset = $credited - $refund - array_sum($settled);
		foreach ($credits as $i => $credit) {
			$share = min($offset, $room[$i] - $settled[$i]);
			$offset -= $share;
			$this->setPaid($credit, $this->received($credit) + $settled[$i] + $share);
		}
		// Paid back to the customer, who then took the money back as well (returned debit): owed again.
		// Only up to what once arrived, as a payment on a credit note may be there just to close it.
		$arrived = $offset > 0 ? array_sum(array_map(static fn (Payment $p): int => in_array($p->getMethod(), Payment::NO_MONEY, true) ? 0 : max(0, $p->getAmount()), $this->payments->findByDocument($companyId, $documentId))) : 0;
		return $this->setPaid($document, $paid + $credited - min($offset, $arrived));
	}

	/**
	 * Calculates the invoices again that have both a cash discount and a credit
	 * note, for amounts stored by a version before refund(): once after the
	 * update, and for a restored backup.
	 *
	 * @return array<int, list<string>> by company: numbers of these invoices, with the documents whose open amount changed
	 */
	public function recalculateCorrectedDiscounts(?int $companyId = null): array {
		$invoices = [];
		foreach ($this->documents->findCorrectedWithDiscount($companyId) as ['company_id' => $company, 'id' => $id]) {
			$documents = fn (): array => [$this->documents->findInCompany($company, $id), ...$this->documents->findCorrections($company, $id)];
			$before = array_map(self::openAmount(...), $documents());
			$this->recalculate($company, $id);
			$changes = [];
			foreach ($documents() as $i => $document) {
				if (self::openAmount($document) !== $before[$i]) {
					$changes[] = sprintf('%s open %.2f instead of %.2f', $document->getNumber(), self::openAmount($document) / 100, $before[$i] / 100);
				}
			}
			$invoices[$company][] = $documents()[0]->getNumber() . ($changes === [] ? '' : ' (' . implode(', ', $changes) . ')');
		}
		return $invoices;
	}

	/**
	 * Cents to be paid back to the customer in all for the credit notes of an
	 * invoice. A credit note is paid back with its full amount, but all of them
	 * together never with more than was received: a cash discount counts only
	 * up to what they leave of the invoice (as in PaidTaxes::discountRows()).
	 *
	 * @param list<Document> $credits
	 */
	private function refund(Document $invoice, array $credits): int {
		$credited = array_sum(array_map(static fn (Document $c): int => $c->getGrossTotal(), $credits));
		$excess = $credited - $invoice->getGrossTotal();
		if ($excess > 0 && $excess <= $this->splitTolerance($credits)) {
			// Only rounded, nobody gets these cents
			$excess = 0;
		}
		$discount = $this->discounted($invoice, Payment::NO_MONEY);
		$money = $this->received($invoice) - $discount;
		return max(0, min($credited, $money + max(0, min($discount, -$excess)) + $excess));
	}

	/**
	 * What a credit note not issued yet will do with the cash discount the
	 * customer has taken on the invoice, for a hint before it is finalized.
	 *
	 * @return ?array{discount: int, refund: int} cents: the discount until now, and what will be paid back for this credit note; null without a discount
	 */
	public function discountOnCorrection(Document $draft): ?array {
		/** @var Document $invoice */
		$invoice = $this->documents->findInCompany($draft->getCompanyId(), (int)$draft->getReferencedDocumentId());
		$discount = $this->discounted($invoice);
		$credits = $this->documents->findCorrections($draft->getCompanyId(), (int)$invoice->getId());
		return $discount <= 0 ? null : ['discount' => $discount, 'refund' => $this->refund($invoice, [...$credits, $draft]) - $this->refund($invoice, $credits)];
	}

	/**
	 * Cents by which the credit notes of an invoice may exceed it, because VAT
	 * and amounts are rounded in each of them: one per line, only if there are
	 * several. Whether it is only rounding is checked before one is issued,
	 * see DocumentFinalizer::correctedInvoice().
	 *
	 * @param list<Document> $credits
	 */
	public function splitTolerance(array $credits): int {
		return count($credits) < 2 ? 0 : array_sum(array_map(
			fn (Document $c): int => count($this->lines->findByDocument($c->getCompanyId(), (int)$c->getId())),
			$credits,
		));
	}

	/**
	 * Amount in cents that was still open at a time, less what was paid since:
	 * corrections finalized later do not count, as a direct debit handed in
	 * before is collected in full.
	 */
	public function openWithoutCorrectionsSince(Document $document, int $timestamp): int {
		$before = array_filter(
			$this->documents->findCorrections($document->getCompanyId(), (int)$document->getId()),
			static fn (Document $c): bool => (int)$c->getFinalizedAt() < $timestamp,
		);
		$credited = array_sum(array_map(static fn (Document $c): int => $c->getGrossTotal(), $before));
		return max(0, $document->getGrossTotal() - $credited - $this->received($document));
	}

	/** Payments, cash discounts and what was written off of a document in cents, without the credit notes that settle it */
	public function received(Document $document): int {
		return array_sum(array_map(static fn (Payment $p): int => $p->getAmount(), $this->payments->findByDocument($document->getCompanyId(), (int)$document->getId())));
	}

	/**
	 * What the customer has paid beyond an invoice: by mistake, and as reminder
	 * fees and default interest.
	 *
	 * @return array{surplus: int, charges: int} cents
	 */
	public function overpaid(Document $document): array {
		$settlement = $document->getType() === 'invoice' && $document->getStatus() === 'final' && $this->received($document) > 0
			? $this->taxes->findSettlement($document->getCompanyId(), (int)$document->getId()) : null;
		return $settlement === null ? ['surplus' => 0, 'charges' => 0] : PaidTaxes::overpaid($settlement['invoice'], $settlement['credits'], $settlement['payments']);
	}

	/** Cents that can be paid back on the invoice itself, fees and interest included */
	private function refundable(Document $document): int {
		return array_sum($this->overpaid($document));
	}

	/**
	 * How much of what was paid beyond an invoice are reminder fees and default
	 * interest. They have no VAT, unlike what was paid by mistake.
	 *
	 * @param mixed $amount decimal string; null: what the reminders asked for
	 */
	public function setCharges(string $userId, int $companyId, int $documentId, mixed $amount): Document {
		$this->access->requireEditor($userId, $companyId);
		$charges = null;
		if ($amount !== null) {
			$v = new Validator(['amount' => $amount]);
			$charges = $v->cents('amount', 0);
			if ($charges === null) {
				$v->addError('amount', 'Required');
			}
			$v->throwIfInvalid();
		}
		return $this->atomic(function () use ($userId, $companyId, $documentId, $charges): Document {
			$this->audit->lock($companyId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			if ($charges !== null && $charges > $this->refundable($document)) {
				throw new ValidationException(['amount' => 'More than was paid beyond the invoice']);
			}
			if ($document->getPaidCharges() !== $charges) {
				$this->audit->record($companyId, $userId, 'document', $documentId, 'paid_charges', ['amount' => $charges, 'before' => $document->getPaidCharges()]);
				$document->setPaidCharges($charges);
				$this->documents->update($document);
			}
			return $this->recalculate($companyId, $documentId);
		}, $this->db);
	}

	/**
	 * Keeps what was paid too much, so that the invoice is no longer shown as
	 * overpaid, or shows it again. Turnover and VAT stay as they are. If more
	 * is paid too much later, the invoice is shown again by itself.
	 */
	public function keepOverpaid(string $userId, int $companyId, int $documentId, bool $keep): Document {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $documentId, $keep): Document {
			$this->audit->lock($companyId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			if ($keep && $document->getOverpaid() <= 0) {
				throw new ValidationException(['amount' => 'Nothing was paid too much on this invoice']);
			}
			$kept = $keep ? $document->getOverpaid() : 0;
			if ($document->getOverpaidKept() !== $kept) {
				$this->audit->record($companyId, $userId, 'document', $documentId, 'overpaid_kept', ['amount' => $kept, 'before' => $document->getOverpaidKept()]);
				$document->setOverpaidKept($kept);
				$document = $this->documents->update($document);
			}
			return $document;
		}, $this->db);
	}

	/** Stores what was paid too much, for all invoices: once after the update, and for a restored backup. */
	public function recalculateOverpaid(?int $companyId = null): void {
		foreach ($this->documents->findPaidBeyond($companyId) as ['company_id' => $company, 'id' => $id]) {
			$this->recalculate($company, $id);
		}
	}

	private function setPaid(Document $document, int $paid): Document {
		$document->setPaidTotal($paid);
		$document->setWrittenOff($document->getType() === 'invoice' ? $this->discounted($document, [Payment::WRITE_OFF]) : 0);
		$document->setOverpaid($this->overpaid($document)['surplus']);
		$document->setOverpaidKept(min($document->getOverpaidKept(), $document->getOverpaid()));
		$document->setPaymentStatus(match (true) {
			$paid >= $document->getGrossTotal() => 'paid',
			$paid > 0 => 'partial',
			default => 'open',
		});
		return $this->documents->update($document);
	}

	/** Amount still to be paid, in cents (never negative). */
	public static function openAmount(Document $document): int {
		return max(0, $document->getGrossTotal() - $document->getPaidTotal());
	}
}
