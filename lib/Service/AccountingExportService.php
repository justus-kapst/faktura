<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CashEntryMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Creditor;
use OCA\Faktura\Db\CreditorMapper;
use OCA\Faktura\Db\CustomerMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Db\LateRecordMapper;
use OCA\Faktura\Exception\EInvoiceException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Export\Accounting\AccountingSettings;
use OCA\Faktura\Export\Accounting\Booking;
use OCA\Faktura\Export\Accounting\BookingCollector;
use OCA\Faktura\Export\Accounting\CreditorKey;
use OCA\Faktura\Export\Accounting\DatevReceiptArchive;
use OCA\Faktura\Export\Accounting\DatevWriter;
use OCA\Faktura\Export\Accounting\RzlWriter;
use OCA\Faktura\Money\ScaledDecimal;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\IDBConnection;
use OCP\ITempManager;
use ZipArchive;

/**
 * Booking export for the tax advisor: DATEV Buchungsstapel (Germany) and
 * RZL booking import (Austria), per month, quarter or year.
 */
class AccountingExportService {
	use TTransactional;

	/** Formats per company country */
	public const FORMATS = ['DE' => ['datev'], 'AT' => ['rzl']];

	public function __construct(
		private CompanyAccess $access,
		private CompanyMapper $companies,
		private CustomerMapper $customers,
		private CreditorMapper $creditors,
		private BookingCollector $collector,
		private DatevWriter $datev,
		private RzlWriter $rzl,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private IDBConnection $db,
		private ExpenseMapper $expenses,
		private CashEntryMapper $cashEntries,
		private DocumentExportService $files,
		private ITempManager $temp,
		private LateRecordMapper $late,
		private CountryRegistry $countries,
		private DocumentMapper $documents,
		private ChangedFigures $changed,
		private PaidTaxes $paidTaxes,
		private DownPaymentPeriods $downPayments,
		private InputTax $inputTax,
	) {
	}

	/** @return array<string, mixed> settings, defaults of every chart and the formats */
	public function settings(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$company = $this->companies->find($companyId);
		$charts = [];
		foreach (AccountingSettings::CHARTS[$company->getCountryCode()] ?? [] as $chart) {
			$charts[$chart] = AccountingSettings::chartAccounts($chart);
		}
		return [
			'settings' => AccountingSettings::of($company),
			'charts' => $charts,
			'formats' => self::FORMATS[$company->getCountryCode()] ?? [],
		];
	}

	/** @param array<string, mixed> $input */
	public function updateSettings(string $userId, int $companyId, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		$settings = AccountingSettings::validate($company->getCountryCode(), $input);
		$this->atomic(function () use ($userId, $companyId, $settings): void {
			$company = $this->companies->find($companyId);
			$company->setAccountingSettings(json_encode($settings, JSON_THROW_ON_ERROR));
			$company->setUpdatedAt($this->time->getTime());
			$this->companies->update($company);
			$this->audit->record($companyId, $userId, 'company', $companyId, 'accounting_settings', $settings);
		}, $this->db);
		return $this->settings($userId, $companyId);
	}

	/**
	 * Counts and warnings of an export without producing or logging the file.
	 *
	 * @return array{count: int, warnings: list<array{code: string, document: string}>, from: string, until: string, late: ?array{since: int, records: list<array{kind: string, number: string, date: string, amount: int}>}, changed: ?array{since: int, documents: list<array{invoice: string, creditNotes: list<string>}>}}
	 */
	public function preview(string $userId, int $companyId, string $format, int $year, string $period): array {
		$built = $this->build($userId, $companyId, $format, $year, $period, false);
		$company = $this->companies->find($companyId);
		return ['count' => count($built['bookings']), 'warnings' => $built['warnings'], 'from' => $built['from'], 'until' => $built['until'],
			'late' => $this->late->find($companyId, $built['from'], $built['until'], inputTaxDay: fn (Expense $e): ?string => $this->inputTax->day($company, $e)),
			'changed' => $this->changed->find($companyId, $built['from'], $built['until'], static fn (): bool => true)];
	}

