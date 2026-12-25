<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Faktura\CashBook\CashTypes;
use OCA\Faktura\CashBook\CountedEntries;
use OCA\Faktura\CashBook\VatSplit;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CashBook;
use OCA\Faktura\Db\CashBookMapper;
use OCA\Faktura\Db\CashClosing;
use OCA\Faktura\Db\CashClosingMapper;
use OCA\Faktura\Db\CashCount;
use OCA\Faktura\Db\CashCountMapper;
use OCA\Faktura\Db\CashEntry;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\ExpenseCalculator;
use OCA\Faktura\Expense\ExpenseCategories;
use OCA\Faktura\Expense\InboundInvoiceReader;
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
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Cash book of a company: start with an opening balance, entries by hand,
 * reversals, cash counts, closing of months with carry-over.
 *
 * Cash payments and expenses paid in cash get into the book by themselves,
 * see CashLedger. Income without an invoice (a single sale, the takings of a
 * day) is entered here with its VAT and counts in the reports and exports.
 * This is a book only, not a cash register: there is no point of sale.
 */
class CashBookService {
	use TTransactional;

	/** Notes and coins in cents (EUR) */
	public const DENOMINATIONS = [50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 2, 1];

	/** Input of the zero rate, "0" is income without VAT */
	private const ZERO_RATE = 'zero';
	private const EARLIEST_START = '2021-01-01';

