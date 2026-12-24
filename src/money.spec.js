// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { amountCents, centsToDecimal, lineNetCents, parseAmount, parseDecimal, parseE6, sendDecimal, totals, typedLineNet } from './money.js'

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

	it('reads prices and quantities as people type them', () => {
		for (const [text, value] of [
			['1.250', '1250'],
			['1.200,50', '1200.50'],
			['1 250', '1250'],
			['1,125', '1.125'],
			['1.234,567', '1234.567'],
			['0.123', '0.123'],
			['0,000001', '0.000001'],
			['7,5', '7.5'],
			['95.5', '95.5'],
			['10 %', '10'],
			['-1.200', '-1200'],
		]) {
			expect(parseDecimal(text, 'de-AT'), text).toBe(value)
		}
		for (const text of ['', null, 'abc', '1.23.4', '1,2,3', '1,2345678']) {
			expect(parseDecimal(text, 'de-AT'), String(text)).toBeNull()
		}
		expect(parseDecimal('1,250', 'en-US')).toBe('1250')
		expect(parseDecimal('1.250', 'en-US')).toBe('1.250')
		expect(sendDecimal(' abc ')).toBe('abc')
		expect(sendDecimal(null)).toBe('')
	})

	it('takes spaces only as separators of thousands', () => {
		for (const [text, value] of [['1\u202f234\u202f567,89', '1234567.89'], ['1’234.50', '1234.50'], ['€\u00a01 234,50 ', '1234.50']]) {
			expect(parseDecimal(text, 'de-DE'), text).toBe(value)
		}
		for (const text of ['12 50', '1234 567', '1 5', '1 2345', '1.234 567', '12, 50']) {
			expect(parseDecimal(text, 'de-DE'), text).toBeNull()
			expect(sendDecimal(text), text).toBe(text)
		}
	})

	it('reads the Arabic decimal separator, which fields are filled in with', () => {
		expect(parseAmount('12٫5', 'ar-EG')).toBe('12.5')
		expect(parseDecimal('1٫234', 'ar-EG')).toBe('1.234')
		expect(parseDecimal('1,234٫5', 'ar-EG')).toBe('1234.5')
	})

	it('calculates a line from typed numbers', () => {
		expect(typedLineNet('2', '1.200,50', '')).toBe(240100n)
		expect(typedLineNet('1', '100', '10')).toBe(9000n)
		expect(typedLineNet('1', '100', 'x')).toBeNull()
		expect(typedLineNet('', '100', '')).toBeNull()
	})
})
