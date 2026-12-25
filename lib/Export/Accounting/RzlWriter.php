<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Export\Accounting;

use OCA\Faktura\Money\ScaledDecimal;

/**
 * RZL FIBU / EA booking import ("Datenimport Buchungen, Euro-Version mit
 * Trennzeichen"), see the RZL "Handbuch Datenimport".
 *
 * - one line per account side: a booking with counter entry has two lines
 *   (Buchungsart 1); invoices with several revenue lines are written as
 *   split booking (4 on the debtor, 3 on each revenue account)
 * - 41 fields, ";" separated, no quoting (";" is not allowed in texts),
 *   Windows-1252 (ANSI), amounts with decimal comma, dates TTMMJJJJ
 * - the debtor, creditor and tax collective bookings are made by RZL
 *
 * VAT keys (USt-Schlüssel / USt-Code / USt-Sondercode) follow the tables of
 * the manual: rate + code 2 for output tax, rate + code 1 for input tax,
 * 01/02/03 for export, intra-community supply and EU services, special
 * codes 14 (reverse charge on domestic supplies), 22 (small business) and
 * 13 (other tax-free supplies).
 */
final class RzlWriter {
	private const FIELDS = 41;

	/**
	 * @param list<Booking> $bookings
	 * @return string file content in Windows-1252
	 */
	public function write(array $bookings): string {
		$lines = [];
		// Revenue lines of one document form one (split) booking
		$groups = [];
		foreach ($bookings as $b) {
			$key = in_array($b->kind, ['invoice', 'credit_note', 'discount', 'write_off'], true) ? $b->kind . ':' . $b->number . ':' . $b->date . (in_array($b->kind, ['discount', 'write_off'], true) ? ':' . (int)$b->debit : '') : spl_object_id($b);
			$groups[$key][] = $b;
		}
		foreach ($groups as $group) {
			$first = $group[0];
			if (in_array($first->kind, ['invoice', 'credit_note', 'discount', 'write_off'], true)) {
				array_push($lines, ...$this->revenue($group));
			} elseif (in_array($first->kind, ['payment', 'offset', 'expense_payment'], true)) {
				array_push($lines, ...$this->payment($first));
			} elseif ($first->kind === 'cash') {
				array_push($lines, ...$this->cash($first));
			} else {
				array_push($lines, ...$this->expense($first));
			}
		}
		$content = implode("\r\n", array_map(fn (array $l) => implode(';', $l), $lines)) . ($lines !== [] ? "\r\n" : '');
		return (string)mb_convert_encoding($content, 'Windows-1252', 'UTF-8');
	}

	/**
	 * @param list<Booking> $group revenue lines of one invoice or credit note
	 * @return list<list<string>>
	 */
	private function revenue(array $group): array {
		$first = $group[0];
		$credit = $first->kind !== 'invoice';
		// A negative line (discount) is booked on the other side: signed here
		$sign = static fn (Booking $b): int => $b->debit === $credit ? -1 : 1;
		$gross = array_sum(array_map(static fn (Booking $b): int => $sign($b) * $b->amount, $group));
		$split = count($group) > 1;
		$op = self::opNumber($first->number, $first->kind === 'credit_note' || $first->creditNote);
		$lines = [];

		$discount = in_array($first->kind, ['discount', 'write_off'], true);
		$keys = array_map(static fn (Booking $b): array => $discount ? self::discountKeys($b) : self::revenueKeys($b), $group);
		$sameKeys = count(array_unique(array_map('serialize', $keys))) === 1;
		$debtor = self::line(
			account: $first->account, contra: $split ? '0' : $first->contraAccount, op: $op, date: $first->date,
			valuta: $first->dueDate, debit: $credit ? 0 : $gross, credit: $credit ? $gross : 0, tax: 0,
			circle: 'AR', number: $first->number, keys: $split && !$sameKeys ? ['0', '0', $discount ? '99' : '0'] : $keys[0],
			type: $split ? '4' : '1', text: $first->text, text2: $first->number, vatId: $first->vatId,
		);
		$lines[] = $debtor;
		foreach ($group as $i => $b) {
			$lines[] = self::line(
				account: $b->contraAccount, contra: $b->account, op: $op, date: $b->date, valuta: null,
				debit: $credit ? $sign($b) * $b->net : 0, credit: $credit ? 0 : $sign($b) * $b->net, tax: ($credit ? -1 : 1) * $sign($b) * $b->tax,
				circle: 'AR', number: $b->number, keys: $keys[$i], type: $split ? '3' : '1',
				text: $b->text, text2: $b->number, vatId: $b->vatId,
			);
		}
		return $lines;
	}

