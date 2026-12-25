// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { n, t } from '@nextcloud/l10n'
import { formatDecimal, inputDecimal } from './format.js'
import { centsToDecimal, parseAmount } from './money.js'

/**
 * Value ×10^6 as a short decimal string, e.g. 20000000 → "20".
 *
 * @param {number} e6 scaled integer
 */
export function e6ToDecimal(e6) {
	const value = BigInt(e6 ?? 0)
	const negative = value < 0n
	const abs = negative ? -value : value
	const frac = (abs % 1000000n).toString().padStart(6, '0').replace(/0+$/, '')
	return (negative ? '-' : '') + (abs / 1000000n).toString() + (frac ? '.' + frac : '')
}

/**
 * Booked, but not paid yet
 *
 * @param {{status: string, paidOn: ?string}} row expense
 */
export function isUnpaid(row) {
	return row.status === 'booked' && !row.paidOn
}

/** @param {string} status draft|booked */
export function expenseStatusLabel(status) {
	return { draft: t('faktura', 'Draft'), booked: t('faktura', 'Booked') }[status] ?? status
}

/**
 * @param {object} row expense of the list
 * @param {string} filter "all", "draft", "booked" or "missing" (receipt file)
 */
export function matchesExpense(row, filter) {
	return filter === 'all' || row.status === filter
		|| (filter === 'unpaid' && isUnpaid(row))
		// A reversal has the receipt of its original
		|| (filter === 'missing' && !row.fileId && !row.reversesId)
}

/**
 * @param {object[]} rows expenses of the list
 * @param {string} filter see matchesExpense()
 * @param {string} search text in supplier, numbers, note or amount
 * @return {object[]}
 */
export function filterExpenses(rows, filter, search) {
	const text = search.trim().toLowerCase()
	return rows.filter((row) => matchesExpense(row, filter) && (!text || [
		row.supplierName,
		row.number,
		row.receiptNumber,
		row.note,
		formatDecimal(centsToDecimal(row.grossTotal)),
		centsToDecimal(row.grossTotal),
	].some((value) => String(value ?? '').toLowerCase().includes(text))))
}

/**
 * Usual VAT rate of the company's country, e.g. "19"
 *
 * @param {object} options company options of the server
 */
export function usualVatRate(options) {
	return options?.vatRates?.find((r) => r.key === 'standard')?.rate ?? ''
}

/**
 * Whether the rate was never usual in the company's country, today or recently (typing error or foreign receipt)
 *
 * @param {string} rate entered rate, e.g. "20" or "4,9"
 * @param {object} options company options of the server
 */
export function isForeignRate(rate, options) {
	const known = options?.knownVatRates ?? []
	const value = Number(String(rate || '0').replace(/[,٫]/, '.'))
	return known.length > 0 && value !== 0 && !known.some((r) => Number(r) === value)
}

/**
 * @param {string} vatRate usual rate, see usualVatRate()
 * @return {object} empty expense line for the editor
 */
export function emptyExpenseLine(vatRate = '') {
	return { category: 'other', description: '', amount: '', vatRate, privatePercent: '0', deductible: true, vehicle: null }
}

/**
 * @param {bigint} a dividend
 * @param {bigint} b positive divisor
 */
function divRound(a, b) {
	const negative = a < 0n
	const abs = negative ? -a : a
	const q = (abs * 2n + b) / (2n * b)
	return negative ? -q : q
}

/**
 * Live preview of an expense line (the server recalculates on save).
 *
 * @param {bigint|null} amountE6 entered amount ×10^6
 * @param {bigint|null} rateE6 VAT rate ×10^6
 * @param {boolean} gross whether the amount includes VAT
 * @return {{net: bigint, tax: bigint, gross: bigint}|null} cents
 */
export function splitLine(amountE6, rateE6, gross) {
	if (amountE6 === null || rateE6 === null) {
		return null
	}
	const cents = divRound(amountE6, 10000n)
	if (gross) {
		const net = divRound(cents * 100000000n, 100000000n + rateE6)
		return { net, tax: cents - net, gross: cents }
	}
	const tax = divRound(cents * rateE6, 100000000n)
	return { net: cents, tax, gross: cents + tax }
}

/**
 * Amounts that cannot be read, or may mean two things ("1,200"), are asked for
 * instead of being sent.
 *
 * @param {Array<{amount: string}>} lines lines of the form
 * @param {boolean} required empty amounts are missing
 * @return {object} messages keyed like those of the server, "lines.0.amount"
 */
