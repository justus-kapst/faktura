// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { localToday } from '../documents.js'
import { inputDecimal } from '../format.js'

/**
 * Depreciation methods for the select
 *
 * @param {object} [rules] rules of the country; without them all methods
 */
export function methodOptions(rules) {
	return [
		{ id: 'linear', label: t('faktura', 'Linear') },
		{ id: 'declining', label: t('faktura', 'Declining balance') },
		...(!rules || rules.electric ? [{ id: 'electric', label: t('faktura', 'Electric vehicle: 75 % in the first year') }] : []),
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

/** Ways an asset leaves the business */
export function disposalOptions() {
	return [
		{ id: 'sold', label: t('faktura', 'Sold') },
		{ id: 'withdrawn', label: t('faktura', 'Taken for private use') },
		{ id: 'scrapped', label: t('faktura', 'Scrapped or given away') },
		{ id: 'destroyed', label: t('faktura', 'Destroyed or stolen') },
	]
}

/**
 * Rates of the Austrian investment allowance for an acquisition date
 *
 * @param {object} rules rules from the API
 * @param {string} acquiredOn date
 * @return {{standard: number, eco: number}|null} percent
 */
export function allowanceRates(rules, acquiredOn) {
	return (rules?.allowances ?? []).find((p) => acquiredOn >= p.from && (p.to === null || acquiredOn <= p.to)) ?? null
}

/** Kinds of assets, where the country has limits for cars */
export function typeOptions() {
	return [
		{ id: 'other', label: t('faktura', 'Other (also taxis and driving school cars)') },
		{ id: 'car', label: t('faktura', 'Car with CO₂ emissions (also hybrid)') },
		{ id: 'car_zero', label: t('faktura', 'Car without CO₂ emissions (electric)') },
	]
}

/**
 * Half years since year 0, the second half starts in July
 *
 * @param {string} ymd date
 */
function half(ymd) {
	return Number(ymd.slice(0, 4)) * 2 + (Number(ymd.slice(5, 7)) > 6 ? 1 : 0)
}

/**
 * Shortest useful life of a car in years: a used one keeps the rest, see Asset\CarRules
 *
 * @param {number} minLife years for a new car
 * @param {string} acquiredOn date
 * @param {string} firstRegisteredOn date, empty for a new car
 */
export function minCarLife(minLife, acquiredOn, firstRegisteredOn) {
	if (!acquiredOn || !firstRegisteredOn) {
		return minLife
	}
	return Math.max(Math.ceil((minLife * 2 - (half(acquiredOn) - half(firstRegisteredOn) + 1)) / 2), 1)
}

/**
 * Whether the original new price is needed: a used car of up to five years
 *
 * @param {string} acquiredOn date
 * @param {string} firstRegisteredOn date
 */
export function needsNewPrice(acquiredOn, firstRegisteredOn) {
	return !!acquiredOn && !!firstRegisteredOn && acquiredOn <= (Number(firstRegisteredOn.slice(0, 4)) + 5) + firstRegisteredOn.slice(4)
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
		privateByYear: [],
		expenseLineId: null,
		disposedOn: '',
		disposalKind: 'sold',
		proceeds: '',
		proceedsOn: '',
		allowance: null,
		assetType: 'other',
		used: false,
		firstRegisteredOn: '',
		newPrice: '',
		inputTax: '',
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
		privateByYear: (asset.privateByYear ?? []).map((p) => ({ year: String(p.year), percent: inputDecimal(p.percent) })),
		inServiceOn: asset.inServiceOn === asset.acquiredOn ? '' : asset.inServiceOn,
		disposedOn: asset.disposedOn ?? '',
		disposalKind: asset.disposalKind ?? (asset.disposedOn ? null : 'sold'),
		proceeds: asset.proceeds !== null && asset.proceeds !== undefined ? inputDecimal((asset.proceeds / 100).toFixed(2)) : '',
		proceedsOn: asset.proceedsOn ?? '',
		firstRegisteredOn: asset.firstRegisteredOn ?? '',
		newPrice: asset.newPrice ? inputDecimal((asset.newPrice / 100).toFixed(2)) : '',
		inputTax: asset.inputTax !== null && asset.inputTax !== undefined ? inputDecimal((asset.inputTax / 100).toFixed(2)) : '',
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
 * Next private share to enter: a year later, with the share of the year before
 *
 * @param {object} form form values
 * @param {number} thisYear current year
 * @return {{year: string, percent: string}} new row
 */
export function nextPrivateShare(form, thisYear) {
	const last = form.privateByYear.at(-1)
	const first = Number(form.acquiredOn.slice(0, 4)) + 1
	return {
		year: String(last ? Number(last.year) + 1 : Math.max(first || 0, thisYear)),
		percent: last ? last.percent : form.privatePercent,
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