	public function __construct(
		private CashBookMapper $books,
		private CashEntryMapper $entries,
		private CashCountMapper $counts,
		private CashClosingMapper $closings,
		private CashLedger $ledger,
		private PaymentService $paymentService,
		private ExpenseService $expenseService,
		private ExpenseImportService $receipts,
		private PaymentMapper $payments,
		private DocumentMapper $documents,
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $expenseLines,
		private CompanyMapper $companies,
		private CountryRegistry $countries,
		private CompanyAccess $access,
		private NumberRangeService $numbers,
		private SmallBusinessMonitor $smallBusiness,
		private DocumentExportService $export,
		private CashBookPdf $pdf,
		private AuditLogService $audit,
		private IRootFolder $rootFolder,
		private ITimeFactory $time,
		private IDBConnection $db,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * State of the book and one month of it (default: the current month).
	 *
	 * @return array<string, mixed> "book" is null while no cash book is kept
	 */
	public function month(string $userId, int $companyId, ?string $month = null): array {
		$this->access->requireMember($userId, $companyId);
		$today = $this->ledger->today();
		$currency = $this->companies->find($companyId)->getCurrency() ?: 'EUR';
		$book = $this->books->findOfCompany($companyId);
		if ($book === null) {
			return ['book' => null, 'currency' => $currency, 'today' => $today];
		}
		$month ??= substr($today, 0, 7);
		$this->assertMonth($book, $month);
		$closings = $this->closings->findByMonth($companyId);
		$next = $this->nextToClose($book, $closings);
		return [
			'book' => ['startDate' => $book->getStartDate(), 'openingBalance' => $book->getOpeningBalance()],
			'currency' => $currency,
			'today' => $today,
			'balance' => $this->ledger->balance($book, $today),
			'months' => array_map(static fn (string $m): array => ['month' => $m, 'closed' => isset($closings[$m])], $this->monthList($book)),
			'nextToClose' => $next < substr($today, 0, 7) ? $next : null,
			'month' => $month,
			// A gap in the numbers means that entries were removed from the database
			'complete' => $this->ledger->isComplete($companyId),
			'vatRates' => $this->vatRates($companyId, $today),
			'smallBusiness' => $this->smallBusiness->status($userId, $companyId),
			'closing' => isset($closings[$month]) ? self::closingJson($closings[$month]) : null,
		] + $this->report($book, $month, $closings);
	}

	/**
	 * Entries of any period with the balance after each of them.
	 *
	 * @param string $from first day
	 * @param string $until last day
	 * @return array<string, mixed>
	 */
	public function period(string $userId, int $companyId, string $from, string $until): array {
		$this->access->requireMember($userId, $companyId);
		$book = $this->requireBook($companyId);
		$v = new Validator(['from' => $from, 'until' => $until]);
		$this->checkDate($v, 'from', $from);
		$this->checkDate($v, 'until', $until);
		if ($until < $from) {
			$v->addError('until', 'Must not be before the start');
		}
		$v->throwIfInvalid();
		$today = $this->ledger->today();
		return ['from' => $from, 'until' => $until, 'today' => $today, 'balance' => $this->ledger->balance($book, $today)]
			+ $this->rows($book, $from, LocalDate::dayAfter($until));
	}

	/**
	 * Cash income without an invoice per month, since the documents do not
	 * show this turnover. Empty while no cash book is kept.
	 *
	 * @param string $from first day
	 * @return array<string, array{net: int, gross: int}> by month, oldest first
	 */
	public function incomeByMonth(string $userId, int $companyId, string $from, ?string $until = null): array {
		$this->access->requireMember($userId, $companyId);
		$v = new Validator(['from' => $from, 'until' => $until ??= $this->ledger->today()]);
		$this->checkDate($v, 'from', $from);
		$this->checkDate($v, 'until', $until);
		$v->throwIfInvalid();
		$months = [];
		foreach ($this->entries->findProfitAndLoss($companyId, $from, LocalDate::dayAfter($until)) as $e) {
			if ($e->getType() === CashTypes::INCOME) {
				$month = substr($e->getEntryDate(), 0, 7);
				$months[$month] ??= ['net' => 0, 'gross' => 0];
				$months[$month]['net'] += array_sum(array_column($e->taxRows(), 'net'));
				$months[$month]['gross'] += $e->getAmount();
			}
		}
		ksort($months);
		return $months;
	}

	/**
	 * Starts the cash book. Cash payments and cash expenses recorded since
	 * the start date are taken over. Start and opening balance are final.
	 *
	 * @param array<string, mixed> $input startDate, openingBalance (decimal string)
	 */
	public function start(string $userId, int $companyId, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		if (!$this->companies->find($companyId)->getCashBook()) {
			throw new FinalizationException('cash_book', 'The cash book is turned off for this company. Turn it on in the company settings first.');
		}
		$v = new Validator($input);
		$startDate = (string)$v->string('startDate', true, 10);
		if ($startDate !== '') {
			$this->checkDate($v, 'startDate', $startDate);
			if ($startDate > $this->ledger->today()) {
				$v->addError('startDate', 'Must not be in the future');
			} elseif ($startDate < self::EARLIEST_START) {
				// Before 2021 other VAT rates applied in Germany (16 % and 5 %)
				$v->addError('startDate', 'Out of range');
			}
		}
		$opening = $v->cents('openingBalance');
		$v->throwIfInvalid();
		if ($this->books->findOfCompany($companyId) !== null) {
			throw new FinalizationException('cash_book', 'The company already has a cash book.');
		}
		$thisYear = (int)substr($this->ledger->today(), 0, 4);
		for ($year = (int)substr($startDate, 0, 4); $year <= $thisYear; $year++) {
			$this->numbers->prepare($companyId, CashLedger::NUMBER_RANGE, new DateTimeImmutable($year . '-01-01'));
		}
		$this->atomic(function () use ($userId, $companyId, $startDate, $opening): void {
			$this->audit->lock($companyId);
			if ($this->books->findOfCompany($companyId) !== null) {
				throw new FinalizationException('cash_book', 'The company already has a cash book.');
			}
			$book = new CashBook();
			$book->setCompanyId($companyId);
			$book->setStartDate($startDate);
			$book->setOpeningBalance($opening);
			$book->setCreatedBy($userId);
			$book->setCreatedAt($this->time->getTime());
			/** @var CashBook $book */
			$book = $this->books->insert($book);
			$this->audit->record($companyId, $userId, 'cash_book', (int)$book->getId(), 'create', ['start_date' => $startDate, 'opening_balance' => $opening]);
			$this->takeOver($book, $userId);
		}, $this->db);
		return $this->month($userId, $companyId);
	}

	/**
	 * Entry by hand: cash income without an invoice, private deposit or
	 * withdrawal, money from or to the bank. With type "expense" a purchase
	 * paid in cash is booked as an expense, which puts it into the book.
	 *
	 * @param array<string, mixed> $input type, date, amount (decimal string, positive), text, receiptNumber, filePath (receipt in the user's files),
	 *                                    requestId (optional, chosen by the client: sending the same request again returns the entry of the first time);
	 *                                    income: vatRate, or lines (list of amount and vatRate) instead of amount;
	 *                                    expense: supplierName, category, vatRate or lines (list of amount, vatRate, category)
	 * @return array<string, mixed> the entry
	 */
	public function add(string $userId, int $companyId, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		$book = $this->requireBook($companyId);
		return $this->once($book, self::requestId($input), function (?string $requestId) use ($userId, $companyId, $book, $input): CashEntry {
			if (in_array($input['type'] ?? null, [CashTypes::EXPENSE, CashTypes::REFUND], true)) {
				return $this->addExpense($userId, $book, $input, $requestId);
			}
			$data = $this->entryInput($userId, $book, $input) + ['requestId' => $requestId];
			$this->ledger->prepare($companyId, $data['date'], $data['amount']);
			return $this->withReceipt($companyId, $data, fn (array $data): CashEntry => $this->appendEntry($userId, $companyId, $data));
		});
	}

	/**
	 * Corrects an entry made by hand: reverses it and makes the right one, both
	 * or none.
	 *
	 * @param array<string, mixed> $input as for add(), and reason; without filePath the receipt is taken over, except with removeFile
	 * @return array<string, mixed> the new entry
	 */
	public function correct(string $userId, int $companyId, int $id, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		$book = $this->requireBook($companyId);
		return $this->once($book, self::requestId($input), fn (?string $requestId): CashEntry => $this->correctOnce($userId, $book, $id, $input, $requestId));
	}

	private function correctOnce(string $userId, CashBook $book, int $id, array $input, ?string $requestId): CashEntry {
		$companyId = $book->getCompanyId();
		$original = $this->reversible($companyId, $id);
		if (!in_array($original->getType(), [CashTypes::INCOME, ...array_keys(CashTypes::MANUAL)], true)) {
			throw new FinalizationException('cash_correct', 'Only entries made by hand can be corrected here. Reverse this one and record it again.');
		}
		$reason = $this->reason($input['reason'] ?? null);
		$data = $this->entryInput($userId, $book, $input);
		$date = $this->reversalDate($original);
		foreach ([$date, $data['date']] as $day) {
			$this->ledger->assertOpen($companyId, $day);
			$this->numbers->prepare($companyId, CashLedger::NUMBER_RANGE, new DateTimeImmutable($day));
		}
		$data['requestId'] = $requestId;
		if (!filter_var($input['removeFile'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
			$data += ['fileId' => $original->getFileId(), 'sha256' => $original->getFileSha256()];
		}
		return $this->withReceipt($companyId, $data, function (array $data) use ($userId, $companyId, $original, $date, $reason): CashEntry {
			// Money in before money out, so the balance does not dip below zero in between
			if ($original->getAmount() < 0) {
				$this->appendReversal($userId, $original, $date, $reason);
				return $this->appendEntry($userId, $companyId, $data);
			}
			$entry = $this->appendEntry($userId, $companyId, $data);
			$this->appendReversal($userId, $original, $date, $reason);
			return $entry;
		});
	}

	/** Where an entry comes from: "payment", "expense", or null when made by hand. */
	public function origin(string $userId, int $companyId, int $id): ?string {
		$this->access->requireMember($userId, $companyId);
		$entry = $this->entries->findInCompany($companyId, $id);
		return $entry->getPaymentId() !== null ? 'payment' : ($entry->getExpenseId() !== null ? 'expense' : null);
	}

	/**
	 * Reverses an entry with a second one of the opposite amount. Entries
	 * made from a payment or an expense reverse that payment or expense.
	 *
	 * @param ?string $date default: the day of the entry (of an expense not before its receipt date), or today if its month is closed
	 * @param ?string $reason why; required
	 * @return array<string, mixed> the reversing entry
	 */
	public function reverse(string $userId, int $companyId, int $id, ?string $date = null, ?string $reason = null): array {
		$this->access->requireEditor($userId, $companyId);
		$book = $this->requireBook($companyId);
		$original = $this->reversible($companyId, $id);
		$reason = $this->reason($reason);
		if ($date !== null) {
			$v = new Validator(['date' => $date]);
			$this->checkEntryDate($v, 'date', $date, $book);
			if ($date < $original->getEntryDate()) {
				$v->addError('date', 'A reversal cannot be dated before the entry it reverses.');
			}
			$v->throwIfInvalid();
		}

		if ($original->getPaymentId() !== null) {
			$this->paymentService->reverse($userId, $companyId, (int)$original->getDocumentId(), $original->getPaymentId(), $date, $reason);
		} elseif ($original->getExpenseId() !== null) {
			$this->expenseService->reverse($userId, $companyId, $original->getExpenseId(), $date, $reason);
		} else {
			$date ??= $this->reversalDate($original);
			$this->ledger->prepare($companyId, $date, -$original->getAmount());
			$this->atomic(fn (): CashEntry => $this->appendReversal($userId, $original, $date, $reason), $this->db);
		}
		/** @var CashEntry $reversal */
		$reversal = $this->entries->findReversalOf($companyId, $id);
		return $this->entryWithBalance($book, $reversal);
	}

	/**
	 * Records a cash count. A difference can be booked at once, so that the
	 * book shows what is in the cash box: as difference, or as the takings of
	 * the day (what is in the box beyond the entries so far was sold today).
	 *
	 * @param array<string, mixed> $input date, counted (decimal string) or denominations (cents => pieces), bookAs (none, difference, income), vatRate (income), note,
	 *                                    expected (decimal string: balance shown to the user; refused if the book has changed since), requestId as for add()
	 * @return array<string, mixed>
	 */
	public function count(string $userId, int $companyId, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		$book = $this->requireBook($companyId);
		$v = new Validator($input);
		$date = (string)($v->string('date', false, 10) ?? $this->ledger->today());
		$this->checkEntryDate($v, 'date', $date, $book);
		$pieces = $this->denominations($v, $input['denominations'] ?? null);
		if ($pieces !== null) {
			$counted = 0;
			foreach ($pieces as $value => $number) {
				$counted += $value * $number;
			}
			if ($v->has('counted') && $v->cents('counted') !== $counted && !isset($v->errors()['counted'])) {
				$v->addError('counted', 'Does not match the notes and coins');
			}
		} else {
			$counted = $v->cents('counted');
		}
		$bookAs = $v->oneOf('bookAs', ['none', CashTypes::DIFFERENCE, CashTypes::INCOME], 'none');
		$rate = $bookAs === CashTypes::INCOME ? $this->vatRate($v, 'vatRate', $companyId, $date) : ['rate_e6' => 0];
		$note = $v->string('note', false, 255);
		$shown = $v->has('expected') ? $v->cents('expected') : null;
		$v->throwIfInvalid();
		$requestId = self::requestId($input);
		$this->ledger->prepare($companyId, $date, 0);

		$count = $this->atomic(function () use ($userId, $companyId, $book, $date, $pieces, $counted, $bookAs, $rate, $note, $shown, $requestId): CashCount {
			$this->audit->lock($companyId);
			$before = $requestId !== null ? $this->counts->findByRequest($companyId, $requestId) : null;
			if ($before !== null) {
				return $before;
			}
			$this->ledger->assertOpen($companyId, $date);
			$expected = $this->ledger->balance($book, $date);
			if ($shown !== null && $shown !== $expected) {
				throw new FinalizationException('cash_expected', 'The cash book has changed in the meantime. Please check the difference again.');
			}
			$count = new CashCount();
			$count->setCompanyId($companyId);
			$count->setCountedOn($date);
			$count->setCounted($counted);
			$count->setExpected($expected);
			$count->setDifference($counted - $expected);
			$count->setDenominations($pieces !== null ? json_encode((object)$pieces, JSON_THROW_ON_ERROR) : null);
			$count->setNote($note);
			$count->setRequestKey($requestId);
			$count->setCreatedBy($userId);
			$count->setCreatedAt($this->time->getTime());
			if ($bookAs === CashTypes::INCOME && $counted < $expected) {
				throw new FinalizationException('cash_takings', 'There is less in the cash box than the cash book shows, so these cannot be takings. Check whether an expense or withdrawal is missing.');
			}
			if ($bookAs !== 'none' && $counted !== $expected) {
				$text = $bookAs === CashTypes::INCOME ? 'Tageseinnahme laut Kassenbericht' : CashTypes::LABELS[CashTypes::DIFFERENCE] . ($note !== null ? ': ' . $note : '');
				$entry = $this->ledger->entry($companyId, $date, $bookAs, $counted - $expected, $text);
				if ($bookAs === CashTypes::INCOME) {
					$entry->setTaxes(CashLedger::encodeTaxes(self::splitRates([['amount' => $counted - $expected, 'rate' => $rate]])));
				}
				$count->setEntryId((int)$this->ledger->append($entry, $userId)->getId());
			}
			/** @var CashCount $count */
			$count = $this->counts->insert($count);
			$this->audit->record($companyId, $userId, 'cash_count', (int)$count->getId(), 'create', [
				'date' => $date, 'counted' => $counted, 'expected' => $expected, 'difference' => $counted - $expected, 'booked' => $count->getEntryId() !== null,
			]);
			return $count;
		}, $this->db);
		return self::countJson($count);
	}

	/**
	 * Closes a month: its entries are final and the balance is carried over.
	 * Months are closed one after the other, once they are over.
	 */
	public function close(string $userId, int $companyId, string $month): array {
		$this->access->requireEditor($userId, $companyId);
		$book = $this->requireBook($companyId);
		$this->assertMonth($book, $month);
		$closing = $this->atomic(function () use ($userId, $companyId, $book, $month): CashClosing {
			$this->audit->lock($companyId);
			$closings = $this->closings->findByMonth($companyId);
			if (isset($closings[$month])) {
				throw new FinalizationException('cash_closed', 'This month is already closed.');
			}
			if ($month >= substr($this->ledger->today(), 0, 7)) {
				throw new FinalizationException('cash_month', 'A month can be closed once it is over.');
			}
			if ($month !== $this->nextToClose($book, $closings)) {
				throw new FinalizationException('cash_month', 'Close the earlier months first.');
			}
			$report = $this->report($book, $month, $closings);
			$previous = $closings === [] ? null : end($closings);
			$closing = new CashClosing();
			$closing->setCompanyId($companyId);
			$closing->setMonth($month);
			$closing->setOpeningBalance($report['opening']);
			$closing->setIncome($report['income']);
			$closing->setExpenses($report['expenses']);
			$closing->setClosingBalance($report['closingBalance']);
			$closing->setEntryCount(count($report['entries']));
			$closing->setPrevHash($previous?->getContentHash());
			$closing->setCreatedBy($userId);
			$closing->setCreatedAt($this->time->getTime());
			$closing->setContentHash($this->closingHash($closing));
			/** @var CashClosing $closing */
			$closing = $this->closings->insert($closing);
			$this->audit->record($companyId, $userId, 'cash_closing', (int)$closing->getId(), 'create', [
				'month' => $month, 'opening' => $closing->getOpeningBalance(), 'closing' => $closing->getClosingBalance(),
				'entries' => $closing->getEntryCount(), 'content_hash' => $closing->getContentHash(),
			]);
			return $closing;
		}, $this->db);
		try {
			$this->archive($userId, $book, $closing);
		} catch (Throwable $e) {
			// The month stays closed; pdf() archives the file the next time it is opened
			$this->logger->error('Could not archive the cash book PDF', ['exception' => $e, 'month' => $month]);
		}
		return $this->month($userId, $companyId, $month);
	}

	/**
	 * Cash book of a month as PDF: the archived file of a closed month, a
	 * preliminary one otherwise.
	 *
	 * @return array{content: string, filename: string}
	 */
	public function pdf(string $userId, int $companyId, string $month): array {
		$this->access->requireMember($userId, $companyId);
		$book = $this->requireBook($companyId);
		$this->assertMonth($book, $month);
		$closing = $this->closings->findByMonth($companyId)[$month] ?? null;
		if ($closing === null) {
			return ['content' => $this->renderPdf($book, $month, null), 'filename' => 'Kassenbuch-' . $month . '-vorlaeufig.pdf'];
		}
		// A file that was deleted or changed in the archive is made again from the book; the changed one is kept
		$file = $this->export->unchangedFile($companyId, $closing->getPdfFileId(), $closing->getPdfSha256()) ?? $this->archive($userId, $book, $closing);
		return ['content' => $file->getContent(), 'filename' => 'Kassenbuch-' . $month . '.pdf'];
	}

	/**
	 * Daily cash report (Kassenbericht): the takings of a day worked out
	 * backwards from the counted cash, with the notes and coins counted.
	 *
	 * @return array{content: string, filename: string}
	 */
	public function dayPdf(string $userId, int $companyId, string $date): array {
		$this->access->requireMember($userId, $companyId);
		$book = $this->requireBook($companyId);
		$v = new Validator(['date' => $date]);
		$this->checkEntryDate($v, 'date', $date, $book);
		$v->throwIfInvalid();
		$rows = $this->rows($book, $date, LocalDate::dayAfter($date));
		$counts = $this->counts->findBetween($companyId, $date, LocalDate::dayAfter($date));
		return [
			'content' => $this->pdf->renderDay($this->companies->find($companyId), $date, $rows, $counts === [] ? null : $this->countNow($book, end($counts))),
			'filename' => 'Kassenbericht-' . $date . '.pdf',
		];
	}

	/**
	 * Own receipt (Eigenbeleg) for an entry without a receipt of somebody else.
	 *
	 * @return array{content: string, filename: string}
	 */
	public function voucher(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		$book = $this->requireBook($companyId);
		/** @var CashEntry $entry */
		$entry = $this->entries->findInCompany($companyId, $id);
		if (!in_array($entry->getType(), CashTypes::VOUCHER, true)) {
			throw new FinalizationException('cash_voucher', 'This entry has an invoice or expense as its receipt.');
		}
		return [
			'content' => $this->pdf->renderVoucher($this->companies->find($companyId), $this->entryWithBalance($book, $entry)),
			'filename' => 'Eigenbeleg-' . DocumentExportService::fileBase($entry->getNumber()) . '.pdf',
		];
	}

	/**
	 * All data of the entries of a period for evaluation by machine (tax
	 * audit, tax advisor): semicolon, decimal comma, UTF-8.
	 *
	 * @return array{content: string, filename: string}
	 */
	public function csv(string $userId, int $companyId, string $from, string $until): array {
		$report = $this->period($userId, $companyId, $from, $until);
		$money = static fn (int $c): string => ($c < 0 ? '-' : '') . intdiv(abs($c), 100) . ',' . str_pad((string)(abs($c) % 100), 2, '0', STR_PAD_LEFT);
		// Text that a spreadsheet would run as a formula gets an apostrophe
		$text = static fn (?string $x): string => preg_match('/^[=+\-@\t\r]/', (string)$x) === 1 ? "'" . $x : (string)$x;
		$numbers = $this->entries->numbers($companyId);
		$out = fopen('php://temp', 'r+');
		$put = static fn (array $row) => fputcsv($out, $row, ';', '"', '', "\r\n");
		$put(['Nummer', 'Datum', 'Art', 'Kategorie', 'Text', 'Beleg', 'Einnahme', 'Ausgabe', 'Bestand', 'USt-Aufteilung (Satz: netto / Steuer)', 'Steuer gesamt', 'Storno zu', 'Stornogrund', 'Erfasst am', 'Erfasst von', 'Prüfsumme Belegdatei', 'Prüfsumme']);
		$put(['', $from, 'Anfangsbestand', '', '', '', '', '', $money($report['opening']), '', '', '', '', '', '', '', '']);
		foreach ($report['entries'] as $e) {
			$put([
				$e['number'], $e['date'], CashTypes::label($e['type'], $e['direction']), $e['expenseId'] !== null ? implode(', ', array_map(self::categoryLabel(...), $e['categories'])) : '', $text($e['text']), $text($e['receiptNumber']),
				$e['direction'] === 'in' ? $money($e['amount']) : '', $e['direction'] === 'out' ? $money(-$e['amount']) : '', $money($e['balance']),
				implode(' | ', array_map(static fn (array $t): string => str_replace('.', ',', ScaledDecimal::toString($t['rateE6'])) . (isset($t['category']) ? ' % (Nullsteuersatz): ' : ' %: ') . $money($t['net']) . ' / ' . $money($t['tax']), $e['taxes'])),
				$money(array_sum(array_column($e['taxes'], 'tax'))), $e['reversesId'] !== null ? $numbers[$e['reversesId']] ?? '' : '', $text($e['reason']),
				(new DateTimeImmutable('@' . $e['createdAt']))->setTimezone(new DateTimeZone(LocalDate::TIMEZONE))->format('Y-m-d H:i:s'), $text($e['createdBy']), (string)$e['fileSha256'], $e['contentHash'],
			]);
		}
		rewind($out);
		$content = "\u{FEFF}" . stream_get_contents($out);
		fclose($out);
		return ['content' => $content, 'filename' => 'Kassenbuch-' . $from . '-bis-' . $until . '.csv'];
	}

	/**
	 * Saves the photo or PDF of a receipt in "<receipts folder>/Kassenbelege"
	 * of the user, so it can be attached to an entry.
	 *
	 * @return array{path: string, name: string}
	 */
	public function storeReceipt(string $userId, int $companyId, string $name, ?string $content): array {
		$this->access->requireEditor($userId, $companyId);
		if ($content === null) {
			// Mostly a file above the upload limit of the server; PHP drops it without a trace
			throw new ValidationException(['filePath' => 'The file did not arrive. It may be too large.']);
		}
		if ($content === '' || strlen($content) > InboundInvoiceReader::MAX_BYTES) {
			throw new ValidationException(['filePath' => 'Invalid file size']);
		}
		$root = trim((string)($this->companies->find($companyId)->getReceiptsFolder() ?: DocumentExportService::DEFAULT_ROOT), '/');
		try {
			$file = $this->receipts->store($userId, $companyId, $name, $content, $root . '/Kassenbelege');
		} catch (ValidationException $e) {
			throw new ValidationException(['filePath' => array_values($e->errors)[0] ?? 'Unsupported file type']);
		}
		return ['path' => (string)$this->rootFolder->getUserFolder($userId)->getRelativePath($file->getPath()), 'name' => $file->getName()];
	}

	/** Receipt attached to an entry by hand. */
	public function receiptFile(string $userId, int $companyId, int $id): File {
		$this->access->requireMember($userId, $companyId);
		/** @var CashEntry $entry */
		$entry = $this->entries->findInCompany($companyId, $id);
		$file = $this->export->archivedFile($companyId, $entry->getFileId()) ?? throw new DoesNotExistException('No receipt file');
		return $this->export->unchangedFile($companyId, $entry->getFileId(), $entry->getFileSha256())
			?? throw new FinalizationException('cash_receipt_changed', sprintf('The receipt "%s" was changed in the archive after it was recorded. Restore the original version in Nextcloud Files (Versions) or from a backup.', $file->getName()));
	}

	// ------------------------------------------------------------------

	private static function requestId(array $input): ?string {
		$v = new Validator($input);
		$id = $v->string('requestId', false, 64);
		$v->throwIfInvalid();
		return $id;
	}

	/**
	 * Records an entry, or returns the one that the same request has made
	 * before: when the answer got lost on the way, clients send it again.
	 *
	 * @param callable(?string): CashEntry $record
	 * @return array<string, mixed>
	 */
	private function once(CashBook $book, ?string $requestId, callable $record): array {
		$find = fn (): ?CashEntry => $requestId !== null ? $this->entries->findByRequest($book->getCompanyId(), $requestId) : null;
		$entry = $find();
		if ($entry === null) {
			try {
				$entry = $record($requestId);
			} catch (Throwable $e) {
				// Both arrived at the same time and the other one was faster
				$entry = $find() ?? throw $e;
			}
		}
		return $this->entryWithBalance($book, $entry);
	}

	/** Books a purchase paid in cash; nothing is left behind when it cannot be booked. */
	private function addExpense(string $userId, CashBook $book, array $input, ?string $requestId): CashEntry {
		$companyId = $book->getCompanyId();
		$v = new Validator($input);
		$date = (string)($v->string('date', false, 10) ?? $this->ledger->today());
		$this->checkEntryDate($v, 'date', $date, $book);
		$supplier = $v->string('supplierName', true);
		// Money that comes back makes the expense smaller, and its input tax too
		$sign = $input['type'] === CashTypes::REFUND ? -1 : 1;
		$lines = [];
		foreach ($this->lines($v, $input) as $i => $line) {
			$lv = new Validator($line);
			$cents = $lv->cents('amount', 1);
			// Any rate is possible on a receipt, but it has to be said: 0 % would lose the input tax
			if (!$lv->has('vatRate') && !TaxHistory::smallBusinessOn($this->companies->find($companyId), $date)) {
				$lv->addError('vatRate', 'Required');
			}
			foreach ($lv->errors() as $field => $message) {
				$v->addError(is_array($input['lines'] ?? null) ? 'lines.' . $i . '.' . $field : $field, $message);
			}
			$lines[] = [
				'category' => (string)($line['category'] ?? $input['category'] ?? ''), 'description' => $v->string('text'),
				'amount' => ScaledDecimal::toString($sign * $cents * 10000), 'vatRate' => $line['vatRate'] ?? '0', 'deductible' => $line['deductible'] ?? $input['deductible'] ?? null,
				'vehicle' => $line['vehicle'] ?? $input['vehicle'] ?? null,
			];
		}
		$v->throwIfInvalid();
		try {
			$draft = $this->expenseService->create($userId, $companyId, [
				'supplierName' => $supplier, 'receiptNumber' => $input['receiptNumber'] ?? null, 'receiptDate' => $date, 'paidOn' => $date,
				'paymentMethod' => 'cash', 'amountsAreGross' => true, 'lines' => $lines, 'filePath' => $input['filePath'] ?? null,
			]);
		} catch (ValidationException $e) {
			// "lines.0.amount" of the only line is the field of the form itself
			throw is_array($input['lines'] ?? null) ? $e : new ValidationException(array_combine(
				array_map(static fn (string $f): string => (string)preg_replace('/^lines\.0\./', '', $f), array_keys($e->errors)), $e->errors));
		}
		$expenseId = (int)$draft->getId();
		try {
			$this->expenseService->book($userId, $companyId, $expenseId, $requestId);
		} catch (Throwable $e) {
			$this->expenseService->deleteDraftIfUnbooked($companyId, $userId, $expenseId);
			throw $e;
		}
		/** @var CashEntry $entry */
		$entry = $this->entries->findByExpense($companyId, $expenseId);
		return $entry;
	}

	/**
	 * Checks the data of an entry made by hand.
	 *
	 * @param array<string, mixed> $input see add()
	 * @return array{type: string, date: string, amount: int, text: string, receiptNumber: ?string, taxes: ?string, source: ?File} amount signed
	 */
	private function entryInput(string $userId, CashBook $book, array $input): array {
		$companyId = $book->getCompanyId();
		$v = new Validator($input);
		$type = (string)$v->oneOf('type', [CashTypes::INCOME, ...array_keys(CashTypes::MANUAL)]);
		if ($type === '' && !isset($v->errors()['type'])) {
			$v->addError('type', 'Required');
		}
		$date = (string)($v->string('date', false, 10) ?? $this->ledger->today());
		$this->checkEntryDate($v, 'date', $date, $book);
		$taxes = null;
		if ($type === CashTypes::INCOME) {
			$parts = [];
			$single = !is_array($input['lines'] ?? null);
			foreach ($this->lines($v, $input) as $i => $line) {
				$lv = new Validator($line);
				$parts[] = ['amount' => $lv->cents('amount', 1), 'rate' => isset($v->errors()['date']) ? ['rate_e6' => 0] : $this->vatRate($lv, 'vatRate', $companyId, $date)];
				foreach ($lv->errors() as $field => $message) {
					$v->addError($single ? $field : 'lines.' . $i . '.' . $field, $message);
				}
			}
			$amount = array_sum(array_column($parts, 'amount'));
			$taxes = CashLedger::encodeTaxes(self::splitRates($parts));
			// What was sold has to be recorded (single records, § 146 AO)
			$text = $v->string('text', true, 255);
		} else {
			$amount = (CashTypes::MANUAL[$type] ?? 1) * $v->cents('amount', 1);
			$text = $v->string('text', false, 255) ?? CashTypes::LABELS[$type] ?? '';
		}
		$receiptNumber = $v->string('receiptNumber', false, 64);
		$source = null;
		$path = $v->string('filePath', false, 4096);
		if ($path !== null) {
			try {
				$source = $this->rootFolder->getUserFolder($userId)->get($path);
			} catch (NotFoundException|NotPermittedException) {
				$v->addError('filePath', 'File not found');
			}
			if ($source !== null && !$source instanceof File) {
				$v->addError('filePath', 'Not a file');
			} elseif ($source !== null && !in_array($source->getMimetype(), ExpenseImportService::MIME, true)) {
				$v->addError('filePath', 'Unsupported file type');
			} elseif ($source !== null && ($source->getSize() <= 0 || $source->getSize() > InboundInvoiceReader::MAX_BYTES)) {
				$v->addError('filePath', 'Invalid file size');
			}
		}
		$v->throwIfInvalid();
		return ['type' => $type, 'date' => $date, 'amount' => $amount, 'text' => (string)$text, 'receiptNumber' => $receiptNumber, 'taxes' => $taxes, 'source' => $source];
	}

	/**
	 * Amounts per VAT rate: the list "lines", or the single amount of the input.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function lines(Validator $v, array $input): array {
		if (!is_array($input['lines'] ?? null)) {
			return [array_intersect_key($input, ['amount' => 1, 'vatRate' => 1, 'category' => 1])];
		}
		$lines = array_values(array_filter($input['lines'], is_array(...)));
		if ($lines === [] || count($lines) > 10 || count($lines) !== count($input['lines'])) {
			$v->addError('lines', 'Invalid value');
			return [];
		}
		return $lines;
	}

	/**
	 * @param list<array{amount: int, rate: array{rate_e6: int, category?: string}}> $parts gross cents and rate, see vatRate()
	 * @return list<array{rate_e6: int, net: int, tax: int, category?: string}>
	 */
	private static function splitRates(array $parts): array {
		return VatSplit::byRate(array_map(static function (array $p): array {
			$split = ExpenseCalculator::split($p['amount'], $p['rate']['rate_e6'], true);
			return $p['rate'] + ['net' => $split['net'], 'tax' => $split['tax']];
		}, $parts));
	}

	/** @return list<string> VAT rates for cash income on that day, the usual one first; "0" is without VAT, "zero" the zero rate */
	private function vatRates(int $companyId, string $date): array {
		$company = $this->companies->find($companyId);
		if (TaxHistory::smallBusinessOn($company, $date)) {
			return ['0'];
		}
		$rates = [];
		$country = $this->countries->get($company->getCountryCode());
		foreach ($country->getVatRates(new DateTimeImmutable($date)) as $rate) {
			if ($rate->category === 'S') {
				$rates[] = $rate->rate;
			}
		}
		$rates = array_values(array_unique([...$rates, '0']));
		// Only where the VAT return tells the zero rate from exempt income
		return $country->getVatReturnField(VatSplit::ZERO_RATED, 0, $company->getCountryCode()) !== null ? [...$rates, self::ZERO_RATE] : $rates;
	}

	/** @return array{rate_e6: int, category?: string} VAT rate of the input; must be given, except by small businesses */
	private function vatRate(Validator $v, string $field, int $companyId, string $date): array {
		$rates = $this->vatRates($companyId, $date);
		if (!$v->has($field)) {
			if ($rates !== ['0']) {
				$v->addError($field, 'Required');
			}
			return ['rate_e6' => 0];
		}
		$zero = $v->string($field) === self::ZERO_RATE;
		$rate = $zero ? 0 : $v->decimalE6($field, true);
		$allowed = $zero ? in_array(self::ZERO_RATE, $rates, true)
			: in_array($rate, array_map(ScaledDecimal::toInt(...), array_diff($rates, [self::ZERO_RATE])), true);
		if ($rate !== null && !$allowed) {
			$v->addError($field, 'This VAT rate does not apply on that day');
		}
		return ['rate_e6' => $rate ?? 0] + ($zero ? ['category' => VatSplit::ZERO_RATED] : []);
	}

	/**
	 * Copies the receipt into the archive (before the transaction, the file
	 * system is not transactional) and makes the entry; the copy goes away
	 * again when the entry is refused.
	 *
	 * @param array<string, mixed> $data see entryInput()
	 * @param callable(array<string, mixed>): CashEntry $record gets the data with fileId and sha256 of the copy
	 */
	private function withReceipt(int $companyId, array $data, callable $record): CashEntry {
		$copy = null;
		if ($data['source'] instanceof File) {
			$extension = pathinfo($data['source']->getName(), PATHINFO_EXTENSION);
			$name = sprintf('%s %s%s', $data['date'], DocumentExportService::fileBase($data['text']), $extension !== '' ? '.' . strtolower($extension) : '');
			$content = $data['source']->getContent();
			$copy = $this->export->storeNew($companyId, 'Kassenbuch', substr($data['date'], 0, 4), $name, $content);
			$data = ['fileId' => (int)$copy->getId(), 'sha256' => hash('sha256', $content)] + $data;
		}
		try {
			return $this->atomic(static fn (): CashEntry => $record($data), $this->db);
		} catch (Throwable $e) {
			$copy?->delete();
			throw $e;
		}
	}

	private function appendEntry(string $userId, int $companyId, array $data): CashEntry {
		$entry = $this->ledger->entry($companyId, $data['date'], $data['type'], $data['amount'], $data['text']);
		$entry->setReceiptNumber($data['receiptNumber']);
		$entry->setTaxes($data['taxes']);
		$entry->setFileId($data['fileId'] ?? null);
		$entry->setFileSha256($data['sha256'] ?? null);
		$entry->setRequestKey($data['requestId'] ?? null);
		return $this->ledger->append($entry, $userId);
	}

	private function appendReversal(string $userId, CashEntry $original, string $date, string $reason): CashEntry {
		$entry = $this->ledger->entry($original->getCompanyId(), $date, $original->getType(), -$original->getAmount(), 'Storno ' . $original->getNumber() . ' ' . $original->getText());
		$entry->setReceiptNumber($original->getReceiptNumber());
		$entry->setTaxes(CashLedger::encodeTaxes(VatSplit::negate($original->taxRows())));
		$entry->setReversesId((int)$original->getId());
		$entry->setReason($reason);
		return $this->ledger->append($entry, $userId);
	}

	/** The entry, if it can still be reversed. */
	private function reversible(int $companyId, int $id): CashEntry {
		/** @var CashEntry $original */
		$original = $this->entries->findInCompany($companyId, $id);
		if ($original->getReversesId() !== null) {
			throw new FinalizationException('cash_reversed', 'A reversal cannot be reversed. Make a new entry instead.');
		}
		if ($this->entries->findReversalOf($companyId, $id) !== null) {
			throw new FinalizationException('cash_reversed', 'This entry has already been reversed.');
		}
		return $original;
	}

	private function reversalDate(CashEntry $original): string {
		return $this->ledger->isClosed($original->getCompanyId(), $original->getEntryDate()) ? $this->ledger->today() : $original->getEntryDate();
	}

	private function reason(mixed $input): string {
		$v = new Validator(['reason' => $input]);
		$reason = $v->string('reason', true, 255);
		$v->throwIfInvalid();
		return (string)$reason;
	}

	/** Whether the expense was reversed by the day it is dated: no cash moved then. */
	private function wasTakenBack(Expense $e): bool {
		$reversal = $this->expenses->findReversalOf($e->getCompanyId(), (int)$e->getId());
		return $reversal !== null && $reversal->getPaidOn() <= $e->getPaidOn();
	}

	/**
	 * Lines of expenses with those of the cash discount, which was not paid.
	 *
	 * @param list<int> $expenseIds
	 * @return array<int, list<ExpenseLine>> by expense
	 */
	private function paidLines(int $companyId, array $expenseIds): array {
		$out = $this->expenseLines->findByExpenses($companyId, $expenseIds);
		$discounts = $this->expenseLines->findDiscounts($companyId);
		foreach ($out as $id => $lines) {
			foreach ($lines as $line) {
				if (isset($discounts[(int)$line->getId()])) {
					$out[$id][] = $discounts[(int)$line->getId()];
				}
			}
		}
		return $out;
	}

	/** Takes over the cash payments and expenses recorded since the start. */
	private function takeOver(CashBook $book, string $userId): void {
		$companyId = $book->getCompanyId();
		$from = $book->getStartDate();
		$until = LocalDate::dayAfter($this->ledger->today());
		/** @var list<array{0: string, 1: int, 2: int, 3: callable(): ?CashEntry}> $moves date, 0 = in / 1 = out, id */
		$moves = [];
		// Later they would count in the reports, but never get into the book
		$ahead = array_filter($this->expenses->findCashBetween($companyId, $until, '9999-12-31'),
			fn (Expense $e): bool => $e->getReversesId() === null && !$this->wasTakenBack($e));
		if ($ahead !== [] || $this->payments->findCashBetween($companyId, $until, '9999-12-31') !== []) {
			throw new FinalizationException('cash_future', 'There are cash payments or cash expenses dated in the future. Correct their date first: delete the payment or reverse the expense, and record it again.');
		}
		foreach ($this->payments->findCashBetween($companyId, $from, $until) as $payment) {
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $payment->getDocumentId());
			$moves[] = [substr($payment->getPaidOn(), 0, 10), CashLedger::paymentAmount($payment, $document) > 0 ? 0 : 1, (int)$payment->getId(),
				fn () => $this->ledger->recordPayment($payment, $document, $userId, false)];
		}
		// A purchase that was taken back by the day it is dated never moved cash
		$expenses = array_values(array_filter($this->expenses->findCashBetween($companyId, $from, $until),
			fn (Expense $e): bool => $e->getReversesId() !== null || !$this->wasTakenBack($e)));
		$lines = $this->paidLines($companyId, array_map(static fn (Expense $e): int => (int)$e->getId(), $expenses));
		foreach ($expenses as $expense) {
			$moves[] = [substr((string)$expense->getPaidOn(), 0, 10), $expense->getGrossTotal() < 0 ? 0 : 1, (int)$expense->getId(),
				fn () => $this->ledger->recordExpense($expense, $lines[(int)$expense->getId()] ?? [], $userId, false,
					$expense->getReversesId() !== null ? 'Vor Beginn des Kassenbuchs storniert' : null)];
		}
		usort($moves, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
		$balance = $book->getOpeningBalance();
		foreach ($moves as [, , , $record]) {
			$balance += $record()?->getAmount() ?? 0;
			if ($balance < 0) {
				throw new FinalizationException('cash_negative', 'With this opening balance the cash payments and expenses already recorded would make the balance negative. Check the opening balance and the start date.');
			}
		}
	}

	/**
	 * Figures of a month.
	 *
	 * @param array<string, CashClosing> $closings
	 * @return array<string, mixed>
	 */
	private function report(CashBook $book, string $month, array $closings): array {
		[$from, $to] = self::monthRange($month);
		$rows = $this->rows($book, $from, $to);
		$closing = $closings[$month] ?? null;
		$reversed = array_flip($this->entries->reversedIds($book->getCompanyId()));
		return $rows + [
			'counts' => array_map(fn (CashCount $c): array => $this->countNow($book, $c, isset($reversed[$c->getEntryId() ?? 0])),
				$this->counts->findBetween($book->getCompanyId(), $from, $to)),
			// Closed months: do entries and carry-over still match what was closed?
			'intact' => $rows['entriesIntact'] && ($closing === null || (
				hash_equals($closing->getContentHash(), $this->closingHash($closing))
				&& $closing->getPrevHash() === ($closings[self::monthBefore($month)] ?? null)?->getContentHash()
				&& $closing->getOpeningBalance() === $rows['opening'] && $closing->getClosingBalance() === $rows['closingBalance']
			)),
		];
	}

	/**
	 * A count compared with the book as it is now: entries may have been added
	 * since. "balance" is that of the book at the end of the day, "open" the
	 * difference that is still neither booked nor explained, "movedAfter" the
	 * ids of the entries that moved cash after the count.
	 *
	 * @return array<string, mixed>
	 */
	private function countNow(CashBook $book, CashCount $c, bool $reversed = false): array {
		$balance = $this->ledger->balance($book, $c->getCountedOn());
		// An earlier day is over at the count: what is dated there was missing in the book
		$later = array_values(array_filter($this->recordedAfter($c, $balance), static fn (CashEntry $e): bool => $e->getEntryDate() === $c->getCountedOn()));
		// Taking back the booked difference moves no cash, it opens the difference again
		$movements = array_values(array_filter($later, static fn (CashEntry $e): bool => $c->getEntryId() === null || $e->getReversesId() !== $c->getEntryId()));
		$after = CountedEntries::movedAfter($c->getCounted() - $balance + CountedEntries::sum($movements), $movements);
		$open = $c->getCounted() - $balance + CountedEntries::sum($after);
		if ($reversed && count($movements) === count($later)) {
			// Taken back on a later day
			$open += $c->getDifference();
		}
		return self::countJson($c, $reversed) + ['balance' => $balance, 'open' => $open, 'movedAfter' => array_map(static fn (CashEntry $e): int => (int)$e->getId(), $after)];
	}

	/**
	 * Entries up to the day of the count that were recorded after it.
	 *
	 * @param int $balance balance at the end of that day as it is now
	 * @return list<CashEntry>
	 */
	private function recordedAfter(CashCount $c, int $balance): array {
		$since = $this->entries->findRecordedSince($c->getCompanyId(), $c->getCountedOn(), $c->getCreatedAt());
		if ($c->getEntryId() !== null) {
			// The count has booked an entry itself, which marks its place
			return array_values(array_filter($since, static fn (CashEntry $e): bool => (int)$e->getId() > $c->getEntryId()));
		}
		// Recorded in the same second: the count came where the book had the balance it was compared with
		$balance -= CountedEntries::sum($since);
		$before = 0;
		foreach ($since as $i => $e) {
			if ($e->getCreatedAt() !== $c->getCreatedAt()) {
				break;
			}
			$balance += $e->getAmount();
			if ($balance === $c->getExpected()) {
				$before = $i + 1;
			}
		}
		return array_slice($since, $before);
	}

	/**
	 * Entries in [from, to) with the balance after each and the totals.
	 *
	 * @return array{opening: int, income: int, expenses: int, closingBalance: int, entries: list<array<string, mixed>>, taxes: list<array<string, mixed>>, categories: list<array{category: string, type: string, label: string, count: int, in: int, out: int}>, entriesIntact: bool}
	 */
	private function rows(CashBook $book, string $from, string $to): array {
		$companyId = $book->getCompanyId();
		$reversed = array_flip($this->entries->reversedIds($companyId));
		$opening = $book->getOpeningBalance() + $this->entries->sumBefore($companyId, $from);
		$balance = $opening;
		$income = $expenses = 0;
		$intact = true;
		$entries = [];
		// The receipt of a purchase is kept with its expense
		$withReceipt = [];
		$purchases = [];
		$today = $this->ledger->today();
		foreach ($this->expenses->findCashBetween($companyId, $from, $to) as $expense) {
			$purchases[(int)$expense->getId()] = $expense;
			if ($expense->getFileId() !== null) {
				$withReceipt[(int)$expense->getId()] = true;
			}
		}
		$taxes = ['in' => [], 'out' => []];
		$found = $this->entries->findBetween($companyId, $from, $to);
		$expenseLines = $this->paidLines($companyId, array_values(array_filter(array_map(static fn (CashEntry $e): ?int => $e->getExpenseId(), $found))));
		$categories = [];
		foreach ($found as $entry) {
			$balance += $entry->getAmount();
			$row = self::entryJson($entry, $balance, isset($reversed[(int)$entry->getId()]));
			$row['hasReceipt'] = $row['hasFile'] || isset($withReceipt[$entry->getExpenseId() ?? 0]);
			// First day a reversal may have, see ExpenseService::reverse()
			$purchase = $purchases[$entry->getExpenseId() ?? 0] ?? null;
			$row['reversibleFrom'] = $purchase !== null ? ExpenseService::reversibleFrom($purchase, $today) : $row['date'];
			// Its input tax belongs to the receipt date
			$row['taxDate'] = $purchase?->taxDate() ?? $row['date'];
			if ($row['direction'] === 'in') {
				$income += $entry->getAmount();
			} else {
				$expenses -= $entry->getAmount();
			}
			// VAT by what it belongs to: a refund lowers that of the purchases, a refunded credit note that of the sales
			$side = [CashTypes::EXPENSE => 'out', CashTypes::PAYMENT => 'in'][$entry->getType()] ?? $row['direction'];
			array_push($taxes[$side], ...$entry->taxRows());
			$parts = self::categoryAmounts($entry, $expenseLines[$entry->getExpenseId() ?? 0] ?? []);
			$row['categories'] = array_keys($parts);
			foreach ($parts as $key => $amount) {
				$categories[$key] ??= ['category' => $key, 'type' => $entry->getType(), 'label' => self::categoryLabel($key), 'count' => 0, 'in' => 0, 'out' => 0];
				$categories[$key]['count']++;
				$categories[$key][$row['direction']] += $row['direction'] === 'in' ? $amount : -$amount;
			}
			$intact = $intact && hash_equals($entry->getContentHash(), CashLedger::contentHash($entry));
			$entries[] = $row;
		}
		$order = array_flip([CashTypes::INCOME, CashTypes::PAYMENT, ...array_keys(ExpenseCategories::LABELS), CashTypes::EXPENSE]);
		uksort($categories, static fn (string $a, string $b): int => [$order[$a] ?? 99, $a] <=> [$order[$b] ?? 99, $b]);
		$summary = [];
		foreach ($taxes as $direction => $list) {
			foreach (VatSplit::byRate($direction === 'in' ? $list : VatSplit::negate($list)) as $row) {
				$summary[] = ['direction' => $direction, 'rateE6' => $row['rate_e6'], 'net' => $row['net'], 'tax' => $row['tax']] + array_intersect_key($row, ['category' => 1]);
			}
		}
		return [
			'opening' => $opening, 'income' => $income, 'expenses' => $expenses, 'closingBalance' => $balance,
			'entries' => $entries, 'taxes' => $summary, 'categories' => array_values($categories), 'entriesIntact' => $intact,
		];
	}

	/**
	 * What the money of an entry was for: the categories of an expense,
	 * otherwise the type of the entry.
	 *
	 * @param list<ExpenseLine> $lines lines of its expense
	 * @return array<string, int> signed cents by category or type; they add up to the amount of the entry
	 */
	private static function categoryAmounts(CashEntry $entry, array $lines): array {
		$amounts = [];
		foreach ($lines as $line) {
			$amounts[$line->getCategory()] = ($amounts[$line->getCategory()] ?? 0) - $line->getNet() - $line->getTax();
		}
		return $amounts !== [] && array_sum($amounts) === $entry->getAmount() ? $amounts : [$entry->getType() => $entry->getAmount()];
	}

	private static function categoryLabel(string $key): string {
		return $key === CashTypes::PAYMENT ? 'Rechnungen und Gutschriften' : CashTypes::LABELS[$key] ?? ExpenseCategories::label($key);
	}

	/** Hash over the entries of the month and the hash of the month before. */
	private function closingHash(CashClosing $closing): string {
		[$from, $to] = self::monthRange($closing->getMonth());
		return CanonicalJson::hash([
			'month' => $closing->getMonth(), 'opening' => $closing->getOpeningBalance(), 'income' => $closing->getIncome(),
			'expenses' => $closing->getExpenses(), 'closing' => $closing->getClosingBalance(), 'prev_hash' => $closing->getPrevHash(),
			'entries' => array_map(static fn (CashEntry $e): string => $e->getContentHash(), $this->entries->findBetween($closing->getCompanyId(), $from, $to)),
		]);
	}

	private function archive(string $userId, CashBook $book, CashClosing $closing): File {
		$companyId = $book->getCompanyId();
		$content = $this->renderPdf($book, $closing->getMonth(), $closing);
		$file = $this->export->storeNew($companyId, 'Kassenbuch', substr($closing->getMonth(), 0, 4), 'Kassenbuch-' . $closing->getMonth() . '.pdf', $content);
		$this->atomic(function () use ($userId, $companyId, $closing, $file, $content): void {
			$closing->setPdfFileId((int)$file->getId());
			$closing->setPdfSha256(hash('sha256', $content));
			$this->closings->update($closing);
			$this->audit->record($companyId, $userId, 'cash_closing', (int)$closing->getId(), 'export', [
				'pdf_file_id' => $file->getId(), 'pdf_sha256' => hash('sha256', $content),
			]);
		}, $this->db);
		return $file;
	}

	private function renderPdf(CashBook $book, string $month, ?CashClosing $closing): string {
		return $this->pdf->render(
			$this->companies->find($book->getCompanyId()), $month,
			$this->report($book, $month, $this->closings->findByMonth($book->getCompanyId())) + ['complete' => $this->ledger->isComplete($book->getCompanyId())],
			$closing !== null ? self::closingJson($closing) : null,
		);
	}

	private function requireBook(int $companyId): CashBook {
		return $this->books->findOfCompany($companyId)
			?? throw new FinalizationException('cash_book', 'The company has no cash book yet. Start it first.');
	}

	/** @return list<string> all months of the book up to the current one */
	private function monthList(CashBook $book): array {
		$months = [];
		$end = substr($this->ledger->today(), 0, 7);
		for ($m = substr($book->getStartDate(), 0, 7); $m <= $end; $m = self::monthAfter($m)) {
			$months[] = $m;
		}
		return $months;
	}

	private function assertMonth(CashBook $book, string $month): void {
		if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
			throw new ValidationException(['month' => 'Invalid value']);
		}
		if ($month < substr($book->getStartDate(), 0, 7) || $month > substr($this->ledger->today(), 0, 7)) {
			throw new ValidationException(['month' => 'Out of range']);
		}
	}

	/** @param array<string, CashClosing> $closings oldest first */
	private function nextToClose(CashBook $book, array $closings): string {
		return $closings === [] ? substr($book->getStartDate(), 0, 7) : self::monthAfter((string)array_key_last($closings));
	}

	private function checkDate(Validator $v, string $field, string $date): void {
		if (!LocalDate::isDate($date)) {
			$v->addError($field, 'Invalid date');
		}
	}

	private function checkEntryDate(Validator $v, string $field, string $date, CashBook $book): void {
		$this->checkDate($v, $field, $date);
		if (isset($v->errors()[$field])) {
			return;
		}
		if ($date < $book->getStartDate()) {
			$v->addError($field, 'Before the start of the cash book');
		} elseif ($date > $this->ledger->today()) {
			$v->addError($field, 'Must not be in the future');
		}
	}

	/** @return ?array<int, int> cents => pieces, only those counted */
	private function denominations(Validator $v, mixed $input): ?array {
		if ($input === null || $input === [] || $input === '') {
			return null;
		}
		$pieces = [];
		foreach (is_array($input) ? $input : ['' => ''] as $value => $number) {
			$valid = in_array($value, self::DENOMINATIONS, true) && is_numeric($number) && (int)$number == $number && $number >= 0 && $number <= 100000;
			if (!$valid) {
				$v->addError('denominations', 'Invalid value');
				return null;
			}
			if ((int)$number > 0) {
				$pieces[(int)$value] = (int)$number;
			}
		}
		krsort($pieces);
		return $pieces;
	}

	/** @return array<string, mixed> */
	private function entryWithBalance(CashBook $book, CashEntry $entry): array {
		$day = $this->rows($book, $entry->getEntryDate(), LocalDate::dayAfter($entry->getEntryDate()))['entries'];
		return array_column($day, null, 'id')[(int)$entry->getId()];
	}

	/** @return array<string, mixed> */
	private static function entryJson(CashEntry $e, int $balance, bool $reversed): array {
		$isReversal = $e->getReversesId() !== null;
		return [
			'id' => (int)$e->getId(), 'number' => $e->getNumber(), 'date' => $e->getEntryDate(), 'type' => $e->getType(), 'text' => $e->getText(),
			'receiptNumber' => $e->getReceiptNumber(), 'amount' => $e->getAmount(),
			// A reversal is shown in the column of the entry it takes back, with a minus
			'direction' => ($e->getAmount() > 0) !== $isReversal ? 'in' : 'out',
			'balance' => $balance,
			'taxes' => array_map(static fn (array $r): array => ['rateE6' => $r['rate_e6'], 'net' => $r['net'], 'tax' => $r['tax']] + array_intersect_key($r, ['category' => 1]), $e->taxRows()),
			'documentId' => $e->getDocumentId(), 'expenseId' => $e->getExpenseId(), 'reversesId' => $e->getReversesId(), 'reversed' => $reversed, 'reason' => $e->getReason(),
			'hasFile' => $e->getFileId() !== null, 'createdBy' => $e->getCreatedBy(), 'createdAt' => $e->getCreatedAt(), 'contentHash' => $e->getContentHash(), 'fileSha256' => $e->getFileSha256(),
		];
	}

	/** @return array<string, mixed> */
	private static function countJson(CashCount $c, bool $reversed = false): array {
		return [
			'id' => (int)$c->getId(), 'date' => $c->getCountedOn(), 'counted' => $c->getCounted(), 'expected' => $c->getExpected(),
			'difference' => $c->getDifference(), 'reversed' => $reversed, 'booked' => $c->getEntryId() !== null, 'entryId' => $c->getEntryId(), 'note' => $c->getNote(),
			'denominations' => $c->getDenominations() !== null ? (object)json_decode($c->getDenominations(), true) : null,
			'createdBy' => $c->getCreatedBy(), 'createdAt' => $c->getCreatedAt(),
		];
	}

	/** @return array<string, mixed> */
	private static function closingJson(CashClosing $c): array {
		return ['closedBy' => $c->getCreatedBy(), 'closedAt' => $c->getCreatedAt(), 'closingBalance' => $c->getClosingBalance(), 'contentHash' => $c->getContentHash(), 'archived' => $c->getPdfFileId() !== null];
	}

	/** @return array{0: string, 1: string} first day, day after the last day */
	private static function monthRange(string $month): array {
		return [$month . '-01', self::monthAfter($month) . '-01'];
	}

	private static function monthAfter(string $month): string {
		return (new DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m');
	}

	private static function monthBefore(string $month): string {
		return (new DateTimeImmutable($month . '-01'))->modify('-1 month')->format('Y-m');
	}
}