export function amountErrors(lines, required = false) {
	const errors = {}
	lines.forEach((line, i) => {
		if (String(line.amount ?? '').trim() === '') {
			if (required) {
				errors[`lines.${i}.amount`] = 'Required'
			}
		} else if (parseAmount(line.amount) === null) {
			errors[`lines.${i}.amount`] = 'Invalid number'
		}
	})
	return errors
}

/**
 * Law under which the input tax of a category is usually not deductible in the
 * company's country (Austria: cars).
 *
 * @param {Array<{key: string, noInputTaxLaw: ?string}>} categories categories of the server
 * @param {{category: string, vehicle?: ?string}} line expense line; with a vehicle it counts as vehicle cost
 * @return {string} empty if there is no such rule
 */
export function noInputTaxLaw(categories, line) {
	const law = (key) => categories.find((c) => c.key === key)?.noInputTaxLaw ?? ''
	return law(line.category) || (line.vehicle ? law('vehicle') : '')
}

/**
 * Changes the category of a line. The input tax is preselected as it usually
 * is for the category; within the same kind the user's choice stays.
 *
 * @param {object} line expense line (changed in place)
 * @param {string} category new category
 * @param {Array} categories categories of the server
 */
export function setCategory(line, category, categories) {
	const excluded = (key) => noInputTaxLaw(categories, { category: key }) !== ''
	if (excluded(line.category) !== excluded(category)) {
		line.deductible = !excluded(category)
	}
	line.category = category
}

/** @param {string} law see noInputTaxLaw() */
export function noInputTaxText(law) {
	return t('faktura', 'In Austria, input tax for passenger cars, station wagons and motorcycles is usually not deductible ({law}). Exceptions are for example trucks and vans on the list of the Ministry of Finance ("Fiskal-LKW") and, up to a price limit, electric cars. Tick the box only for those.', { law })
}

/** @param {string[]} keys missing fields reported by the server */
export function missingExpenseText(keys) {
	const labels = {
		supplierName: t('faktura', 'supplier'),
		receiptDate: t('faktura', 'receipt date'),
		paidOn: t('faktura', 'payment date'),
		lines: t('faktura', 'at least one amount'),
	}
	return t('faktura', 'Before booking, please add: {list}.', { list: keys.map((k) => labels[k] ?? k).join(', ') })
}

/**
 * Prefills an expense form from a receipt scan (e-invoice or text). Only empty fields are
 * filled; the lines are replaced only while the form has no amounts yet.
 *
 * @param {object} form editor form (changed in place)
 * @param {object} invoice suggestion of the receipt-scan endpoint
 * @param {string} vatRate usual rate for lines without one
 * @param {Array} categories categories of the server, for the usual input tax deduction
 * @return {boolean} whether the lines were taken over
 */
export function applyScan(form, invoice, vatRate = '', categories = []) {
	form.supplierName ||= invoice.supplierName ?? ''
	form.supplierVatId ||= invoice.supplierVatId ?? ''
	form.supplierCountry ||= invoice.supplierCountry ?? ''
	form.receiptNumber ||= invoice.invoiceNumber ?? ''
	form.receiptDate ||= invoice.issueDate ?? ''
	const empty = form.lines.every((l) => String(l.amount).trim() === '')
	if (!empty || invoice.lines.length === 0) {
		return false
	}
	form.lines = invoice.lines.map((l) => {
		const line = { ...emptyExpenseLine(vatRate), deductible: noInputTaxLaw(categories, l) === '', ...l }
		return { ...line, amount: inputDecimal(line.amount), vatRate: inputDecimal(line.vatRate), privatePercent: inputDecimal(line.privatePercent) }
	})
	form.amountsAreGross = !!invoice.amountsAreGross
	if (invoice.paymentMethod) {
		form.paymentMethod = invoice.paymentMethod
	}
	return true
}

/**
 * @param {object} invoice suggestion of the receipt-scan endpoint
 * @param {boolean} linesTaken whether applyScan took over the lines
 * @return {string} message for the editor
 */
