<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\Asset\Depreciation;
use OCA\Faktura\Asset\Disposal;
use OCA\Faktura\Asset\ProfitAllowances;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\EInvoice\Formatter;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Expense\ExpenseCategories;
use OCA\Faktura\Money\Money;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Year-end report as PDF: the cash-basis summary arranged by the fields of
 * the tax form (AT Beilage E 1a, DE Anlage EÜR), expenses by category, the
 * asset register of the year, the small-business turnover and the single
 * entries. German only: the forms it helps to fill in are German.
 */
class AnnualReportService {
	public function __construct(
		private CashBasisService $cashBasis,
		private AssetService $assets,
		private SmallBusinessMonitor $smallBusiness,
		private CompanyMapper $companies,
		private DesignService $design,
		private InvoicePdfRenderer $renderer,
		private ITimeFactory $time,
	) {
	}

	/** @return array{content: string, filename: string} */
	public function pdf(string $userId, int $companyId, int $year): array {
		$vm = $this->viewModel($userId, $companyId, $year);
		return [
			'content' => $this->renderer->renderReport($vm, $this->design->renderOptions($companyId)),
			'filename' => sprintf('%s-%d.pdf', $vm['country'] === 'DE' ? 'EUER' : 'Einnahmen-Ausgaben-Rechnung', $year),
		];
	}

