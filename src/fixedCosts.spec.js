// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { cancelByDate, fixedCostFromExpense, fixedCostFromSuggestion, fixedCostInput, nextMonthSameDay, setPrefill, takePrefill } from './fixedCosts.js'
import { inputDecimal } from './format.js'

describe('cancelByDate', () => {
	it('subtracts months, keeping the end of the month', () => {
		expect(cancelByDate('2027-05-31', 3, 'months')).toBe('2027-02-28')
		expect(cancelByDate('2027-12-31', 1, 'months')).toBe('2027-11-30')
		expect(cancelByDate('2027-03-15', 14, 'months')).toBe('2026-01-15')
	})
	it('subtracts days and weeks', () => {
		expect(cancelByDate('2027-03-01', 2, 'weeks')).toBe('2027-02-15')
		expect(cancelByDate('2027-03-01', 30, 'days')).toBe('2027-01-30')
	})
	it('is the end itself without notice period, and null without end', () => {
		expect(cancelByDate('2027-03-01', '', 'months')).toBe('2027-03-01')
		expect(cancelByDate('', 3, 'months')).toBeNull()
	})
})

describe('prefills', () => {
	it('takes the lines of an expense as net amounts', () => {
		const prefill = fixedCostFromExpense(
			{ supplierName: 'A1 Telekom', supplierVatId: 'ATU1', paidOn: '2027-01-31', paymentMethod: null },
			[{ category: 'phone', description: 'Handy', net: 2492, vatRateE6: 20000000, privatePercentE6: 20000000, deductible: true }],
		)
		expect(prefill.startDate).toBe('2027-02-28')
		expect(prefill.amountsAreGross).toBe(false)
		expect(prefill.paymentMethod).toBe('direct_debit')
		expect(prefill.lines[0]).toMatchObject({ amount: '24.92', vatRate: '20', privatePercent: '20' })
	})
	it('takes amount and rhythm of a suggestion', () => {
		const prefill = fixedCostFromSuggestion({ name: 'Post', frequency: 'quarterly', last: '2027-01-10', amount: 1500, iban: 'AT61', vatId: null })
		expect(prefill).toMatchObject({ supplierName: 'Post', frequency: 'quarterly', counterpartyIban: 'AT61', startDate: '2027-02-10' })
		expect(fixedCostInput(prefill).lines[0].amount).toBe(inputDecimal('15.00'))
	})
	it('starts with the usual VAT rate of the country', () => {
		const suggestion = { name: 'Post', frequency: 'monthly', last: '2027-01-10', amount: 1190 }
		expect(fixedCostFromSuggestion(suggestion, '19').lines[0].vatRate).toBe('19')
		expect(fixedCostInput(null, '19').lines[0].vatRate).toBe('19')
	})

	it('trims stored decimals for the form', () => {
		const form = fixedCostInput({ lines: [{ category: 'phone', amount: '29.900000', vatRate: '20.000000', privatePercent: '0' }] })
		expect(form.lines[0]).toMatchObject({ amount: inputDecimal('29.90'), vatRate: '20', privatePercent: '0' })
	})
	it('hands a prefill over once', () => {
		setPrefill({ supplierName: 'X' })
		expect(takePrefill()).toEqual({ supplierName: 'X' })
		expect(takePrefill()).toBeNull()
	})
	it('moves to the same day of the next month', () => {
		expect(nextMonthSameDay('2027-12-15')).toBe('2028-01-15')
	})
})
