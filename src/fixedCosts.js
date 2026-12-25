// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { localToday } from './documents.js'
import { e6ToDecimal, emptyExpenseLine } from './expenses.js'
import { inputDecimal } from './format.js'
import { centsToDecimal } from './money.js'

/** @return {Array<{value: string, label: string}>} */
export function receiptViaOptions() {
	return [
		{ value: 'mail', label: t('faktura', 'The invoice comes by e-mail (receipt inbox)') },
		{ value: 'portal', label: t('faktura', 'I fetch the invoice from a portal (an info mail announces it)') },
		{ value: 'paper', label: t('faktura', 'Paper or other: remind me when a period is due') },
		{ value: 'contract', label: t('faktura', 'No invoice per period: a contract or standing invoice is the receipt for all of them') },
	]
}

/** @return {Array<{value: string, label: string}>} */
export function noticeUnitOptions() {
	return [
		{ value: 'days', label: t('faktura', 'Days') },
		{ value: 'weeks', label: t('faktura', 'Weeks') },
		{ value: 'months', label: t('faktura', 'Months') },
	]
}

/**
 * Last day to cancel: contract end minus the notice period (same rule as the server).
 *
 * @param {string|null} end "Y-m-d"
 * @param {number|string|null} value notice period
 * @param {string|null} unit days|weeks|months
 * @return {string|null}
 */
export function cancelByDate(end, value, unit) {
	if (!end) {
		return null
	}
	const [y, m, d] = end.slice(0, 10).split('-').map(Number)
	const n = Number(value) || 0
	let date
	if (n <= 0 || !['days', 'weeks', 'months'].includes(unit)) {
		date = new Date(Date.UTC(y, m - 1, d))
	} else if (unit === 'months') {
		const total = y * 12 + (m - 1) - n
		const year = Math.floor(total / 12)
		const month = total % 12
		const last = new Date(Date.UTC(year, month + 1, 0)).getUTCDate()
		date = new Date(Date.UTC(year, month, Math.min(d, last)))
	} else {
		date = new Date(Date.UTC(y, m - 1, d - n * (unit === 'weeks' ? 7 : 1)))
	}
	return date.toISOString().slice(0, 10)
}

/**
 * Form data for the dialog from a fixed cost of the server, a suggestion
 * or nothing.
 *
 * @param {object|null} fc fixed cost (lines with decimal strings)
 * @param {string} vatRate usual rate for lines without one
 * @return {object}
 */
export function fixedCostInput(fc, vatRate = '') {
	return {
		name: fc?.name ?? '',
		supplierName: fc?.supplierName ?? '',
		supplierVatId: fc?.supplierVatId ?? '',
		supplierCountry: fc?.supplierCountry ?? null,
		matchText: fc?.matchText ?? '',
		counterpartyIban: fc?.counterpartyIban ?? '',
		receiptVia: fc?.receiptVia ?? 'mail',
		portalUrl: fc?.portalUrl ?? '',
		contractNumber: fc?.contractNumber ?? '',
		contractPath: null,
		frequency: fc?.frequency ?? 'monthly',
		startDate: fc?.startDate ?? localToday(),
		endDate: fc?.endDate ?? '',
		paymentMethod: fc?.paymentMethod ?? 'direct_debit',
		amountsAreGross: fc?.amountsAreGross ?? true,
		variableAmount: fc?.variableAmount ?? false,
		contractEnd: fc?.contractEnd ?? '',
		noticeValue: fc?.noticeValue ?? '',
		noticeUnit: fc?.noticeUnit ?? 'months',
		renewalMonths: fc?.renewalMonths ?? '',
		note: fc?.note ?? '',
		active: fc?.active ?? true,
		lines: (fc?.lines?.length ? fc.lines : [emptyExpenseLine(vatRate)]).map((l) => ({
			category: l.category ?? 'other',
			description: l.description ?? '',
			amount: inputDecimal(moneyDecimal(l.amount ?? '')),
			vatRate: inputDecimal(trimDecimal(l.vatRate ?? vatRate)),
			privatePercent: inputDecimal(trimDecimal(l.privatePercent ?? '0')),
			deductible: l.deductible ?? true,
			vehicle: l.vehicle ?? null,
		})),
	}
}

/**
 * Prefill for a new fixed cost from an expense with its lines (editor) or
 * from a suggestion.
 *
 * @param {object} expense expense of the server
 * @param {Array<object>} lines its lines (net, vatRateE6, privatePercentE6)
 * @return {object}
 */
export function fixedCostFromExpense(expense, lines) {
	return {
		supplierName: expense.supplierName,
		supplierVatId: expense.supplierVatId,
		supplierCountry: expense.supplierCountry,
		paymentMethod: expense.paymentMethod ?? 'direct_debit',
		amountsAreGross: false,
		startDate: nextMonthSameDay(expense.paidOn ?? expense.receiptDate ?? localToday()),
		lines: lines.map((l) => ({
			category: l.category,
			description: l.description ?? '',
			amount: centsToDecimal(l.net),
			vatRate: e6ToDecimal(l.vatRateE6),
			privatePercent: e6ToDecimal(l.privatePercentE6),
			deductible: !!l.deductible,
			vehicle: l.vehicle ?? null,
		})),
	}
}

/**
 * @param {object} s suggestion of the server
 * @param {string} vatRate usual rate of the country
 * @return {object} prefill for the dialog
 */
export function fixedCostFromSuggestion(s, vatRate = '') {
	return {
		supplierName: s.name,
		supplierVatId: s.vatId ?? '',
		counterpartyIban: s.iban ?? '',
		frequency: s.frequency,
		startDate: nextMonthSameDay(s.last),
		lines: [{ ...emptyExpenseLine(vatRate), amount: centsToDecimal(s.amount) }],
	}
}

/**
 * The same day one month later (end of month where shorter), "Y-m-d".
 *
 * @param {string} date "Y-m-d"
 */
export function nextMonthSameDay(date) {
	const [y, m, d] = date.slice(0, 10).split('-').map(Number)
	const last = new Date(Date.UTC(y, m + 1, 0)).getUTCDate()
	return new Date(Date.UTC(y, m, Math.min(d, last))).toISOString().slice(0, 10)
}

/** @param {string|number} value decimal string, e.g. "29.900000" → "29.90", "15" → "15" */
function moneyDecimal(value) {
	const s = String(value)
	if (!/^-?\d+\.\d+$/.test(s)) {
		return s
	}
	const [whole, frac] = s.split('.')
	return whole + '.' + (frac.replace(/0+$/, '').padEnd(2, '0'))
}

/** @param {string|number} value decimal string, e.g. "20.000000" → "20" */
function trimDecimal(value) {
	const s = String(value)
	return s.includes('.') ? s.replace(/0+$/, '').replace(/\.$/, '') : s
}

const PREFILL_KEY = 'faktura.fixedCostPrefill'

/**
 * Hands a prefilled fixed cost to the fixed-cost view (opened next).
 *
 * @param {object} data prefill
 */
export function setPrefill(data) {
	try {
		window.sessionStorage.setItem(PREFILL_KEY, JSON.stringify(data))
	} catch {
		// private mode: the view just opens without the dialog
	}
}

/** @return {object|null} the prefill handed over, removed on reading */
export function takePrefill() {
	try {
		const raw = window.sessionStorage.getItem(PREFILL_KEY)
		window.sessionStorage.removeItem(PREFILL_KEY)
		return raw ? JSON.parse(raw) : null
	} catch {
		return null
	}
}
