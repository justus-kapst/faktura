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
use OCA\Faktura\Db\Payment;
use OCA\Faktura\Db\PaymentMapper;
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
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private BankAccountService $bankAccounts,
		private CashLedger $cash,
		private CashEntryMapper $cashEntries,
		private BankEntryMapper $bankEntries,
	) {
	}

	/** @return list<Payment> */
	public function list(string $userId, int $companyId, int $documentId): array {
		$this->access->requireMember($userId, $companyId);
		$this->documents->findInCompany($companyId, $documentId);
		return $this->payments->findByDocument($companyId, $documentId);
	}

	/**
	 * @param array<string, mixed> $input amount (decimal string), paidOn, method, reference, bankAccountId, withDiscount (the rest is the agreed cash discount),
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
		$repeated = fn (): ?Payment => $this->repeated($companyId, $documentId, $amount, (string)$paidOn, $method, $withDiscount, $requestId);
		$first = $repeated();
		if ($first !== null) {
			return $first;
		}
		if ($bankAccountId !== null) {
			$this->bankAccounts->activeAccount($companyId, $bankAccountId);
		}
		$discount = 0;
		if ($withDiscount) {
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			$discount = self::discountFor($document, (int)$amount);
		}
		try {
			return $this->record($companyId, $documentId, $amount, (string)$paidOn, $method, $reference, null, $userId, $bankAccountId, discount: $discount, requestId: $requestId, withDiscount: $withDiscount);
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
	 */
	public function record(int $companyId, int $documentId, int $amount, string $paidOn, string $method, ?string $reference, ?string $fingerprint, ?string $userId, ?int $bankAccountId = null, ?int $reversesId = null, ?string $reason = null, int $discount = 0, ?string $requestId = null, bool $withDiscount = false): Payment {
		if ($method === 'cash') {
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			$this->cash->prepare($companyId, $paidOn, $document->getType() === 'credit_note' ? -$amount : $amount);
		}
		return $this->atomic(function () use ($companyId, $documentId, $amount, $paidOn, $method, $reference, $fingerprint, $userId, $bankAccountId, $reversesId, $reason, $discount, $requestId, $withDiscount): Payment {
			$this->audit->lock($companyId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			if ($document->getStatus() !== 'final' || !in_array($document->getType(), ['invoice', 'credit_note'], true)) {
				throw new FinalizationException('payment', 'Payments can only be recorded for issued invoices and credit notes.');
			}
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
			$payment->setRequestKey($requestId);
			$payment->setWithDiscount($requestId !== null ? $withDiscount : null);
			$payment->setCreatedBy($userId);
			$payment->setCreatedAt($this->time->getTime());
			$payment = $this->payments->insert($payment);
			$this->audit->record($companyId, $userId, 'document', $documentId, $reversesId !== null ? 'payment_reverse' : 'payment', [
				'payment_id' => $payment->getId(), 'amount' => $amount, 'paid_on' => $paidOn, 'method' => $method,
			] + ($reversesId !== null ? ['reverses' => $reversesId] : []));
			$this->cash->recordPayment($payment, $document, $userId, true, $reason);
			if ($amount < 0 && $document->getType() === 'invoice') {
				// The money went back (returned debit, reversal): so does the discount it earned
				$discount = -$this->discounted($document);
			}
			if ($discount !== 0) {
				$this->recordDiscount($payment, $discount, $userId);
			}
			$this->recalculate($companyId, $documentId);
			return $payment;
		}, $this->db);
	}

	private function recordDiscount(Payment $payment, int $amount, ?string $userId): void {
		$discount = new Payment();
		$discount->setCompanyId($payment->getCompanyId());
		$discount->setDocumentId($payment->getDocumentId());
		$discount->setAmount($amount);
		$discount->setPaidOn($payment->getPaidOn());
		$discount->setMethod(Payment::DISCOUNT);
		$discount->setDiscountOf((int)$payment->getId());
		$discount->setCreatedBy($userId);
		$discount->setCreatedAt($this->time->getTime());
		$discount = $this->payments->insert($discount);
		$this->audit->record($payment->getCompanyId(), $userId, 'document', $payment->getDocumentId(), 'payment', [
			'payment_id' => $discount->getId(), 'amount' => $amount, 'paid_on' => $payment->getPaidOn(), 'method' => Payment::DISCOUNT,
		]);
	}

	/** Cash discounts granted on a document so far, in cents */
	private function discounted(Document $document): int {
		return array_sum(array_map(
			static fn (Payment $p): int => $p->getMethod() === Payment::DISCOUNT ? $p->getAmount() : 0,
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
				$this->payments->delete($discount);
				$this->audit->record($companyId, $userId, 'document', $payment->getDocumentId(), 'payment_delete', [
					'payment_id' => $discount->getId(), 'amount' => $discount->getAmount(), 'paid_on' => substr($discount->getPaidOn(), 0, 10),
					'method' => Payment::DISCOUNT, 'created_at' => $discount->getCreatedAt(),
				]);
			}
			$this->payments->delete($payment);
			$this->audit->record($companyId, $userId, 'document', $payment->getDocumentId(), 'payment_delete', [
				'payment_id' => $paymentId, 'amount' => $payment->getAmount(), 'paid_on' => substr($payment->getPaidOn(), 0, 10),
				'method' => $payment->getMethod(), 'created_at' => $payment->getCreatedAt(),
			]);
			$this->recalculate($companyId, $payment->getDocumentId());
		}, $this->db);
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
		$arrived = $offset > 0 ? array_sum(array_map(static fn (Payment $p): int => $p->getMethod() === Payment::DISCOUNT ? 0 : max(0, $p->getAmount()), $this->payments->findByDocument($companyId, $documentId))) : 0;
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
		$discount = $this->discounted($invoice);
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

	/** Payments and cash discounts of a document in cents, without the credit notes that settle it */
	public function received(Document $document): int {
		return array_sum(array_map(static fn (Payment $p): int => $p->getAmount(), $this->payments->findByDocument($document->getCompanyId(), (int)$document->getId())));
	}

	private function setPaid(Document $document, int $paid): Document {
		$document->setPaidTotal($paid);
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
