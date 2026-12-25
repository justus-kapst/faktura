<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\Payment;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\TurnOfYear;
use OCA\Faktura\FixedCost\SuggestionFinder;
use OCP\AppFramework\Db\TTransactional;
use OCP\IDBConnection;

/**
 * Regularly recurring income received shortly before or after the turn of the
 * year, like TurnOfYearService for expenses: in Austria it counts in the year
 * it was due (§ 19 Abs. 1 Z 2 EStG), in Germany in the year it is for, if it was
 * due in these days too (§ 11 Abs. 1 S. 2 EStG). The user decides; until then
 * the year of the payment counts. VAT and exports are not affected.
 */
class IncomeTurnOfYearService {
	use TTransactional;

	/** Payments of the same customer this far away show whether they are regular; a year and a bit */
	private const LOOK_AROUND = '400 days';
	private const MAX_SPREAD_PERCENT = 10;

	public function __construct(
		private PaymentMapper $payments,
		private DocumentMapper $documents,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private AuditLogService $audit,
		private IDBConnection $db,
	) {
	}

	/**
	 * Payments of a year for which the year can be chosen, at its beginning
	 * and end. "asked" are those of customers who pay about the same amount
	 * regularly, and those with an answer.
	 *
	 * @return list<array{id: int, documentId: int, number: ?string, customerName: string, gross: int, paidOn: string, paidYear: int, otherYear: int, countYear: ?int, due: ?string, serviceFrom: ?string, serviceTo: ?string, suggestedYear: ?int, byDueDate: bool, asked: bool}>
	 */
	public function forYear(int $companyId, int $year): array {
		$rules = $this->rules($companyId);
		$out = [];
		foreach ([$year, $year + 1] as $turn) {
			[$from, $to] = TurnOfYear::window($turn, $rules['turnOfYearDays']);
			foreach ($this->payments->findReceived($companyId, $from, LocalDate::dayAfter($to)) as $p) {
				/** @var Document $document */
				$document = $this->documents->findInCompany($companyId, $p->getDocumentId());
				$choice = $this->choice($p, $document, $rules);
				if ($choice === null) {
					continue;
				}
				$customer = json_decode((string)$document->getCustomerSnapshot(), true);
				$out[] = ['id' => (int)$p->getId(), 'documentId' => (int)$document->getId(), 'number' => $document->getNumber(),
					'customerName' => is_array($customer) ? (string)($customer['name'] ?? '') : '', 'gross' => $p->getAmount(),
					'byDueDate' => $rules['turnOfYearByDueDate'], 'asked' => $choice['countYear'] !== null || $this->mayRecur($p, $document, $choice, $rules)] + $choice;
			}
		}
		return $out;
	}

