<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Asset\CarRules;
use OCA\Faktura\Asset\Depreciation;
use OCA\Faktura\Asset\DepreciationRules;
use OCA\Faktura\Asset\Disposal;
use OCA\Faktura\Asset\ProfitAllowances;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Asset;
use OCA\Faktura\Db\AssetMapper;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseLine;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\FinalizationException;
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
	 * @return array{year: int, rules: array<string, mixed>, assets: list<array<string, mixed>>, totals: array{cost: int, opening: int, additions: int, amount: int, deductible: int, disposals: int, closing: int}}
	 */
	public function register(string $userId, int $companyId, ?int $year = null): array {
		$this->access->requireMember($userId, $companyId);
		$year ??= $this->currentYear();
		$rules = $this->rules($companyId);
		$out = [];
		$totals = ['cost' => 0, 'opening' => 0, 'additions' => 0, 'amount' => 0, 'deductible' => 0, 'disposals' => 0, 'closing' => 0];
		foreach ($this->assets->findByCompany($companyId) as $asset) {
			// Not yet in service, or sold/scrapped before the year: not in this year's register
			$disposed = $asset->getDisposedOn();
			if ((int)substr($asset->getInServiceOn(), 0, 4) > $year || ($disposed !== null && (int)substr($disposed, 0, 4) < $year)) {
				continue;
			}
			$view = $this->view($asset, $rules, $year);
			$out[] = $view;
			if ($view['opening'] > 0 || $view['additions'] > 0) {
				foreach (array_keys($totals) as $key) {
					$totals[$key] += $view[$key];
				}
			}
		}
		return ['year' => $year, 'rules' => self::rulesView($rules) + ['allowances' => $this->hasAllowances($companyId) ? ProfitAllowances::periods() : null], 'assets' => $out, 'totals' => $totals];
	}

	/**
	 * Depreciation entries of a year for the cash-basis summary, and the
	 * receipt lines that must not count there (they belong to an asset).
	 * "unregistered" are receipts paid in the year that should be an asset but
	 * are not in the register, so they count in full.
	 *
	 * Proceeds are the sale prices of the year, and the values of assets taken
	 * for private use; "counted" is lower for cars above the limit. Warnings
	 * name assets with something missing: kind (how it left) or proceeds; or with
	 * too much private use, see privateWarning().
	 *
	 * @return array{entries: list<array{category: string, date: string, reference: string, amount: int}>, proceeds: list<array{name: string, kind: string, date: string, amount: int, counted: int}>, warnings: list<array{reason: string, asset: string}>, linkedLines: list<int>, unregistered: list<array<string, mixed>>}
	 */
	public function forCashBasis(int $companyId, int $year): array {
		$rules = $this->rules($companyId);
		$fields = $this->countries->get($this->companies->find($companyId)->getCountryCode())->getAssetFormFields();
		$entries = $proceeds = $warnings = [];
		foreach ($this->assets->findByCompany($companyId) as $asset) {
			$parts = $this->deductibleIn($asset, $rules, $year);
			if ($parts['planned'] !== 0) {
				$entries[] = ['category' => $parts['declining'] && $fields['declining'] !== null ? 'depreciation_declining' : $asset->getCategory(),
					'date' => sprintf('%04d-12-31', $year), 'reference' => 'AfA ' . $asset->getName(), 'amount' => $parts['planned']];
			}
			$private = self::privateWarning($asset, $rules, $year);
			if ($private !== null) {
				$warnings[] = ['reason' => $private, 'asset' => $asset->getName()];
			}
			$kind = $asset->getDisposalKind();
			if ($parts['residual'] !== 0) {
				$entries[] = ['category' => $kind === Disposal::DESTROYED && $fields['destroyedIsDepreciation'] ? 'depreciation' : 'asset_book_value',
					'date' => (string)$asset->getDisposedOn(), 'reference' => 'Restbuchwert ' . $asset->getName(), 'amount' => $parts['residual']];
			}
			$left = $asset->getDisposedOn();
			if ($left === null) {
				continue;
			}
			if ((int)substr($left, 0, 4) === $year && ($kind === null || (Disposal::hasProceeds($kind) && $asset->getProceeds() === null))) {
				$warnings[] = ['reason' => $kind === null ? 'kind' : 'proceeds', 'asset' => $asset->getName()];
			}
			$date = $asset->getProceedsOn() ?? $left;
			if ((int)substr($date, 0, 4) === $year && Disposal::hasProceeds($kind) && ($asset->getProceeds() ?? 0) > 0) {
				$proceeds[] = ['name' => $asset->getName(), 'kind' => (string)$kind, 'date' => $date, 'amount' => (int)$asset->getProceeds(), 'counted' => self::countedProceeds($asset)];
			}
		}
		return [
			'entries' => $entries,
			'proceeds' => $proceeds,
			'warnings' => $warnings,
			'linkedLines' => $this->withDiscounts($companyId, $this->assets->linkedLineIds($companyId)),
			'unregistered' => array_values(array_filter(
				$this->openCandidates($companyId),
				static fn (array $c): bool => $c['needsAsset'] && (int)substr((string)$c['paidOn'], 0, 4) === $year,
			)),
		];
	}

	/**
	 * Austria: an asset used for half or more privately is no business asset
	 * (EStR 2000 Rz 479, 2477).
	 *
	 * @return ?string private_since: it was one before, so it has to be taken
	 *                 out at its current value; private_always: never was one, but its book
	 *                 value and proceeds count in this year
	 */
	private static function privateWarning(Asset $a, DepreciationRules $rules, int $year): ?string {
		$limit = $rules->privatePropertyFrom === null ? null : $rules->privatePropertyFrom * 1_000_000;
		$left = $a->getDisposedOn() === null ? null : (int)substr($a->getDisposedOn(), 0, 4);
		if ($limit === null || (int)substr($a->getAcquiredOn(), 0, 4) > $year || $a->privateShareIn($year) < $limit) {
			return null;
		}
		if ($a->getPrivatePercentE6() >= $limit) {
			return $left === $year ? 'private_always' : null;
		}
		return $left === null || $left > $year ? 'private_since' : null;
	}

	private function hasAllowances(int $companyId): bool {
		return $this->countries->get($this->companies->find($companyId)->getCountryCode())->hasProfitAllowances();
	}

	/**
	 * Investment allowance of a year (AT, § 11 EStG): claimed, added back
	 * because the asset left within four years, and open where the user has
	 * not decided yet. Null in countries without it.
	 *
	 * @return ?array{
	 *   claimed: list<array{name: string, percent: int, field: string, base: int, amount: int}>,
	 *   addedBack: list<array{name: string, amount: int}>,
	 *   open: list<array{name: string, percent: int, amount: int}>,
	 *   capped: bool
	 * }
	 */
	public function investmentAllowance(int $companyId, int $year): ?array {
		if (!$this->hasAllowances($companyId)) {
			return null;
		}
		$out = ['claimed' => [], 'addedBack' => [], 'open' => [], 'capped' => false];
		$assets = $this->assets->findByCompany($companyId);
		usort($assets, static fn (Asset $a, Asset $b): int => $a->getId() <=> $b->getId());
		// Bases by year, oldest asset first, so that an added back amount is the one that was claimed
		$left = [];
		foreach ($assets as $a) {
			$bought = (int)substr($a->getAcquiredOn(), 0, 4);
			$rates = ProfitAllowances::rates($a->getAcquiredOn());
			if ($rates === null) {
				continue;
			}
			$base = self::allowanceBase($a);
			$choice = $a->getAllowance();
			if ($choice === null) {
				if ($bought === $year && self::allowanceObstacle($a) === null && $a->getDisposedOn() === null) {
					$out['open'][] = ['name' => $a->getName(), 'percent' => $rates['standard'][0], 'amount' => ProfitAllowances::percentOf($base, $rates['standard'][0])];
				}
				continue;
			}
			if ($choice === ProfitAllowances::NONE) {
				continue;
			}
			$left[$bought] ??= ProfitAllowances::MAX_BASE;
			$counted = min($base, $left[$bought]);
			$left[$bought] -= $counted;
			[$percent, $field] = $rates[$choice];
			$amount = ProfitAllowances::percentOf($counted, $percent);
			if ($bought === $year) {
				$out['claimed'][] = ['name' => $a->getName(), 'percent' => $percent, 'field' => $field, 'base' => $counted, 'amount' => $amount];
				$out['capped'] = $out['capped'] || $counted < $base;
			}
			$gone = $a->getDisposedOn();
			// Not after an accident, a fire or theft (§ 11 Abs. 5 Z 3 EStG)
			if ($gone !== null && (int)substr($gone, 0, 4) === $year && $a->getDisposalKind() !== Disposal::DESTROYED && ProfitAllowances::leftEarly($a->getAcquiredOn(), $gone)) {
				$out['addedBack'][] = ['name' => $a->getName(), 'amount' => $amount];
			}
		}
		return $out;
	}

	/** Cost the allowance is calculated from: recognized for tax, without the private share in the year of the purchase. */
	private static function allowanceBase(Asset $a): int {
		return ExpenseCalculator::businessShare($a->getRecognizedCost() ?? $a->getCost(), $a->getPrivatePercentE6());
	}

	private static function allowanceObstacle(Asset $a): ?string {
		return ProfitAllowances::obstacle($a->getAcquiredOn(), $a->getUsefulLifeYears(), $a->getMethod(), $a->getUsed() === 1, $a->getAssetType(), $a->getPrivatePercentE6());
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

	/**
	 * Adds the lines of cash discounts to the lines they lower.
	 *
	 * @param list<int> $lineIds
	 * @return list<int>
	 */
	public function withDiscounts(int $companyId, array $lineIds): array {
		$discounts = $lineIds === [] ? [] : array_intersect_key($this->lines->findDiscounts($companyId), array_flip($lineIds));
		return [...$lineIds, ...array_values(array_map(static fn (ExpenseLine $l): int => (int)$l->getId(), $discounts))];
	}

	/**
	 * A cash discount lowers the cost of an asset when it is taken (DE § 255
	 * Abs. 1 S. 3 HGB, H 6.2 EStH). In a later year than the purchase the
	 * depreciation would have to change from then on, which the register cannot show.
	 *
	 * @param list<ExpenseLine> $lines of the expense
	 * @throws FinalizationException
	 */
	public function assertDiscount(Expense $expense, array $lines, string $paidOn): void {
		$needsAsset = array_column(array_filter($this->openCandidates($expense->getCompanyId()), static fn (array $c): bool => $c['needsAsset']), null, 'expenseLineId');
		$assets = $this->ofLines($expense->getCompanyId(), $lines);
		foreach ($lines as $line) {
			$asset = $assets[(int)$line->getId()] ?? null;
			$bought = $asset?->getAcquiredOn() ?? (isset($needsAsset[(int)$line->getId()]) ? (string)$expense->getReceiptDate() : null);
			if ($bought !== null && substr($paidOn, 0, 4) > substr($bought, 0, 4)) {
				throw new FinalizationException('discount_asset', 'The cash discount lowers the cost of a fixed asset bought in an earlier year, which Faktura cannot do afterwards. Please reverse the expense and enter it again with the amount paid.');
			}
		}
	}

	/**
	 * Lowers the cost of the assets on the expense by a cash discount, or
	 * raises it again. Within a transaction, after locking.
	 *
	 * @param list<ExpenseLine> $lines of the expense
	 * @param list<ExpenseLine> $discount its lines, in the same order, negative
	 */
	public function applyDiscount(string $userId, Expense $expense, array $lines, array $discount, bool $undo = false): void {
		$companyId = $expense->getCompanyId();
		$withoutInputTax = ExpenseCalculator::withoutInputTax($expense, $lines, (bool)$this->companies->find($companyId)->getSmallBusiness());
		$assets = $this->ofLines($companyId, $lines);
		foreach ($lines as $i => $line) {
			$asset = $assets[(int)$line->getId()] ?? null;
			if ($asset === null || !isset($discount[$i])) {
				continue;
			}
			$full = $line->getNet() + self::vatInCost($line, $withoutInputTax);
			$less = $discount[$i]->getNet() + self::vatInCost($discount[$i], $withoutInputTax);
			[$from, $to] = $undo ? [$full + $less, $full] : [$full, $full + $less];
			// The asset may be only a part of the line, or cost more than it
			$cost = $asset->getCost() >= $from ? $asset->getCost() + $to - $from : (int)round($asset->getCost() * $to / max($from, 1));
			$before = self::audited($asset);
			$asset->setCost(max($cost, 1));
			$this->setRecognizedCost($asset, $this->rules($companyId));
			$asset->setUpdatedAt($this->time->getTime());
			$this->assets->update($asset);
			$this->audit->record($companyId, $userId, 'asset', (int)$asset->getId(), 'update', ['changes' => AuditDiff::changes($before, self::audited($asset))]);
		}
	}

	/**
	 * @param list<ExpenseLine> $lines
	 * @return array<int, Asset> by line id
	 */
	private function ofLines(int $companyId, array $lines): array {
		$ids = array_map(static fn (ExpenseLine $l): int => (int)$l->getId(), $lines);
		$out = [];
		foreach ($this->assets->findByCompany($companyId) as $asset) {
			if (in_array($asset->getExpenseLineId(), $ids, true)) {
				$out[(int)$asset->getExpenseLineId()] = $asset;
			}
		}
		return $out;
	}

	private function setRecognizedCost(Asset $a, DepreciationRules $rules): void {
		$cars = $rules->cars;
		$a->setRecognizedCost($cars === null || $a->getAssetType() === CarRules::OTHER ? null
			: $cars->recognizedCost($a->getCost(), $this->isNetCost($a), $a->getNewPrice()));
	}

	/** @return list<array<string, mixed>> */
	private function openCandidates(int $companyId): array {
		$smallBusiness = (bool)$this->companies->find($companyId)->getSmallBusiness();
		$linked = array_flip($this->assets->linkedLineIds($companyId));
		$discounts = $this->lines->findDiscounts($companyId);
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
			$lines = $byExpense[$expense->getId()] ?? [];
			$withoutInputTax = ExpenseCalculator::withoutInputTax($expense, $lines, $smallBusiness);
			foreach ($lines as $line) {
				if (isset($linked[(int)$line->getId()]) || !in_array($line->getCategory(), self::ASSET_CATEGORIES, true)) {
					continue;
				}
				$discount = $discounts[(int)$line->getId()] ?? null;
				$net = $line->getNet() + ($discount?->getNet() ?? 0);
				$cost = $net + self::vatInCost($line, $withoutInputTax) + ($discount !== null ? self::vatInCost($discount, $withoutInputTax) : 0);
				$out[] = [
					'expenseId' => (int)$expense->getId(),
					'expenseLineId' => (int)$line->getId(),
					'number' => $expense->getNumber(),
					'supplierName' => $expense->getSupplierName(),
					'receiptDate' => $expense->getReceiptDate(),
					'description' => $line->getDescription(),
					'category' => $line->getCategory(),
					'categoryLabel' => ExpenseCategories::label($line->getCategory()),
					// Without a cash discount taken when paying
					'net' => $net,
					'cost' => $cost,
					'paidOn' => $expense->getPaidOn(),
					// Counts in full as long as it is not in the register
					'needsAsset' => $line->getCategory() === 'depreciation' || ($rules->lowValueNet ? $net : $cost) > $rules->lowValueLimit,
					'privatePercent' => ScaledDecimal::toString($line->getPrivatePercentE6()),
				];
			}
		}
		return $out;
	}

	/** VAT that is part of the cost, as it was when the receipt was booked. */
	private static function vatInCost(ExpenseLine $line, bool $withoutInputTax): int {
		return $line->getTax() - ExpenseCalculator::deductibleTax($line->getTax(), (bool)$line->getDeductible(), 0, $withoutInputTax);
	}

	private function vatInCostOf(ExpenseLine $line): int {
		$companyId = $line->getCompanyId();
		/** @var Expense $expense */
		$expense = $this->expenses->findInCompany($companyId, $line->getExpenseId());
		return self::vatInCost($line, ExpenseCalculator::withoutInputTax($expense, $this->lines->findByExpense($companyId, $line->getExpenseId()), (bool)$this->companies->find($companyId)->getSmallBusiness()));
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
			// In proportion: the asset may be only a part of the line, or cost more than it
			$cost = $line->getNet() + $this->vatInCostOf($line);
			return $cost > 0 ? (int)round($a->getCost() * $line->getNet() / $cost) : $a->getCost();
		}
		$company = $this->companies->find($companyId);
		if (!TaxHistory::smallBusinessOn($company, $a->getAcquiredOn())) {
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
		foreach (['acquiredOn' => true, 'inServiceOn' => false, 'disposedOn' => false, 'firstRegisteredOn' => false, 'proceedsOn' => false] as $field => $required) {
			$values[$field] = $v->date($field, $required);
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
		$kind = $a->getDisposedOn() === null ? null : $v->oneOf('disposalKind', Disposal::KINDS);
		$a->setDisposalKind($kind);
		$price = $v->string('proceeds', false, 20);
		$price = $price === null || $price === '' ? null : $v->cents('proceeds');
		$a->setProceeds(Disposal::hasProceeds($kind) ? $price : null);
		// Taken for private use: no money, it counts on that day
		$a->setProceedsOn($kind === Disposal::SOLD ? $values['proceedsOn'] ?? null : null);

		$a->setCost($v->cents('cost', 1));
		$method = (string)$v->oneOf('method', Depreciation::METHODS, Depreciation::LINEAR);
		$a->setMethod($method);
		$life = $v->int('usefulLifeYears', 0, 100) ?? 0;
		if ($method === Depreciation::ELECTRIC) {
			// Fixed shares by law, the useful life does not matter
			$life = count(Depreciation::ELECTRIC_SHARES);
			if ($acquired !== '' && !$rules->allowsElectric($acquired)) {
				$v->addError('method', 'Only for electric vehicles bought in Germany from July 2025 to December 2027');
			}
		}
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
		$this->applyPrivateByYear($a, $v, $input);
		$allowance = $this->hasAllowances($companyId) ? $v->oneOf('allowance', ProfitAllowances::CHOICES) : null;
		$a->setAllowance($allowance === '' ? null : $allowance);
		if ($allowance === ProfitAllowances::STANDARD || $allowance === ProfitAllowances::ECO) {
			$obstacle = $acquired === '' ? null : self::allowanceObstacle($a);
			if ($obstacle !== null) {
				$v->addError('allowance', $obstacle);
			}
		}
		if (array_key_exists('inputTax', $input)) {
			$tax = $v->string('inputTax', false, 20);
			$a->setInputTax($tax === null || $tax === '' ? null : $v->cents('inputTax'));
		}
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
		if ($a->getExpenseLineId() !== null) {
			// Known from the receipt
			$a->setInputTax(null);
		}
		$v->throwIfInvalid();
		// Once accepted, it stays: the company may no longer be a small business when the asset is sold
		if ($method === Depreciation::IMMEDIATE && self::lowValueBasis($a) !== $before && $this->lowValueCost($a, $rules) > $rules->lowValueLimit) {
			throw new ValidationException(['method' => 'Only for low-value assets']);
		}
		$this->setRecognizedCost($a, $rules);
	}

	/**
	 * Private shares of later years, a list of {year, percent}. Left as they
	 * are when the input does not name them.
	 *
	 * @param array<string, mixed> $input
	 */
	private function applyPrivateByYear(Asset $a, Validator $v, array $input): void {
		if (array_key_exists('privateByYear', $input)) {
			$shares = [];
			foreach (array_values((array)($input['privateByYear'] ?? [])) as $i => $row) {
				$rv = new Validator((array)$row);
				$year = $rv->int('year', 1900, 2200);
				$percent = $rv->decimalE6('percent', true) ?? 0;
				if ($percent < 0 || $percent > 100_000_000) {
					$rv->addError('percent', 'Out of range');
				}
				if ($year === null) {
					$rv->addError('year', 'Required');
				} elseif (isset($shares[$year])) {
					$rv->addError('year', 'This year is already in the list');
				} else {
					$shares[$year] = $percent;
				}
				foreach ($rv->errors() as $field => $message) {
					$v->addError('privateByYear.' . $i . '.' . $field, $message);
				}
			}
			ksort($shares);
			$a->setPrivateByYear($shares === [] ? null : json_encode($shares, JSON_THROW_ON_ERROR));
		}
		$first = array_key_first($a->laterPrivateShares());
		if ($first !== null && $a->getAcquiredOn() !== '' && $first <= (int)substr($a->getAcquiredOn(), 0, 4)) {
			$v->addError('privateByYear', 'Only years after the purchase');
		}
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
			return $line->getTax() > 0 && $this->vatInCostOf($line) === 0;
		}
		// Entered by hand: only cars without emissions, and only up to twice the limit
		return $a->getAssetType() === CarRules::CAR_ZERO && !TaxHistory::smallBusinessOn($this->companies->find($a->getCompanyId()), $a->getAcquiredOn())
			&& $a->getCost() < 2 * ($this->rules($a->getCompanyId())->cars?->maxCost ?? 0);
	}

	/**
	 * What of a year counts as an expense: only the part of the cost recognized
	 * for tax. The private share reduces the depreciation, but not the book
	 * value left at the end, just as the proceeds of a sale count in full.
	 *
	 * @return array{planned: int, residual: int, declining: bool}
	 */
	private function deductibleIn(Asset $a, DepreciationRules $rules, int $year): array {
		$schedule = $this->schedule($a, $rules, $a->getRecognizedCost() ?? $a->getCost());
		$parts = Depreciation::in($schedule, $year);
		$parts['planned'] = ExpenseCalculator::businessShare($parts['planned'], $a->privateShareIn($year));
		return $parts;
	}

	/** Proceeds of a car above the limit count in the same proportion as its cost. */
	private static function countedProceeds(Asset $a): int {
		$proceeds = $a->getProceeds() ?? 0;
		$recognized = $a->getRecognizedCost();
		return $recognized === null || $a->getCost() === 0 ? $proceeds : (int)round($proceeds * $recognized / $a->getCost());
	}

	/** @return array<int, int> deductible depreciation and investment allowance of the years that are over */
	private function pastYears(Asset $a, DepreciationRules $rules): array {
		$out = [];
		for ($year = (int)substr($a->getAcquiredOn(), 0, 4); $year < $this->currentYear(); $year++) {
			$parts = $this->deductibleIn($a, $rules, $year);
			$out[$year] = $parts['planned'] + $parts['residual'];
		}
		$bought = (int)substr($a->getAcquiredOn(), 0, 4);
		$rate = ProfitAllowances::rates($a->getAcquiredOn())[$a->getAllowance() ?? ''][0] ?? 0;
		if ($rate > 0 && $bought < $this->currentYear()) {
			$out[$bought] = ($out[$bought] ?? 0) + ProfitAllowances::percentOf(self::allowanceBase($a), $rate);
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
			$cost ?? $a->getCost(), $a->getMethod() === Depreciation::ELECTRIC ? $a->getAcquiredOn() : $a->getInServiceOn(), $a->getUsefulLifeYears(), $a->getMethod(), $rules,
			$a->getDecliningRateE6() / 1_000_000, $a->getDisposedOn(),
		);
	}

	/** @return array<string, mixed> */
	private function view(Asset $a, DepreciationRules $rules, int $year): array {
		$schedule = $this->schedule($a, $rules);
		$parts = Depreciation::in($schedule, $year);
		$start = (int)substr($a->getInServiceOn(), 0, 4);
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
			'privateByYear' => array_map(
				static fn (int $from, int $share): array => ['year' => $from, 'percent' => ScaledDecimal::toString($share)],
				array_keys($a->laterPrivateShares()), $a->laterPrivateShares(),
			),
			// Of the year shown
			'privateShare' => ScaledDecimal::toString($a->privateShareIn($year)),
			'expenseId' => $a->getExpenseId(),
			'expenseLineId' => $a->getExpenseLineId(),
			'disposedOn' => $a->getDisposedOn(),
			'disposalKind' => $a->getDisposalKind(),
			'proceeds' => $a->getProceeds(),
			'proceedsOn' => $a->getProceedsOn(),
			'allowance' => $a->getAllowance(),
			'assetType' => $a->getAssetType(),
			'used' => $a->getUsed() === 1,
			'firstRegisteredOn' => $a->getFirstRegisteredOn(),
			'newPrice' => $a->getNewPrice(),
			'recognizedCost' => $a->getRecognizedCost() ?? $a->getCost(),
			'inputTax' => $a->getInputTax(),
			'note' => $a->getNote(),
			// Opening + additions - amount - disposals = closing
			'opening' => $start >= $year ? 0 : Depreciation::bookValueAt($a->getCost(), $schedule, $year - 1),
			'additions' => $start === $year ? $a->getCost() : 0,
			'amount' => $parts['planned'],
			'disposals' => $parts['residual'],
			'deductible' => $this->deductibleIn($a, $rules, $year)['planned'],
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
			'electric' => $rules->electric,
			'cars' => $rules->cars,
			'privatePropertyFrom' => $rules->privatePropertyFrom,
		];
	}

	/** @return array<string, mixed> */
	private static function audited(Asset $a): array {
		return [
			'name' => $a->getName(), 'category' => $a->getCategory(), 'acquired_on' => $a->getAcquiredOn(),
			'in_service_on' => $a->getInServiceOn(), 'cost' => $a->getCost(), 'useful_life_years' => $a->getUsefulLifeYears(),
			'method' => $a->getMethod(), 'declining_rate_e6' => $a->getDecliningRateE6(), 'private_percent_e6' => $a->getPrivatePercentE6(),
			'private_by_year' => $a->getPrivateByYear(), 'expense_line_id' => $a->getExpenseLineId(), 'disposed_on' => $a->getDisposedOn(),
			'allowance' => $a->getAllowance(), 'disposal_kind' => $a->getDisposalKind(), 'proceeds' => $a->getProceeds(), 'proceeds_on' => $a->getProceedsOn(),
			'asset_type' => $a->getAssetType(), 'used' => $a->getUsed(), 'first_registered_on' => $a->getFirstRegisteredOn(),
			'new_price' => $a->getNewPrice(), 'recognized_cost' => $a->getRecognizedCost(), 'input_tax' => $a->getInputTax(),
		];
	}
}