	/**
	 * Pre-formatted values for templates/pdf/annual-report.html.twig.
	 *
	 * @return array<string, mixed>
	 */
	public function viewModel(string $userId, int $companyId, int $year): array {
		$report = $this->cashBasis->year($userId, $companyId, $year);
		$register = $this->assets->register($userId, $companyId, $year);
		$company = $this->companies->find($companyId);
		$country = $company->getCountryCode() === 'DE' ? 'DE' : 'AT';
		$currency = $report['currency'];
		$f = new Formatter('de');
		$money = static fn (int $cents): string => $f->money(Money::ofMinor($cents, $currency));
		$date = static fn (?string $d): string => $d === null || $d === '' ? '' : $f->date(new DateTimeImmutable(substr($d, 0, 10)));
		$gross = $report['vatMethod'] === 'gross';

		$settled = $report['vatPayments'];
		$settles = $settled['paidField'] !== '';
		$form = array_map(static fn (array $row): array => array_replace($row, ['amount' => $money($row['amount'])]), self::formRows($report));
		$income = $report['income']['net'] + ($gross ? $report['vat']['received'] : 0) + ($settles ? $settled['refunded'] : 0);
		$expenses = $report['expenseTotal'] + ($gross ? $report['vat']['inputTax'] : 0) + ($settles ? $settled['paid'] : 0);

		$small = null;
		$smallAllYear = TaxHistory::smallBusinessAllYear($company, $year);
		if (TaxHistory::smallBusinessOn($company, $year . '-01-01') || TaxHistory::smallBusinessOn($company, $year . '-12-31')) {
			$s = $this->smallBusiness->yearStatus($company, $year);
			$small = [
				'turnover' => $money($s['turnover']), 'limit' => $money($s['limit']),
				'previousTurnover' => $money($s['previousTurnover']), 'previousLimit' => $money($s['previousLimit']),
				'exceeded' => $s['turnover'] > $s['limit'] || $s['previousTurnover'] > $s['previousLimit'],
			];
		}

		$assets = [];
		foreach ($register['assets'] as $a) {
			$assets[] = [
				'name' => $a['name'],
				'method' => 'ab ' . $date($a['inServiceOn']) . ', ' . match ($a['method']) {
					Depreciation::IMMEDIATE => 'GWG sofort',
					Depreciation::DECLINING => 'degressiv ' . $f->percent($a['decliningRate']) . ', ' . $a['usefulLifeYears'] . ' J.',
					Depreciation::ELECTRIC => 'E-Fahrzeug 75/10/5/5/3/2 %',
					default => 'linear, ' . $a['usefulLifeYears'] . ' J.',
				},
				'note' => implode(', ', array_filter([
					$a['disposedOn'] !== null ? match ($a['disposalKind']) {
						Disposal::SOLD => 'verkauft ',
						Disposal::WITHDRAWN => 'entnommen ',
						Disposal::SCRAPPED => 'entsorgt ',
						Disposal::DESTROYED => 'zerstört oder gestohlen ',
						default => 'ausgeschieden ',
					} . $date($a['disposedOn']) . ($a['proceeds'] !== null ? ' um ' . $money($a['proceeds']) : '') : '',
					$a['recognizedCost'] < $a['cost'] ? 'steuerlich anerkannt ' . $money($a['recognizedCost']) : '',
					in_array($a['allowance'], [ProfitAllowances::STANDARD, ProfitAllowances::ECO], true) ? 'Investitionsfreibetrag ' . (ProfitAllowances::rates($a['acquiredOn'])[$a['allowance']][0] ?? 0) . ' %' : '',
					(float)$a['privateShare'] > 0 ? $f->percent($a['privateShare']) . ' privat' : '',
				])),
				'cost' => $money($a['cost']),
				'opening' => $money($a['opening']),
				'additions' => $money($a['additions']),
				'disposals' => $money($a['disposals']),
				'amount' => $money($a['amount']),
				'deductible' => $money($a['deductible']),
				'closing' => $money($a['closing']),
			];
		}

		$missing = [];
		if ($report['unregisteredAssets'] !== []) {
			$missing[] = 'Nicht im Anlagenverzeichnis und daher in voller Höhe als Ausgabe gezählt: ' . implode('; ', array_map(
				static fn (array $a): string => implode(', ', array_filter([$a['number'], $a['supplierName'], $a['description'], $money($a['cost'])])),
				$report['unregisteredAssets'],
			)) . '. Solche Anschaffungen werden über die Nutzungsdauer abgeschrieben.';
		}
		if ($report['drafts']['count'] > 0) {
			$missing[] = sprintf(
				$report['drafts']['count'] === 1 ? '%d Ausgabe dieses Jahres ist noch ein Entwurf und zählt nicht mit (%s).' : '%d Ausgaben dieses Jahres sind noch Entwürfe und zählen nicht mit (zusammen %s).',
				$report['drafts']['count'], $money($report['drafts']['gross']),
			);
		}

		$undecided = array_filter([...$report['turnOfYear']['income'], ...$report['turnOfYear']['expenses']], static fn (array $e): bool => $e['countYear'] === null && ($e['asked'] ?? true));
		if ($undecided !== []) {
			$missing[] = 'Regelmäßige Zahlungen rund um den Jahreswechsel, für die noch nicht festgelegt ist, in welchem Jahr sie zählen (bis dahin im Jahr der Zahlung): '
				. implode('; ', array_map(static fn (array $e): string => implode(', ', array_filter([$e['number'], $e['customerName'] ?? $e['supplierName'], $date($e['paidOn']), $money($e['gross'])])), $undecided)) . '.';
		}

		foreach ($report['assetWarnings'] as $w) {
			$missing[] = $w['asset'] . ': ' . match ($w['reason']) {
				'kind' => 'Im Anlagenverzeichnis fehlt, ob das Anlagegut verkauft, entnommen, entsorgt oder zerstört wurde. Davon hängt das Formularfeld ab.',
				'proceeds' => 'Der Verkaufserlös oder Entnahmewert fehlt im Anlagenverzeichnis.',
				'private_since' => 'Das Anlagegut wird in diesem Jahr mindestens zur Hälfte privat genutzt. In Österreich gehört es dann in der Regel zum Privatvermögen. Bitte im Anlagenverzeichnis als privat entnommen eintragen, mit Tag und aktuellem Wert.',
				'private_always' => 'Das Anlagegut wurde von Anfang an mindestens zur Hälfte privat genutzt und gehört in Österreich dann in der Regel zum Privatvermögen. Restbuchwert und Erlös zählen steuerlich nicht, sind hier aber enthalten. Bitte prüfen.',
				default => 'Der Verkaufserlös ist höher als die erfassten Einnahmen des Jahres. Wahrscheinlich fehlt die Rechnung oder die Bareinnahme für den Verkauf.',
			};
		}
		foreach ($report['assetProceeds'] as $p) {
			if ($p['counted'] < $p['amount']) {
				$missing[] = sprintf('%s: Vom Erlös von %s zählen nur %s, im selben Verhältnis wie bei den Anschaffungskosten.', $p['name'], $money($p['amount']), $money($p['counted']));
			}
		}

		return [
			'warnings' => $missing,
			'allowances' => self::allowances($report['allowances'], $report['profit'], $money),
			'country' => $country,
			'year' => $year,
			'vehicles' => array_map(static fn (array $v): array => ['plate' => $v['plate'] !== '' ? $v['plate'] : 'ohne Kennzeichen', 'name' => $v['name'], 'count' => $v['count'], 'amount' => $money($v['amount'])], $report['vehicles']),
			'title' => $country === 'DE' ? 'Einnahmenüberschussrechnung ' . $year : 'Einnahmen-Ausgaben-Rechnung ' . $year,
			'subtitle' => $country === 'DE' ? 'Übersicht für die Anlage EÜR' : 'Übersicht für die Beilage E 1a',
			'period' => sprintf('01.01.%d – 31.12.%d', $year, $year),
			'created' => $f->date((new DateTimeImmutable())->setTimestamp($this->time->getTime())),
			'company' => [
				'name' => (string)$company->getName(),
				'address' => trim($company->getStreet() . ', ' . $company->getPostalCode() . ' ' . $company->getCity(), ', '),
				'taxNumber' => (string)$company->getTaxNumber(),
				'vatId' => (string)$company->getVatId(),
				'vatLabel' => $this->renderer->texts('de', $country)['vat_id'],
				'smallBusiness' => $smallAllYear,
			],
			'method' => match (true) {
				$gross => 'Bruttomethode: vereinnahmte Umsatzsteuer zählt als Einnahme, gezahlte Vorsteuer als Ausgabe. Umsatzsteuer-Zahlungen an das Finanzamt zählen als Ausgabe, Erstattungen als Einnahme.'
					. ($settled['paidCount'] + $settled['refundCount'] === 0 ? ' Für dieses Jahr sind keine erfasst; falls es welche gab, fehlen sie im Gewinn.' : ''),
				$smallAllYear => 'Kleinunternehmer: alle Beträge brutto, ohne Vorsteuerabzug.',
				default => 'Nettomethode: Umsatzsteuer ist weder Einnahme noch Ausgabe; nur nicht abziehbare Vorsteuer zählt zu den Ausgaben.',
			},
			'summary' => [
				'income' => $money($income),
				'expenses' => $money($expenses),
				'profit' => $money($report['profit']),
				'loss' => $report['profit'] < 0,
			],
			'form' => $form,
			'categories' => array_map(static fn (array $c): array => [
				'label' => $c['label'], 'field' => $c['field'], 'count' => $c['count'], 'amount' => $money($c['amount']),
			], $report['expenses']),
			'expenseTotal' => $money($report['expenseTotal']),
			'incomeCount' => $report['income']['count'],
			'nonDeductible' => array_map(static fn (array $n): string => $n['percent'] === 0 ? sprintf(
				'%s: %s zählen nicht als Betriebsausgabe (%s).', $n['label'], $money($n['amount']), $n['law'],
			) : sprintf(
				'%s: nur %d %% von %s zählen als Ausgabe (%s); %s sind nicht absetzbar. Die Vorsteuer bleibt abziehbar.',
				$n['label'], $n['percent'], $money($n['full']), $n['law'], $money($n['amount']),
			), $report['nonDeductible']),
			'vatInfo' => $gross || $smallAllYear ? null : sprintf(
				'Zur Information: vereinnahmte Umsatzsteuer %s, abziehbare Vorsteuer %s.',
				$money($report['vat']['received']), $money($report['vat']['inputTax']),
			),
			'assets' => $assets,
			'assetTotals' => array_map($money, $register['totals']),
			'assetRules' => sprintf('GWG-Grenze %s (%s), AfA %s.', $money($register['rules']['lowValueLimit'] ?? 0), $register['rules']['lowValueLaw'] ?? '', $register['rules']['linearLaw'] ?? ''),
			'smallBusiness' => $small,
			'entries' => array_map(static fn (array $e): array => [
				'date' => $date($e['date']),
				'kind' => $e['kind'] === 'income' ? 'Einnahme' : 'Ausgabe',
				'reference' => $e['reference'],
				'category' => $e['category'] !== '' ? ExpenseCategories::label($e['category']) : '',
				'amount' => $money($e['amount']),
			], $report['entries']),
			'seller' => ['name' => (string)$company->getName()],
		];
	}

