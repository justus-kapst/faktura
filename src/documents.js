// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { getCanonicalLocale, n, t } from '@nextcloud/l10n'

/** Paid longer before the document than this is rather a typing error than a prepayment */
const PREPAID_DAYS = 90
/** A year, also a leap year: older receipts are rare, a mistyped year is not */
const OLD_DAYS = 366

/** @param {string} type document type */
export function typeLabel(type) {
	return {
		invoice: t('faktura', 'Invoice'),
		credit_note: t('faktura', 'Credit note'),
		quote: t('faktura', 'Quote'),
		order_confirmation: t('faktura', 'Order confirmation'),
		delivery_note: t('faktura', 'Delivery note'),
	}[type] ?? type
}

/** Document types of the lists; one list can hold several */
export const DOCUMENT_TYPES = {
	quotes: ['quote'],
	orders: ['order_confirmation', 'delivery_note'],
	invoices: ['invoice', 'credit_note'],
}

/** @param {string} type document type without a claim: it is sent, not finalized */
export function isPaper(type) {
	return ['quote', 'order_confirmation', 'delivery_note'].includes(type)
}

/** @param {string} type document type; the view with its list */
export function viewOf(type) {
	return Object.keys(DOCUMENT_TYPES).find((view) => DOCUMENT_TYPES[view].includes(type)) ?? 'invoices'
}

/** @param {string} status document status */
export function statusLabel(status) {
	return {
		draft: t('faktura', 'Draft'),
		final: t('faktura', 'Issued'),
		sent: t('faktura', 'Sent'),
		accepted: t('faktura', 'Accepted'),
		rejected: t('faktura', 'Rejected'),
	}[status] ?? status
}

/** @param {string|null} date "YYYY-MM-DD" */
export function formatDate(date) {
	if (!date) {
		return ''
	}
	const [y, m, d] = date.slice(0, 10).split('-').map(Number)
	return new Intl.DateTimeFormat(getCanonicalLocale(), { dateStyle: 'medium', timeZone: 'UTC' }).format(Date.UTC(y, m - 1, d))
}

/** @param {number} seconds Unix time */
export function localDay(seconds) {
	const d = new Date(seconds * 1000)
	return [d.getFullYear(), d.getMonth() + 1, d.getDate()].map((v) => String(v).padStart(2, '0')).join('-')
}

/**
 * What is unusual about the date of a draft, as a question before finalizing.
 *
 * @param {{kind: string, date: string, number?: string, issued?: string}} note see DocumentService::dateNotes()
 */
export function dateNoteText(note) {
	const values = { date: formatDate(note.date), number: note.number, issued: formatDate(note.issued) }
	return {
		future: t('faktura', 'The document date {date} is in the future. Is that right?', values, undefined, { escape: false }),
		year: t('faktura', 'The document date {date} is in another year. Is that right?', values, undefined, { escape: false }),
		before: t('faktura', 'The document date {date} is before the date of {number} ({issued}). The numbers would then no longer follow the dates. Is that right?', values, undefined, { escape: false }),
	}[note.kind] ?? ''
}

/**
 * The server refuses other years anyway, so there is nothing to ask about them.
 *
 * @param {string} date "YYYY-MM-DD" or empty
 */
function isPossible(date) {
	return date >= '1900' && date < '2101'
}

/**
 * What is unusual about the day of a payment, one question each, before it is recorded.
 *
 * @param {{paidOn: string, method: string}} payment day "YYYY-MM-DD" and how it was paid
 * @param {string|null} [documentDate] date of the invoice or receipt
 * @param {string|null} [cashBookStart] first day of the cash book, if one is kept
 * @return {string[]}
 */