	/** @return list<list<string>> */
	private function expense(Booking $b): array {
		$sign = $b->reversal ? -1 : 1;
		$keys = $b->taxType === Booking::INPUT_TAX ? [self::rateKey($b->rateE6), '1', '0'] : ['', '', ''];
		$text2 = $b->kind === 'private' ? 'Privatanteil' : (string)($b->reference ?? '');
		return [
			self::line(
				account: $b->account, contra: $b->contraAccount, op: '0', date: $b->date, valuta: null,
				debit: $sign * $b->net, credit: 0, tax: $sign * $b->tax, circle: 'ER', number: $b->number, keys: $keys,
				type: '1', text: $b->text, text2: $text2, vatId: null,
			),
			self::line(
				account: $b->contraAccount, contra: $b->account, op: $b->openItem ? self::opNumber($b->number) : '0', date: $b->date, valuta: null,
				debit: 0, credit: $sign * $b->amount, tax: 0, circle: 'ER', number: $b->number, keys: $keys,
				type: '1', text: $b->text, text2: $text2, vatId: null,
			),
		];
	}

	/** @return list<list<string>> bank / cash against debtor or creditor, open item cleared via special code 99 */
	private function payment(Booking $b): array {
		$op = self::opNumber($b->number, $b->creditNote);
		$keys = ['', '', '99'];
		return [
			self::line(
				account: $b->account, contra: $b->contraAccount, op: '0', date: $b->date, valuta: null,
				debit: $b->debit ? $b->amount : 0, credit: $b->debit ? 0 : $b->amount, tax: 0, circle: 'BA', number: $b->number,
				keys: $keys, type: '1', text: $b->text, text2: ($b->kind === 'offset' ? 'Verrechnung ' : 'Zahlung ') . $b->number, vatId: null,
			),
			self::line(
				account: $b->contraAccount, contra: $b->account, op: $op, date: $b->date, valuta: null,
				debit: $b->debit ? 0 : $b->amount, credit: $b->debit ? $b->amount : 0, tax: 0, circle: 'BA', number: $b->number,
				keys: $keys, type: '1', text: $b->text, text2: ($b->kind === 'offset' ? 'Verrechnung ' : 'Zahlung ') . $b->number, vatId: null,
			),
		];
	}

	/** @return list<list<string>> cash book entry without open item: cash against the contra account */
	private function cash(Booking $b): array {
		if ($b->revenue) {
			$keys = self::revenueKeys($b);
			return [
				self::line(
					account: $b->account, contra: $b->contraAccount, op: '0', date: $b->date, valuta: null,
					debit: $b->debit ? $b->amount : 0, credit: $b->debit ? 0 : $b->amount, tax: 0, circle: 'BA', number: $b->number,
					keys: $keys, type: '1', text: $b->text, text2: (string)($b->reference ?? ''), vatId: null,
				),
				self::line(
					account: $b->contraAccount, contra: $b->account, op: '0', date: $b->date, valuta: null,
					debit: $b->debit ? 0 : $b->net, credit: $b->debit ? $b->net : 0, tax: $b->debit ? $b->tax : -$b->tax, circle: 'BA', number: $b->number,
					keys: $keys, type: '1', text: $b->text, text2: (string)($b->reference ?? ''), vatId: null,
				),
			];
		}
		$line = static fn (string $account, string $contra, bool $debit): array => self::line(
			account: $account, contra: $contra, op: '0', date: $b->date, valuta: null,
			debit: $debit ? $b->amount : 0, credit: $debit ? 0 : $b->amount, tax: 0, circle: 'BA', number: $b->number,
			keys: ['', '', ''], type: '1', text: $b->text, text2: (string)($b->reference ?? ''), vatId: null,
		);
		return [$line($b->account, $b->contraAccount, $b->debit), $line($b->contraAccount, $b->account, !$b->debit)];
	}

