// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { formatDecimal } from './format.js'
import { centsToDecimal } from './money.js'

/** @return {Array<{value: string, label: string}>} */
export function paymentMethodOptions() {
	return [
		{ value: 'transfer', label: t('faktura', 'Bank transfer') },
		{ value: 'cash', label: t('faktura', 'Cash') },
		{ value: 'card', label: t('faktura', 'Card') },
		{ value: 'paypal', label: t('faktura', 'PayPal') },
		{ value: 'direct_debit', label: t('faktura', 'Direct debit') },
		{ value: 'other', label: t('faktura', 'Other') },
	]
}

/** @param {string} value payment method key */
export function paymentMethodLabel(value) {
	return {
		discount: t('faktura', 'Cash discount'),
		offset: t('faktura', 'Set-off'),
		write_off: t('faktura', 'Written off as uncollectible'),
	}[value] ?? paymentMethodOptions().find((o) => o.value === value)?.label ?? value
}

/** @param {string} status open|partial|paid */
export function paymentStatusLabel(status) {
	return {
		open: t('faktura', 'Unpaid'),
		partial: t('faktura', 'Partly paid'),
		paid: t('faktura', 'Paid'),
	}[status] ?? status
}

/**
 * @param {number} cents amount in minor units
 * @param {string} currency ISO code
 */
export function formatMoney(cents, currency) {
	return formatDecimal(centsToDecimal(cents)) + ' ' + currency
}
