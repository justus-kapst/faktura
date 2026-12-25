<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Faktura\CashBook\CashTypes;
use OCA\Faktura\Db\Company;
use OCA\Faktura\EInvoice\Formatter;
use OCA\Faktura\EInvoice\InvoicePdfRenderer;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\ScaledDecimal;
use OCP\AppFramework\Utility\ITimeFactory;

/** Cash book of a month, daily cash report and own receipts as PDF (templates/pdf/cash-*.html.twig). German only. */
class CashBookPdf {
	private const MONTHS = ['Jänner', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

	public function __construct(
		private DesignService $design,
		private InvoicePdfRenderer $renderer,
		private ITimeFactory $time,
	) {
	}

	/**
	 * @param array<string, mixed> $report see CashBookService::report()
	 * @param ?array<string, mixed> $closing null for a month that is still open
	 */
	public function render(Company $company, string $month, array $report, ?array $closing): string {
		return $this->renderer->renderCashBook($this->viewModel($company, $month, $report, $closing), $this->design->renderOptions((int)$company->getId()));
	}

	/**
	 * @param array<string, mixed> $day see CashBookService::rows()
	 * @param ?array<string, mixed> $count last cash count of the day
	 */
	public function renderDay(Company $company, string $date, array $day, ?array $count): string {
		return $this->renderer->renderCashBook($this->dayModel($company, $date, $day, $count), $this->design->renderOptions((int)$company->getId()), 'cash-day');
	}

	/** @param array<string, mixed> $entry */
	public function renderVoucher(Company $company, array $entry): string {
		return $this->renderer->renderCashBook($this->voucherModel($company, $entry), $this->design->renderOptions((int)$company->getId()), 'cash-voucher');
	}

	/**
	 * Takings of the day, worked out backwards: counted cash plus what went
	 * out, minus what was there before and what came in otherwise. What moved
	 * after the count is not in it and leads on to the closing balance.
	 *
	 * @param array<string, mixed> $day
	 * @param ?array<string, mixed> $count see CashBookService::countNow()
	 * @return array<string, mixed>
	 */
	public function dayModel(Company $company, string $date, array $day, ?array $count): array {
		$money = self::moneyFormat($company);
		$sums = [];
		$after = [];
		foreach ($day['entries'] as $e) {
			if (in_array($e['id'], $count['movedAfter'] ?? [], true)) {
				$after[] = $e;
				continue;
			}
			$key = $e['type'] === CashTypes::DIFFERENCE ? $e['type'] : $e['type'] . ':' . $e['direction'];
			$sums[$key] = ($sums[$key] ?? 0) + $e['amount'];
		}
		$cash = $count['counted'] ?? $day['closingBalance'];
		$rows = [['label' => $count !== null ? 'Kassenbestand bei Geschäftsschluss (gezählt)' : 'Kassenbestand laut Kassenbuch', 'amount' => $money($cash), 'sum' => true]];
		$total = $cash;
		foreach ([
			'expense:out' => '+ Ausgaben', 'payment:out' => '+ Rückzahlungen zu Gutschriften', 'private_withdrawal:out' => '+ Privatentnahmen', 'to_bank:out' => '+ Einzahlungen auf die Bank',
		] as $key => $label) {
			if (($sums[$key] ?? 0) !== 0) {
				$total -= $sums[$key];
				$rows[] = ['label' => $label, 'amount' => $money(-$sums[$key]), 'sum' => false];
			}
		}
		$total -= $day['opening'];
		$rows[] = ['label' => '− Kassenbestand des Vortages', 'amount' => $money($day['opening']), 'sum' => false];
		foreach ([
			'payment:in' => '− Bezahlte Rechnungen', 'expense:in' => '− Erstattungen von Lieferanten', 'private_deposit:in' => '− Privateinlagen', 'from_bank:in' => '− Abhebungen von der Bank',
		] as $key => $label) {
			if (($sums[$key] ?? 0) !== 0) {
				$total -= $sums[$key];
				$rows[] = ['label' => $label, 'amount' => $money($sums[$key]), 'sum' => false];
			}
		}
		$income = $sums['income:in'] ?? 0;
		$rows[] = ['label' => '= Tageseinnahme (ohne Rechnungen)', 'amount' => $money($total), 'sum' => true];
		$rows[] = ['label' => 'Davon im Kassenbuch gebucht', 'amount' => $money($income), 'sum' => false];
		$rows[] = ['label' => 'Differenz', 'amount' => $money($total - $income), 'sum' => false];
		if (isset($sums['difference'])) {
			$rows[] = ['label' => 'Davon als Kassendifferenz gebucht', 'amount' => $money($sums['difference']), 'sum' => false];
		}
		$later = [];
		if ($after !== []) {
			$open = $cash - $day['closingBalance'] + array_sum(array_column($after, 'amount'));
			$later[] = ['label' => 'Kassenbestand laut Kassensturz (gezählt)', 'amount' => $money($cash), 'sum' => true];
			if ($open !== 0) {
				$later[] = ['label' => 'Ausgleich der nicht gebuchten Differenz', 'amount' => $money(-$open), 'sum' => false];
			}
			foreach ($after as $e) {
				$later[] = ['label' => $e['number'] . ' ' . CashTypes::label($e['type'], $e['direction']) . ', erfasst am ' . self::time($e['createdAt']), 'amount' => $money($e['amount']), 'sum' => false];
			}
			$later[] = ['label' => '= Kassenbestand laut Kassenbuch am Ende des Tages', 'amount' => $money($day['closingBalance']), 'sum' => true];
		}
		return $this->frame($company) + [
			'title' => 'Kassenbericht ' . self::date($date),
			'rows' => $rows,
			'later' => $later,
			'count' => $count === null ? null : [
				'counted' => $money($count['counted']), 'by' => (string)$count['createdBy'], 'at' => self::time($count['createdAt']), 'note' => (string)$count['note'],
			],
			'pieces' => array_map(static fn (int $value, int $number): array => [
				'value' => $money($value), 'number' => $number, 'amount' => $money($value * $number),
			], array_keys((array)($count['denominations'] ?? [])), array_values((array)($count['denominations'] ?? []))),
			'entries' => $this->entryRows($company, $day['entries']),
		];
	}

	/**
	 * @param array<string, mixed> $e entry
	 * @return array<string, mixed>
	 */
	public function voucherModel(Company $company, array $e): array {
		$money = self::moneyFormat($company);
		$rows = [
			['Buchungsnummer', $e['number']], ['Datum', self::date($e['date'])], ['Art', CashTypes::label($e['type'], $e['direction'])],
			['Betrag', $money(abs($e['amount'])) . ($e['amount'] > 0 ? ' (in die Kasse)' : ' (aus der Kasse)')],
			['Verwendungszweck', $e['text']],
		];
		foreach ($e['taxes'] as $t) {
			$rows[] = ['Enthaltene Umsatzsteuer', self::rate($t) . ': ' . $money(abs($t['tax'])) . ' (netto ' . $money(abs($t['net'])) . ')'];
		}
		foreach (['Fremdbeleg' => (string)$e['receiptNumber'], 'Stornogrund' => (string)$e['reason']] as $label => $value) {
			if ($value !== '') {
				$rows[] = [$label, $value];
			}
		}
		$rows[] = ['Erfasst', self::time($e['createdAt']) . ' von ' . $e['createdBy']];
		return $this->frame($company) + [
			'title' => 'Eigenbeleg ' . $e['number'],
			'rows' => array_map(static fn (array $r): array => ['label' => $r[0], 'value' => $r[1]], $rows),
		];
	}

	/**
	 * @param array<string, mixed> $report
	 * @param ?array<string, mixed> $closing
	 * @return array<string, mixed>
	 */
	public function viewModel(Company $company, string $month, array $report, ?array $closing): array {
		$money = self::moneyFormat($company);
		$first = new DateTimeImmutable($month . '-01');
		$name = self::MONTHS[(int)$first->format('n') - 1];
		if ($company->getCountryCode() !== 'AT' && $name === 'Jänner') {
			$name = 'Januar';
		}
		return $this->frame($company) + [
			'title' => 'Kassenbuch ' . $name . ' ' . $first->format('Y'),
			'period' => $first->format('d.m.Y') . ' – ' . $first->modify('last day of this month')->format('d.m.Y'),
			'closing' => $closing === null ? null : ['at' => self::time($closing['closedAt']), 'by' => (string)$closing['closedBy'], 'hash' => $closing['contentHash']],
			'damaged' => !$report['intact'] || !$report['complete'],
			'opening' => $money($report['opening']),
			'income' => $money($report['income']),
			'expenses' => $money($report['expenses']),
			'closingBalance' => $money($report['closingBalance']),
			'entries' => $this->entryRows($company, $report['entries']),
			'taxes' => array_map(static fn (array $t): array => [
				'label' => $t['direction'] === 'in' ? 'Einnahmen (abzüglich Gutschriften)' : 'Ausgaben (abzüglich Erstattungen)', 'rate' => self::rate($t),
				'net' => $money($t['net']), 'tax' => $money($t['tax']), 'gross' => $money($t['net'] + $t['tax']),
			], $report['taxes']),
			'categories' => array_map(static fn (array $c): array => [
				'label' => $c['label'], 'count' => $c['count'], 'in' => $c['in'] !== 0 ? $money($c['in']) : '', 'out' => $c['out'] !== 0 ? $money($c['out']) : '',
			], $report['categories']),
			'counts' => array_map(static fn (array $c): array => [
				'date' => self::date($c['date']), 'counted' => $money($c['counted']), 'expected' => $money($c['expected']),
				'difference' => $money($c['difference']), 'booked' => $c['booked'], 'note' => (string)$c['note'], 'by' => (string)$c['createdBy'],
			], $report['counts']),
		];
	}

	/** @return array<string, mixed> values of cash-layout.html.twig */
	private function frame(Company $company): array {
		return [
			'created' => self::time($this->time->getTime()),
			'seller' => ['name' => (string)$company->getName()],
			'company' => [
				'name' => (string)$company->getName(),
				'address' => trim($company->getStreet() . ', ' . $company->getPostalCode() . ' ' . $company->getCity(), ', '),
				'taxNumber' => (string)$company->getTaxNumber(),
				'vatId' => (string)$company->getVatId(),
				'vatLabel' => $this->renderer->texts('de', $company->getCountryCode())['vat_id'],
			],
			'currency' => $company->getCurrency() ?: 'EUR',
		];
	}

	/**
	 * @param list<array<string, mixed>> $entries
	 * @return list<array<string, mixed>>
	 */
	private function entryRows(Company $company, array $entries): array {
		$money = self::moneyFormat($company);
		return array_map(static fn (array $e): array => [
			'date' => self::date($e['date']), 'number' => $e['number'], 'receipt' => (string)$e['receiptNumber'], 'text' => $e['text'],
			'type' => CashTypes::label($e['type'], $e['direction']),
			'taxes' => array_map(static fn (array $t): array => ['rate' => self::rate($t), 'tax' => $money($e['direction'] === 'in' ? $t['tax'] : -$t['tax'])], $e['taxes']),
			'in' => $e['direction'] === 'in' ? $money($e['amount']) : '', 'out' => $e['direction'] === 'out' ? $money(-$e['amount']) : '',
			'balance' => $money($e['balance']), 'reversed' => $e['reversed'], 'reason' => (string)$e['reason'],
			'recorded' => self::time($e['createdAt']) . ((string)$e['createdBy'] !== '' ? ' von ' . $e['createdBy'] : ''),
		], $entries);
	}

	/** @return callable(int): string */
	private static function moneyFormat(Company $company): callable {
		$f = new Formatter('de');
		$currency = $company->getCurrency() ?: 'EUR';
		return static fn (int $cents): string => $f->money(Money::ofMinor($cents, $currency));
	}

	private static function date(string $ymd): string {
		return (new DateTimeImmutable($ymd))->format('d.m.Y');
	}

	private static function time(int $timestamp): string {
		return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone(LocalDate::TIMEZONE))->format('d.m.Y H:i');
	}

	/** @param array{rateE6: int, category?: string} $tax */
	private static function rate(array $tax): string {
		return (new Formatter('de'))->percent(ScaledDecimal::toString($tax['rateE6'])) . (isset($tax['category']) ? ' (Nullsteuersatz)' : '');
	}
}
