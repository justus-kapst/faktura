<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\BankEntry;
use OCA\Faktura\Db\BankEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\FixedCost;
use OCA\Faktura\Db\FixedCostMapper;
use OCA\Faktura\Db\Payment;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ForbiddenException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\ExpenseCalculator;
use OCA\Faktura\Expense\ExpenseCategories;
use OCA\Faktura\FixedCost\Contract;
use OCA\Faktura\FixedCost\FixedCostMatcher;
use OCA\Faktura\FixedCost\SuggestionFinder;
use OCA\Faktura\Inbox\InboxRules;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Recurring\Schedule;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/**
 * Fixed costs: recurring expenses such as a phone contract or a mailbox
 * service (docs/fixed-costs.md).
 *
 * - The background job creates one expense draft per period on its due
 *   day, marked "receipt missing" (state "missing").
 * - A receipt arriving through the receipt inbox or an upload is attached to
 *   the open draft of its fixed cost. When the amount fits, the draft is
 *   booked at once (on the due day if that is still ahead); otherwise it
 *   stays a draft (state "review") and the user is notified.
 * - A bank debit of the fixed cost is linked to its expense; a draft takes
 *   the debit's date as payment date.
 * - Portal receipts: an info mail of the supplier becomes a reminder to
 *   fetch the invoice. Contract end and notice period give reminders too.
 *
 * - Without an invoice per period (rent), the contract or a standing invoice
 *   is the receipt of every period, which is booked on its due day.
 *
 * Nothing is ever booked without a receipt.
 */
class FixedCostService {
	use TTransactional;

	public const STATE_MISSING = 'missing';
	public const STATE_READY = 'ready';
	public const STATE_REVIEW = 'review';
	public const MAX_LINES = 20;
	/** Periods caught up per fixed cost and run */
	private const MAX_CATCH_UP = 12;
	/** A receipt or debit may come this many days before the due day */
	private const EARLY_DAYS = 45;
	private const PAUSED = 'Paused: the user who saved this fixed cost is no longer a member of the company.';
	/** A debit or receipt belongs to the period whose due day is at most this far away */
	private const DEBIT_DAYS = 25;
	/** Day of the month for the "receipts missing" reminder, before the VAT return deadline */
	private const DIGEST_DAY = ['AT' => 8, 'DE' => 3];
	private const CONFIG_DISMISSED = 'fixed_cost_dismissed_';
	private const CONFIG_DIGEST = 'fixed_cost_digest_';

	public function __construct(
		private FixedCostMapper $fixedCosts,
		private ExpenseMapper $expenses,
		private BankEntryMapper $bankEntries,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private ExpenseService $expenseService,
		private AuditLogService $audit,
		private INotificationManager $notifications,
		private IAppConfig $config,
		private IRootFolder $rootFolder,
		private ITimeFactory $time,
		private IDBConnection $db,
		private LoggerInterface $logger,
		private VehicleService $vehicles,
		private CountryRegistry $countries,
		private CompanyUserMapper $memberships,
		private DocumentExportService $export,
	) {
	}

	// ------------------------------------------------------------------
	// Templates

	/** @return list<array<string, mixed>> */
	public function list(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return array_map(fn (FixedCost $fc) => $this->present($fc), $this->fixedCosts->findAllInCompany($companyId));
	}

	/** @return array<string, mixed> */
	public function get(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		return $this->present($this->fixedCosts->findInCompany($companyId, $id));
	}

	/** @param array<string, mixed> $input */
	public function create(string $userId, int $companyId, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		$fc = new FixedCost();
		$fc->setCompanyId($companyId);
		$this->apply($fc, $input);
		$this->storeContract($userId, $fc, $input);
		return $this->atomic(function () use ($userId, $companyId, $fc): array {
			$now = $this->time->getTime();
			$fc->setRunAs($userId);
			$fc->setCreatedAt($now);
			$fc->setUpdatedAt($now);
			$fc = $this->fixedCosts->insert($fc);
			$this->audit->record($companyId, $userId, 'fixed_cost', (int)$fc->getId(), 'create', ['name' => $fc->getName(), 'gross' => $fc->getGrossTotal()] + self::auditedContract($fc));
			return $this->present($fc);
		}, $this->db);
	}

	/** @param array<string, mixed> $input */
	public function update(string $userId, int $companyId, int $id, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		return $this->atomic(function () use ($userId, $companyId, $id, $input): array {
			// The same order as the job, so they wait for each other instead of blocking
			$this->audit->lock($companyId);
			/** @var FixedCost $fc */
			$fc = $this->fixedCosts->findInCompany($companyId, $id);
			$skipped = $this->apply($fc, $input);
			$this->storeContract($userId, $fc, $input);
			// The user who last saved it creates and books the expenses
			$fc->setRunAs($userId);
			if ($fc->getActive()) {
				$fc->setLastError(null);
			}
			$fc->setUpdatedAt($this->time->getTime());
			$fc = $this->fixedCosts->update($fc);
			$this->audit->record($companyId, $userId, 'fixed_cost', $id, 'update', ['name' => $fc->getName(), 'gross' => $fc->getGrossTotal()] + self::auditedContract($fc));
			return ['skipped' => $skipped] + $this->present($fc);
		}, $this->db);
	}

