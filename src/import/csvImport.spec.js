// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it, vi } from 'vitest'
import { countryCode, decimalSeparator, decodeText, guessMapping, importFields, isWorkbook, parseCsv, toDecimal, toEntries, unitCode, vatRateKey } from './csvImport.js'

const locale = vi.hoisted(() => ({ value: 'en-US' }))
vi.mock('@nextcloud/l10n', async (original) => ({ ...await original(), getCanonicalLocale: () => locale.value }))

const vatRates = [
	{ key: 'standard', category: 'S', rate: '20', label: 'Normalsteuersatz 20 %' },
	{ key: 'reduced_10', category: 'S', rate: '10', label: 'Ermäßigter Steuersatz 10 %' },
	{ key: 'export', category: 'G', rate: '0', label: '0 % Ausfuhr (Drittland)' },
]
const units = { C62: 'Stk.', HUR: 'Std.', DAY: 'Tage' }

/**
 * @param {string} kind "customers" or "articles"
 * @param {string} csv content of the file
 */
function read(kind, csv) {
	const [header, ...rows] = parseCsv(csv)
	return toEntries(kind, rows, guessMapping(header, importFields(kind)), { countryCode: 'AT', units, vatRates })
}

describe('CSV files', () => {
	it('reads quotes, line breaks in cells and the separator of the file', () => {
		expect(parseCsv('a;b\r\n"x; ""y""";"1\n2"\r\n;\r\n\r\nc;d')).toEqual([['a', 'b'], ['x; "y"', '1\n2'], ['c', 'd']])
		expect(parseCsv('a,"b;c;d;e"\n1,2\n')).toEqual([['a', 'b;c;d;e'], ['1', '2']])
		expect(parseCsv('a\tb\n1\t2')).toEqual([['a', 'b'], ['1', '2']])
		// 5" in the middle of a cell is no quote
		expect(parseCsv('a;b\n5" Rohr;2')).toEqual([['a', 'b'], ['5" Rohr', '2']])
	})

	it('reads umlauts from Excel and from other programs', () => {
		const latin = new Uint8Array([0x4B, 0xF6, 0x6E, 0x69, 0x67]).buffer
		expect(decodeText(latin)).toBe('König')
		expect(decodeText(new Uint8Array([0xEF, 0xBB, 0xBF, ...new TextEncoder().encode('König')]).buffer)).toBe('König')
		expect(isWorkbook(new Uint8Array([0x50, 0x4B, 3, 4]).buffer)).toBe(true)
		expect(isWorkbook(latin)).toBe(false)
	})

	it.each([
		[['1.234,50', '12'], ',', '1.234,50', '1234.50'],
		[['1,234.50'], '.', '1,234.50', '1234.50'],
		[['85,5 €'], ',', '85,5 €', '85.5'],
		[['0,125'], ',', '0,125', '0.125'],
		[['1.500'], ',', '1.500', '1500'],
		[['1.500', '99.90'], '.', '99.90', '99.90'],
		[['1.000.000'], ',', '1.000.000', '1000000'],
		[['100'], '.', '100', '100'],
		[['5,-'], ',', '5,-', '5'],
	])('reads the numbers of a column as a whole (%s)', (column, separator, value, number) => {
		expect(decimalSeparator(column)).toBe(separator)
		expect(toDecimal(value, separator)).toBe(number)
	})

	it.each([['de-AT', '1.125'], ['en-US', '1125']])('reads prices that all have three decimals as in the language of the user (%s)', (code, price) => {
		locale.value = code
		const separator = decimalSeparator(['1,125', '12,500'])
		expect(toDecimal('1,125', separator)).toBe(price)
		expect(decimalSeparator(['1.500', '2.000'])).toBe(',')
	})

	it('leaves what is no number to the check of the server', () => {
		expect(toDecimal('auf Anfrage', ',')).toBe('auf Anfrage')
	})

	it('knows countries by name and code', () => {
		expect(['Österreich', 'austria', 'D', 'at', '', 'Kroatien', 'Atlantis'].map((c) => countryCode(c, 'DE')))
			.toEqual(['AT', 'AT', 'DE', 'AT', 'DE', 'HR', 'ATLANTIS'])
	})

	it('knows units and VAT rates, but does not guess the reason for 0 %', () => {
		expect(['Stk', 'Stunden', 'h', 'Tage', '', 'Palette'].map((u) => unitCode(u, units))).toEqual(['C62', 'HUR', 'HUR', 'DAY', 'C62', 'Palette'])
		expect(['20', '10,0 %', '', 'export', 'Normalsteuersatz 20 %', '0', '19'].map((r) => vatRateKey(r, vatRates)))
			.toEqual(['standard', 'reduced_10', 'standard', 'export', 'standard', '0', '19'])
	})

	it('makes customers of companies and of people', () => {
		const rows = read('customers', 'Kundennummer;Firma;Vorname;Nachname;Straße;PLZ;Ort;Land;E-Mail;UID-Nummer;IBAN\n'
			+ '1001;Beispiel GmbH;Eva;Muster;Ring 1;A-4020;Linz;Österreich;a@example.com;ATU12345678;AT611904300234573201\n'
			+ ';;Max;Huber;Weg 2;80331;München;D;;;')
		expect(rows[0]).toMatchObject({ customerNumber: '1001', name: 'Beispiel GmbH', kind: 'business', contactName: 'Eva Muster', postalCode: '4020', countryCode: 'AT', vatId: 'ATU12345678', bankAccounts: [{ iban: 'AT611904300234573201' }] })
		expect(rows[1]).toMatchObject({ customerNumber: '', name: 'Max Huber', kind: 'consumer', contactName: '', countryCode: 'DE', bankAccounts: [] })
	})

	it('makes articles', () => {
		expect(read('articles', 'Artikelnummer,Bezeichnung,Beschreibung,Einheit,Nettopreis,MwSt\nA1,Montage,"vor Ort, inkl. Weg",Std.,"85,50",20%'))
			.toEqual([{ articleNumber: 'A1', name: 'Montage', description: 'vor Ort, inkl. Weg', unitPrice: '85.50', unitCode: 'HUR', vatRateKey: 'standard' }])
	})
})
