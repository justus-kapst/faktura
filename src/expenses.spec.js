// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { amountErrors, applyScan, e6ToDecimal, emptyExpenseLine, importSummary, isForeignRate, noInputTaxLaw, scanText, setCategory, splitLine, usualVatRate } from './expenses.js'
import { inputDecimal } from './format.js'

describe('expenses', () => {
	it('formats scaled rates', () => {
		expect(e6ToDecimal(20000000)).toBe('20')
		expect(e6ToDecimal(7500000)).toBe('7.5')
		expect(e6ToDecimal(-1500000)).toBe('-1.5')
	})

	it('splits gross and net amounts like the server', () => {
		expect(splitLine(120000000n, 20000000n, true)).toEqual({ net: 10000n, tax: 2000n, gross: 12000n })
		expect(splitLine(100000000n, 10000000n, false)).toEqual({ net: 10000n, tax: 1000n, gross: 11000n })
		// 10.00 gross at 19 % -> 8.40 net
		expect(splitLine(10000000n, 19000000n, true)).toEqual({ net: 840n, tax: 160n, gross: 1000n })
		expect(splitLine(null, 0n, true)).toBeNull()
	})
})

describe('VAT rate of the country', () => {
	const options = { vatRates: [{ key: 'standard', rate: '19' }, { key: 'reduced_7', rate: '7' }], knownVatRates: ['19', '7', '16', '5'] }

	it('is the default of a new line', () => {
		expect(emptyExpenseLine(usualVatRate(options)).vatRate).toBe('19')
		expect(usualVatRate({ vatRates: [] })).toBe('')
	})

	it('points out other rates', () => {
		expect(['19', '7,0', '16', '0', ''].some((r) => isForeignRate(r, options))).toBe(false)
		expect(isForeignRate('20', options)).toBe(true)
		expect(isForeignRate('20', {})).toBe(false)
	})
})

describe('applyScan', () => {
	const invoice = {
		format: 'ubl',
		supplierName: 'Bürobedarf Nord GmbH',
		supplierVatId: 'DE123456789',
		supplierCountry: 'DE',
		invoiceNumber: '2026-4711',
		issueDate: '2026-11-28',
		paymentMethod: 'transfer',
		currency: 'EUR',
		lines: [{ amount: '100.00', vatRate: '19', category: 'other', description: 'Toner' }],
		warnings: [],
	}

	it('fills an empty form', () => {
		const form = { supplierName: '', supplierVatId: '', supplierCountry: '', receiptNumber: '', receiptDate: '', paymentMethod: 'cash', amountsAreGross: true, lines: [emptyExpenseLine()] }
		expect(applyScan(form, invoice)).toBe(true)
		expect(form.supplierName).toBe('Bürobedarf Nord GmbH')
		expect(form.receiptDate).toBe('2026-11-28')
		expect(form.amountsAreGross).toBe(false)
		expect(form.paymentMethod).toBe('transfer')
		expect(form.lines).toEqual([{ ...emptyExpenseLine(), amount: inputDecimal('100.00'), vatRate: '19', description: 'Toner' }])
	})

	it('keeps what the user entered', () => {
		const line = { ...emptyExpenseLine(), amount: '50' }
		const form = { supplierName: 'Mine', supplierVatId: '', supplierCountry: '', receiptNumber: '', receiptDate: '', paymentMethod: 'cash', amountsAreGross: true, lines: [line] }
		expect(applyScan(form, invoice)).toBe(false)
		expect(form.supplierName).toBe('Mine')
		expect(form.receiptNumber).toBe('2026-4711')
		expect(form.lines).toEqual([line])
		expect(form.amountsAreGross).toBe(true)
		expect(form.paymentMethod).toBe('cash')
	})

	it('takes gross lines from a text scan', () => {
		const form = { supplierName: '', supplierVatId: '', supplierCountry: '', receiptNumber: '', receiptDate: '', paymentMethod: 'cash', amountsAreGross: false, lines: [emptyExpenseLine()] }
		const scan = { ...invoice, format: 'pdf_text', amountsAreGross: true, paymentMethod: null, warnings: ['guessed'] }
		expect(applyScan(form, scan)).toBe(true)
		expect(form.amountsAreGross).toBe(true)
		expect(form.paymentMethod).toBe('cash')
		expect(scanText(scan, true)).toContain('guesses')
	})

	it('describes warnings', () => {
		const text = scanText({ ...invoice, warnings: ['reverse_charge', 'unknown'] }, true)
		expect(text).toContain('XRechnung (UBL)')
		expect(text).toContain('Reverse charge')
	})
})

describe('input tax of cars in Austria', () => {
	const categories = [{ key: 'vehicle', noInputTaxLaw: '§ 12' }, { key: 'office', noInputTaxLaw: null }, { key: 'other', noInputTaxLaw: null }]

	it('is preselected as usual for the category, and stays as chosen otherwise', () => {
		const line = emptyExpenseLine('20')
		setCategory(line, 'vehicle', categories)
		expect(line).toMatchObject({ category: 'vehicle', deductible: false })
		setCategory(line, 'office', categories)
		expect(line.deductible).toBe(true)
		line.deductible = false
		setCategory(line, 'other', categories)
		expect(line.deductible).toBe(false)
	})

	it('names the law for the category and for costs of a vehicle', () => {
		expect(noInputTaxLaw(categories, { category: 'vehicle' })).toBe('§ 12')
		expect(noInputTaxLaw(categories, { category: 'other', vehicle: 'W-1' })).toBe('§ 12')
		expect(noInputTaxLaw(categories, { category: 'other' })).toBe('')
		expect(noInputTaxLaw([], { category: 'vehicle' })).toBe('')
	})

	it('is not taken over from a scanned fuel receipt', () => {
		const form = { lines: [emptyExpenseLine()] }
		applyScan(form, { lines: [{ amount: '50.00', vatRate: '20', category: 'vehicle' }] }, '20', categories)
		expect(form.lines[0].deductible).toBe(false)
	})
})

describe('amountErrors', () => {
	it('names amounts that cannot be read', () => {
		expect(amountErrors([{ amount: '12' }, { amount: 'abc' }, { amount: '' }])).toEqual({ 'lines.1.amount': 'Invalid number' })
		expect(amountErrors([{ amount: '' }], true)).toEqual({ 'lines.0.amount': 'Required' })
	})
})

describe('importSummary', () => {
	it('counts drafts and lists skipped files', () => {
		const s = importSummary({ created: [{ format: 'ubl' }, { format: null }], skipped: [{ name: 'a.pdf', reason: 'already_imported' }] })
		expect(s.type).toBe('warning')
		expect(s.text).toContain('2 drafts created')
		expect(s.text).toContain('a.pdf (already imported)')
		expect(importSummary({ created: [], skipped: [] }).type).toBe('success')
	})
})
