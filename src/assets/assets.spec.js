// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { inputDecimal } from '../format.js'
import { allowanceRates, applyCandidate, assetToForm, emptyAsset, maxDecliningRate, methodOptions, minCarLife, needsNewPrice, nextPrivateShare } from './assets.js'

const de = { declining: [{ from: '2025-07-01', to: '2027-12-31', maxPercent: 30, maxFactor: 3 }] }

describe('assets', () => {
	it('limits the declining rate by period and useful life', () => {
		expect(maxDecliningRate(de, '2026-03-01', 5)).toBe(30)
		expect(maxDecliningRate(de, '2026-03-01', 15)).toBe(20)
		expect(maxDecliningRate(de, '2024-01-01', 5)).toBeNull()
	})

	it('takes a receipt line over', () => {
		const form = applyCandidate(emptyAsset(), { description: 'Laptop', receiptDate: '2026-08-20', cost: 180000, privatePercent: '0', category: 'depreciation', expenseLineId: 7 }, 100000)
		expect(form).toMatchObject({ name: 'Laptop', acquiredOn: '2026-08-20', cost: inputDecimal('1800.00'), expenseLineId: 7, method: 'linear' })
		const gwg = applyCandidate(emptyAsset(), { description: 'Monitor', receiptDate: '2026-08-20', cost: 40000, privatePercent: '0', category: 'low_value_assets', expenseLineId: 8 }, 100000)
		expect(gwg.method).toBe('immediate')
	})

	it('compares the net price where the limit is without VAT', () => {
		const monitor = { description: 'Monitor', receiptDate: '2026-08-20', net: 79000, cost: 94010, privatePercent: '0', category: 'low_value_assets', expenseLineId: 8 }
		expect(applyCandidate(emptyAsset(), monitor, 80000, true).method).toBe('immediate')
		expect(applyCandidate(emptyAsset(), monitor, 80000).method).toBe('linear')
	})

	it('turns an asset into form values', () => {
		const form = assetToForm({ name: 'X', cost: 123456, acquiredOn: '2026-01-02', inServiceOn: '2026-01-02', method: 'linear', decliningRate: '0', disposedOn: null, note: null })
		expect(form.cost).toBe(inputDecimal('1234.56'))
		expect(form.inServiceOn).toBe('')
		expect(form.decliningRate).toBe('')
	})

	it('finds the rate of the investment allowance by the purchase date', () => {
		const at = { allowances: [{ from: '2027-01-01', to: null, standard: 10, eco: 15 }, { from: '2025-11-01', to: '2026-12-31', standard: 20, eco: 22 }] }
		expect(allowanceRates(at, '2026-12-31').standard).toBe(20)
		expect(allowanceRates(at, '2027-01-01').eco).toBe(15)
		expect(allowanceRates(at, '2022-01-01')).toBeNull()
		expect(allowanceRates({ allowances: null }, '2026-01-01')).toBeNull()
	})

	it('offers the shares for electric vehicles only where the country has them', () => {
		const ids = (rules) => methodOptions(rules).map((m) => m.id)
		expect(ids({ electric: null })).not.toContain('electric')
		expect(ids({ electric: { from: '2025-07-01' } })).toContain('electric')
	})

	it('starts a later private share with the one of the year before', () => {
		const form = { ...emptyAsset(), acquiredOn: '2026-03-01', privatePercent: '20' }
		expect(nextPrivateShare(form, 2026)).toEqual({ year: '2027', percent: '20' })
		expect(nextPrivateShare(form, 2029).year).toBe('2029')
		form.privateByYear = [{ year: '2027', percent: '35' }]
		expect(nextPrivateShare(form, 2030)).toEqual({ year: '2028', percent: '35' })
	})

	it('knows the shortest useful life of a car like the server', () => {
		expect(minCarLife(8, '2026-04-10', '')).toBe(8)
		expect(minCarLife(8, '2026-04-10', '2023-08-15')).toBe(5)
		expect(minCarLife(8, '2026-04-10', '2019-01-15')).toBe(1)
		expect(needsNewPrice('2026-04-10', '2021-04-10')).toBe(true)
		expect(needsNewPrice('2026-04-11', '2021-04-10')).toBe(false)
	})
})
