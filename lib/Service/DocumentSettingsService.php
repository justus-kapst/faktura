<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Mail\MailTexts;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/** Number ranges, default terms and default texts of a company. */
class DocumentSettingsService {
	use TTransactional;

	public function __construct(
		private IDBConnection $db,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private NumberRangeService $numbers,
		private AuditLogService $audit,
		private ITimeFactory $time,
	) {
	}

	/** @return array<string, mixed> */
	public function get(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		$company = $this->companies->find($companyId);
		return [
			'numberRanges' => $this->numbers->overview($companyId, $this->today()),
			'paymentTermsDays' => $company->getPaymentTermsDays(),
			'quoteValidDays' => $company->getQuoteValidDays(),
			'discountPercent' => self::percent($company),
			'discountDays' => $company->getDiscountDays(),
			'texts' => DocumentTexts::of($company),
			'mailExamples' => ['invoiceMail' => MailTexts::example('invoice'), 'quoteMail' => MailTexts::example('quote')],
		];
	}

	/**
	 * Everything is saved or nothing. Number ranges that are not given stay
	 * as they are.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed> like get()
	 * @throws ValidationException
	 */
	public function update(string $userId, int $companyId, array $input): array {
		$this->access->requireOwner($userId, $companyId);
		$v = new Validator($input);
		$paymentTerms = $v->int('paymentTermsDays', 0, 365);
		$validDays = $v->int('quoteValidDays', 0, 365);
		$discount = $v->decimalE6('discountPercent');
		$discountDays = $v->int('discountDays', 0, 365);
		if ($discount !== null && ($discount < 0 || $discount >= 100_000_000)) {
			$v->addError('discountPercent', 'Out of range');
		} elseif (($discount ?? 0) > 0 && $discountDays === null && !isset($v->errors()['discountDays'])) {
			$v->addError('discountDays', 'Required');
		}
		$tv = new Validator(is_array($input['texts'] ?? null) ? $input['texts'] : []);
		$texts = [];
		foreach (DocumentTexts::KEYS as $key) {
			$texts[$key] = $tv->string($key, false, 10000);
		}
		foreach ($tv->errors() as $key => $message) {
			$v->addError('texts.' . $key, $message);
		}
		$ranges = $this->ranges($input['numberRanges'] ?? [], $v);
		$v->throwIfInvalid();

		$today = $this->today();
		$this->numbers->prepareConfigure($companyId, $today);
		$this->atomic(function () use ($userId, $companyId, $paymentTerms, $validDays, $discount, $discountDays, $texts, $ranges, $today): void {
			$this->audit->lock($companyId);
			$company = $this->companies->find($companyId);
			$before = $this->state($companyId, $today);
			$texts = array_filter($texts, static fn (?string $t): bool => $t !== null);
			$company->setPaymentTermsDays($paymentTerms);
			$company->setQuoteValidDays($validDays);
			$company->setDiscountPercentE6(($discount ?? 0) > 0 ? $discount : null);
			$company->setDiscountDays(($discount ?? 0) > 0 ? $discountDays : null);
			$company->setDocumentTexts($texts === [] ? null : json_encode($texts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
			$company->setUpdatedAt($this->time->getTime());
			$this->companies->update($company);
			$errors = $this->numbers->configure($companyId, $ranges, $today);
			if ($errors !== []) {
				$fields = [];
				foreach ($errors as $field => $message) {
					$fields['numberRanges.' . $field] = $message;
				}
				throw new ValidationException($fields);
			}
			$changes = AuditDiff::changes($before, $this->state($companyId, $today));
			if ($changes !== []) {
				$this->audit->record($companyId, $userId, 'company', $companyId, 'update', ['changes' => $changes]);
			}
		}, $this->db);
		return $this->get($userId, $companyId);
	}

	/** @return array<string, array{pattern: string, next: ?int}> */
	private function ranges(mixed $rows, Validator $v): array {
		$ranges = [];
		foreach (is_array($rows) ? $rows : [] as $row) {
			$type = is_array($row) ? ($row['type'] ?? null) : null;
			if (!in_array($type, NumberRangeService::CONFIGURABLE, true)) {
				$v->addError('numberRanges', 'Invalid value');
				continue;
			}
			$rv = new Validator($row);
			$ranges[$type] = ['pattern' => (string)$rv->string('pattern', true, 40), 'next' => $rv->int('next', 1)];
			foreach ($rv->errors() as $field => $message) {
				$v->addError('numberRanges.' . $type . '.' . $field, $message);
			}
		}
		return $ranges;
	}

	/** @return array<string, mixed> flat, for the audit log */
	private function state(int $companyId, DateTimeImmutable $today): array {
		$company = $this->companies->find($companyId);
		$state = ['paymentTermsDays' => $company->getPaymentTermsDays(), 'quoteValidDays' => $company->getQuoteValidDays(),
			'discountPercent' => self::percent($company), 'discountDays' => $company->getDiscountDays()] + DocumentTexts::of($company);
		foreach ($this->numbers->overview($companyId, $today) as $range) {
			$state['numberRange.' . $range['type']] = $range['preview'] . ' (' . $range['pattern'] . ')';
		}
		return $state;
	}

	private static function percent(Company $company): ?string {
		return $company->getDiscountPercentE6() === null ? null : ScaledDecimal::toString($company->getDiscountPercentE6());
	}

	private function today(): DateTimeImmutable {
		return new DateTimeImmutable(LocalDate::today($this->time));
	}
}