	/**
	 * @param string $period 01..12, Q1..Q4 or "year"
	 * @param bool $receipts DATEV only: a ZIP with the booking file and the receipt images (Beleglink)
	 * @return array{name: string, content: string, count: int, warnings: list<array{code: string, document: string}>}
	 */
	public function export(string $userId, int $companyId, string $format, int $year, string $period, bool $receipts = false): array {
		$built = $this->build($userId, $companyId, $format, $year, $period, true);
		$label = sprintf('%04d-%s', $year, $period === 'year' ? 'Jahr' : $period);
		$now = new DateTimeImmutable('@' . $this->time->getTime());

		$receiptCount = null;
		if ($format === 'datev' && $receipts) {
			[$content, $receiptCount] = $this->datevWithReceipts($userId, $companyId, $built, $label, $now);
			$name = sprintf('DATEV_%s.zip', $label);
		} elseif ($format === 'datev') {
			$content = $this->datev->write($built['bookings'], $built['settings'], $built['from'], $built['until'], 'Faktura ' . $label, $now);
			$name = sprintf('EXTF_Buchungsstapel_%s.csv', $label);
		} else {
			$content = $this->rzl->write($built['bookings']);
			$name = sprintf('RZL_Buchungen_%s.txt', $label);
		}
		$this->atomic(fn () => $this->audit->record($companyId, $userId, 'company', $companyId, 'accounting_export', [
			'format' => $format, 'from' => $built['from'], 'until' => $built['until'], 'bookings' => count($built['bookings']),
			'sha256' => hash('sha256', $content),
		] + ($receiptCount !== null ? ['receipts' => $receiptCount] : [])), $this->db);
		return ['name' => $name, 'content' => $content, 'count' => count($built['bookings']), 'warnings' => $built['warnings']];
	}

