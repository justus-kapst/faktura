<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Asset\CarRules;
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
use OCA\Faktura\Exception\PastYearsException;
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
	 * "unregistered" are receipts paid in the year that should be an asset but
	 * are not in the register, so they count in full.
	 *
	 * @return array{entries: list<array{asset: Asset, amount: int}>, linkedLines: list<int>, unregistered: list<array<string, mixed>>}
	 */
	public function forCashBasis(int $companyId, int $year): array {
		$rules = $this->rules($companyId);
		$entries = [];
		foreach ($this->assets->findByCompany($companyId) as $asset) {
			$amount = $this->deductibleIn($asset, $rules, $year);
			if ($amount !== 0) {
				$entries[] = ['asset' => $asset, 'amount' => $amount];
			}
		}
		return [
			'entries' => $entries,
			'linkedLines' => $this->assets->linkedLineIds($companyId),
			'unregistered' => array_values(array_filter(
				$this->openCandidates($companyId),
				static fn (array $c): bool => $c['needsAsset'] && (int)substr((string)$c['paidOn'], 0, 4) === $year,
			)),
		];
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
	 * @param array<string, mixed> $input confirmPastYears: the user agreed to change years that are over
	 * @return array<string, mixed>
	 * @throws PastYearsException
	 */
	public function update(string $userId, int $companyId, int $id, array $input): array {
		$this->access->requireEditor($userId, $companyId);
		$this->atomic(function () use ($id, $input, $userId, $companyId): void {
			$this->audit->lock($companyId);
			$asset = $this->assets->findInCompany($companyId, $id);
			$before = self::audited($asset);
			$rules = $this->rules($companyId);
			$past = $this->pastYears($asset, $rules);
			$this->apply($asset, $companyId, $input);
			$changed = self::changedYears($past, $this->pastYears($asset, $rules));
			if ($changed !== [] && ($input['confirmPastYears'] ?? false) !== true) {
				throw new PastYearsException($changed);
			}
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
		$rules = $this->rules($companyId);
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
				$cost = $line->getNet() + self::vatInCost($expense, $line);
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
					'cost' => $cost,
					'paidOn' => $expense->getPaidOn(),
					// Counts in full as long as it is not in the register
					'needsAsset' => $line->getCategory() === 'depreciation' || ($rules->lowValueNet ? $line->getNet() : $cost) > $rules->lowValueLimit,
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
		foreach (['acquiredOn' => true, 'inServiceOn' => false, 'disposedOn' => false, 'firstRegisteredOn' => false] as $field => $required) {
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

		$a->setCost($v->cents('cost', 1));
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
		$this->applyType($a, $rules, $v, $values);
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
		$cars = $rules->cars;
		$a->setRecognizedCost($cars === null || $a->getAssetType() === CarRules::OTHER ? null
			: $cars->recognizedCost($a->getCost(), $this->isNetCost($a), $a->getNewPrice()));
	}

	/**
	 * Kind of the asset and what the country asks for it.
	 *
	 * @param array<string, ?string> $dates valid dates of the input
	 */
	private function applyType(Asset $a, DepreciationRules $rules, Validator $v, array $dates): void {
		$type = (string)$v->oneOf('assetType', CarRules::TYPES, CarRules::OTHER);
		$used = $v->bool('used');
		$newPrice = $v->string('newPrice', false, 20);
		$newPrice = $newPrice === null || $newPrice === '' ? null : $v->cents('newPrice', 1);
		$cars = $rules->cars;
		if ($cars === null) {
			$type = CarRules::OTHER;
		}
		$car = $type !== CarRules::OTHER;
		$first = $car && $used ? $dates['firstRegisteredOn'] ?? null : null;
		$a->setAssetType($type);
		$a->setUsed($used ? 1 : 0);
		$a->setFirstRegisteredOn($first);
		if ($a->getMethod() === Depreciation::DECLINING && $type === CarRules::CAR) {
			$v->addError('method', 'Declining balance is not allowed for cars with CO₂ emissions');
		} elseif ($a->getMethod() === Depreciation::DECLINING && $used && $rules->decliningNewOnly) {
			$v->addError('method', 'Declining balance is not allowed for used assets');
		}
		if (!$car || $a->getAcquiredOn() === '') {
			$a->setNewPrice(null);
			return;
		}
		if ($used && $first === null) {
			$v->addError('firstRegisteredOn', 'Required');
		} elseif ($first !== null && $first > $a->getAcquiredOn()) {
			$v->addError('firstRegisteredOn', 'After the acquisition');
			$first = null;
		}
		$needed = $first !== null && CarRules::needsNewPrice($a->getAcquiredOn(), $first);
		if ($needed && $newPrice === null) {
			$v->addError('newPrice', 'Required');
		}
		$a->setNewPrice($needed ? $newPrice : null);
		if ($a->getMethod() !== Depreciation::IMMEDIATE && $a->getUsefulLifeYears() > 0 && $a->getUsefulLifeYears() < $cars->minLifeYears($a->getAcquiredOn(), $first)) {
			$v->addError('usefulLifeYears', 'Too short for a car');
		}
	}

	/** Whether the VAT of a car was deducted, so that its cost is net. */
	private function isNetCost(Asset $a): bool {
		if ($a->getExpenseLineId() !== null) {
			/** @var ExpenseLine $line */
			$line = $this->lines->findInCompany($a->getCompanyId(), $a->getExpenseLineId());
			/** @var Expense $expense */
			$expense = $this->expenses->findInCompany($a->getCompanyId(), $line->getExpenseId());
			return $line->getTax() > 0 && self::vatInCost($expense, $line) === 0;
		}
		// Entered by hand: only cars without emissions, and only up to twice the limit
		return $a->getAssetType() === CarRules::CAR_ZERO && !$this->companies->find($a->getCompanyId())->getSmallBusiness()
			&& $a->getCost() < 2 * ($this->rules($a->getCompanyId())->cars?->maxCost ?? 0);
	}

	/** Depreciation of a year that counts as an expense: the part recognized for tax, without the private share. */
	private function deductibleIn(Asset $a, DepreciationRules $rules, int $year): int {
		$schedule = $this->schedule($a, $rules, $a->getRecognizedCost() ?? $a->getCost());
		return ExpenseCalculator::businessShare(Depreciation::amountIn($schedule, $year), $a->getPrivatePercentE6());
	}

	/** @return array<int, int> deductible depreciation of the years that are over */
	private function pastYears(Asset $a, DepreciationRules $rules): array {
		$out = [];
		for ($year = (int)substr($a->getInServiceOn(), 0, 4); $year < $this->currentYear(); $year++) {
			$out[$year] = $this->deductibleIn($a, $rules, $year);
		}
		return $out;
	}

	/**
	 * @param array<int, int> $before
	 * @param array<int, int> $after
	 * @return list<array{year: int, before: int, after: int}>
	 */
	private static function changedYears(array $before, array $after): array {
		$years = array_keys($before + $after);
		sort($years);
		$out = [];
		foreach ($years as $year) {
			if (($before[$year] ?? 0) !== ($after[$year] ?? 0)) {
				$out[] = ['year' => $year, 'before' => $before[$year] ?? 0, 'after' => $after[$year] ?? 0];
			}
		}
		return $out;
	}

	private function currentYear(): int {
		return (int)substr(LocalDate::today($this->time), 0, 4);
	}

	private function rules(int $companyId): DepreciationRules {
		return $this->countries->get($this->companies->find($companyId)->getCountryCode())->getDepreciationRules();
	}

	/** @return list<array{year: int, opening: int, amount: int, closing: int, kind: string}> */
	private function schedule(Asset $a, DepreciationRules $rules, ?int $cost = null): array {
		return Depreciation::schedule(
			$cost ?? $a->getCost(), $a->getInServiceOn(), $a->getUsefulLifeYears(), $a->getMethod(), $rules,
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
			'assetType' => $a->getAssetType(),
			'used' => $a->getUsed() === 1,
			'firstRegisteredOn' => $a->getFirstRegisteredOn(),
			'newPrice' => $a->getNewPrice(),
			'recognizedCost' => $a->getRecognizedCost() ?? $a->getCost(),
			'note' => $a->getNote(),
			'opening' => $opening,
			'amount' => $amount,
			'deductible' => $this->deductibleIn($a, $rules, $year),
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
			'decliningNewOnly' => $rules->decliningNewOnly,
			'cars' => $rules->cars,
		];
	}

	/** @return array<string, mixed> */
	private static function audited(Asset $a): array {
		return [
			'name' => $a->getName(), 'category' => $a->getCategory(), 'acquired_on' => $a->getAcquiredOn(),
			'in_service_on' => $a->getInServiceOn(), 'cost' => $a->getCost(), 'useful_life_years' => $a->getUsefulLifeYears(),
			'method' => $a->getMethod(), 'declining_rate_e6' => $a->getDecliningRateE6(), 'private_percent_e6' => $a->getPrivatePercentE6(),
			'expense_line_id' => $a->getExpenseLineId(), 'disposed_on' => $a->getDisposedOn(),
			'asset_type' => $a->getAssetType(), 'used' => $a->getUsed(), 'first_registered_on' => $a->getFirstRegisteredOn(),
			'new_price' => $a->getNewPrice(), 'recognized_cost' => $a->getRecognizedCost(),
		];
	}

	private static function isDate(string $value): bool {
		return (DateTimeImmutable::createFromFormat('!Y-m-d', $value) ?: null)?->format('Y-m-d') === $value;
	}
}