export function paymentDateNotes({ paidOn, method }, documentDate = null, cashBookStart = null) {
	if (!isPossible(paidOn)) {
		return []
	}
	const today = localToday()
	const values = { date: formatDate(paidOn), issued: formatDate(documentDate), start: formatDate(cashBookStart) }
	const text = (message) => t('faktura', message, values, undefined, { escape: false })
	const notes = []
	if (paidOn > today) {
		notes.push(text('The payment date {date} is in the future. Is that right?'))
	} else if (documentDate && daysBetween(paidOn, documentDate) > PREPAID_DAYS) {
		notes.push(text('The payment date {date} is long before the document date {issued}. Is that right?'))
	} else if (daysBetween(paidOn, today) > OLD_DAYS) {
		notes.push(oldPayment(paidOn))
	}
	if (method === 'cash' && cashBookStart && paidOn < cashBookStart) {
		notes.push(text('The cash book starts on {start}. A cash payment before that gets no entry there, because the opening balance already takes it into account. Is that right?'))
	}
	return notes
}

/** @param {string} paidOn day "YYYY-MM-DD" */
function oldPayment(paidOn) {
	return t('faktura', 'The payment date {date} is more than a year ago. Is that right?', { date: formatDate(paidOn) }, undefined, { escape: false })
}

/**
 * The same for an expense, with its receipt date.
 *
 * @param {{receiptDate: string, paidOn: string, paymentMethod: string}} expense form data
 * @param {string|null} [cashBookStart] first day of the cash book, if one is kept
 * @return {string[]}
 */
export function expenseDateNotes({ receiptDate, paidOn, paymentMethod }, cashBookStart = null) {
	const today = localToday()
	const values = { date: formatDate(receiptDate), paid: formatDate(paidOn) }
	const text = (message) => t('faktura', message, values, undefined, { escape: false })
	const notes = paymentDateNotes({ paidOn, method: paymentMethod }, receiptDate, cashBookStart)
	if (!isPossible(receiptDate)) {
		return notes
	}
	if (receiptDate > today) {
		notes.unshift(text('The receipt date {date} is in the future. Is that right?'))
	} else if (daysBetween(receiptDate, today) > OLD_DAYS) {
		const paid = notes.indexOf(oldPayment(paidOn))
		if (paid === -1) {
			notes.unshift(text('The receipt date {date} is more than a year ago. Is that right?'))
		} else {
			notes[paid] = text('The receipt date {date} and the payment date {paid} are more than a year ago. Is that right?')
		}
	}
	return notes
}

/**
 * Human-readable list of the data the e-invoice still needs.
 *
 * @param {string[]} keys e.g. ["seller.street", "buyer.email"]
 * @param {string} [purpose] 'finalize' or 'peppol'
 */
export function missingDataText(keys, purpose = 'finalize') {
	const labels = {
		'seller.vat_id': t('faktura', 'VAT ID or tax number of your company'),
		'buyer.vat_id': t('faktura', 'VAT ID of the customer'),
		'seller.name': t('faktura', 'name of your company'),
		'seller.street': t('faktura', 'street of your company'),
		'seller.postal_code': t('faktura', 'postal code of your company'),
		'seller.city': t('faktura', 'city of your company'),
		'seller.country_code': t('faktura', 'country of your company'),
		'seller.iban': t('faktura', 'IBAN of your company'),
		'seller.email': t('faktura', 'e-mail of your company'),
		'seller.phone': t('faktura', 'phone number of your company'),
		'buyer.name': t('faktura', 'customer name'),
		'buyer.street': t('faktura', 'street of the customer'),
		'buyer.postal_code': t('faktura', 'postal code of the customer'),
		'buyer.city': t('faktura', 'city of the customer'),
		'buyer.country_code': t('faktura', 'country of the customer'),
		'buyer.email': t('faktura', 'e-mail of the customer'),
		'document.buyer_reference': t('faktura', 'buyer reference / Leitweg-ID'),
		'seller.peppol_id': t('faktura', 'Peppol ID of your company (or a VAT ID it can be derived from)'),
		'buyer.peppol_id': t('faktura', 'Peppol ID of the customer (or a VAT ID it can be derived from)'),
	}
	const list = keys.map((k) => labels[k] ?? k).join(', ')
	return purpose === 'peppol'
		? t('faktura', 'For the Peppol file, please add: {list}.', { list })
		: t('faktura', 'Before finalizing, please add: {list}.', { list })
}

