<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\VatPayment;
use OCA\Faktura\Db\VatPaymentMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * VAT paid to the tax office and refunds. With the gross method of the
 * Anlage EÜR (DE) and for small businesses in Austria they are an expense
 * or income; with the net method they
 * change nothing, but show what has been paid towards the annual return.
 */
class VatPaymentService {
	use TTransactional;

	public const PERIODS = ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11', '12', 'Q1', 'Q2', 'Q3', 'Q4', 'special', 'year'];

	/** Advance payments that may be due around the turn of the year */
	private const YEAR_END = ['11', '12', 'Q4'];

	public function __construct(
		private IDBConnection $db,
		private VatPaymentMapper $payments,
		private CompanyMapper $companies,
		private CountryRegistry $countries,
		private CompanyAccess $access,
		private AuditLogService $audit,
		private ITimeFactory $time,
	) {
	}

	/** @return list<VatPayment> for a return of the year or counted in the year */
	public function list(string $userId, int $companyId, int $year): array {
		$this->access->requireMember($userId, $companyId);
		return $this->payments->findConcerning($companyId, $year);
	}

	/**
	 * @param array<string, mixed> $input paidOn, amount (decimal string, above 0), refund, vatYear, period, countYear, note
	 * @throws ValidationException
	 */
	public function create(string $userId, int $companyId, array $input): VatPayment {
		$this->access->requireEditor($userId, $companyId);
		$payment = new VatPayment();
		$payment->setCompanyId($companyId);
		$this->apply($payment, $input);
		$now = $this->time->getTime();
		$payment->setCreatedAt($now);
		$payment->setUpdatedAt($now);
		return $this->atomic(function () use ($payment, $userId, $companyId): VatPayment {
			$payment = $this->payments->insert($payment);
			$this->audit->record($companyId, $userId, 'vat_payment', (int)$payment->getId(), 'create', self::audited($payment));
			return $payment;
		}, $this->db);
	}

	/**
	 * @param array<string, mixed> $input see create()
	 * @throws ValidationException
	 */
	public function update(string $userId, int $companyId, int $id, array $input): VatPayment {
		$this->access->requireEditor($userId, $companyId);
		$payment = $this->payments->findInCompany($companyId, $id);
		$before = self::audited($payment);
		$this->apply($payment, $input);
		$changes = AuditDiff::changes($before, self::audited($payment));
		if ($changes === []) {
			return $payment;
		}
		$payment->setUpdatedAt($this->time->getTime());
		return $this->atomic(function () use ($payment, $userId, $companyId, $changes): VatPayment {
			$payment = $this->payments->update($payment);
			$this->audit->record($companyId, $userId, 'vat_payment', (int)$payment->getId(), 'update', ['changes' => $changes]);
			return $payment;
		}, $this->db);
	}

	public function delete(string $userId, int $companyId, int $id): void {
		$this->access->requireEditor($userId, $companyId);
		$payment = $this->payments->findInCompany($companyId, $id);
		$this->atomic(function () use ($payment, $userId, $companyId): void {
			$this->payments->delete($payment);
			$this->audit->record($companyId, $userId, 'vat_payment', (int)$payment->getId(), 'delete', self::audited($payment));
		}, $this->db);
	}

	/**
	 * Whether an advance payment made in January may still count in the year
	 * before (§ 11 Abs. 1 S. 2 and Abs. 2 S. 2 EStG; guide to the Anlage EÜR
	 * 2026, line 59): it must be due and paid by 10 January. When it was due
	 * depends on the permanent extension, and a direct debit counts on the due
	 * date, also if it is taken later. Faktura knows neither, so the user decides.
	 */
	public static function mayCountInYearBefore(string $paidOn, int $vatYear, string $period): bool {
		return substr($paidOn, 5, 2) === '01' && $vatYear === (int)substr($paidOn, 0, 4) - 1 && in_array($period, self::YEAR_END, true);
	}

	/** @param array<string, mixed> $input */
	private function apply(VatPayment $payment, array $input): void {
		$v = new Validator($input);
		$paidOn = (string)$v->string('paidOn', true, 10);
		if ($paidOn !== '' && !LocalDate::isDate($paidOn)) {
			$v->addError('paidOn', 'Invalid date');
		} elseif ($paidOn > LocalDate::today($this->time)) {
			$v->addError('paidOn', 'Must not be in the future');
		}
		$amount = $v->cents('amount', 1);
		$vatYear = $v->int('vatYear', 2000, 2100);
		if ($vatYear === null) {
			$v->addError('vatYear', 'Required');
		}
		$period = $v->oneOf('period', self::PERIODS);
		if ($period === null) {
			$v->addError('period', 'Required');
		}
		$countYear = $v->int('countYear', 2000, 2100);
		$note = $v->string('note');
		$refund = $v->bool('refund');
		$v->throwIfInvalid();

		$paidYear = (int)substr($paidOn, 0, 4);
		$company = $this->companies->find($payment->getCompanyId());
		$rules = $this->countries->get($company->getCountryCode())->getCashBasisRules((bool)$company->getSmallBusiness());
		if (!$rules['vatTenDays'] || !self::mayCountInYearBefore($paidOn, (int)$vatYear, (string)$period)) {
			$countYear = $paidYear;
		} elseif ($countYear === null) {
			throw new ValidationException(['countYear' => 'Required']);
		} elseif ($countYear !== $paidYear && $countYear !== $paidYear - 1) {
			throw new ValidationException(['countYear' => 'Out of range']);
		}
		$payment->setPaidOn($paidOn);
		$payment->setAmount($refund ? -$amount : $amount);
		$payment->setVatYear((int)$vatYear);
		$payment->setPeriod((string)$period);
		$payment->setCountYear($countYear);
		$payment->setNote($note);
	}

	/** @return array<string, mixed> */
	private static function audited(VatPayment $p): array {
		return ['paid_on' => $p->getPaidOn(), 'amount' => $p->getAmount(), 'vat_year' => $p->getVatYear(), 'period' => $p->getPeriod(),
			'count_year' => $p->getCountYear(), 'note' => $p->getNote()];
	}
}