export function scanText(invoice, linesTaken) {
	const format = { zugferd: 'ZUGFeRD/Factur-X', cii: 'XRechnung (CII)', ubl: 'XRechnung (UBL)' }[invoice.format]
	let lead
	if (format) {
		lead = linesTaken
			? t('faktura', 'E-invoice ({format}) read. Please check the suggested values before saving.', { format })
			: t('faktura', 'E-invoice ({format}) read. Existing amounts were kept; only empty fields were filled.', { format })
	} else {
		lead = {
			ocr: t('faktura', 'Text recognised in the image. The values are guesses: please check every field.'),
			ai: t('faktura', 'Receipt read by AI. Please check every field before booking.'),
		}[invoice.format] ?? t('faktura', 'Values taken from the text of the PDF. They are guesses: please check every field.')
		if (!linesTaken && invoice.lines.length > 0) {
			lead += ' ' + t('faktura', 'Existing amounts were kept.')
		}
	}
	const parts = [lead]
	const texts = {
		reverse_charge: t('faktura', 'Reverse charge or intra-community acquisition: you may owe the VAT yourself. This is not booked automatically, please check with your tax advisor.'),
		total_mismatch: t('faktura', 'The invoice total does not match its VAT breakdown.'),
		currency: t('faktura', 'The invoice is not in euros ({currency}). Convert the amounts before booking.', { currency: invoice.currency }),
		credit_note: t('faktura', 'This is a credit note; the amounts are negative.'),
		no_breakdown: t('faktura', 'The invoice has no VAT breakdown; please enter the amounts.'),
		own_invoice: t('faktura', 'The seller is your own company. Is this really an incoming invoice?'),
		several_rates: t('faktura', 'The receipt has several VAT rates; split the amount into one line per rate.'),
		ambiguous_total: t('faktura', 'The receipt names several totals; please check which amount applies.'),
		no_total: t('faktura', 'No total found; please enter the amounts.'),
		duplicate: t('faktura', 'An expense with this supplier and receipt number already exists.'),
		learned: t('faktura', 'Supplier name, categories and split were taken from the last checked expense of this supplier.'),
	}
	for (const w of invoice.warnings) {
		if (texts[w]) {
			parts.push(texts[w])
		}
	}
	return parts.join(' ')
}

/**
 * @param {{created: Array, skipped: Array}} result expense import result
 * @return {{type: string, text: string}} note for the expense list
 */
export function importSummary(result) {
	const reasons = {
		already_imported: t('faktura', 'already imported'),
		type: t('faktura', 'file type not supported'),
		limit: t('faktura', 'too many files at once'),
		not_found: t('faktura', 'not found'),
	}
	const parts = []
	if (result.created.length > 0) {
		const read = result.created.filter((c) => c.format).length
		parts.push(n('faktura', '%n draft created', '%n drafts created', result.created.length)
			+ (read > 0 ? ' ' + n('faktura', '(%n prefilled from the file, please check)', '(%n prefilled from the files, please check)', read) : '') + '.')
	}
	if (result.skipped.length > 0) {
		parts.push(t('faktura', 'Skipped: {list}', {
			list: result.skipped.map((s) => `${s.name} (${s.message ?? reasons[s.reason] ?? s.reason})`).join(', '),
		}, undefined, { escape: false }))
	}
	const duplicates = result.created.filter((c) => c.warnings?.includes('duplicate')).map((c) => c.name)
	if (duplicates.length > 0) {
		parts.push(t('faktura', 'Possible duplicates: {list}', { list: duplicates.join(', ') }, undefined, { escape: false }))
	}
	if (parts.length === 0) {
		parts.push(t('faktura', 'No new receipt files found.'))
	}
	return { type: result.skipped.length > 0 || duplicates.length > 0 ? 'warning' : 'success', text: parts.join(' ') }
}

/**
 * What decides the year of a recurring payment around the turn of the year
 *
 * @param {{byDueDate: boolean, days: number}} rule of the country, from the server
 * @return {string}
 */
export function turnOfYearText({ byDueDate, days }) {
	return byDueDate
		? t('faktura', 'Regular payments such as rent, insurance or wages that are due at the turn of the year and paid up to {days} days before or after it count in the year in which they were due (§ 19 EStG): rent due on 1 January and paid on 30 December counts in the new year, rent due on 31 December and paid on 5 January in the old one. If a payment was due at another time, for example on 15 December, choose the year of the payment. The tax office accepts up to 15 days, courts have spoken of about 10. Until you choose, the year of the payment counts. The VAT return does not change.', { days })
		: t('faktura', 'Regular payments such as rent, insurance or wages count in the year they are for if they were both due and paid between 22 December and 10 January (§ 11 EStG): rent for December, due and paid on 5 January, counts in the old year. If a payment was not due within these days, choose the year of the payment. Until you choose, the year of the payment counts. The VAT return does not change.')
}