	/**
	 * Rows below the profit: Investitionsfreibetrag and Grundfreibetrag (AT).
	 *
	 * @param ?array<string, mixed> $a allowances of the cash-basis summary
	 * @param callable(int): string $money
	 * @return ?array{rows: list<array{field: string, name: string, amount: string}>, before: string, profit: string, notes: list<string>}
	 */
	private static function allowances(?array $a, int $profit, callable $money): ?array {
		if ($a === null) {
			return null;
		}
		$rows = $notes = [];
		foreach ($a['claimed'] as $c) {
			$rows[] = ['field' => $c['field'], 'name' => $c['name'], 'amount' => $money(-$c['amount'])];
		}
		foreach ($a['addedBack'] as $c) {
			$rows[] = ['field' => $a['addBackField'], 'name' => $c['name'], 'amount' => $money($c['amount'])];
		}
		if ($a['basic'] > 0) {
			$rows[] = ['field' => $a['basicField'], 'name' => '', 'amount' => $money(-$a['basic'])];
			$notes[] = 'Der Grundfreibetrag (15 % des Gewinns, § 10 EStG) steht jeder Person nur einmal im Jahr zu, auch bei mehreren Betrieben. Das Finanzamt berücksichtigt ihn von sich aus.'
				. ($a['owner'] === 'partnership' ? ' Bei einer Personengesellschaft teilen ihn die Gesellschafter nach ihrem Gewinnanteil auf.' : '');
		}
		foreach ($a['open'] as $o) {
			$notes[] = sprintf('%s: Ein Investitionsfreibetrag von %s (%d %%, § 11 EStG) ist wahrscheinlich möglich, im Anlagenverzeichnis aber noch nicht entschieden. Er kann nur in diesem Jahr geltend gemacht werden.', $o['name'], $money($o['amount']), $o['percent']);
		}
		if ($a['capped']) {
			$notes[] = 'Der Investitionsfreibetrag gilt höchstens für Anschaffungskosten von 1 Mio. Euro im Jahr.';
		}
		return $rows === [] && $notes === [] ? null : ['rows' => $rows, 'before' => $money($profit), 'profit' => $money($a['profit']), 'notes' => $notes];
	}

