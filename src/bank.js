// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

/**
 * Labels for the matcher's reason codes (PaymentMatcher on the server).
 *
 * @param {string} reason reason code
 */
export function reasonLabel(reason) {
	return {
		number: t('faktura', 'Invoice number'),
		number_digits: t('faktura', 'Number without prefix'),
		amount_exact: t('faktura', 'Exact amount'),
		amount_discount: t('faktura', 'Amount less cash discount'),
		amount_partial: t('faktura', 'Partial payment'),
		amount_over: t('faktura', 'Overpayment'),
		iban: t('faktura', 'Known account'),
		name: t('faktura', 'Name'),
		name_similar: t('faktura', 'Similar name'),
		combined: t('faktura', 'Several invoices'),
	}[reason] ?? reason
}

/** Fields of the CSV column mapping, in the order shown in the editor. */
export function mappingFields() {
	return [
		{ key: 'bookingDate', label: t('faktura', 'Booking date'), required: true },
		{ key: 'valueDate', label: t('faktura', 'Value date') },
		{ key: 'amount', label: t('faktura', 'Amount (signed)') },
		{ key: 'credit', label: t('faktura', 'Credit (money in)') },
		{ key: 'debit', label: t('faktura', 'Debit (money out)') },
		{ key: 'currency', label: t('faktura', 'Currency') },
		{ key: 'counterpartyName', label: t('faktura', 'Payer / payee') },
		{ key: 'debtorName', label: t('faktura', 'Payer (for money in)') },
		{ key: 'creditorName', label: t('faktura', 'Payee (for money out)') },
		{ key: 'counterpartyIban', label: t('faktura', 'IBAN of payer / payee') },
		{ key: 'remittance', label: t('faktura', 'Payment reference'), multiple: true },
		{ key: 'bankReference', label: t('faktura', 'Bank reference') },
	]
}

export const DATE_FORMATS = ['d.m.Y', 'd.m.y', 'Y-m-d', 'd/m/Y', 'm/d/Y', 'Y/m/d']

/**
 * Guesses a mapping from header names as used by common AT/DE banks, so
 * the user only has to check it.
 *
 * @param {string[]} header column names
 * @return {object} columns: field => column name (remittance: array)
 */
export function guessColumns(header) {
	const rules = {
		bookingDate: /^(buchungs?datum|buchungstag|datum|booking date|date)$/i,
		valueDate: /^(valuta(datum)?|wertstellung|value date)$/i,
		amount: /^(betrag|umsatz|amount|betrag \(eur\))$/i,
		credit: /^(haben|gutschrift|credit)$/i,
		debit: /^(soll|lastschrift|belastung|debit)$/i,
		currency: /^(währung|waehrung|currency)$/i,
		counterpartyName: /(auftraggeber|empfänger|zahlungspflichtiger|beguenstigter|begünstigter|partnername|name)/i,
		counterpartyIban: /(iban|kontonummer)/i,
		remittance: /(verwendungszweck|buchungstext|zahlungsreferenz|text|reference|purpose)/i,
	}
	const columns = {}
	for (const [field, pattern] of Object.entries(rules)) {
		const matches = header.filter((h) => pattern.test(h.trim()))
		if (field === 'remittance') {
			if (matches.length) {
				columns.remittance = matches
			}
		} else if (matches.length && !Object.values(columns).flat().includes(matches[0])) {
			columns[field] = matches[0]
		}
	}
	if (columns.amount) {
		delete columns.credit
		delete columns.debit
	}
	return columns
}

/**
 * Guesses date format and decimal separator from sample values.
 *
 * @param {string[]} dates sample date values
 * @param {string[]} amounts sample amount values
 */
export function guessFormats(dates, amounts) {
	const date = dates.find(Boolean) ?? ''
	let dateFormat = 'd.m.Y'
	if (/^\d{4}-\d{2}-\d{2}/.test(date)) {
		dateFormat = 'Y-m-d'
	} else if (/^\d{1,2}\.\d{1,2}\.\d{2}$/.test(date)) {
		dateFormat = 'd.m.y'
	} else if (/^\d{1,2}\/\d{1,2}\/\d{4}$/.test(date)) {
		dateFormat = dates.some((d) => Number(d.split('/')[1]) > 12) ? 'm/d/Y' : 'd/m/Y'
	}
	// Without currency and sign; "1.500" can only be a thousand and a half
	const numbers = amounts.map((a) => a.replace(/[^\d.,]/g, ''))
	const commaDecimal = numbers.some((a) => /,\d{1,2}$/.test(a))
		|| (!numbers.some((a) => /\.\d{1,2}$/.test(a)) && numbers.some((a) => /^\d{1,3}(\.\d{3})+$/.test(a)))
	return { dateFormat, decimalSeparator: commaDecimal ? ',' : '.', thousandsSeparator: commaDecimal ? '.' : ',' }
}