	/** @return array{0: string, 1: string, 2: string} USt-Schlüssel, USt-Code, USt-Sondercode */
	private static function revenueKeys(Booking $b): array {
		return match ($b->vatCase) {
			'standard' => [self::rateKey($b->rateE6), '2', '0'],
			'export' => ['01', '2', '0'],
			'ic_supply' => ['02', '2', '0'],
			'rc_eu' => ['03', '2', '0'],
			'rc_domestic' => ['01', '2', '14'],
			'small_business' => ['01', '2', '22'],
			'exempt' => ['01', '2', '13'],
			default => ['', '', ''],
		};
	}

	/**
	 * A cash discount clears the open item with special code 99, like the
	 * payment. A special code of the invoice stays (manual, example 12).
	 *
	 * @return array{0: string, 1: string, 2: string}
	 */
	private static function discountKeys(Booking $b): array {
		[$key, $code, $special] = self::revenueKeys($b);
		return [$key, $code, in_array($special, ['', '0'], true) ? '99' : $special];
	}

	private static function rateKey(int $rateE6): string {
		$rate = ScaledDecimal::toString($rateE6);
		return str_contains($rate, '.') ? str_replace('.', '', $rate) : $rate;
	}

	/**
	 * OP-Nummer: numeric, at most 16 digits; taken from the document number.
	 * Credit notes have a number range of their own, often with the same
	 * digits as an invoice (RE-2026-0001, RK-2026-0001): theirs always has 16
	 * digits and starts with 9.
	 */
	private static function opNumber(string $number, bool $creditNote = false): string {
		$digits = ltrim((string)preg_replace('/\D/', '', $number), '0');
		if ($creditNote) {
			return '9' . str_pad(substr($digits, -15), 15, '0', STR_PAD_LEFT);
		}
		return $digits !== '' ? substr($digits, -16) : '0';
	}

	/**
	 * @param array{0: string, 1: string, 2: string} $keys
	 * @return list<string>
	 */
	private static function line(string $account, string $contra, string $op, string $date, ?string $valuta, int $debit, int $credit,
		int $tax, string $circle, string $number, array $keys, string $type, string $text, string $text2, ?string $vatId): array {
		$f = array_fill(0, self::FIELDS, '');
		$f[0] = $account;
		$f[1] = $contra;
		$f[2] = $op;
		$f[3] = self::date($date);
		$f[4] = $valuta !== null ? self::date($valuta) : '';
		$f[5] = 'EUR';
		$f[6] = self::amount($debit);
		$f[7] = self::amount($credit);
		$f[8] = self::amount($tax);
		$f[10] = '0,00';
		$f[11] = '0,00';
		$f[12] = '0';
		$f[13] = $circle;
		$f[14] = self::text($number, 15);
		$f[15] = '1';
		[$f[16], $f[17], $f[18]] = $keys;
		$f[19] = $type;
		$f[23] = self::text($text, 40);
		$f[24] = self::text($text2, 40);
		$f[25] = $vatId !== null ? self::text($vatId, 14) : '';
		return $f;
	}

	private static function date(string $ymd): string {
		return substr($ymd, 8, 2) . substr($ymd, 5, 2) . substr($ymd, 0, 4);
	}

	private static function amount(int $cents): string {
		$sign = $cents < 0 ? '-' : '';
		$cents = abs($cents);
		return $sign . intdiv($cents, 100) . ',' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT);
	}

	private static function text(string $value, int $max): string {
		$value = (string)preg_replace('/[;\x00-\x1F\x7F]+/u', ' ', $value);
		return mb_substr(trim((string)preg_replace('/ {2,}/', ' ', $value)), 0, $max);
	}
}
