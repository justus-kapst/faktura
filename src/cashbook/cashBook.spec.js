// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { countedTotal, countResult, DENOMINATIONS, entryTypes, filterEntries, monthLabel, periodWarning, proposedDate, requestIds, typeLabel, vatRateOptions } from './cashBook.js'

describe('cash book helpers', () => {
	it('adds up notes and coins', () => {
		expect(countedTotal({})).toBe(0)
		expect(countedTotal({ 5000: '2', 200: ' 3 ', 1: '', 10: null })).toBe(10600)
		expect(countedTotal({ 5000: '1,5' })).toBeNull()
		expect(countedTotal({ 5000: '-1' })).toBeNull()
		expect(DENOMINATIONS[0]).toBe(50000)
	})

	it('says what became of a cash count', () => {
		const count = (data) => countResult({ counted: 10000 + (data.difference ?? 0), expected: 10000, difference: 0, booked: false, reversed: false, balance: 10000, open: 0, ...data })
		expect(count({})).toEqual({ open: 0, changed: false })
		// Sold in the afternoon: no cash difference
		expect(count({ balance: 15000 })).toEqual({ open: 0, changed: true })
		expect(count({ difference: -500, open: -500 })).toEqual({ open: -500, changed: false })
		// The missing receipt was found and recorded, or something else was
		expect(count({ difference: -500, balance: 9500 })).toEqual({ open: 0, changed: true })
		expect(count({ difference: -500, open: -500, balance: 12000 })).toEqual({ open: -500, changed: true })
		// Booked, and the booking reversed on the same or on a later day
		const booked = { difference: -500, booked: true, balance: 9500 }
		expect(count(booked)).toEqual({ open: 0, changed: false })
		expect(count({ ...booked, balance: 9000 })).toEqual({ open: 0, changed: true })
		expect(count({ ...booked, open: -500, balance: 10000, reversed: true })).toEqual({ open: -500, changed: false })
		expect(count({ ...booked, open: -500, reversed: true })).toEqual({ open: -500, changed: false })
	})

	it('warns by the month in which the VAT of an expense counts', () => {
		const paid = { type: 'expense', date: '2026-10-10' }
		expect(periodWarning({ ...paid, taxDate: '2026-11-05' }, '2026-11-05')).toBe('')
		expect(periodWarning({ ...paid, taxDate: '2026-09-28' }, '2026-10-10')).toContain('The entry is from ' + monthLabel('2026-09'))
		// The VAT of the receipt is still to come
		expect(periodWarning({ ...paid, taxDate: '2027-11-05' }, '2026-12-05')).toBe('')
		// Paid in the old year, received in the new one
		expect(periodWarning({ type: 'expense', date: '2026-12-30', taxDate: '2027-01-04' }, '2027-01-10')).toContain('another year')
	})

	it('proposes a date in the shown month', () => {
		expect(proposedDate('2026-12', '2026-12-22')).toBe('2026-12-22')
		expect(proposedDate('2026-11', '2026-12-22')).toBe('2026-11-30')
		expect(proposedDate('2028-02', '2028-03-01')).toBe('2028-02-29')
	})

	it('finds entries by words in any order', () => {
		const entries = [{ text: 'Verkauf Regal', number: 'KB-1' }, { text: 'Verkauf Tisch', number: 'KB-2' }]
		const format = (e) => [e.number, e.text]
		expect(filterEntries(entries, '  ', format)).toHaveLength(2)
		expect(filterEntries(entries, 'tisch kb', format)).toEqual([entries[1]])
		expect(filterEntries(entries, 'stuhl', format)).toEqual([])
	})

	it('names months and types', () => {
		expect(monthLabel('2026-03', 'de-DE')).toBe('März 2026')
		for (const { value } of [...entryTypes('in'), ...entryTypes('out')]) {
			expect(typeLabel(value)).not.toBe(value)
		}
	})

	it('finds amounts with and without the separator of the thousands', () => {
		const entries = [{ text: '1.234,50 EUR' }]
		for (const search of ['1234,50', '1.234,50', '1234']) {
			expect(filterEntries(entries, search, (e) => [e.text])).toHaveLength(1)
		}
	})

	it('warns when a mistake is taken back in another period', () => {
		const entry = { type: 'income', date: '2026-12-30' }
		expect(periodWarning(entry, '2026-12-31')).toBe('')
		expect(periodWarning(entry, '')).toBe('')
		expect(periodWarning({ ...entry, type: 'to_bank' }, '2027-01-05')).toBe('')
		expect(periodWarning(entry, '2027-01-05')).toContain('another year')
		expect(periodWarning({ ...entry, date: '2026-11-30' }, '2026-12-01')).toContain('VAT return')
	})

	it('tells the zero rate from income without VAT', () => {
		expect(vatRateOptions(['19', '0', 'zero']).map((o) => o.label)).toEqual(['19 %', 'tax-exempt, without VAT', '0 % (zero rate, e.g. photovoltaics)'])
		expect(vatRateOptions(['20', '0']).map((o) => o.label)).toEqual(['20 %', 'without VAT'])
	})

	it('keeps the request id for the same data only', () => {
		const id = requestIds()
		const first = id({ amount: '1' })
		expect(first).toMatch(/^[0-9a-f]{32}$/)
		expect(id({ amount: '1' })).toBe(first)
		expect(id({ amount: '2' })).not.toBe(first)
	})
})
