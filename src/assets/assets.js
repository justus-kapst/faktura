// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { localToday } from '../documents.js'
import { inputDecimal } from '../format.js'

/** Depreciation methods for the select */
export function methodOptions() {
	return [
		{ id: 'linear', label: t('faktura', 'Linear') },
		{ id: 'declining', label: t('faktura', 'Declining balance') },
		{ id: 'immediate', label: t('faktura', 'Low-value asset: written off at once') },
	]
}

/**
 * Label of a method
 *
 * @param {string} id method
 */
export function methodLabel(id) {
	return methodOptions().find((m) => m.id === id)?.label ?? id
}

/** Empty form for a new asset */
export function emptyAsset() {
	return {
		name: '',
		category: 'depreciation',
		acquiredOn: localToday(),
		inServiceOn: '',
		cost: '',
		usefulLifeYears: 3,
		method: 'linear',
		decliningRate: '',
		privatePercent: '0',
		expenseLineId: null,
		disposedOn: '',
		note: '',
	}
}

/**
 * Form values from an asset of the API (amounts in cents)
 *
 * @param {object} asset asset
 */
export function assetToForm(asset) {
	return {
		...emptyAsset(),
		...asset,
		cost: inputDecimal((asset.cost / 100).toFixed(2)),
		privatePercent: inputDecimal(asset.privatePercent),
		inServiceOn: asset.inServiceOn === asset.acquiredOn ? '' : asset.inServiceOn,
		disposedOn: asset.disposedOn ?? '',
		note: asset.note ?? '',
		decliningRate: asset.method === 'declining' ? inputDecimal(asset.decliningRate) : '',
	}
}

/**
 * Form values taken over from a booked receipt line
 *
 * @param {object} form current form
 * @param {object} c candidate from the API
 * @param {number} lowValueLimit cents
 * @param {boolean} net the limit is meant without VAT
 */
export function applyCandidate(form, c, lowValueLimit, net = false) {
	return {
		...form,
		name: form.name || c.description || c.supplierName,
		acquiredOn: c.receiptDate,
		cost: inputDecimal((c.cost / 100).toFixed(2)),
		privatePercent: inputDecimal(c.privatePercent),
		category: c.category,
		method: c.category === 'low_value_assets' && (net ? c.net : c.cost) <= lowValueLimit ? 'immediate' : form.method,
		expenseLineId: c.expenseLineId,
	}
}

/**
 * Hint on the method for the company's country
 *
 * @param {object} rules rules from the API
 * @param {string} acquiredOn date
 * @param {number} life useful life in years
 * @return {number|null} highest declining rate in percent, or null
 */
export function maxDecliningRate(rules, acquiredOn, life) {
	for (const p of rules?.declining ?? []) {
		if (acquiredOn >= p.from && (p.to === null || acquiredOn <= p.to)) {
			let max = p.maxPercent
			if (p.maxFactor && life > 0) {
				max = Math.min(max, p.maxFactor * 100 / life)
			}
			return Math.round(max * 100) / 100
		}
	}
	return null
}
