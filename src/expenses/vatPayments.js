// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { localToday } from '../documents.js'
import { inputDecimal } from '../format.js'

/** Advance payments that may be due around the turn of the year */
const YEAR_END = ['11', '12', 'Q4']

/**
 * Returns a payment can belong to
 *
 * @param {string} country country code of the company
 */
export function periodOptions(country) {
	return [
		...Array.from({ length: 12 }, (_, i) => ({
			value: String(i + 1).padStart(2, '0'),
			label: new Date(2000, i, 1).toLocaleDateString(undefined, { month: 'long' }),
		})),
		...[1, 2, 3, 4].map((q) => ({ value: 'Q' + q, label: t('faktura', 'Quarter {q}', { q }) })),
		// Only Germany asks for a special prepayment (§ 47 UStDV)
		...(country === 'DE' ? [{ value: 'special', label: t('faktura', 'Special prepayment (1/11)') }] : []),
		{ value: 'year', label: t('faktura', 'Annual return') },
	]
}

/**
 * Whether the user has to say in which year a payment counts: a payment for
 * the last months of a year made in January (§ 11 EStG). Mirrors the server.
 *
 * @param {object} form form values
 * @param {string} form.paidOn Y-m-d
 * @param {number} form.vatYear year of the VAT return
 * @param {string} form.period period of the VAT return
 */
export function mayCountInYearBefore({ paidOn, vatYear, period }) {
	return paidOn?.slice(5, 7) === '01' && vatYear === Number(paidOn.slice(0, 4)) - 1 && YEAR_END.includes(period)
}

/**
 * Empty form
 *
 * @param {number} year year of the VAT return
 */
export function emptyVatPayment(year) {
	return { paidOn: localToday(), amount: '', refund: false, vatYear: year, period: null, countYear: null, note: '' }
}

/**
 * Form values from a payment of the API (signed cents)
 *
 * @param {object} p payment
 */
export function vatPaymentToForm(p) {
	return {
		paidOn: p.paidOn,
		amount: inputDecimal((Math.abs(p.amount) / 100).toFixed(2)),
		refund: p.amount < 0,
		vatYear: p.vatYear,
		period: p.period,
		countYear: p.countYear,
		note: p.note ?? '',
	}
}