/**
 * Column names (not indexes) a mapping refers to.
 *
 * @param {object} mapping CSV column mapping
 * @return {string[]}
 */
export function mappingColumnNames(mapping) {
	return Object.values(mapping?.columns ?? {}).flat().filter((ref) => typeof ref === 'string')
}

/**
 * Index of the first row that contains all given column names (case
 * insensitive), or -1.
 *
 * @param {string[][]} rows preview rows
 * @param {string[]} names column names
 */
export function findHeaderRow(rows, names) {
	const wanted = names.map((n) => n.trim().toLowerCase())
	return rows.findIndex((row) => {
		const cells = row.map((c) => String(c).trim().toLowerCase())
		return wanted.length > 0 && wanted.every((n) => cells.includes(n))
	})
}

/**
 * Index of the row that contains most of the given column names (at least
 * half of them, since presets may have optional columns), or -1.
 *
 * @param {string[][]} rows preview rows
 * @param {string[]} names column names
 */
export function bestHeaderRow(rows, names) {
	const wanted = names.map((n) => n.trim().toLowerCase())
	let best = -1
	let bestCount = Math.max(1, Math.ceil(wanted.length / 2)) - 1
	rows.forEach((row, i) => {
		const cells = row.map((c) => String(c).trim().toLowerCase())
		const count = wanted.filter((n) => cells.includes(n)).length
		if (count > bestCount) {
			best = i
			bestCount = count
		}
	})
	return best
}

/**
 * Whether all columns of a mapping exist in a header row.
 *
 * @param {object} mapping CSV column mapping
 * @param {string[]} header column titles of the file
 */
export function mappingFits(mapping, header) {
	return findHeaderRow([header], mappingColumnNames(mapping)) === 0
}

/**
 * Columns of a preset, spelled as in the file's header row, so that the
 * column selects show them as chosen. Columns the file does not have are
 * left out (some presets have optional columns).
 *
 * @param {object} mapping the preset's mapping
 * @param {string[]} header column titles of the file
 */
export function presetColumns(mapping, header) {
	const spell = (ref) => typeof ref === 'string'
		? header.find((h) => h.trim().toLowerCase() === ref.trim().toLowerCase())
		: ref
	const columns = {}
	for (const [field, ref] of Object.entries(mapping.columns ?? {})) {
		if (Array.isArray(ref)) {
			const present = ref.map(spell).filter((r) => r !== undefined)
			if (present.length) {
				columns[field] = present
			}
		} else if (spell(ref) !== undefined) {
			columns[field] = spell(ref)
		}
	}
	return columns
}

/**
 * Settings of the mapping dialog filled from a bank preset for this file.
 * The header row is searched in the preview, since several banks put a
 * varying number of account lines above it.
 *
 * @param {object} preset { id, name, mapping } as sent by the server
 * @param {string[][]} preview first rows of the file
 */
export function presetForm(preset, preview) {
	const m = preset.mapping
	const row = m.hasHeader === false ? -1 : bestHeaderRow(preview.slice(0, 30), mappingColumnNames(m))
	const skipLines = row >= 0 ? row : (m.skipLines ?? 0)
	return {
		skipLines,
		// header row not found (e.g. other delimiter): keep the preset's columns as they are
		columns: row >= 0 ? presetColumns(m, preview[skipLines] ?? []) : { ...m.columns },
		dateFormat: m.dateFormat,
		decimalSeparator: m.decimalSeparator,
		thousandsSeparator: m.thousandsSeparator,
		encoding: m.encoding,
	}
}

/**
 * Counts of an import preview.
 *
 * @param {Array<{status: string}>} rows preview rows
 * @return {{new: number, duplicates: number, possible: number}}
 */
export function previewCounts(rows) {
	const count = (status) => rows.filter((r) => r.status === status).length
	return { new: count('new'), duplicates: count('duplicate'), possible: count('possible_duplicate') }
}

/**
 * Possible duplicates the user did not tick: they are not imported.
 *
 * @param {Array<{index: number, status: string}>} rows preview rows
 * @param {number[]} included indexes ticked for import
 * @return {number[]}
 */
export function skippedIndexes(rows, included) {
	return rows.filter((r) => r.status === 'possible_duplicate' && !included.includes(r.index)).map((r) => r.index)
}