	/**
	 * The user says in which year the payment counts, or takes the answer back (null).
	 *
	 * @throws FinalizationException if there is nothing to choose
	 * @throws ValidationException
	 */
	public function choose(string $userId, int $companyId, int $documentId, int $paymentId, ?int $year): void {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($userId, $companyId, $documentId, $paymentId, $year): void {
			$this->audit->lock($companyId);
			/** @var Payment $payment */
			$payment = $this->payments->findInCompany($companyId, $paymentId);
			/** @var Document $document */
			$document = $this->documents->findInCompany($companyId, $documentId);
			$choice = $payment->getDocumentId() === $documentId ? $this->choice($payment, $document, $this->rules($companyId)) : null;
			if ($choice === null) {
				throw new FinalizationException('count_year', 'The year can only be chosen for payments received for an invoice shortly before or after the turn of the year.');
			}
			if ($year !== null && !in_array($year, [$choice['paidYear'], $choice['otherYear']], true)) {
				throw new ValidationException(['year' => 'Out of range']);
			}
			$before = $payment->getCountYear();
			if ($before === $year) {
				return;
			}
			$payment->setCountYear($year);
			$this->payments->update($payment);
			$this->audit->record($companyId, $userId, 'document', $documentId, 'count_year', ['payment_id' => $paymentId, 'year' => $year, 'before' => $before]);
		}, $this->db);
	}

	/**
	 * @param array{turnOfYearDays: int, turnOfYearByDueDate: bool} $rules
	 * @return ?array{paidOn: string, paidYear: int, otherYear: int, countYear: ?int, due: ?string, serviceFrom: ?string, serviceTo: ?string, suggestedYear: ?int}
	 */
	private function choice(Payment $p, Document $document, array $rules): ?array {
		$paidOn = substr($p->getPaidOn(), 0, 10);
		$other = TurnOfYear::otherYear($paidOn, $rules['turnOfYearDays']);
		if ($other === null || $document->getType() !== 'invoice' || $p->getAmount() <= 0 || !in_array($p->getMethod(), Payment::METHODS, true) || $this->wentBack($p)) {
			return null;
		}
		$paidYear = (int)substr($paidOn, 0, 4);
		$day = static fn (?string $date): ?string => $date !== null && $date !== '' ? substr($date, 0, 10) : null;
		$due = $day($document->getDueDate());
		$from = $day($document->getServiceDateFrom());
		$to = $day($document->getServiceDateTo()) ?? $from;
		$from ??= $to;
		$suggested = null;
		if ($due === null || $this->isNear($due, $paidYear, $other, $rules)) {
			$suggested = $rules['turnOfYearByDueDate'] ? $due : ($from !== null && substr($from, 0, 4) === substr((string)$to, 0, 4) ? $from : null);
			$suggested = $suggested !== null ? (int)substr($suggested, 0, 4) : null;
		}
		return ['paidOn' => $paidOn, 'paidYear' => $paidYear, 'otherYear' => $other, 'countYear' => $p->getCountYear(), 'due' => $due,
			'serviceFrom' => $from, 'serviceTo' => $to, 'suggestedYear' => in_array($suggested, [$paidYear, $other], true) ? $suggested : null];
	}

	/** @param array{turnOfYearDays: int} $rules */
	private function isNear(string $due, int $paidYear, int $other, array $rules): bool {
		return TurnOfYear::otherYear($due, $rules['turnOfYearDays']) !== null && in_array((int)substr($due, 0, 4), [$paidYear, $other], true);
	}

	/** Whether the same amount was taken back or returned later: then nothing was received. */
	private function wentBack(Payment $p): bool {
		foreach ($this->payments->findByDocument($p->getCompanyId(), $p->getDocumentId()) as $other) {
			if ($other->getReversesId() === $p->getId() || ($other->getAmount() === -$p->getAmount() && $other->getPaidOn() >= $p->getPaidOn())) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether to ask without being asked to.
	 *
	 * @param array{paidOn: string, paidYear: int, otherYear: int, due: ?string, suggestedYear: ?int} $choice
	 * @param array{turnOfYearDays: int, turnOfYearByDueDate: bool} $rules
	 */
	private function mayRecur(Payment $p, Document $document, array $choice, array $rules): bool {
		// Due at another time of the year, or in the year of the payment anyway
		if ($document->getCustomerId() === null || $choice['suggestedYear'] === $choice['paidYear']
			|| ($choice['due'] !== null && !$this->isNear($choice['due'], $choice['paidYear'], $choice['otherYear'], $rules))) {
			return false;
		}
		$paidOn = new DateTimeImmutable($choice['paidOn']);
		$others = $this->payments->findReceived($p->getCompanyId(), $paidOn->modify('-' . self::LOOK_AROUND)->format('Y-m-d'),
			$paidOn->modify('+' . self::LOOK_AROUND)->format('Y-m-d'), $document->getCustomerId());
		// The customer may buy other things as well
		$similar = array_values(array_filter($others, static fn (Payment $o): bool => abs($o->getAmount() - $p->getAmount()) * 100 <= $p->getAmount() * self::MAX_SPREAD_PERCENT));
		return SuggestionFinder::find(array_map(static fn (Payment $o): array => [
			'key' => 'customer', 'name' => '', 'date' => substr($o->getPaidOn(), 0, 10), 'amount' => $p->getAmount(), 'source' => 'payment',
		], $similar)) !== [];
	}

	/** @return array{turnOfYearDays: int, turnOfYearByDueDate: bool} */
	private function rules(int $companyId): array {
		$company = $this->companies->find($companyId);
		return $this->countries->get($company->getCountryCode())->getCashBasisRules((bool)$company->getSmallBusiness());
	}
}
