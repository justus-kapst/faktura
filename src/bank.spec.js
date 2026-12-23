// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { findHeaderRow, guessColumns, guessFormats, mappingFits, presetForm, previewCounts, reasonLabel, skippedIndexes } from './bank.js'

describe('guessColumns', () => {
	it('recognises a typical Austrian export', () => {
		const columns = guessColumns(['Buchungsdatum', 'Valutadatum', 'Betrag', 'Währung', 'Auftraggeber/Empfänger', 'IBAN', 'Verwendungszweck', 'Buchungstext'])
		expect(columns).toEqual({
			bookingDate: 'Buchungsdatum',
			valueDate: 'Valutadatum',
			amount: 'Betrag',
			currency: 'Währung',
			counterpartyName: 'Auftraggeber/Empfänger',
			counterpartyIban: 'IBAN',
			remittance: ['Verwendungszweck', 'Buchungstext'],
		})
	})

	it('uses credit and debit columns when there is no amount', () => {
		const columns = guessColumns(['Datum', 'Soll', 'Haben', 'Text'])
		expect(columns.credit).toBe('Haben')
		expect(columns.debit).toBe('Soll')
		expect(columns.amount).toBeUndefined()
	})
})

describe('guessFormats', () => {
	it('detects German formats', () => {
		expect(guessFormats(['08.12.2026'], ['1.234,56'])).toEqual({ dateFormat: 'd.m.Y', decimalSeparator: ',', thousandsSeparator: '.' })
	})

	it('detects ISO dates and decimal points', () => {
		expect(guessFormats(['2026-12-08'], ['-12.50'])).toEqual({ dateFormat: 'Y-m-d', decimalSeparator: '.', thousandsSeparator: ',' })
	})

	it('ignores currency signs behind the amount', () => {
		for (const amount of ['12,50 €', '1.234,56 EUR', 'EUR 7,00', '12,50-']) {
			expect(guessFormats(['08.12.2026'], [amount]).decimalSeparator).toBe(',')
		}
		expect(guessFormats(['2026-12-08'], ['12.50 EUR']).decimalSeparator).toBe('.')
	})

	it('takes three digits after the only point as thousands', () => {
		expect(guessFormats(['08.12.2026'], ['1.500']).decimalSeparator).toBe(',')
		expect(guessFormats(['08.12.2026'], ['1,500']).decimalSeparator).toBe('.')
	})

	it('detects US dates', () => {
		expect(guessFormats(['12/08/2026', '12/24/2026'], ['1.00']).dateFormat).toBe('m/d/Y')
	})
})

describe('reasonLabel', () => {
	it('falls back to the code', () => {
		expect(reasonLabel('unknown')).toBe('unknown')
	})
})

describe('presets', () => {
	const preview = [
		['Girokonto', 'DE12 3456'],
		[],
		['buchungsdatum', 'Betrag (€)', 'Verwendungszweck', 'Status'],
		['08.12.26', '120,00', 'RE-1', 'Gebucht'],
	]
	const preset = {
		id: 'x',
		name: 'Test bank',
		mapping: {
			columns: { bookingDate: 'Buchungsdatum', amount: 'Betrag (€)', remittance: ['Verwendungszweck'] },
			delimiter: ';',
			hasHeader: true,
			skipLines: 0,
			dateFormat: 'd.m.y',
			decimalSeparator: ',',
			thousandsSeparator: '.',
			encoding: 'UTF-8',
		},
	}

	it('finds the header row below account lines', () => {
		expect(findHeaderRow(preview, ['Buchungsdatum', 'Betrag (€)'])).toBe(2)
		expect(findHeaderRow(preview, ['Wertstellung'])).toBe(-1)
	})

	it('fills the form from a preset, spelled as in the file', () => {
		expect(presetForm(preset, preview)).toEqual({
			skipLines: 2,
			columns: { bookingDate: 'buchungsdatum', amount: 'Betrag (€)', remittance: ['Verwendungszweck'] },
			dateFormat: 'd.m.y',
			decimalSeparator: ',',
			thousandsSeparator: '.',
			encoding: 'UTF-8',
		})
	})

	it('leaves out preset columns the file does not have', () => {
		const withOptional = { ...preset, mapping: { ...preset.mapping, columns: { ...preset.mapping.columns, valueDate: 'Wertstellung', remittance: ['Verwendungszweck', 'Notiz'] } } }
		const form = presetForm(withOptional, preview)
		expect(form.columns.valueDate).toBeUndefined()
		expect(form.columns.remittance).toEqual(['Verwendungszweck'])
	})

	it('keeps index columns of headerless presets', () => {
		const headerless = { ...preset, mapping: { ...preset.mapping, hasHeader: false, columns: { bookingDate: 0, amount: 3 } } }
		const form = presetForm(headerless, [['01.12.2026', 'Text', '01.12.2026', '-5,00', 'EUR']])
		expect(form.skipLines).toBe(0)
		expect(form.columns).toEqual({ bookingDate: 0, amount: 3 })
	})

	it('checks whether a stored mapping fits the file', () => {
		expect(mappingFits(preset.mapping, preview[2])).toBe(true)
		expect(mappingFits(preset.mapping, ['Datum', 'Betrag'])).toBe(false)
	})
})

describe('import preview', () => {
	const rows = [
		{ index: 0, status: 'new' },
		{ index: 1, status: 'duplicate' },
		{ index: 2, status: 'possible_duplicate' },
		{ index: 3, status: 'possible_duplicate' },
	]
	it('counts the rows by status', () => {
		expect(previewCounts(rows)).toEqual({ new: 1, duplicates: 1, possible: 2 })
	})
	it('skips possible duplicates that were not ticked', () => {
		expect(skippedIndexes(rows, [3])).toEqual([2])
		expect(skippedIndexes(rows, [])).toEqual([2, 3])
	})
})
