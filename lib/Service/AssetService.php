<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Asset\Depreciation;
use OCA\Faktura\Asset\DepreciationRules;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Asset;
use OCA\Faktura\Db\AssetMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\ExpenseCalculator;
use OCA\Faktura\Expense\ExpenseCategories;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Asset register (Anlagenverzeichnis): fixed assets with acquisition cost,
 * useful life and depreciation method. The yearly depreciation is computed
 * from that (Asset\Depreciation) and counted in the cash-basis summary; a
 * receipt line linked to an asset is left out there instead.
 */
class AssetService {
	use TTransactional;

	/** Expense categories offered when taking an asset over from a receipt */
	public const ASSET_CATEGORIES = ['depreciation', 'low_value_assets'];

	public function __construct(
		private IDBConnection $db,
		private AssetMapper $assets,
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $lines,
		private CompanyMapper $companies,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private AuditLogService $audit,
		private ITimeFactory $time,
	) {
	}

	/**
	 * The register for a year: every asset with its depreciation in that
	 * year and book values, plus the rules of the company's country.
	 *
	 * @return array{year: int, rules: array<string, mixed>, assets: list<array<string, mixed>>, totals: array{cost: int, opening: int, amount: int, deductible: int, closing: int}}
	 */
	public function register(string $userId, int $companyId, ?int $year = null): array {
		$this->access->requireMember($userId, $companyId);
		$year ??= $this->currentYear();
		$rules = $this->rules($companyId);
		$out = [];
		$totals = ['cost' => 0, 'opening' => 0, 'amount' => 0, 'deductible' => 0, 'closing' => 0];
		foreach ($this->assets->findByCompany($companyId) as $asset) {
			// Not yet in service, or sold/scrapped before the year: not in this year's register
			$disposed = $asset->getDisposedOn();
			if ((int)substr($asset->getInServiceOn(), 0, 4) > $year || ($disposed !== null && (int)substr($disposed, 0, 4) < $year)) {
				continue;
			}
			$view = $this->view($asset, $rules, $year);
			$out[] = $view;
			if ($view['opening'] > 0 || $view['amount'] > 0) {
				$totals['cost'] += $asset->getCost();
				$totals['opening'] += $view['opening'];
				$totals['amount'] += $view['amount'];
				$totals['deductible'] += $view['deductible'];
				$totals['closing'] += $view['closing'];
			}
		}
		return ['year' => $year, 'rules' => self::rulesView($rules), 'assets' => $out, 'totals' => $totals];
	}

	/**
	 * Depreciation entries of a year for the cash-basis summary, and the
	 * receipt lines that must not count there (they belong to an asset).
	 *
	 * @return array{entries: list<array{asset: Asset, amount: int}>, linkedLines: list<int>}
	 */
	public function forCashBasis(int $companyId, int $year): array {
		$rules = $this->rules($companyId);
		$entries = [];
		foreach ($this->assets->findByCompany($companyId) as $asset) {
			$amount = ExpenseCalculator::businessShare(Depreciation::amountIn($this->schedule($asset, $rules), $year), $asset->getPrivatePercentE6());
			if ($amount !== 0) {
				$entries[] = ['asset' => $asset, 'amount' => $amount];
			}
		}
		return ['entries' => $entries, 'linkedLines' => $this->assets->linkedLineIds($companyId)];
	}

