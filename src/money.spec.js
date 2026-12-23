// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { amountCents, centsToDecimal, lineNetCents, parseAmount, parseE6, totals } from './money.js'

describe('money', () => {
	it('parses decimals exactly', () => {
		expect(parseE6('7,5')).toBe(7_500_000n)
		expect(parseE6('0.000001')).toBe(1n)
		expect(parseE6('-2')).toBe(-2_000_000n)
		expect(parseE6('1.2345678')).toBeNull()
		expect(parseE6('abc')).toBeNull()
	})

	it('rounds line nets half up like the server', () => {
		expect(lineNetCents('7.5', '95')).toBe(71250n)
		expect(lineNetCents('2', '39.90', '10')).toBe(7182n)
		expect(lineNetCents('0.5', '0.13')).toBe(7n) // 0.065 → 0.07
		expect(lineNetCents('2.5', '0.13')).toBe(33n) // 0.325 → 0.33
		expect(lineNetCents('-1', '0.125')).toBe(-13n)
		expect(lineNetCents('x', '1')).toBeNull()
	})

	it('computes VAT per rate on the sum (EN 16931)', () => {
		// Same case as the PHP finalization test: 19 % group 0.07 + 0.33 = 0.40 → 0.08
		const result = totals([
			{ net: 7n, category: 'S', rate: '19' },
			{ net: 33n, category: 'S', rate: '19' },
			{ net: 71250n, category: 'S', rate: '20' },
			{ net: 7980n, category: 'S', rate: '10' },
		])
		expect(result.net).toBe(79270n)
		expect(result.tax).toBe(15056n)
		expect(result.gross).toBe(94326n)
	})

	it('formats cents', () => {
		expect(centsToDecimal(94326n)).toBe('943.26')
		expect(centsToDecimal(-5)).toBe('-0.05')
	})

	it('reads amounts as people type them', () => {
		for (const [text, value] of [
			['1.234,50', '1234.50'],
			['1 234,50 €', '1234.50'],
			['1,234.50', '1234.50'],
			['1.200', '1200'],
			['1.234.567', '1234567'],
			['12,5', '12.5'],
			['12.50', '12.50'],
			['12', '12'],
			['0,05', '0.05'],
			[',5', '0.5'],
			['5,-', '5'],
			['12,', '12'],
			['-3,20', '-3.20'],
			['EUR 7', '7'],
			[' 100 ', '100'],
		]) {
			expect(parseAmount(text, 'de-DE'), text).toBe(value)
		}
		for (const text of ['', null, 'abc', '1,200', '1.23.4', '12,345', '1.2345', '0.123', '1,2,3', '1.234,567', '12.34,50', '.', '1e3']) {
			expect(parseAmount(text, 'de-DE'), String(text)).toBeNull()
		}
		expect(parseAmount('1,200', 'en-US')).toBe('1200')
		expect(parseAmount('1.200', 'en-US')).toBeNull()
		expect(amountCents('19.99')).toBe(1999)
	})
})
