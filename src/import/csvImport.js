// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Reads customers and articles from CSV files of other programs. The file is
 * read in the browser; the server gets entries in the shape of its forms and
 * checks them.
 */

import { t } from '@nextcloud/l10n'
import { countryOptions } from '../fields.js'
import { inputDecimal } from '../format.js'

/**
 * Text of a file. Excel on Windows saves CSV files in the old Western
 * encoding, most other programs in UTF-8 (or UTF-16 as "Unicode text").
 *
 * @param {ArrayBuffer} buffer content of the file
 * @return {string}
 */
export function decodeText(buffer) {
	const bytes = new Uint8Array(buffer)
	if (bytes[0] === 0xFF && bytes[1] === 0xFE) {
		return new TextDecoder('utf-16le').decode(buffer)
	}
	try {
		return new TextDecoder('utf-8', { fatal: true }).decode(buffer)
	} catch {
		return new TextDecoder('windows-1252').decode(buffer)
	}
}

/**
 * @param {ArrayBuffer} buffer content of the file
 * @return {boolean} whether it is a workbook of Excel or LibreOffice instead of a CSV file
 */
export function isWorkbook(buffer) {
	const [a, b] = new Uint8Array(buffer)
	return (a === 0x50 && b === 0x4B) || (a === 0xD0 && b === 0xCF)
}

/**
 * Splits CSV text into rows. The separator is the one that occurs most often
 * outside of quotes in the first line.
 *
 * @param {string} text content of the file
 * @return {string[][]} rows without empty ones
 */
export function parseCsv(text) {
	const first = text.split(/\r?\n/).find((l) => l.trim() !== '') ?? ''
	const bare = first.replace(/"[^"]*"/g, '')
	const count = (separator) => bare.split(separator).length
	const separator = [';', '\t', ',', '|'].reduce((best, s) => (count(s) > count(best) ? s : best))
	const rows = []
	let row = []
	let cell = ''
	let quoted = false
	const endRow = () => {
		row.push(cell.trim())
		if (row.some((c) => c !== '')) {
			rows.push(row)
		}
		row = []
		cell = ''
	}
	for (let i = 0; i < text.length; i++) {
		const char = text[i]
		if (quoted) {
			if (char !== '"') {
				cell += char
			} else if (text[i + 1] === '"') {
				cell += '"'
				i++
			} else {
				quoted = false
			}
		} else if (char === '"' && cell.trim() === '') {
			quoted = true
			cell = ''
		} else if (char === separator) {
			row.push(cell.trim())
			cell = ''
		} else if (char === '\n' || char === '\r') {
			endRow()
		} else {
			cell += char
		}
	}
	endRow()
	return rows
}

/**
 * Fields a column can be assigned to, with the usual column names.
 *
 * @param {string} kind "customers" or "articles"
 * @return {Array<{key: string, label: string, required?: boolean, names: RegExp}>}
 */