	/** @return array<string, mixed> */
	public function get(string $userId, int $companyId, int $id): array {
		$this->access->requireMember($userId, $companyId);
		$asset = $this->assets->findInCompany($companyId, $id);
		$rules = $this->rules($companyId);
		$year = $this->currentYear();
		return $this->view($asset, $rules, $year) + ['schedule' => $this->schedule($asset, $rules)];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function create(string $userId, int $companyId, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		$asset = $this->atomic(function () use ($input, $userId, $companyId): Asset {
			// Nobody reverses the receipt while it is taken over
			$this->audit->lock($companyId);
			$asset = new Asset();
			$asset->setCompanyId($companyId);
			$this->apply($asset, $companyId, $input);
			$now = $this->time->getTime();
			$asset->setCreatedAt($now);
			$asset->setUpdatedAt($now);
			$asset = $this->assets->insert($asset);
			$this->audit->record($companyId, $userId, 'asset', (int)$asset->getId(), 'create', self::audited($asset));
			return $asset;
		}, $this->db);
		return $this->get($userId, $companyId, (int)$asset->getId());
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	public function update(string $userId, int $companyId, int $id, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($id, $input, $userId, $companyId): void {
			$this->audit->lock($companyId);
			$asset = $this->assets->findInCompany($companyId, $id);
			$before = self::audited($asset);
			$this->apply($asset, $companyId, $input);
			$changes = AuditDiff::changes($before, self::audited($asset));
			if ($changes !== []) {
				$asset->setUpdatedAt($this->time->getTime());
				$this->assets->update($asset);
				$this->audit->record($companyId, $userId, 'asset', (int)$asset->getId(), 'update', ['changes' => $changes]);
			}
		}, $this->db);
		return $this->get($userId, $companyId, $id);
	}

	public function delete(string $userId, int $companyId, int $id): void {
		$this->access->requireEditor($userId, $companyId);
		$asset = $this->assets->findInCompany($companyId, $id);
		$this->atomic(function () use ($asset, $userId, $companyId): void {
			$this->assets->delete($asset);
			$this->audit->record($companyId, $userId, 'asset', (int)$asset->getId(), 'delete', self::audited($asset));
		}, $this->db);
	}

	/**
	 * Booked receipt lines of the asset categories that no asset uses yet,
	 * with the cost to take over (net plus input tax that is not deductible).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function candidates(string $userId, int $companyId): array {
		$this->access->requireMember($userId, $companyId);
		return $this->openCandidates($companyId);
	}

	/** @return list<array<string, mixed>> */
	private function openCandidates(int $companyId): array {
		$linked = array_flip($this->assets->linkedLineIds($companyId));
		$expenses = $this->expenses->findAllInCompany($companyId, 100000);
		$booked = array_values(array_filter(
			$expenses,
			static fn ($e) => $e->getStatus() === 'booked' && $e->getReversesId() === null && $e->getGrossTotal() > 0,
		));
		$reversed = [];
		foreach ($expenses as $e) {
			if ($e->getReversesId() !== null) {
				$reversed[(int)$e->getReversesId()] = true;
			}
		}
		$byExpense = $this->lines->findByExpenses($companyId, array_map(static fn ($e): int => (int)$e->getId(), $booked));
		$out = [];
		foreach ($booked as $expense) {
			if (isset($reversed[(int)$expense->getId()])) {
				continue;
			}
			foreach ($byExpense[$expense->getId()] ?? [] as $line) {
				if (isset($linked[(int)$line->getId()]) || !in_array($line->getCategory(), self::ASSET_CATEGORIES, true)) {
					continue;
				}
				$out[] = [
					'expenseId' => (int)$expense->getId(),
					'expenseLineId' => (int)$line->getId(),
					'number' => $expense->getNumber(),
					'supplierName' => $expense->getSupplierName(),
					'receiptDate' => $expense->getReceiptDate(),
					'description' => $line->getDescription(),
					'category' => $line->getCategory(),
					'categoryLabel' => ExpenseCategories::label($line->getCategory()),
					'net' => $line->getNet(),
					'cost' => $line->getNet() + self::vatInCost($expense, $line),
					'privatePercent' => ScaledDecimal::toString($line->getPrivatePercentE6()),
				];
			}
		}
		return $out;
	}

	/** VAT that is part of the cost, as it was when the receipt was booked. */
	private static function vatInCost(Expense $expense, ExpenseLine $line): int {
		return $line->getTax() - ExpenseCalculator::deductibleTax($line->getTax(), (bool)$line->getDeductible(), 0, $expense->getDeductibleTax() === 0);
	}

	/** @return list<mixed> what decides whether the asset may be written off at once */
	private static function lowValueBasis(Asset $a): array {
		return [$a->getMethod(), $a->getCost(), $a->getAcquiredOn(), $a->getExpenseLineId()];
	}

	/** Cost compared with the low-value limit: in Germany always without VAT. */
	private function lowValueCost(Asset $a, DepreciationRules $rules): int {
		$companyId = $a->getCompanyId();
		if (!$rules->lowValueNet) {
			return $a->getCost();
		}
		if ($a->getExpenseLineId() !== null) {
			/** @var ExpenseLine $line */
			$line = $this->lines->findInCompany($companyId, $a->getExpenseLineId());
			/** @var Expense $expense */
			$expense = $this->expenses->findInCompany($companyId, $line->getExpenseId());
			// In proportion: the asset may be only a part of the line, or cost more than it
			$cost = $line->getNet() + self::vatInCost($expense, $line);
			return $cost > 0 ? (int)round($a->getCost() * $line->getNet() / $cost) : $a->getCost();
		}
		$company = $this->companies->find($companyId);
		if (!$company->getSmallBusiness()) {
			return $a->getCost();
		}
		// Entered by hand, so the rate is not known: taken as the standard rate, the first one
		$standard = $this->countries->get($company->getCountryCode())->getVatRates(new DateTimeImmutable($a->getAcquiredOn()))[0]->rate;
		return ExpenseCalculator::split($a->getCost(), ScaledDecimal::toInt($standard), true)['net'];
	}

	/** @param array<string, mixed> $input */
	private function apply(Asset $a, int $companyId, array $input): void {
		$rules = $this->rules($companyId);
		$before = self::lowValueBasis($a);
		$v = new Validator($input);
		$values = [];
		$a->setName((string)$v->string('name', true, 255));
		$category = $v->oneOf('category', self::ASSET_CATEGORIES, 'depreciation');
		$a->setCategory((string)$category);
		foreach (['acquiredOn' => true, 'inServiceOn' => false, 'disposedOn' => false] as $field => $required) {
			$value = $v->string($field, $required, 10);
			if ($value !== null && $value !== '' && !self::isDate($value)) {
				$v->addError($field, 'Invalid date');
				$value = null;
			}
			$values[$field] = $value !== '' ? $value : null;
		}
		$acquired = (string)($values['acquiredOn'] ?? '');
		$a->setAcquiredOn($acquired);
		$a->setInServiceOn((string)($values['inServiceOn'] ?? $acquired));
		if ($a->getInServiceOn() !== '' && $a->getInServiceOn() < $acquired) {
			$v->addError('inServiceOn', 'Before the acquisition');
		}
		$a->setDisposedOn($values['disposedOn'] ?? null);
		if ($a->getDisposedOn() !== null && $a->getDisposedOn() < $a->getInServiceOn()) {
			$v->addError('disposedOn', 'Before it was put into service');
		}

		$cost = $v->decimalE6('cost', true);
		if ($cost !== null && $cost % 10000 !== 0) {
			$v->addError('cost', 'At most 2 decimal places');
		}
		$a->setCost(intdiv((int)$cost, 10000));
		$method = (string)$v->oneOf('method', Depreciation::METHODS, Depreciation::LINEAR);
		$a->setMethod($method);
		$life = $v->int('usefulLifeYears', 0, 100) ?? 0;
		if ($method !== Depreciation::IMMEDIATE && $life < 1) {
			$v->addError('usefulLifeYears', 'Required');
		}
		$a->setUsefulLifeYears($life);
		$rate = $v->decimalE6('decliningRate') ?? 0;
		if ($method === Depreciation::DECLINING) {
			$max = $rules->maxDecliningPercent($acquired, max($life, 1));
			if ($max === null) {
				$v->addError('method', 'Declining balance is not allowed for this acquisition date');
			} elseif ($rate <= 0 || $rate > (int)round($max * 1_000_000)) {
				$v->addError('decliningRate', 'Out of range');
			}
		} else {
			$rate = 0;
		}
		$a->setDecliningRateE6($rate);
		$private = $v->decimalE6('privatePercent') ?? 0;
		if ($private < 0 || $private > 100_000_000) {
			$v->addError('privatePercent', 'Out of range');
		}
		$a->setPrivatePercentE6($private);
		$a->setNote($v->string('note', false, 2000));

		if (array_key_exists('expenseLineId', $input)) {
			$lineId = $input['expenseLineId'] === null || $input['expenseLineId'] === '' ? null : (int)$input['expenseLineId'];
			if ($lineId !== null && $lineId !== $a->getExpenseLineId()) {
				$candidate = null;
				foreach ($this->openCandidates($companyId) as $c) {
					if ($c['expenseLineId'] === $lineId) {
						$candidate = $c;
					}
				}
				if ($candidate === null) {
					$v->addError('expenseLineId', 'Receipt line not available');
				} else {
					$a->setExpenseId($candidate['expenseId']);
				}
			}
			$a->setExpenseLineId($lineId);
			if ($lineId === null) {
				$a->setExpenseId(null);
			}
		}
		$v->throwIfInvalid();
		// Once accepted, it stays: the company may no longer be a small business when the asset is sold
		if ($method === Depreciation::IMMEDIATE && self::lowValueBasis($a) !== $before && $this->lowValueCost($a, $rules) > $rules->lowValueLimit) {
			throw new ValidationException(['method' => 'Only for low-value assets']);
		}
	}

	private function currentYear(): int {
		return (int)substr(LocalDate::today($this->time), 0, 4);
	}

	private function rules(int $companyId): DepreciationRules {
		return $this->countries->get($this->companies->find($companyId)->getCountryCode())->getDepreciationRules();
	}

	/** @return list<array{year: int, opening: int, amount: int, closing: int, kind: string}> */
	private function schedule(Asset $a, DepreciationRules $rules): array {
		return Depreciation::schedule(
			$a->getCost(), $a->getInServiceOn(), $a->getUsefulLifeYears(), $a->getMethod(), $rules,
			$a->getDecliningRateE6() / 1_000_000, $a->getDisposedOn(),
		);
	}

	/** @return array<string, mixed> */
	private function view(Asset $a, DepreciationRules $rules, int $year): array {
		$schedule = $this->schedule($a, $rules);
		$amount = Depreciation::amountIn($schedule, $year);
		$start = (int)substr($a->getInServiceOn(), 0, 4);
		$opening = match (true) {
			$start > $year => 0,
			$start === $year => $a->getCost(),
			default => Depreciation::bookValueAt($a->getCost(), $schedule, $year - 1),
		};
		return [
			'id' => (int)$a->getId(),
			'name' => $a->getName(),
			'category' => $a->getCategory(),
			'acquiredOn' => $a->getAcquiredOn(),
			'inServiceOn' => $a->getInServiceOn(),
			'cost' => $a->getCost(),
			'usefulLifeYears' => $a->getUsefulLifeYears(),
			'method' => $a->getMethod(),
			'decliningRate' => ScaledDecimal::toString($a->getDecliningRateE6()),
			'privatePercent' => ScaledDecimal::toString($a->getPrivatePercentE6()),
			'expenseId' => $a->getExpenseId(),
			'expenseLineId' => $a->getExpenseLineId(),
			'disposedOn' => $a->getDisposedOn(),
			'note' => $a->getNote(),
			'opening' => $opening,
			'amount' => $amount,
			'deductible' => ExpenseCalculator::businessShare($amount, $a->getPrivatePercentE6()),
			'closing' => $start > $year ? 0 : Depreciation::bookValueAt($a->getCost(), $schedule, $year),
			'lastYear' => $schedule === [] ? null : end($schedule)['year'],
		];
	}

	/** @return array<string, mixed> */
	private static function rulesView(DepreciationRules $rules): array {
		return [
			'lowValueLimit' => $rules->lowValueLimit,
			'lowValueNet' => $rules->lowValueNet,
			'firstYear' => $rules->firstYear,
			'lowValueLaw' => $rules->lowValueLaw,
			'linearLaw' => $rules->linearLaw,
			'declining' => $rules->declining,
		];
	}

	/** @return array<string, mixed> */
	private static function audited(Asset $a): array {
		return [
			'name' => $a->getName(), 'category' => $a->getCategory(), 'acquired_on' => $a->getAcquiredOn(),
			'in_service_on' => $a->getInServiceOn(), 'cost' => $a->getCost(), 'useful_life_years' => $a->getUsefulLifeYears(),
			'method' => $a->getMethod(), 'declining_rate_e6' => $a->getDecliningRateE6(), 'private_percent_e6' => $a->getPrivatePercentE6(),
			'expense_line_id' => $a->getExpenseLineId(), 'disposed_on' => $a->getDisposedOn(),
		];
	}

	private static function isDate(string $value): bool {
		return (DateTimeImmutable::createFromFormat('!Y-m-d', $value) ?: null)?->format('Y-m-d') === $value;
	}
}