	/** Deletes the template; expenses created from it stay (drafts too). */
	public function delete(string $userId, int $companyId, int $id): void {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($userId, $companyId, $id): void {
			$this->audit->lock($companyId);
			/** @var FixedCost $fc */
			$fc = $this->fixedCosts->findInCompany($companyId, $id);
			$this->fixedCosts->delete($fc);
			$this->audit->record($companyId, $userId, 'fixed_cost', $id, 'delete', ['name' => $fc->getName()]);
		}, $this->db);
	}

	/**
	 * Fixed-cost drafts still waiting for their receipt, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function missingReceipts(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$names = [];
		foreach ($this->fixedCosts->findAllInCompany($companyId) as $fc) {
			$names[(int)$fc->getId()] = ['name' => $fc->getName(), 'receiptVia' => $fc->getReceiptVia(), 'portalUrl' => $fc->getPortalUrl()];
		}
		$out = [];
		foreach ($this->expenses->findFixedCostDrafts($companyId) as $e) {
			if ($e->getFileId() !== null) {
				continue;
			}
			$out[] = $e->jsonSerialize() + ['fixedCost' => $names[(int)$e->getFixedCostId()] ?? null];
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Background job

	/**
	 * Creates the drafts of all due periods, books drafts whose receipt is
	 * in and whose due day has come, and sends the reminders.
	 *
	 * @param ?int $companyId only this company (tests); null for all
	 * @return array{created: int, booked: int}
	 */
	public function runDue(?DateTimeImmutable $today = null, ?int $companyId = null): array {
		$today ??= new DateTimeImmutable(LocalDate::today($this->time));
		$day = $today->format('Y-m-d');
		$created = 0;
		foreach ($this->fixedCosts->findDue($day, $companyId) as $fc) {
			try {
				for ($i = 0; $i < self::MAX_CATCH_UP; $i++) {
					if ($this->createNext($fc->getCompanyId(), (int)$fc->getId(), $day) === null) {
						break;
					}
					$created++;
				}
			} catch (\Throwable $e) {
				// One broken fixed cost must not stop the others; the next run tries it again
				$this->logger->error('Fixed costs: could not create a draft', ['exception' => $e, 'fixedCost' => $fc->getId()]);
				$this->fail($fc->getCompanyId(), (int)$fc->getId(), 'The draft of the due period could not be created. It is tried again every hour; details are in the Nextcloud log.', false);
			}
		}
		$booked = 0;
		foreach ($this->expenses->findReadyFixedCostDrafts($day, $companyId) as $expense) {
			if ($this->tryBook($expense)) {
				$booked++;
			}
		}
		$this->contractReminders($today, $companyId);
		$this->missingDigest($today, $companyId);
		return ['created' => $created, 'booked' => $booked];
	}

	/**
	 * Creates the draft of the next period of a fixed cost, if it is due on
	 * or before $until. The fixed cost is advanced in the same transaction,
	 * so a period never gets two drafts.
	 */
	private function createNext(int $companyId, int $id, string $until): ?Expense {
		try {
			// Before the transaction: attachReceipt() has one open, which an exception inside would spoil
			$this->access->requireEditor($this->fixedCosts->findInCompany($companyId, $id)->getRunAs(), $companyId);
			return $this->atomic(function () use ($companyId, $id, $until): ?Expense {
				$this->audit->lock($companyId);
				/** @var FixedCost $fc */
				$fc = $this->fixedCosts->findInCompany($companyId, $id);
				$next = $fc->upcoming();
				if (!$fc->getActive() || $next === null || $next > $until) {
					return null;
				}
				$expense = $this->createPeriod($fc, $next);
				$start = new DateTimeImmutable(substr($fc->getStartDate(), 0, 10));
				$following = Schedule::next($start, $fc->getFrequency(), new DateTimeImmutable($next))->format('Y-m-d');
				$fc->setNextDate($following);
				$fc->setLastRunAt($this->time->getTime());
				$fc->setLastError(null);
				$this->fixedCosts->update($fc);
				return $expense;
			}, $this->db);
		} catch (ForbiddenException|DoesNotExistException) {
			$this->fail($companyId, $id, self::PAUSED, true);
			return null;
		}
	}

	/** The draft of one period (inside the caller's transaction). */
	private function createPeriod(FixedCost $fc, string $due): Expense {
		$companyId = $fc->getCompanyId();
		$country = $this->companies->find($companyId)->getCountryCode();
		$start = new DateTimeImmutable(substr($fc->getStartDate(), 0, 10));
		[$from, $to] = Schedule::period($start, $fc->getFrequency(), new DateTimeImmutable($due));
		$lines = [];
		foreach ($fc->lines() as $line) {
			$line['description'] = Schedule::fill($line['description'] ?? null, $from, $to, 'de', $country);
			$lines[] = $line;
		}
		$expense = $this->expenseService->createDraft($companyId, $fc->getRunAs(), [
			'supplierName' => $fc->getSupplierName(), 'supplierVatId' => $fc->getSupplierVatId(), 'supplierCountry' => $fc->getSupplierCountry(),
			'paidOn' => $due, 'paymentMethod' => $fc->getPaymentMethod(), 'amountsAreGross' => (bool)$fc->getAmountsAreGross(),
			'note' => Schedule::fill($fc->getName() . ' {period}', $from, $to, 'de', $country), 'lines' => $lines,
		]);
		$expense->setFixedCostId((int)$fc->getId());
		$expense->setFixedCostDue($due);
		$expense->setFixedCostState(self::STATE_MISSING);
		if ($fc->getReceiptVia() === 'contract') {
			$expense->setFileId($fc->getContractFileId());
			$expense->setReceiptNumber(($fc->getContractNumber() ?? 'Dauerrechnung') . ' ' . $from->format('m/Y'));
			$expense->setReceiptDate($due);
			$expense->setFixedCostState($fc->getContractFileId() !== null ? self::STATE_READY : self::STATE_MISSING);
		}
		$expense = $this->expenses->update($expense);
		$this->audit->record($companyId, $fc->getRunAs(), 'fixed_cost', (int)$fc->getId(), 'run', ['expense_id' => $expense->getId(), 'due' => $due]);
		if ($fc->getReceiptVia() === 'paper') {
			$this->notify($fc->getRunAs(), 'fixed_cost_fetch', 'fixed_cost_period', $expense->getId() . '', ['name' => $fc->getName(), 'company' => $companyId, 'expense' => $expense->getId()]);
		}
		return $expense;
	}

	/** Books a ready draft; a problem turns it into a draft to review. */
	private function tryBook(Expense $expense, ?string $asUser = null): bool {
		$companyId = $expense->getCompanyId();
		try {
			/** @var FixedCost $fc */
			$fc = $this->fixedCosts->findInCompany($companyId, (int)$expense->getFixedCostId());
		} catch (DoesNotExistException) {
			$fc = null;
		}
		$userId = $asUser ?? $fc?->getRunAs() ?? (string)$expense->getCreatedBy();
		try {
			$this->expenseService->book($userId, $companyId, (int)$expense->getId());
			return true;
		} catch (\Throwable $e) {
			try {
				if ($this->expenses->findInCompany($companyId, (int)$expense->getId())->getStatus() !== 'draft') {
					// Booked by somebody else at the same moment: nothing to check
					return false;
				}
			} catch (DoesNotExistException) {
				return false;
			}
			if (!$e instanceof FinalizationException && !$e instanceof ValidationException && !$e instanceof ForbiddenException) {
				$this->logger->error('Fixed costs: could not book a draft', ['exception' => $e, 'expense' => $expense->getId()]);
			}
			$this->setState($expense, self::STATE_REVIEW);
			$this->notify($userId, 'fixed_cost_review', 'fixed_cost_expense', (string)$expense->getId(), [
				'name' => $fc?->getName() ?? $expense->getSupplierName(), 'reason' => 'book_failed', 'company' => $companyId, 'expense' => $expense->getId(),
			]);
			return false;
		}
	}

	// ------------------------------------------------------------------
	// Receipts

	/**
	 * Attaches a receipt to the open draft of the fixed cost it belongs to
	 * and books it when everything fits. Returns null when the receipt is
	 * not one of a fixed cost (the caller creates an ordinary draft).
	 *
	 * @param ?array<string, mixed> $suggestion of ReceiptScanService (with "text" for PDFs)
	 * @param list<string> $origin mail sender and subject, if it came by mail
	 * @return ?array{expense: Expense, fixedCost: string, booked: bool, state: string, reasons: list<string>}
	 */
	public function attachReceipt(string $userId, int $companyId, File $file, ?array $suggestion, array $origin = [], ?string $note = null): ?array {
		// With a contract as receipt every period has its own already: anything else is an expense of its own
		$candidates = array_values(array_filter($this->fixedCosts->findActive($companyId), static fn (FixedCost $fc): bool => $fc->getReceiptVia() !== 'contract'));
		if ($candidates === []) {
			return null;
		}
		$total = self::cents($suggestion['total'] ?? null);
		$texts = array_values(array_filter([
			$suggestion['supplierName'] ?? null, $file->getName(), ...$origin, $suggestion['text'] ?? null,
		], static fn ($t) => is_string($t) && $t !== ''));
		$fc = FixedCostMatcher::forReceipt($candidates, $suggestion['supplierVatId'] ?? null, $texts, $total);
		if ($fc === null) {
			return null;
		}
		$path = $this->rootFolder->getUserFolder($userId)->getRelativePath($file->getPath());
		if ($path === null) {
			return null;
		}
		$issueDate = is_string($suggestion['issueDate'] ?? null) ? $suggestion['issueDate'] : null;
		$today = LocalDate::today($this->time);
		// One transaction with the lock first: two receipts at once must not take the same draft
		$attached = $this->atomic(function () use ($userId, $companyId, $fc, $suggestion, $issueDate, $today, $total, $path, $note): ?array {
			$this->audit->lock($companyId);
			if (in_array('credit_note', $suggestion['warnings'] ?? [], true) || $this->isSecondCopy($fc, $suggestion['invoiceNumber'] ?? null, $issueDate)) {
				// Must not take the place of the invoice of another period
				return null;
			}
			$expense = $this->openPeriod($fc, $issueDate ?? $today, $today);
			if ($expense === null) {
				return null;
			}
			// The template's lines stay; a variable amount replaces the amount of its single line
			$input = $this->expenseInput($fc, $expense, $this->expenseService->get($userId, $companyId, (int)$expense->getId())['lines']);
			$reasons = self::doubts($fc, $suggestion ?? []);
			$previous = $this->previousGross($fc, (int)$expense->getId());
			if ($total === null) {
				$reasons[] = 'amount_unknown';
			} elseif ($total !== $expense->getGrossTotal()) {
				if ($fc->getVariableAmount() && count($input['lines']) === 1) {
					$input['lines'][0]['amount'] = ScaledDecimal::toString($total * 10000);
					$input['amountsAreGross'] = true;
				} else {
					$reasons[] = 'amount_differs';
				}
			}
			if ($issueDate === null) {
				$reasons[] = 'date_unknown';
			} elseif ($this->isTaken($fc, $expense, $issueDate)) {
				$reasons[] = 'period_taken';
			}
			$input['filePath'] = $path;
			$input['receiptDate'] = $issueDate;
			$input['receiptNumber'] = is_string($suggestion['invoiceNumber'] ?? null) ? mb_substr($suggestion['invoiceNumber'], 0, 64) : null;
			if ($input['receiptNumber'] === null) {
				// Without a number nobody can tell a second copy of the same invoice
				$reasons[] = 'number_unknown';
			}
			$input['supplierVatId'] = $input['supplierVatId'] ?? ($suggestion['supplierVatId'] ?? null);
			if ($note !== null && $note !== '') {
				$input['note'] = mb_substr(trim(($input['note'] ?? '') . "\n" . $note), 0, 4000);
			}
			try {
				$expense = $this->expenseService->update($userId, $companyId, (int)$expense->getId(), $input);
			} catch (ValidationException) {
				// Keep the receipt at least: attach it without the receipt's data
				$input['receiptDate'] = $input['receiptNumber'] = null;
				$expense = $this->expenseService->update($userId, $companyId, (int)$expense->getId(), $input);
				$reasons[] = 'date_unknown';
			}
			return [$this->setState($expense, $reasons === [] ? self::STATE_READY : self::STATE_REVIEW), $reasons, $previous];
		}, $this->db);
		if ($attached === null) {
			return null;
		}
		/** @var Expense $expense */
		[$expense, $reasons, $previous] = $attached;
		$state = (string)$expense->getFixedCostState();

		$params = ['name' => $fc->getName(), 'company' => $companyId, 'expense' => $expense->getId(), 'amount' => $total, 'expected' => $fc->getGrossTotal()];
		if ($state === self::STATE_REVIEW) {
			$this->notify($fc->getRunAs(), 'fixed_cost_review', 'fixed_cost_expense', (string)$expense->getId(), $params + ['reason' => $reasons[0]]);
		} elseif ($previous !== null && $total !== null && $previous !== $total) {
			// Variable amount: say when the price changed against the last period
			$this->notify($fc->getRunAs(), 'fixed_cost_price', 'fixed_cost_expense', (string)$expense->getId(), $params + ['previous' => $previous]);
		}
		$booked = false;
		if ($state === self::STATE_READY && $expense->getPaidOn() !== null && substr($expense->getPaidOn(), 0, 10) <= $today) {
			$this->tryBook($expense, $userId);
			$expense = $this->expenses->findInCompany($companyId, (int)$expense->getId());
			$booked = $expense->getStatus() === 'booked';
		}
		return ['expense' => $expense, 'fixedCost' => $fc->getName(), 'booked' => $booked, 'state' => (string)$expense->getFixedCostState(), 'reasons' => $reasons];
	}

	/** The same receipt again; the number alone does not tell, some suppliers print the contract number there. */
	private function isSecondCopy(FixedCost $fc, mixed $number, ?string $issueDate): bool {
		if (!is_string($number) || $number === '' || $issueDate === null) {
			return false;
		}
		foreach ($this->expenses->findByFixedCost($fc->getCompanyId(), (int)$fc->getId()) as $e) {
			if ($e->getReceiptNumber() === mb_substr($number, 0, 64) && substr((string)$e->getReceiptDate(), 0, 10) === $issueDate) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a period closer to the date has its receipt already, e.g.
	 * because this is a corrected invoice. Not if the supplier always writes
	 * the invoices that long before or after the due day.
	 */
	private function isTaken(FixedCost $fc, Expense $chosen, string $date): bool {
		$offset = static fn (string $day, ?string $due): int
			=> (int)(new DateTimeImmutable(substr((string)$due, 0, 10)))->diff(new DateTimeImmutable(substr($day, 0, 10)))->format('%r%a');
		$new = $offset($date, $chosen->getFixedCostDue());
		foreach ($this->expenses->findByFixedCost($fc->getCompanyId(), (int)$fc->getId()) as $e) {
			if ($e->getFileId() !== null && $e->getFixedCostDue() !== null && $e->getReversesId() === null
				&& abs($offset($date, $e->getFixedCostDue())) < abs($new)
				&& ($e->getReceiptDate() === null || abs($offset($e->getReceiptDate(), $e->getFixedCostDue()) - $new) > 7)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Why a person has to look at the receipt before it is booked: every
	 * warning of the reader, and VAT rates the template does not have.
	 *
	 * @param array<string, mixed> $suggestion
	 * @return list<string>
	 */
	private static function doubts(FixedCost $fc, array $suggestion): array {
		$rates = static fn (array $lines): array => array_values(array_unique(array_map(static fn (array $l): float => (float)($l['vatRate'] ?? 0), $lines)));
		$expected = $rates($fc->lines());
		$found = $rates($suggestion['lines'] ?? []);
		$warnings = $suggestion['warnings'] ?? [];
		// "no_total" is reported as amount_unknown
		$known = ['guessed', 'learned', 'no_total'];
		if (count($expected) > 1) {
			$known[] = 'several_rates';
		}
		$reasons = array_values(array_diff($warnings, $known));
		if (in_array('guessed', $warnings, true)) {
			// 0 only says that no rate was recognised
			$found = array_values(array_filter($found));
		}
		sort($expected);
		sort($found);
		// A template without VAT claims none back, whatever the receipt says
		if ($reasons === [] && $found !== [] && array_filter($expected) !== [] && $found !== $expected) {
			$reasons[] = 'vat_differs';
		}
		return $reasons;
	}

	/**
	 * The open draft without a receipt closest to $date; when there is none,
	 * the next period's draft is created early, if it is due soon. Null when
	 * the receipt is too far from every period, e.g. an invoice of last year.
	 */
	private function openPeriod(FixedCost $fc, string $date, string $today): ?Expense {
		$best = null;
		$bestDistance = PHP_INT_MAX;
		foreach ($this->expenses->findByFixedCost($fc->getCompanyId(), (int)$fc->getId(), 'draft') as $e) {
			if ($e->getFileId() !== null || $e->getFixedCostDue() === null) {
				continue;
			}
			$distance = self::days($date, $e->getFixedCostDue());
			if ($distance <= self::DEBIT_DAYS && $distance < $bestDistance) {
				[$best, $bestDistance] = [$e, $distance];
			}
		}
		if ($best !== null) {
			return $best;
		}
		// Read again: another receipt may have opened a period meanwhile
		$next = $this->fixedCosts->findInCompany($fc->getCompanyId(), (int)$fc->getId())->upcoming();
		if ($next === null || self::days($date, $next) > self::DEBIT_DAYS || ($next > $today && self::days($today, $next) > self::EARLY_DAYS)) {
			return null;
		}
		return $this->createNext($fc->getCompanyId(), (int)$fc->getId(), $next);
	}

	/**
	 * Input for ExpenseService::update() that keeps the draft as it is:
	 * the template's amounts (recalculating stored net amounts could move
	 * the total by a cent) with the period's line texts.
	 *
	 * @param list<\OCA\Faktura\Db\ExpenseLine> $current
	 * @return array<string, mixed>
	 */
	private function expenseInput(FixedCost $fc, Expense $e, array $current): array {
		$lines = $fc->lines();
		foreach ($lines as $i => &$line) {
			if (count($current) === count($lines)) {
				$line['description'] = $current[$i]->getDescription();
				$line['vehicle'] = $current[$i]->getVehicle() ?? $line['vehicle'] ?? null;
			}
		}
		unset($line);
		return [
			'supplierName' => $e->getSupplierName(), 'supplierVatId' => $e->getSupplierVatId(), 'supplierCountry' => $e->getSupplierCountry(),
			'receiptNumber' => $e->getReceiptNumber(), 'receiptDate' => $e->getReceiptDate() !== null ? substr($e->getReceiptDate(), 0, 10) : null,
			'paidOn' => $e->getPaidOn() !== null ? substr($e->getPaidOn(), 0, 10) : null, 'paymentMethod' => $e->getPaymentMethod(),
			'note' => $e->getNote(), 'amountsAreGross' => (bool)$fc->getAmountsAreGross(), 'lines' => $lines,
		];
	}

	/** Gross amount of the latest other expense of the fixed cost that has a receipt. */
	private function previousGross(FixedCost $fc, int $exceptId): ?int {
		$previous = null;
		foreach ($this->expenses->findByFixedCost($fc->getCompanyId(), (int)$fc->getId()) as $e) {
			if ((int)$e->getId() !== $exceptId && $e->getFileId() !== null && $e->getReversesId() === null) {
				$previous = $e->getGrossTotal();
			}
		}
		return $previous;
	}

	// ------------------------------------------------------------------
	// Bank debits

	/**
	 * Links a new outgoing bank entry to the expense of its fixed cost.
	 * A draft takes the booking day as payment date and is booked if its
	 * receipt is in. Called by the bank import for each new entry.
	 */
	public function matchDebit(BankEntry $entry, ?string $userId = null, bool $book = true): bool {
		$amount = -$entry->getAmount();
		if ($amount <= 0 || $entry->getStatus() !== BankEntry::STATUS_OPEN) {
			return false;
		}
		$companyId = $entry->getCompanyId();
		$fc = FixedCostMatcher::forDebit($this->fixedCosts->findActive($companyId), $entry->getCounterpartyIban(), $entry->getCounterpartyName(), $entry->getRemittance(), $amount);
		if ($fc === null) {
			return false;
		}
		$date = substr($entry->getBookingDate(), 0, 10);
		$expenses = $this->expenses->findByFixedCost($companyId, (int)$fc->getId());
		$linked = array_flip($this->bankEntries->linkedExpenseIds($companyId, array_map(static fn (Expense $e) => (int)$e->getId(), $expenses)));
		$best = null;
		$bestDistance = PHP_INT_MAX;
		foreach ($expenses as $e) {
			if (isset($linked[(int)$e->getId()]) || $e->getFixedCostDue() === null || $e->getReversesId() !== null) {
				continue;
			}
			if (!$fc->getVariableAmount() && $e->getGrossTotal() !== $amount) {
				continue;
			}
			$distance = self::days($date, $e->getFixedCostDue());
			if ($distance <= self::DEBIT_DAYS && $distance < $bestDistance) {
				[$best, $bestDistance] = [$e, $distance];
			}
		}
		if ($best === null) {
			$next = $fc->upcoming();
			if ($next === null || self::days($date, $next) > self::DEBIT_DAYS) {
				return false;
			}
			$best = $this->createNext($companyId, (int)$fc->getId(), $next);
			if ($best === null) {
				return false;
			}
		}
		/** @var Expense $expense */
		$expense = $best;
		$this->atomic(function () use ($entry, $expense, $fc, $date, $userId): void {
			$entry->setExpenseId((int)$expense->getId());
			$entry->setStatus(BankEntry::STATUS_BOOKED);
			$entry->setResolvedBy($userId);
			$entry->setResolvedAt($this->time->getTime());
			$this->bankEntries->update($entry);
			if ($expense->getStatus() === 'draft') {
				$expense->setPaidOn($date);
				if ($fc->getReceiptVia() === 'contract') {
					// Together with the contract, only the payment completes the receipt
					$expense->setReceiptDate(max($date, substr((string)$expense->getFixedCostDue(), 0, 10)));
				}
				if ($expense->getPaymentMethod() === null) {
					$expense->setPaymentMethod($fc->getPaymentMethod() ?? 'direct_debit');
				}
				$expense->setUpdatedAt($this->time->getTime());
				$this->expenses->update($expense);
			}
			$this->audit->record($entry->getCompanyId(), $userId, 'expense', (int)$expense->getId(), 'bank_link', ['bank_entry_id' => $entry->getId(), 'paid_on' => $date]);
		}, $this->db);
		// Not in an import preview: booking copies the receipt file, which no rollback removes
		if ($book && $expense->getStatus() === 'draft' && $expense->getFixedCostState() === self::STATE_READY) {
			$this->tryBook($expense);
		}
		return true;
	}

	// ------------------------------------------------------------------
	// Mail reminders (receipts from a portal)

	/**
	 * An info mail of a supplier whose receipts come from a portal: tells
	 * the user to fetch the invoice. $dryRun only checks whether it is one.
	 */
	public function remindFromMail(int $companyId, string $userId, string $from, string $subject, bool $dryRun = false): bool {
		foreach ($this->fixedCosts->findActive($companyId) as $fc) {
			if ($fc->getReceiptVia() !== 'portal' || !FixedCostMatcher::textMatches($fc, [$from, $subject])) {
				continue;
			}
			if ($dryRun) {
				return true;
			}
			$this->notify($userId, 'fixed_cost_fetch', 'fixed_cost_mail', $fc->getId() . '-' . sha1($from . $subject), [
				'name' => $fc->getName(), 'company' => $companyId, 'url' => $fc->getPortalUrl(), 'subject' => mb_substr($subject, 0, 200),
			]);
			return true;
		}
		return false;
	}

	// ------------------------------------------------------------------
	// Suggestions

	/**
	 * Payments that look like a contract and are no fixed cost yet: from
	 * expenses and bank debits of the last 13 months.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function suggestions(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$since = LocalDate::ofTimestamp($this->time->getTime() - 400 * 86400);
		$active = $this->fixedCosts->findAllInCompany($companyId);
		$rows = [];
		foreach ($this->expenses->search($companyId, null, null, 1000) as $e) {
			$date = $e->getReceiptDate() ?? $e->getPaidOn();
			if ($e->getFixedCostId() !== null || $e->getReversesId() !== null || $date === null || substr($date, 0, 10) < $since) {
				continue;
			}
			$vat = FixedCostMatcher::normalizeVatId($e->getSupplierVatId());
			$rows[] = ['key' => $vat !== null ? 'vat:' . $vat : 'name:' . SuggestionFinder::nameKey($e->getSupplierName()),
				'name' => $e->getSupplierName(), 'date' => substr($date, 0, 10), 'amount' => $e->getGrossTotal(),
				'vatId' => $e->getSupplierVatId(), 'iban' => null, 'source' => 'expense', 'expenseId' => (int)$e->getId()];
		}
		foreach ($this->bankEntries->findOutgoingSince($companyId, $since) as $b) {
			if ($b->getExpenseId() !== null || $b->getStatus() === BankEntry::STATUS_BOOKED) {
				continue;
			}
			$iban = FixedCostMatcher::normalizeIban($b->getCounterpartyIban());
			$rows[] = ['key' => $iban !== null ? 'iban:' . $iban : 'name:' . SuggestionFinder::nameKey($b->getCounterpartyName()),
				'name' => (string)$b->getCounterpartyName(), 'date' => substr($b->getBookingDate(), 0, 10), 'amount' => -$b->getAmount(),
				'vatId' => null, 'iban' => $b->getCounterpartyIban(), 'source' => 'bank', 'expenseId' => null];
		}
		$dismissed = array_flip($this->dismissed($companyId));
		$out = [];
		$names = [];
		foreach (SuggestionFinder::find($rows) as $s) {
			if (isset($dismissed[$s['key']]) || trim($s['name']) === '') {
				continue;
			}
			$covered = $s['source'] === 'bank'
				? FixedCostMatcher::forDebit($active, $s['iban'], $s['name'], null, $s['amount']) !== null
					|| FixedCostMatcher::forReceipt($active, null, [$s['name']], null) !== null
				: FixedCostMatcher::forReceipt($active, $s['vatId'], [$s['name']], $s['amount']) !== null;
			// The same supplier found in the expenses and the bank: one suggestion
			$nameKey = SuggestionFinder::nameKey($s['name']);
			if ($covered || isset($names[$nameKey])) {
				continue;
			}
			$names[$nameKey] = true;
			$out[] = $s;
		}
		return $out;
	}

	public function dismissSuggestion(string $userId, int $companyId, string $key): void {
		$this->access->requireEditor($userId, $companyId);
		$keys = $this->dismissed($companyId);
		$keys[] = mb_substr($key, 0, 200);
		$keys = array_slice(array_values(array_unique($keys)), -500);
		$this->config->setValueString(Application::APP_ID, self::CONFIG_DISMISSED . $companyId, json_encode($keys, JSON_THROW_ON_ERROR));
	}

	/** @return list<string> */
	private function dismissed(int $companyId): array {
		$keys = json_decode($this->config->getValueString(Application::APP_ID, self::CONFIG_DISMISSED . $companyId, '[]'), true);
		return is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];
	}

	// ------------------------------------------------------------------
	// Reminders

	/** Reminds 30 and 7 days before the last day to cancel. */
	private function contractReminders(DateTimeImmutable $today, ?int $companyId): void {
		foreach ($this->fixedCosts->findWithContract($companyId) as $fc) {
			try {
				$this->contractReminder($fc, $today);
			} catch (\Throwable $e) {
				$this->logger->error('Fixed costs: contract reminder failed', ['exception' => $e, 'fixedCost' => $fc->getId()]);
			}
		}
	}

	/**
	 * The stored contract end stays the agreed one; renewals are counted from
	 * it, so a term ending on the 31st does not move to the 28th.
	 */
	private function contractReminder(FixedCost $fc, DateTimeImmutable $today): void {
		$end = Contract::currentEnd($fc->getContractEnd(), $fc->getRenewalMonths(), $today);
		$cancelBy = Contract::cancelBy($end, $fc->getNoticeValue(), $fc->getNoticeUnit());
		$due = Contract::dueReminder($cancelBy, $today);
		if ($due === null) {
			return;
		}
		$marker = $cancelBy . ':' . $due;
		[$lastDate, $lastDays] = array_pad(explode(':', (string)$fc->getNoticeReminded()), 2, '');
		// A reminder per step; the 30-day one is skipped when the 7-day one is due already
		if ($lastDate !== $cancelBy || (int)$lastDays > $due) {
			$this->notify($fc->getRunAs(), 'fixed_cost_notice', 'fixed_cost_contract', $fc->getId() . '-' . $marker, [
				'name' => $fc->getName(), 'company' => $fc->getCompanyId(), 'cancelBy' => $cancelBy, 'end' => $end, 'id' => $fc->getId(),
			]);
			$fc->setNoticeReminded($marker);
			$this->fixedCosts->update($fc);
		}
	}

	/**
	 * Once a month, a few days before the VAT return is due (AT: 15th,
	 * DE: 10th), the users hear how many fixed-cost receipts of past periods
	 * are still missing.
	 */
	private function missingDigest(DateTimeImmutable $today, ?int $companyId): void {
		$month = $today->format('Y-m');
		$firstOfMonth = $today->format('Y-m-01');
		$byCompany = [];
		foreach ($this->fixedCosts->findWithMissingReceipts($firstOfMonth, $companyId) as [$cid, $user, $count]) {
			$byCompany[$cid][$user] = ($byCompany[$cid][$user] ?? 0) + $count;
		}
		foreach ($byCompany as $cid => $users) {
			try {
				$company = $this->companies->find($cid);
			} catch (DoesNotExistException) {
				continue;
			}
			$dayOfMonth = self::DIGEST_DAY[$company->getCountryCode()] ?? 5;
			if ((int)$today->format('j') < $dayOfMonth || $this->config->getValueString(Application::APP_ID, self::CONFIG_DIGEST . $cid, '') === $month) {
				continue;
			}
			$this->config->setValueString(Application::APP_ID, self::CONFIG_DIGEST . $cid, $month);
			foreach ($users as $user => $count) {
				$this->notify((string)$user, 'fixed_cost_missing', 'fixed_cost_digest', $cid . '-' . $month, [
					'count' => $count, 'company' => $cid, 'companyName' => $company->getName(),
					'country' => $company->getCountryCode(), 'smallBusiness' => (bool)$company->getSmallBusiness(),
				]);
			}
		}
	}

	// ------------------------------------------------------------------
	// Helpers

	/**
	 * @param array<string, mixed> $input
	 * @return array{from: string, to: string}|null days no expense is created for
	 */
	private function apply(FixedCost $fc, array $input): ?array {
		$v = new Validator($input);
		$wasActive = (bool)$fc->getActive();
		$fc->setSupplierName((string)$v->string('supplierName', true, 255));
		$fc->setName((string)($v->string('name', false, 255) ?? $fc->getSupplierName()));
		$fc->setSupplierVatId($v->string('supplierVatId', false, 32));
		$country = $v->string('supplierCountry', false, 2);
		$fc->setSupplierCountry($country !== null ? strtoupper($country) : null);
		$match = $v->string('matchText', false, 500);
		foreach (preg_split('/\R/u', (string)$match) ?: [] as $condition) {
			if (!InboxRules::isValidCondition($condition)) {
				$v->addError('matchText', 'Invalid regular expression');
			}
		}
		$fc->setMatchText($match);
		$iban = $v->string('counterpartyIban', false, 42);
		$fc->setCounterpartyIban($iban !== null ? FixedCostMatcher::normalizeIban($iban) : null);
		$fc->setReceiptVia((string)$v->oneOf('receiptVia', FixedCost::RECEIPT_VIA, 'mail'));
		$url = $v->string('portalUrl', false, 1000);
		if ($url !== null && preg_match('#^https?://\S+$#i', $url) !== 1) {
			$v->addError('portalUrl', 'Invalid value');
		}
		$fc->setPortalUrl($url);
		$frequency = (string)$v->oneOf('frequency', array_keys(Schedule::FREQUENCIES), $fc->getFrequency() ?: 'monthly');
		$start = $v->date('startDate', true);
		$end = $v->date('endDate', openEnd: true);
		if ($start !== null && $end !== null && $end < $start) {
			$v->addError('endDate', 'Must not be before the start date');
		}
		$fc->setPaymentMethod($v->oneOf('paymentMethod', Payment::METHODS));
		$fc->setVariableAmount($v->bool('variableAmount', false));
		$fc->setAmountsAreGross($v->bool('amountsAreGross', true));
		$notice = $v->int('noticeValue', 0, 999);
		$fc->setNoticeValue($notice);
		$fc->setNoticeUnit($notice !== null ? $v->oneOf('noticeUnit', Contract::NOTICE_UNITS, 'months') : null);
		// The form shows the renewed end; saving it unchanged must not replace the agreed one
		$contractEnd = $v->date('contractEnd', openEnd: true);
		$today = LocalDate::today($this->time);
		$renewal = $v->int('renewalMonths', 0, 120);
		if ($contractEnd === null || $renewal !== $fc->getRenewalMonths() || $contractEnd !== Contract::currentEnd($fc->getContractEnd(), $renewal, new DateTimeImmutable($today))) {
			$fc->setContractEnd($contractEnd);
		}
		$fc->setRenewalMonths($renewal);
		$fc->setNote($v->string('note', false, 4000));
		$fc->setActive($v->bool('active', $fc->getId() === null ? true : (bool)$fc->getActive()));

		$raw = $input['lines'] ?? [];
		if (!is_array($raw) || $raw === [] || count($raw) > self::MAX_LINES) {
			$v->addError('lines', $raw === [] ? 'Required' : 'Invalid value');
			$raw = [];
		}
		$lines = [];
		$gross = 0;
		$amountsAreGross = (bool)$fc->getAmountsAreGross();
		$noInputTax = $this->countries->get($this->companies->find($fc->getCompanyId())->getCountryCode())->getNoInputTaxCategories();
		foreach (array_values($raw) as $i => $rawLine) {
			$lv = new Validator(is_array($rawLine) ? $rawLine : []);
			$category = (string)$lv->string('category', true, 32);
			if ($category !== '' && !ExpenseCategories::has($category)) {
				$lv->addError('category', 'Invalid value');
			}
			$amount = $lv->cents('amount');
			$rate = $lv->decimalE6('vatRate') ?? 0;
			if ($rate < 0 || $rate > 100_000_000) {
				$lv->addError('vatRate', 'Out of range');
			}
			$private = $lv->decimalE6('privatePercent') ?? 0;
			if ($private < 0 || $private > 100_000_000) {
				$lv->addError('privatePercent', 'Out of range');
			}
			$vehicle = $lv->string('vehicle', false, VehicleService::MAX_PLATE);
			if ($vehicle !== null && ($vehicle = $this->vehicles->plate($fc->getCompanyId(), $vehicle)) === null) {
				$lv->addError('vehicle', 'This vehicle is not in the list. Please add it first.');
			}
			$description = $lv->string('description', false, 255);
			$deductible = $lv->bool('deductible', !isset($noInputTax[$category]));
			foreach ($lv->errors() as $field => $message) {
				$v->addError('lines.' . $i . '.' . $field, $message);
			}
			if ($lv->errors() !== []) {
				continue;
			}
			$gross += ExpenseCalculator::split($amount, $rate, $amountsAreGross)['gross'];
			$lines[] = [
				'category' => $category, 'description' => $description, 'amount' => ScaledDecimal::toString($amount * 10000),
				'vatRate' => ScaledDecimal::toString($rate), 'privatePercent' => ScaledDecimal::toString($private), 'deductible' => $deductible,
				'vehicle' => $vehicle,
			];
		}
		if ($fc->getVariableAmount() && count($lines) > 1) {
			$v->addError('variableAmount', 'Only with a single line');
		}
		$fc->setContractNumber($v->string('contractNumber', false, 50));
		if ($fc->getReceiptVia() === 'contract') {
			if ($fc->getVariableAmount()) {
				$v->addError('variableAmount', 'Not possible with one document for all periods: it has to show the amount.');
			}
			if ($fc->getContractFileId() === null && $v->string('contractPath', false, 4096) === null) {
				$v->addError('contractPath', 'Please choose the contract or the standing invoice.');
			}
		}
		$v->throwIfInvalid();
		$fc->setLineItems(json_encode($lines, JSON_THROW_ON_ERROR));
		$fc->setGrossTotal($gross);

		$day = static fn (?string $date): ?string => $date !== null ? substr($date, 0, 10) : null;
		// A receipt that came early has opened its period before the due day
		$last = $fc->getLastRunAt() !== null ? LocalDate::ofTimestamp($fc->getLastRunAt()) : null;
		foreach ($fc->getId() === null ? [] : $this->expenses->findByFixedCost($fc->getCompanyId(), (int)$fc->getId()) as $e) {
			$last = max($last, $day($e->getFixedCostDue()));
		}
		$old = $fc->getId() === null ? null : [
			'start' => (string)$day($fc->getStartDate()), 'frequency' => $fc->getFrequency(), 'end' => $day($fc->getEndDate()),
			'next' => $day($fc->getNextDate()), 'last' => $last,
		];
		// Paused by the job (its user had left): nobody meant to leave out what became due
		$resumed = $old !== null && !$wasActive && (bool)$fc->getActive() && $fc->getLastError() !== self::PAUSED;
		['start' => $start, 'next' => $next, 'skipped' => $skipped] = Schedule::goOn($old, (string)$start, $frequency, $end, $resumed, $today);
		$fc->setFrequency($frequency);
		$fc->setStartDate($start);
		$fc->setEndDate($end);
		$fc->setNextDate($next);
		return $skipped;
	}

	/**
	 * Copies a newly chosen contract into the archive, where every period
	 * takes it from. The one before stays there: past periods were booked with it.
	 *
	 * @param array<string, mixed> $input
	 */
	private function storeContract(string $userId, FixedCost $fc, array $input): void {
		$path = (new Validator($input))->string('contractPath', false, 4096);
		if ($path === null || $fc->getReceiptVia() !== 'contract') {
			return;
		}
		try {
			$file = $this->rootFolder->getUserFolder($userId)->get($path);
		} catch (NotFoundException|NotPermittedException) {
			$file = null;
		}
		if (!$file instanceof File) {
			throw new ValidationException(['contractPath' => 'File not found']);
		}
		$fc->setContractFileId($this->export->storeNew($fc->getCompanyId(), 'Verträge', substr(LocalDate::today($this->time), 0, 4), $file->getName(), $file->getContent())->getId());
	}

	/** @return array<string, mixed> */
	private static function auditedContract(FixedCost $fc): array {
		return $fc->getReceiptVia() === 'contract' ? ['contract_file_id' => $fc->getContractFileId(), 'contract_number' => $fc->getContractNumber()] : [];
	}

	private function contractName(FixedCost $fc): ?string {
		try {
			return $this->export->archivedFile($fc->getCompanyId(), $fc->getContractFileId())?->getName();
		} catch (EInvoiceException) {
			// Its storage cannot be reached at the moment
			return null;
		}
	}

	/** @return array<string, mixed> */
	private function present(FixedCost $fc): array {
		$today = new DateTimeImmutable(LocalDate::today($this->time));
		$data = $fc->jsonSerialize();
		$end = Contract::currentEnd($fc->getContractEnd(), $fc->getRenewalMonths(), $today);
		$data['contractEnd'] = $end;
		$data['cancelBy'] = Contract::cancelBy($end, $fc->getNoticeValue(), $fc->getNoticeUnit());
		$data['contractFileName'] = $this->contractName($fc);
		$data['perYear'] = Contract::perYear($fc->getFrequency());
		$data['annualGross'] = $fc->getGrossTotal() * $data['perYear'];
		$missing = $review = 0;
		$last = null;
		foreach ($this->expenses->findByFixedCost($fc->getCompanyId(), (int)$fc->getId()) as $e) {
			if ($e->getStatus() === 'draft') {
				if ($e->getFileId() === null) {
					$missing++;
				} elseif ($e->getFixedCostState() === self::STATE_REVIEW) {
					$review++;
				}
			}
			if ($e->getReversesId() === null) {
				$last = $e;
			}
		}
		$data['missingReceipts'] = $missing;
		$data['toReview'] = $review;
		$data['lastExpense'] = $last === null ? null : [
			'id' => $last->getId(), 'status' => $last->getStatus(), 'grossTotal' => $last->getGrossTotal(),
			'due' => $last->getFixedCostDue() !== null ? substr($last->getFixedCostDue(), 0, 10) : null, 'hasReceipt' => $last->getFileId() !== null,
		];
		return $data;
	}

	private function setState(Expense $expense, string $state): Expense {
		$expense->setFixedCostState($state);
		return $this->expenses->update($expense);
	}

	private function fail(int $companyId, int $id, string $message, bool $pause): void {
		try {
			[$fc, $known] = $this->atomic(function () use ($companyId, $id, $message, $pause): array {
				$this->audit->lock($companyId);
				/** @var FixedCost $fc */
				$fc = $this->fixedCosts->findInCompany($companyId, $id);
				$known = $fc->getLastError() === $message;
				$fc->setLastError($message);
				if ($pause) {
					$fc->setActive(false);
				}
				$this->fixedCosts->update($fc);
				return [$fc, $known];
			}, $this->db);
			// Once per failure, not at every run
			foreach ($known ? [] : $this->memberships->findByCompany($companyId) as $member) {
				if ($member->getRole() !== CompanyAccess::ROLE_VIEWER) {
					$this->notify($member->getUserId(), 'fixed_cost_failed', 'fixed_cost', (string)$id, ['name' => $fc->getName(), 'company' => $companyId, 'paused' => $pause]);
				}
			}
		} catch (DoesNotExistException) {
		}
	}

	/** @param array<string, mixed> $params */
	private function notify(string $userId, string $subject, string $objectType, string $objectId, array $params): void {
		if ($userId === '') {
			return;
		}
		try {
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)
				->setUser($userId)
				->setDateTime(new \DateTime('@' . $this->time->getTime()))
				->setObject($objectType, $objectId)
				->setSubject($subject, $params);
			$this->notifications->notify($n);
		} catch (\Throwable $e) {
			$this->logger->warning('Fixed costs: notification failed', ['exception' => $e]);
		}
	}

	/** "29.90" → 2990; null when missing or not a plain amount. */
	private static function cents(mixed $total): ?int {
		if (!is_string($total) && !is_int($total)) {
			return null;
		}
		$value = str_replace(',', '.', trim((string)$total));
		if (preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $value) !== 1) {
			return null;
		}
		$e6 = ScaledDecimal::toInt($value);
		return $e6 % 10000 === 0 ? intdiv($e6, 10000) : null;
	}

	private static function days(string $a, string $b): int {
		return (int)(new DateTimeImmutable(substr($a, 0, 10)))->diff(new DateTimeImmutable(substr($b, 0, 10)))->format('%a');
	}
}
