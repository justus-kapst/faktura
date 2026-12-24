// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

/**
 * Why an invoice cannot be collected (blockedReason of the candidates API,
 * unusableReason of a mandate).
 *
 * @param {string|null} reason reason code
 */
export function blockedReasonLabel(reason) {
	return {
		no_mandate: t('faktura', 'No usable mandate'),
		revoked: t('faktura', 'Mandate revoked'),
		expired: t('faktura', 'Mandate expired (not used for 36 months)'),
		final: t('faktura', 'One-off mandate already used'),
		not_yet_signed: t('faktura', 'Mandate signed after the collection date'),
		pending: t('faktura', 'Already in a direct debit file'),
		currency: t('faktura', 'Only EUR invoices can be collected'),
		transfer: t('faktura', 'Invoice to be paid by transfer'),
		other: t('faktura', 'Mandate cannot be used'),
	}[reason] ?? (reason || '')
}

/**
 * @param {string} type FRST, RCUR, OOFF or FNAL
 */
export function sequenceTypeLabel(type) {
	return {
		FRST: t('faktura', 'First collection'),
		RCUR: t('faktura', 'Recurring collection'),
		OOFF: t('faktura', 'One-off collection'),
		FNAL: t('faktura', 'Final collection'),
	}[type] ?? type
}

/**
 * @param {string} status created, paid or cancelled
 */
export function runStatusLabel(status) {
	return {
		created: t('faktura', 'Created'),
		paid: t('faktura', 'Booked as paid'),
		cancelled: t('faktura', 'Cancelled'),
	}[status] ?? status
}

/**
 * Invoices pre-selected for a new file: all that can be collected and are
 * due on or before the collection date (or have no due date).
 *
 * @param {Array<object>} items candidates
 * @param {string} collectionDate Y-m-d
 * @return {Array<number>} document ids
 */
export function defaultSelection(items, collectionDate) {
	return items
		.filter((i) => !i.blockedReason && (!i.dueDate || i.dueDate <= collectionDate))
		.map((i) => i.documentId)
}

/**
 * Sum of the open amounts of the selected invoices, in cents.
 *
 * @param {Array<object>} items candidates
 * @param {Array<number>} selected document ids
 */
export function selectedTotal(items, selected) {
	const ids = new Set(selected)
	return items.filter((i) => ids.has(i.documentId)).reduce((sum, i) => sum + i.openAmount, 0)
}

/**
 * Formats an IBAN in groups of four for display.
 *
 * @param {string} iban IBAN without spaces
 */
export function formatIban(iban) {
	return (iban || '').replace(/(.{4})(?=.)/g, '$1 ')
}

/**
 * Text for an ISO 20022 return reason code (R-transaction), with the code.
 *
 * @param {string|null} code e.g. MD06
 * @return {string}
 */
export function returnReasonLabel(code) {
	if (!code) {
		return ''
	}
	const labels = {
		AC01: t('faktura', 'Account number incorrect'),
		AC04: t('faktura', 'Account closed'),
		AC06: t('faktura', 'Account blocked'),
		AC13: t('faktura', 'Debtor account is a consumer account'),
		AG01: t('faktura', 'Direct debits not allowed on this account'),
		AG02: t('faktura', 'Invalid operation code'),
		AM04: t('faktura', 'Insufficient funds'),
		AM05: t('faktura', 'Duplicate collection'),
		BE05: t('faktura', 'Creditor unknown to the debtor bank'),
		CNOR: t('faktura', 'Creditor bank not registered'),
		DNOR: t('faktura', 'Debtor bank not registered'),
		DUPL: t('faktura', 'Duplicate payment'),
		FF01: t('faktura', 'Invalid file format'),
		FOCR: t('faktura', 'Returned after a cancellation request'),
		FRAD: t('faktura', 'Suspected fraud'),
		MD01: t('faktura', 'No mandate'),
		MD02: t('faktura', 'Mandate data missing or incorrect'),
		MD06: t('faktura', 'Refund requested by the debtor'),
		MD07: t('faktura', 'Debtor deceased'),
		MS02: t('faktura', 'Refused by the debtor'),
		MS03: t('faktura', 'Reason not specified'),
		RC01: t('faktura', 'Invalid BIC'),
		RR01: t('faktura', 'Regulatory reason'),
		RR02: t('faktura', 'Regulatory reason'),
		RR03: t('faktura', 'Regulatory reason'),
		RR04: t('faktura', 'Regulatory reason'),
		SL01: t('faktura', 'Blocked by a service of the debtor bank'),
		TECH: t('faktura', 'Technical problem'),
	}
	return labels[code] ? `${code} – ${labels[code]}` : code
}

/**
 * Days on which the bank collects the invoices of a file: an invoice that
 * announced a later day is collected on that day.
 *
 * @param {object} run direct debit file
 * @return {{first: string, last: string}} Y-m-d
 */
export function collectionDays(run) {
	const days = run.items.map((i) => i.collectionDate ?? run.collectionDate).sort()
	return { first: days[0] ?? run.collectionDate, last: days.at(-1) ?? run.collectionDate }
}

/**
 * Day on which the bank will collect an invoice. The invoices of a new or
 * one-off mandate are collected together, on the latest of their days.
 *
 * @param {object} item candidate
 * @param {Array<object>} items all candidates
 * @param {Array<number>} selected document ids chosen for the file
 * @return {string} Y-m-d
 */
export function collectionDay(item, items, selected) {
	if (!item.mandate || item.mandate.sequenceType === 'RCUR') {
		return item.collectionDate
	}
	return items
		.filter((i) => i.mandate?.id === item.mandate.id && !i.blockedReason && selected.includes(i.documentId))
		.reduce((day, i) => i.collectionDate > day ? i.collectionDate : day, item.collectionDate)
}

/**
 * What "Book as paid" does with a file: invoices collected until today are
 * booked, later ones stay open until the file is booked again.
 *
 * @param {object} run direct debit file
 * @param {string} [today] Y-m-d
 * @return {{from: string, items: Array<object>, later: boolean}} first day it can be booked, invoices it books now, whether some are left
 */
export function nextBooking(run, today = '') {
	const day = (i) => i.collectionDate ?? run.collectionDate
	const open = run.items.filter((i) => !i.bookedOn)
	const kept = open.filter((i) => !i.returnedOn)
	return {
		// All returned: booking closes the file
		from: collectionDays({ ...run, items: kept.length ? kept : open }).first,
		items: kept.filter((i) => day(i) <= today),
		later: open.some((i) => day(i) > today),
	}
}