/**
 * @param {Date} d moment, now by default
 * @return {string} its day as "YYYY-MM-DD" in local time
 */
export function localToday(d = new Date()) {
	return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-')
}

/**
 * Whole days from one "YYYY-MM-DD" date to another
 *
 * @param {string} from start date
 * @param {string} to end date
 */
export function daysBetween(from, to) {
	const day = (s) => Date.UTC(...s.slice(0, 10).split('-').map((n, i) => Number(n) - (i === 1 ? 1 : 0)))
	return Math.round((day(to) - day(from)) / 86400000)
}

/**
 * One status per list row, as the user thinks about it: draft, open (due in n days),
 * overdue (n days), partly paid, paid; quotes keep their own states.
 *
 * @param {object} row document from the list API
 * @param {string} today "YYYY-MM-DD"
 * @return {{ key: string, label: string }} key is draft|open|overdue|partial|paid|overpaid|written_off|sent|expired|accepted|rejected|final
 */
export function listStatus(row, today) {
	if (row.status === 'draft') {
		return { key: 'draft', label: statusLabel('draft') }
	}
	if (isPaper(row.type)) {
		if (row.status === 'sent' && row.validUntil && daysBetween(today, row.validUntil) < 0) {
			return { key: 'expired', label: t('faktura', 'Expired') }
		}
		return { key: row.status, label: statusLabel(row.status) }
	}
	if (row.type !== 'invoice') {
		return { key: 'final', label: statusLabel('final') }
	}
	if (isOverpaid(row)) {
		return { key: 'overpaid', label: t('faktura', 'Overpaid') }
	}
	if (row.paymentStatus === 'paid' && row.writtenOff > 0) {
		return { key: 'written_off', label: t('faktura', 'Written off') }
	}
	if (row.paymentStatus === 'paid') {
		return { key: 'paid', label: t('faktura', 'Paid') }
	}
	const due = row.dueDate ? daysBetween(today, row.dueDate) : null
	if (due !== null && due < 0) {
		return { key: 'overdue', label: n('faktura', 'Overdue · %n day', 'Overdue · %n days', -due) }
	}
	const prefix = row.paymentStatus === 'partial' ? t('faktura', 'Partly paid') : t('faktura', 'Open')
	if (due === null) {
		return { key: row.paymentStatus === 'partial' ? 'partial' : 'open', label: prefix }
	}
	return {
		key: row.paymentStatus === 'partial' ? 'partial' : 'open',
		label: due === 0 ? prefix + ' · ' + t('faktura', 'due today') : prefix + ' · ' + n('faktura', 'due in %n day', 'due in %n days', due),
	}
}

/**
 * Whether more was paid than due, and nobody decided to keep it
 *
 * @param {object} row document from the list API
 */
export function isOverpaid(row) {
	return (row.overpaid ?? 0) > (row.overpaidKept ?? 0)
}

/**
 * Open amount of a list row in cents (0 for drafts, quotes and credit notes)
 *
 * @param {object} row document from the list API
 */
export function openCents(row) {
	return row.type === 'invoice' && row.status === 'final' ? Math.max(0, (row.grossTotal ?? 0) - (row.paidTotal ?? 0)) : 0
}

/**
 * Number a pattern gives, like NumberPattern on the server
 *
 * @param {string} pattern e.g. "RE-{YYYY}-{NNNN}"
 * @param {string|number} next running number
 * @param {string} today "YYYY-MM-DD"
 * @return {string} empty if the pattern or number is not usable
 */
export function numberPreview(pattern, next, today) {
	const counters = pattern.match(/\{N{1,8}\}/g) ?? []
	const number = pattern
		.replaceAll('{YYYY}', today.slice(0, 4))
		.replaceAll('{YY}', today.slice(2, 4))
		.replaceAll('{MM}', today.slice(5, 7))
		.replace(/\{(N{1,8})\}/, (_, n) => String(next).padStart(n.length, '0'))
	return counters.length === 1 && /^\d+$/.test(String(next)) && Number(next) > 0 && !/[{}]/.test(number) ? number : ''
}