	/**
	 * ZIP for the tax advisor: the booking file with Beleglinks and, as a
	 * ZIP of its own, the receipt archive for DATEV Belegtransfer (it must
	 * be uploaded unchanged, so it is not merged with the booking file).
	 *
	 * @param array{bookings: list<\OCA\Faktura\Export\Accounting\Booking>, warnings: list<array{code: string, document: string}>, settings: array<string, mixed>, from: string, until: string} $built
	 * @return array{0: string, 1: int} content and number of receipts
	 */
	private function datevWithReceipts(string $userId, int $companyId, array &$built, string $label, DateTimeImmutable $now): array {
		$archive = new DatevReceiptArchive();
		$links = [];
		foreach ($built['bookings'] as $b) {
			if ($b->receipt === null || array_key_exists($b->receipt, $links)) {
				continue;
			}
			$links[$b->receipt] = null;
			[$kind, $id] = explode(':', $b->receipt);
			try {
				// Invoices: the archived PDF, created now if it was never rendered
				$file = match ($kind) {
					'document' => $this->files->export($companyId, (int)$id, $userId)['pdf'],
					'cash' => $this->cashReceipt($companyId, (int)$id),
					default => $this->files->archivedFile($companyId, $this->expenses->findInCompany($companyId, (int)$id)->getFileId()),
				};
			} catch (EInvoiceException) {
				$file = null;
			}
			if ($file === null) {
				$built['warnings'][] = ['code' => 'receipt_missing', 'document' => $b->number];
				continue;
			}
			$path = $this->temp->getTemporaryFile();
			if ($path === false) {
				throw new \RuntimeException('No temporary file');
			}
			$in = $file->fopen('r');
			$out = fopen($path, 'w');
			if ($in === false || $out === false) {
				throw new \RuntimeException('Cannot read receipt ' . $b->number);
			}
			stream_copy_to_stream($in, $out);
			fclose($in);
			fclose($out);
			$guid = DatevReceiptArchive::guid($companyId, $b->receipt, (string)hash_file('sha256', $path));
			$ext = strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION));
			$archive->add($guid, $b->number . ($ext !== '' ? '.' . $ext : ''), $path, $kind === 'document' || $b->revenue ? DatevReceiptArchive::TYPE_OUTGOING : DatevReceiptArchive::TYPE_INCOMING);
			$links[$b->receipt] = $guid;
		}
		$links = array_filter($links);
		$csv = $this->datev->write($built['bookings'], $built['settings'], $built['from'], $built['until'], 'Faktura ' . $label, $now, $links);

		$zipPath = $this->temp->getTemporaryFile('.zip');
		if ($zipPath === false) {
			throw new \RuntimeException('No temporary file');
		}
		$zip = new ZipArchive();
		if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			throw new \RuntimeException('Cannot create the ZIP file');
		}
		$zip->addFromString(sprintf('EXTF_Buchungsstapel_%s.csv', $label), $csv);
		if ($archive->count() > 0) {
			$receiptsPath = $this->temp->getTemporaryFile('.zip');
			if ($receiptsPath === false) {
				throw new \RuntimeException('No temporary file');
			}
			$archive->write($receiptsPath, $now, 'Faktura ' . $label);
			$zip->addFile($receiptsPath, sprintf('Belegbilder_%s.zip', $label));
		}
		$zip->close();
		return [(string)file_get_contents($zipPath), $archive->count()];
	}

	/** @return array{bookings: list<\OCA\Faktura\Export\Accounting\Booking>, warnings: list<array{code: string, document: string}>, settings: array<string, mixed>, from: string, until: string} */
	private function build(string $userId, int $companyId, string $format, int $year, string $period, bool $assign): array {
		$this->access->requireMember($userId, $companyId);
		$company = $this->companies->find($companyId);
		if (!in_array($format, self::FORMATS[$company->getCountryCode()] ?? [], true)) {
			throw new ValidationException(['format' => 'Not available for this country']);
		}
		if ($year < 2000 || $year > 2100) {
			throw new ValidationException(['year' => 'Invalid year']);
		}
		[$from, $to] = $period === 'year'
			? [sprintf('%04d-01-01', $year), sprintf('%04d-01-01', $year + 1)]
			: VatReturnService::range($year, $period);
		$until = (new DateTimeImmutable($to))->modify('-1 day')->format('Y-m-d');
		$settings = AccountingSettings::of($company);
		$warnings = [];
		$debtors = $settings['personalDebtors'] ? $this->debtorAccounts($userId, $companyId, $settings, $assign, $warnings) : [];
		if ($debtors !== [] && $format === 'datev') {
			// DATEV: personal accounts have one digit more than G/L accounts
			foreach (array_unique($debtors) as $account) {
				if (strlen($account) !== $settings['accountLength'] + 1) {
					$warnings[] = ['code' => 'debtor_length', 'document' => $account];
				}
			}
		}
		$creditor = null;
		$newCreditors = [];
		$usedCreditors = [];
		if ($settings['personalCreditors']) {
			$creditor = $this->creditorResolver($companyId, $settings['firstCreditorAccount'], $newCreditors, $usedCreditors);
		}
		$result = $this->collector->collect($company, $settings, $from, $to, $debtors, $creditor);
		if ($format === 'datev') {
			$withoutKey = [];
			foreach ($result['bookings'] as $b) {
				if ($b->taxType === Booking::INPUT_TAX && DatevWriter::taxKey($b, $settings['accounts']) === '') {
					$withoutKey[$b->number . ' (' . ScaledDecimal::toString($b->rateE6) . ' %)'] = true;
				}
			}
			foreach (array_keys($withoutKey) as $document) {
				$warnings[] = ['code' => 'no_tax_key', 'document' => $document];
			}
			foreach (array_keys($usedCreditors) as $account) {
				if (strlen((string)$account) !== $settings['accountLength'] + 1) {
					$warnings[] = ['code' => 'creditor_length', 'document' => (string)$account];
				}
			}
		}
		if ($format === 'rzl') {
			// VAT of another country is no input tax here
			$known = $this->countries->get($company->getCountryCode())->getKnownVatRates();
			$foreign = [];
			foreach ($result['bookings'] as $b) {
				$rate = ScaledDecimal::toString($b->rateE6);
				if ($b->taxType === Booking::INPUT_TAX && !in_array($rate, $known, true)) {
					$foreign[$b->number . ' (' . $rate . ' %)'] = true;
				}
			}
			foreach (array_keys($foreign) as $document) {
				$warnings[] = ['code' => 'foreign_vat_rate', 'document' => $document];
			}
		}
		if ($newCreditors !== []) {
			$warnings[] = ['code' => $assign ? 'creditors_assigned' : 'creditors_to_assign', 'document' => (string)count($newCreditors)];
			if ($assign) {
				$this->atomic(function () use ($userId, $companyId, $newCreditors): void {
					foreach ($newCreditors as $new) {
						$this->creditors->insert($new);
						$this->audit->record($companyId, $userId, 'creditor', (int)$new->getId(), 'create', ['name' => $new->getName(), 'account' => $new->getAccount()]);
					}
				}, $this->db);
			}
		}
		$changes = TaxHistory::cashBasisChanges($company);
		if (!$company->getVatCashBasis() || $changes !== []) {
			// Booked on its own date, but the VAT return has it when the money is paid back. Not for
			// small businesses (E), whose advance return does not have it at all.
			$whenRefunded = $this->downPayments->countsWhenRefunded($this->countries->get($company->getCountryCode()), $companyId);
			$whenPaid = TaxHistory::countsWhenPaid($company, $changes === [] ? [] : $this->documents->findSupplyDays($companyId), $this->countries->get($company->getCountryCode())->taxesOpenInvoicesOnChange());
			$corrections = $this->paidTaxes->corrections($companyId, $from, $to, static fn (array $r): bool => $r['category'] !== 'E' && !$whenPaid($r) && $whenRefunded($r));
			$refundedLater = array_filter($corrections['rows'], static fn (array $r): bool => $r['type'] === 'credit_note' && $r['issued'] < $from);
			foreach (array_unique([...array_column($corrections['pending'], 'number'), ...array_column($refundedLater, 'number')]) as $number) {
				$warnings[] = ['code' => 'vat_when_refunded', 'document' => $number];
			}
		}
		return ['bookings' => $result['bookings'], 'warnings' => [...$warnings, ...$result['warnings']], 'settings' => $settings, 'from' => $from, 'until' => $until];
	}

	/**
	 * Resolves the personal creditor account of an expense's supplier.
	 * Suppliers without one get the next free number; they are collected in
	 * $new and only saved by the caller on the real export.
	 *
	 * @param list<Creditor> $new
	 * @param array<string, true> $used accounts used by the bookings
	 * @return callable(Expense): string
	 */
	private function creditorResolver(int $companyId, string $first, array &$new, array &$used): callable {
		$byKey = [];
		$taken = [];
		foreach ($this->creditors->findByCompany($companyId) as $c) {
			$byKey[$c->getSupplierKey()] = $c;
			$taken[(int)$c->getAccount()] = true;
		}
		$next = (int)$first;
		$now = $this->time->getTime();
		return function (Expense $expense) use (&$byKey, &$taken, &$next, &$new, &$used, $companyId, $now): string {
			$key = CreditorKey::of($expense);
			if (!isset($byKey[$key])) {
				while (isset($taken[$next])) {
					$next++;
				}
				$c = new Creditor();
				$c->setCompanyId($companyId);
				$c->setSupplierKey($key);
				$c->setName(mb_substr($expense->getSupplierName() !== '' ? $expense->getSupplierName() : '?', 0, 255));
				$c->setAccount((string)$next);
				$c->setCreatedAt($now);
				$c->setUpdatedAt($now);
				$taken[$next] = true;
				$byKey[$key] = $c;
				$new[] = $c;
			}
			$account = $byKey[$key]->getAccount();
			$used[$account] = true;
			return $account;
		};
	}

	/** @return list<Creditor> */
	public function listCreditors(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return $this->creditors->findByCompany($companyId);
	}

	/** Changes the account number of a creditor, e.g. to match the tax advisor's numbers. */
	public function updateCreditor(string $userId, int $companyId, int $id, string $account): Creditor {
		$this->access->requireOwner($userId, $companyId);
		$account = trim($account);
		if (preg_match('/^\d{1,9}$/', $account) !== 1 || (int)$account === 0) {
			throw new ValidationException(['account' => 'Invalid account']);
		}
		return $this->atomic(function () use ($userId, $companyId, $id, $account): Creditor {
			/** @var Creditor $creditor */
			$creditor = $this->creditors->findInCompany($companyId, $id);
			foreach ($this->creditors->findByCompany($companyId) as $other) {
				if ($other->getId() !== $id && $other->getAccount() === $account) {
					throw new ValidationException(['account' => 'Another supplier has this creditor account']);
				}
			}
			$before = $creditor->getAccount();
			$creditor->setAccount($account);
			$creditor->setUpdatedAt($this->time->getTime());
			$this->creditors->update($creditor);
			$this->audit->record($companyId, $userId, 'creditor', $id, 'update', ['changes' => ['account' => [$before, $account]]]);
			return $creditor;
		}, $this->db);
	}

	/**
	 * Personal debtor account per customer. Customers without one get the
	 * next free number from the first debtor account of the settings; on the
	 * real export these numbers are saved (and audited), so they never change.
	 *
	 * @param array{firstDebtorAccount: string} $settings
	 * @param list<array{code: string, document: string}> $warnings
	 * @return array<int, string>
	 */
	private function debtorAccounts(string $userId, int $companyId, array $settings, bool $assign, array &$warnings): array {
		$customers = $this->customers->findAllInCompany($companyId, 100000);
		$used = [];
		foreach ($customers as $customer) {
			if ($customer->getDebtorAccount() !== null) {
				$used[(int)$customer->getDebtorAccount()] = true;
			}
		}
		$next = (int)$settings['firstDebtorAccount'];
		$result = [];
		$assigned = [];
		foreach ($customers as $customer) {
			$account = $customer->getDebtorAccount();
			if ($account === null) {
				while (isset($used[$next])) {
					$next++;
				}
				$account = (string)$next;
				$used[$next] = true;
				$assigned[] = $customer;
				$customer->setDebtorAccount($account);
			}
			$result[(int)$customer->getId()] = $account;
		}
		if ($assigned !== []) {
			$warnings[] = ['code' => $assign ? 'debtors_assigned' : 'debtors_to_assign', 'document' => (string)count($assigned)];
			if ($assign) {
				$this->atomic(function () use ($userId, $companyId, $assigned): void {
					foreach ($assigned as $customer) {
						$customer->setUpdatedAt($this->time->getTime());
						$this->customers->update($customer);
						$this->audit->record($companyId, $userId, 'customer', (int)$customer->getId(), 'update', [
							'changes' => ['debtorAccount' => [null, $customer->getDebtorAccount()]],
						]);
					}
				}, $this->db);
			}
		}
		return $result;
	}

	/** Null as well when the file in the archive was changed later. */
	private function cashReceipt(int $companyId, int $id): ?File {
		$entry = $this->cashEntries->findInCompany($companyId, $id);
		return $this->files->unchangedFile($companyId, $entry->getFileId(), $entry->getFileSha256());
	}
}