	/**
	 * Rows of the tax form with their amounts in cents. Rows of 0 say nothing
	 * and are left out, except for the income of a year without any.
	 *
	 * @param array<string, mixed> $report of CashBasisService::year()
	 * @return list<array{field: string, amount: int, kind: string}>
	 */
	public static function formRows(array $report): array {
		$income = $report['income'];
		$gross = $report['vatMethod'] === 'gross';
		$taxFree = $income['taxFreeField'] !== '' ? $income['taxFree'] : 0;
		$rows = [
			['field' => $income['field'], 'amount' => $income['net'] - $income['assets'] - $income['small'] - $taxFree, 'kind' => 'income'],
			['field' => $income['smallField'], 'amount' => $income['small'], 'kind' => 'income'],
			['field' => $income['taxFreeField'], 'amount' => $taxFree, 'kind' => 'income'],
			['field' => $income['assetsField'], 'amount' => $income['assets'], 'kind' => 'income'],
		];
		if ($gross) {
			$rows[] = ['field' => $report['vat']['incomeField'], 'amount' => $report['vat']['received'], 'kind' => 'income'];
		}
		$settled = $report['vatPayments'];
		$settles = $settled['paidField'] !== '';
		if ($settles) {
			$rows[] = ['field' => $settled['refundField'], 'amount' => $settled['refunded'], 'kind' => 'income'];
		}
		$expenses = $report['expenses'];
		if ($gross) {
			$expenses[] = ['field' => $report['vat']['inputTaxField'], 'amount' => $report['vat']['inputTax']];
		}
		if ($settles) {
			$expenses[] = ['field' => $settled['paidField'], 'amount' => $settled['paid']];
		}
		foreach (self::byField($expenses) as $row) {
			$rows[] = $row + ['kind' => 'expense'];
		}
		$filled = array_values(array_filter($rows, static fn (array $row): bool => $row['amount'] !== 0));
		return in_array('income', array_column($filled, 'kind'), true) ? $filled : [$rows[0], ...$filled];
	}

	/**
	 * Expense categories summed by form field. AT Kennzahlen are merged by
	 * their number (9130 depreciation and 9130 GWG are one field).
	 *
	 * @param list<array{field: string, amount: int}> $expenses
	 * @return list<array{field: string, amount: int}>
	 */
	public static function byField(array $expenses): array {
		$out = [];
		foreach ($expenses as $c) {
			$field = $c['field'] !== '' ? $c['field'] : 'Sonstige';
			$key = preg_match('/^(\d{4}) /', $field, $m) === 1 ? $m[1] : $field;
			$out[$key] ??= ['field' => preg_replace('/ \((GWG)\)$/', '', $field), 'amount' => 0];
			$out[$key]['amount'] += $c['amount'];
		}
		return array_values($out);
	}
}