export function importFields(kind) {
	return kind === 'articles'
		? [
				{ key: 'articleNumber', label: t('faktura', 'Article number'), names: /^(artikel|produkt|item|article|product)[\s._-]*(nummer|nr|number|no|id)\.?$|^(nummer|nr\.?|number|sku)$/i },
				{ key: 'name', label: t('faktura', 'Name'), required: true, names: /^(name|bezeichnung|artikel(name|bezeichnung)?|produkt(name)?|titel|title|leistung|kurztext|item|product( name)?)$/i },
				{ key: 'description', label: t('faktura', 'Description'), names: /^((artikel|produkt)?beschreibung|langtext|details|text|description)$/i },
				{ key: 'unitPrice', label: t('faktura', 'Net unit price'), required: true, names: /^((netto|einzel|verkaufs|vk)[\s-]*preis.*|preis([\s(]*(netto|eur|€|exkl).*)?|vk([\s-]*netto)?|(unit |net |sales )?price.*)$/i },
				{ key: 'unitCode', label: t('faktura', 'Unit'), names: /^((mengen)?einheit|me|unit)$/i },
				{ key: 'vatRateKey', label: t('faktura', 'VAT rate'), names: /^((mwst|ust|steuer|umsatzsteuer|mehrwertsteuer)[\s.-]*(satz)?[\s(%)]*|(vat|tax)( rate)?.*)$/i },
			]
		: [
				{ key: 'customerNumber', label: t('faktura', 'Customer number'), names: /^(kunden?|debitoren?|customer|client)[\s._-]*(nummer|nr|number|no|id)\.?$|^(kdnr\.?|kd\.?[\s-]*nr\.?|nummer|nr\.?|number)$/i },
				{ key: 'name', label: t('faktura', 'Name'), names: /^(name( ?1)?|firma|firmenname|unternehmen|organi[sz]ation|kunde(nname)?|company( name)?|customer( name)?)$/i },
				{ key: 'firstName', label: t('faktura', 'First name'), names: /^(vorname|first[\s_]?name)$/i },
				{ key: 'lastName', label: t('faktura', 'Last name'), names: /^(nachname|familienname|zuname|last[\s_]?name|surname)$/i },
				{ key: 'kind', label: t('faktura', 'Customer type'), names: /^(kunden(art|typ|gruppe)|art|typ|type|customer type)$/i },
				{ key: 'contactName', label: t('faktura', 'Contact person'), names: /^(ansprechpartner(in)?|kontakt(person)?|contact( person| name)?|z\.? ?hd\.?)$/i },
				{ key: 'street', label: t('faktura', 'Street'), names: /^(stra(ß|ss)e.*|adresse( ?1)?|anschrift|street.*|address.*)$/i },
				{ key: 'postalCode', label: t('faktura', 'Postal code'), names: /^(plz|postleitzahl|postal ?code|zip.*|postcode)$/i },
				{ key: 'city', label: t('faktura', 'City'), names: /^(ort|stadt|city|town)$/i },
				{ key: 'countryCode', label: t('faktura', 'Country'), names: /^(land|l(ä|ae)nder(code|kürzel|kennzeichen)|country.*)$/i },
				{ key: 'email', label: t('faktura', 'E-mail'), names: /^e?-?mail([\s-]*(adresse|address))?$/i },
				{ key: 'phone', label: t('faktura', 'Phone'), names: /^(telefon(nummer)?|tel\.?|phone.*|festnetz)$/i },
				{ key: 'vatId', label: t('faktura', 'VAT ID'), names: /^(uid.*|ust-?id.*|umsatzsteuer-?id.*|vat[\s_-]*(id|number|no).*)$/i },
				{ key: 'buyerReference', label: t('faktura', 'Buyer reference / Leitweg-ID'), names: /^(leitweg.*|auftragsreferenz|buyer reference)$/i },
				{ key: 'paymentTermsDays', label: t('faktura', 'Payment terms (days)'), names: /^(zahlungsziel.*|zahlungsfrist.*|payment terms.*)$/i },
				{ key: 'iban', label: t('faktura', 'IBAN'), names: /^iban$/i },
				{ key: 'notes', label: t('faktura', 'Notes'), names: /^(notiz(en)?|bemerkung(en)?|anmerkung(en)?|kommentar|notes?|comment)$/i },
			]
}

/**
 * @param {string[]} header column names of the file
 * @param {Array} fields see importFields()
 * @return {object} field => index of the column, each column once
 */
export function guessMapping(header, fields) {
	const mapping = {}
	for (const field of fields) {
		const index = header.findIndex((name, i) => field.names.test(name.trim()) && !Object.values(mapping).includes(i))
		if (index >= 0) {
			mapping[field.key] = index
		}
	}
	return mapping
}

/** Further countries by name, as written in lists of addresses */
const COUNTRY_CODES = ['AT', 'DE', 'CH', 'LI', 'IT', 'FR', 'NL', 'BE', 'LU', 'CZ', 'SK', 'HU', 'SI', 'PL', 'DK', 'SE', 'ES', 'PT', 'GB', 'IE', 'US', 'HR', 'RO', 'BG', 'NO', 'FI', 'EE', 'LV', 'LT', 'GR', 'CY', 'MT', 'TR', 'RS', 'BA', 'UA']

/**
 * @param {string} value name or code of a country
 * @param {string} fallback code for an empty value
 * @return {string} ISO code, or the value if it is unknown (the server refuses it then)
 */
export function countryCode(value, fallback) {
	const text = value.trim()
	if (text === '') {
		return fallback
	}
	const short = { A: 'AT', D: 'DE', F: 'FR', I: 'IT', CSSR: 'CZ', FL: 'LI', AUT: 'AT', DEU: 'DE', CHE: 'CH', UK: 'GB', USA: 'US' }[text.toUpperCase()]
	if (short) {
		return short
	}
	const same = (name) => name?.toLowerCase() === text.toLowerCase()
	const names = ['de', 'en'].map((language) => new Intl.DisplayNames([language], { type: 'region' }))
	return COUNTRY_CODES.find((code) => names.some((n) => same(n.of(code))))
		?? countryOptions().find((c) => same(c.label))?.value
		?? text.toUpperCase()
}

/**
 * Decimal separator of a column of numbers. "1.500" alone groups thousands,
 * "0,125" and "12,5" do not, nor does "1,125" where the comma separates decimals.
 *
 * @param {string[]} values cells of the column
 * @return {string} "," or "."
 */
export function decimalSeparator(values) {
	for (const value of values) {
		const digits = value.replace(/[^\d.,]/g, '')
		const last = Math.max(digits.lastIndexOf('.'), digits.lastIndexOf(','))
		if (last < 0) {
			continue
		}
		const other = digits[last] === ',' ? '.' : ','
		const several = digits.split(digits[last]).length > 2
		if (several) {
			return other
		}
		if (digits.includes(other) || !/^[1-9]\d{0,2}[.,]\d{3}$/.test(digits)) {
			return digits[last]
		}
	}
	// Only whole thousands, or no separators at all
	const grouped = values.find((v) => /\d[.,]\d{3}(?!\d)/.test(v))
	if (grouped?.includes(',') && inputDecimal('1.5') === '1,5') {
		return ','
	}
	return grouped?.includes('.') ? ',' : '.'
}

/**
 * @param {string} value number as in the file
 * @param {string} decimal decimal separator of the column
 * @return {string} decimal string for the server; what is no number stays as it is
 */
export function toDecimal(value, decimal) {
	const text = value.replace(/[\s']|€|EUR|%/gi, '').replace(/[.,]-+$/, '')
	const plain = text.replaceAll(decimal === ',' ? '.' : ',', '').replace(',', '.')
	return /^-?\d+(\.\d+)?$/.test(plain) ? plain : value.trim()
}

/**
 * @param {string} value unit as in the file
 * @param {object} units code => label, as offered in forms
 * @return {string} code, or the value if it is unknown
 */
export function unitCode(value, units) {
	const text = value.trim().toLowerCase().replace(/\.$/, '')
	if (text === '') {
		return 'C62'
	}
	const own = Object.entries(units).find(([code, label]) => code.toLowerCase() === text || label.toLowerCase().replace(/\.$/, '') === text)?.[0]
	const usual = [
		['C62', /^(st|stk|stck|stück|stueck|einheit(en)?|h87|pcs?|pieces?|each|ea)$/],
		['HUR', /^(h|std|stunden?|hours?|hrs?)$/],
		['DAY', /^(tage?|tg|days?|pt|personentage?)$/],
		['WEE', /^(wochen?|weeks?)$/],
		['MON', /^(monate?|mon|months?)$/],
		['ANN', /^(jahre?|years?)$/],
		['MIN', /^(min|minuten?|minutes?)$/],
		['KGM', /^(kg|kilogramm|kilo)$/],
		['MTR', /^(m|lfm|laufmeter|meter)$/],
		['LTR', /^(l|lt|ltr|liter)$/],
		['KMT', /^(km|kilometer)$/],
		['LS', /^(pauschale?|psch|pau|lump sum)$/],
	].find(([, names]) => names.test(text))?.[0]
	return own ?? usual ?? value.trim()
}

/**
 * @param {string} value VAT rate as in the file, e.g. "20 %" or "Normalsteuersatz 20 %"
 * @param {Array<{key: string, category: string, rate: string, label: string}>} vatRates rates of the company
 * @return {string} key, or the value if there is no such rate
 */
export function vatRateKey(value, vatRates) {
	const text = value.trim()
	if (text === '') {
		return 'standard'
	}
	const named = vatRates.find((r) => r.key === text.toLowerCase() || r.label.toLowerCase() === text.toLowerCase())
	const number = Number(/\d+([.,]\d+)?/.exec(text)?.[0].replace(',', '.') ?? NaN)
	// 0 % has several reasons, so it is not guessed
	const byRate = vatRates.find((r) => r.category === 'S' && Number(r.rate) === number)
	return (named ?? byRate)?.key ?? text
}

/**
 * @param {string} value kind of customer as in the file
 * @param {boolean} person whether the row names only a person
 * @return {string} "business", "consumer" or "public"
 */
function customerKind(value, person) {
	const text = value.toLowerCase()
	if (/priv|consumer|verbraucher|endkund|^person/.test(text)) {
		return 'consumer'
	}
	if (/behörde|behoerde|öffentlich|public|gemeinde/.test(text)) {
		return 'public'
	}
	return text === '' && person ? 'consumer' : 'business'
}

/**
 * Rows of the file as entries for the server.
 *
 * @param {string} kind "customers" or "articles"
 * @param {string[][]} rows cells without the column titles
 * @param {object} mapping field => index of the column
 * @param {{countryCode: string, units: object, vatRates: Array}} options defaults and choices of the company
 * @return {object[]}
 */
export function toEntries(kind, rows, mapping, options) {
	const cell = (row, key) => (mapping[key] === undefined || mapping[key] === null ? '' : (row[mapping[key]] ?? ''))
	if (kind === 'articles') {
		const decimal = decimalSeparator(rows.map((row) => cell(row, 'unitPrice')))
		return rows.map((row) => ({
			articleNumber: cell(row, 'articleNumber'),
			name: cell(row, 'name'),
			description: cell(row, 'description'),
			unitPrice: toDecimal(cell(row, 'unitPrice'), decimal),
			unitCode: unitCode(cell(row, 'unitCode'), options.units ?? {}),
			vatRateKey: vatRateKey(cell(row, 'vatRateKey'), options.vatRates ?? []),
		}))
	}
	return rows.map((row) => {
		const person = [cell(row, 'firstName'), cell(row, 'lastName')].filter(Boolean).join(' ')
		const name = cell(row, 'name')
		const iban = cell(row, 'iban')
		return {
			customerNumber: cell(row, 'customerNumber'),
			name: name || person,
			kind: customerKind(cell(row, 'kind'), name === ''),
			contactName: cell(row, 'contactName') || (name !== '' && name !== person ? person : ''),
			street: cell(row, 'street'),
			// "A-1010" and "D-80331": the country has its own field
			postalCode: cell(row, 'postalCode').replace(/^[A-Z]{1,2}[\s-]+(?=\d)/i, ''),
			city: cell(row, 'city'),
			countryCode: countryCode(cell(row, 'countryCode') || (/^([A-Z]{1,2})-\d/i.exec(cell(row, 'postalCode'))?.[1] ?? ''), options.countryCode),
			email: cell(row, 'email'),
			phone: cell(row, 'phone'),
			vatId: cell(row, 'vatId'),
			buyerReference: cell(row, 'buyerReference'),
			paymentTermsDays: /\d+/.exec(cell(row, 'paymentTermsDays'))?.[0] ?? '',
			notes: cell(row, 'notes'),
			bankAccounts: iban ? [{ iban }] : [],
		}
	})
}
