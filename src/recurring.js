// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { showWarning } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { formatDate } from './format.js'

/** @return {Array<{value: string, label: string}>} */
export function frequencyOptions() {
	return [
		{ value: 'weekly', label: t('faktura', 'Weekly') },
		{ value: 'monthly', label: t('faktura', 'Monthly') },
		{ value: 'quarterly', label: t('faktura', 'Quarterly') },
		{ value: 'halfyearly', label: t('faktura', 'Every six months') },
		{ value: 'yearly', label: t('faktura', 'Yearly') },
	]
}

/** @return {Array<{value: string, label: string}>} */
export function modeOptions() {
	return [
		{ value: 'draft', label: t('faktura', 'Create a draft for me to check') },
		{ value: 'finalize', label: t('faktura', 'Create and finalize') },
		{ value: 'send', label: t('faktura', 'Create, finalize and send to the customer') },
	]
}

/** @param {string} value frequency key */
export function frequencyLabel(value) {
	return frequencyOptions().find((o) => o.value === value)?.label ?? value
}

/** @param {string} value mode key */
export function modeLabel(value) {
	return modeOptions().find((o) => o.value === value)?.label ?? value
}

/**
 * Says which days are left out after a pause or a change, so nobody misses
 * an invoice without knowing.
 *
 * @param {{skipped?: {from: string, to: string}}} saved schedule or fixed cost as saved
 * @return {object} the same
 */
export function warnSkipped(saved) {
	if (saved.skipped) {
		showWarning(t('faktura', 'Nothing is created for {from} to {to}. If you need it, please add it by hand.', {
			from: formatDate(saved.skipped.from),
			to: formatDate(saved.skipped.to),
		}))
	}
	return saved
}
