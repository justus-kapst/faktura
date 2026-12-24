// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { getCanonicalLocale, t } from '@nextcloud/l10n'
import { formatDecimal } from '../format.js'

/** Notes and coins in cents (EUR), as in CashBookService::DENOMINATIONS */
export const DENOMINATIONS = [50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 2, 1]

/**
 * Options for the VAT rate of an entry
 *
 * @param {string[]} rates from the server: "0" is without VAT, "zero" the zero rate (DE)
 * @return {{value: string, label: string}[]}
 */
export function vatRateOptions(rates) {
	const special = {
		0: rates.includes('zero') ? t('faktura', 'tax-exempt, without VAT') : t('faktura', 'without VAT'),
		zero: t('faktura', '0 % (zero rate, e.g. photovoltaics)'),
	}
	return rates.map((rate) => ({ value: rate, label: special[rate] ?? formatDecimal(rate, 0) + ' %' }))
}

/**
 * Entries that can be made by hand
 *
 * @param {string} direction 'in' or 'out'
 * @return {{value: string, label: string}[]} the most common one first
 */
export function entryTypes(direction) {
	return direction === 'in'
		? [
				{ value: 'income', label: t('faktura', 'Sale or takings without an invoice') },
				{ value: 'refund', label: t('faktura', 'Refund (money back for a purchase)') },
				{ value: 'private_deposit', label: t('faktura', 'Private deposit (own money into the cash box)') },
				{ value: 'from_bank', label: t('faktura', 'From the bank into the cash box') },
			]
		: [
				{ value: 'expense', label: t('faktura', 'Purchase or other expense') },
				{ value: 'private_withdrawal', label: t('faktura', 'Private withdrawal (cash taken out privately)') },
				{ value: 'to_bank', label: t('faktura', 'From the cash box to the bank') },
			]
}

/** Types that correct() accepts */
export const CORRECTABLE = ['income', 'private_deposit', 'private_withdrawal', 'from_bank', 'to_bank']

/**
 * Entries that contain the words (in number, text, receipt, amount or date)
 *
 * @param {object[]} entries entries of the month
 * @param {string} search words typed by the user
 * @param {Function} format returns the texts of an entry as they are shown
 * @return {object[]}
 */
export function filterEntries(entries, search, format) {
	// Amounts are found with and without the separator of the thousands
	const plain = (text) => text.toLowerCase().replace(/(\d)[.\u00a0\u202f](?=\d{3})/g, '$1')
	const words = plain(search).split(/\s+/).filter(Boolean)
	if (words.length === 0) {
		return entries
	}
	return entries.filter((e) => {
		const text = plain(format(e).join(' '))
		return words.every((word) => text.includes(word))
	})
}

/**
 * Short name of an entry type
 *
 * @param {string} type entry type
 * @return {string}
 */
export function typeLabel(type) {
	return {
		payment: t('faktura', 'Payment'),
		expense: t('faktura', 'Expense'),
		refund: t('faktura', 'Refund'),
		income: t('faktura', 'Cash income'),
		private_deposit: t('faktura', 'Private deposit'),
		private_withdrawal: t('faktura', 'Private withdrawal'),
		from_bank: t('faktura', 'From the bank'),
		to_bank: t('faktura', 'To the bank'),
		difference: t('faktura', 'Cash difference'),
	}[type] ?? type
}

/**
 * @param {string} month "YYYY-MM"
 * @param {string} locale BCP 47 locale
 * @return {string} e.g. "December 2026"
 */
export function monthLabel(month, locale = getCanonicalLocale()) {
	return new Date(month + '-01T00:00:00').toLocaleDateString(locale, { month: 'long', year: 'numeric' })
}

/**
 * Day proposed for a new entry: today, or the last day of an earlier month being shown
 *
 * @param {string} month shown month "YYYY-MM"
 * @param {string} today "YYYY-MM-DD"
 * @return {string} "YYYY-MM-DD"
 */
export function proposedDate(month, today) {
	if (month === today.slice(0, 7)) {
		return today
	}
	return monthEnd(month)
}

/**
 * @param {string} month "YYYY-MM"
 * @return {string} its last day "YYYY-MM-DD"
 */
export function monthEnd(month) {
	const [year, m] = month.split('-').map(Number)
	return month + '-' + String(new Date(year, m, 0).getDate()).padStart(2, '0')
}

/**
 * Sum of counted notes and coins
 *
 * @param {object} pieces cents => number of pieces (strings from the form)
 * @return {number|null} cents, null if a number is not valid
 */
export function countedTotal(pieces) {
	let total = 0
	for (const [value, number] of Object.entries(pieces)) {
		const text = String(number ?? '').trim()
		if (text === '') {
			continue
		}
		if (!/^\d{1,6}$/.test(text)) {
			return null
		}
		total += Number(value) * Number(text)
	}
	return total
}

/**
 * Warning when a mistake is taken back in another month than it was made in:
 * VAT return and yearly report count the reversal on its own day.
 *
 * @param {object} entry entry that is reversed; taxDate: day its VAT counts, if not its own day
 * @param {string} date day of the reversal "YYYY-MM-DD"
 * @return {string} empty if there is nothing to consider
 */
export function periodWarning(entry, date) {
	if (['private_deposit', 'private_withdrawal', 'from_bank', 'to_bank'].includes(entry.type) || !/^\d{4}-\d{2}-\d{2}$/.test(date)) {
		return ''
	}
	// The VAT of a reversal does not count before that of the entry
	const taxDate = entry.taxDate || entry.date
	const reversed = date > taxDate ? date : taxDate
	const otherYear = (day, until) => day.slice(0, 4) < until.slice(0, 4)
	if (otherYear(taxDate, reversed) || otherYear(entry.date, date)) {
		const from = taxDate < entry.date || !otherYear(entry.date, date) ? taxDate : entry.date
		return t('faktura', 'The entry is from {from}, the reversal counts in {to}, so in another year. If the entry was wrong from the start, VAT and profit of the earlier year have to be corrected: please ask the tax advisor.', { from: monthLabel(from.slice(0, 7)), to: monthLabel(date.slice(0, 7)) })
	}
	if (taxDate.slice(0, 7) === reversed.slice(0, 7)) {
		return ''
	}
	return t('faktura', 'The entry is from {from}, the reversal counts in {to}. If the VAT return for {from} has been filed already, it may have to be corrected.', { from: monthLabel(taxDate.slice(0, 7)), to: monthLabel(reversed.slice(0, 7)) })
}

/**
 * How a cash count relates to the book as it is now. A later entry on or
 * before that day is no cash difference: the money may have moved after the
 * count.
 *
 * @param {object} count cash count with the current balance of its day
 * @return {{open: number, changed: boolean}} difference found by the count that is not in the book, and whether the book was changed since
 */
export function countResult(count) {
	const booked = count.expected + (count.booked ? count.difference : 0)
	return {
		// Not booked, but the missing entry was made since: settled as well
		open: (count.booked && !count.reversed) || (!count.booked && count.counted === count.balance) ? 0 : count.difference,
		changed: count.balance !== booked && !(count.reversed && count.balance === count.expected),
	}
}

/**
 * Identifies what is sent: the same data gets the same id, so the server
 * records it only once when it is sent again after a lost answer.
 *
 * @return {(data: object) => string}
 */
export function requestIds() {
	let id = ''
	let sent = null
	return (data) => {
		const json = JSON.stringify(data)
		if (json !== sent) {
			sent = json
			// crypto.randomUUID() exists on https pages only
			id = Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('')
		}
		return id
	}
}
