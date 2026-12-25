// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { getCanonicalLocale, t } from '@nextcloud/l10n'
import { parseDecimal } from './money.js'
import { vatIdHint } from './vatId.js'

/** Countries offered in forms; the server accepts any ISO code. */
export function countryOptions() {
	return [
		{ value: 'AT', label: t('faktura', 'Austria') },
		{ value: 'DE', label: t('faktura', 'Germany') },
		{ value: 'CH', label: t('faktura', 'Switzerland') },
		{ value: 'LI', label: t('faktura', 'Liechtenstein') },
		{ value: 'IT', label: t('faktura', 'Italy') },
		{ value: 'FR', label: t('faktura', 'France') },
		{ value: 'NL', label: t('faktura', 'Netherlands') },
		{ value: 'BE', label: t('faktura', 'Belgium') },
		{ value: 'LU', label: t('faktura', 'Luxembourg') },
		{ value: 'CZ', label: t('faktura', 'Czechia') },
		{ value: 'SK', label: t('faktura', 'Slovakia') },
		{ value: 'HU', label: t('faktura', 'Hungary') },
		{ value: 'SI', label: t('faktura', 'Slovenia') },
		{ value: 'PL', label: t('faktura', 'Poland') },
		{ value: 'GB', label: t('faktura', 'United Kingdom') },
		{ value: 'US', label: t('faktura', 'United States') },
	]
}

/** Countries with a country module (VAT rates, legal texts). */
export function companyCountryOptions() {
	return countryOptions().filter((c) => ['AT', 'DE'].includes(c.value))
}

/**
 * Country preselected for a new company. The language does not tell: "Deutsch"
 * is used in both countries, and Nextcloud takes it as the region if none is
 * set. The time zone of the device does.
 *
 * @return {string} country code
 */
export function defaultCompanyCountry() {
	const { timeZone } = new Intl.DateTimeFormat().resolvedOptions()
	return ['Europe/Berlin', 'Europe/Busingen'].includes(timeZone) ? 'DE' : 'AT'
}

/**
 * @param {object} form
 * @param {object|null} stored company as it is saved, null for a new one
 * @param {string} key of a tax setting
 * @return {boolean} whether the setting changed, now or earlier
 */
function changed(form, stored, key) {
	return !!stored && (!!form[key] !== !!stored[key] || !!stored[key + 'Since'])
}

/**
 *
 */
export function companyFields() {
	return [
		{ key: 'name', label: t('faktura', 'Company name'), required: true, wide: true },
		{ key: 'legalForm', label: t('faktura', 'Legal form') },
		{ key: 'countryCode', label: t('faktura', 'Country'), type: 'select', options: companyCountryOptions(), required: true },
		// The address is mandatory on every invoice (and in the e-invoice), so ask for it right away
		{ key: 'street', label: t('faktura', 'Street'), wide: true, required: true },
		{ key: 'postalCode', label: t('faktura', 'Postal code'), required: true },
		{ key: 'city', label: t('faktura', 'City'), required: true },
		{ key: 'section-contact', type: 'section', label: t('faktura', 'Contact') },
		{ key: 'email', label: t('faktura', 'E-mail'), type: 'email' },
		{ key: 'phone', label: t('faktura', 'Phone'), type: 'tel' },
		{ key: 'website', label: t('faktura', 'Website'), type: 'url' },
		{ key: 'section-tax', type: 'section', label: t('faktura', 'Tax') },
		{ key: 'vatId', label: t('faktura', 'VAT ID'), hint: vatIdHint },
		{ key: 'taxNumber', label: t('faktura', 'Tax number') },
		{ key: 'peppolId', label: t('faktura', 'Peppol ID'), helper: t('faktura', 'Peppol participant ID as scheme:ID, e.g. 9915:ATU12345678. Empty: derived from the VAT ID where possible') },
		{ key: 'registerNumber', label: t('faktura', 'Company register number') },
		{ key: 'registerCourt', label: t('faktura', 'Register court') },
		{ key: 'smallBusiness', label: t('faktura', 'Small business (no VAT charged)'), type: 'switch' },
		{
			key: 'smallBusinessSince',
			label: t('faktura', 'Counts from'),
			type: 'date',
			helper: t('faktura', 'First day with this setting. Reports of earlier days follow the setting from before. Empty: counts for all years'),
			when: (form, stored) => changed(form, stored, 'smallBusiness'),
		},
		{
			key: 'businessStart',
			label: t('faktura', 'Start of the business'),
			type: 'date',
			helper: t('faktura', 'In the year a business starts, EUR 25,000 is the limit at once instead of EUR 100,000. Leave empty if it started earlier'),
			when: (form) => !!form.smallBusiness && form.countryCode === 'DE',
		},
		{
			key: 'showVatReturn',
			label: t('faktura', 'Show advance VAT return for small businesses'),
			type: 'switch',
			helper: t('faktura', 'Small businesses usually file none, so the entry is hidden. Turn on if you still owe VAT, e.g. for services from other EU countries (reverse charge) or intra-Community acquisitions above the threshold'),
		},
		{ key: 'vatCashBasis', label: t('faktura', 'VAT on payments received (cash basis, Ist-Besteuerung)'), type: 'switch' },
		{
			key: 'vatCashBasisSince',
			label: t('faktura', 'Method counts from (1 January)'),
			type: 'date',
			helper: t('faktura', 'The method can only change on 1 January. Invoices from before stay with the other method. Empty: counts for all years'),
			when: (form, stored) => changed(form, stored, 'vatCashBasis'),
		},
		{
			key: 'inputTaxYears',
			label: t('faktura', 'Years with input tax by receipt date'),
			helper: t('faktura', 'Only if the turnover of the year before was above EUR 2,000,000, or for utilities (§ 12 Abs. 1 Z 1 lit. a UStG): then input tax counts before the invoice is paid. For example: 2026, 2027'),
			when: (form) => !!form.vatCashBasis && form.countryCode === 'AT',
		},
		{ key: 'section-bank', type: 'section', label: t('faktura', 'Bank account') },
		{ key: 'iban', label: 'IBAN' },
		{ key: 'bic', label: 'BIC' },
		{ key: 'bankName', label: t('faktura', 'Bank') },
		{ key: 'sepaCreditorId', label: t('faktura', 'SEPA creditor ID'), helper: t('faktura', 'Only for SEPA direct debits, e.g. AT12ZZZ00000000001') },
		{ key: 'section-cash', type: 'section', label: t('faktura', 'Cash book') },
		{
			key: 'cashBook',
			label: t('faktura', 'Use the cash book'),
			type: 'switch',
			description: t('faktura', 'For businesses that take or pay cash; found under Payments. Turning it off only hides it: a cash book already started keeps its entries, still takes in cash payments and still counts in the reports.'),
		},
		{ key: 'section-files', type: 'section', label: t('faktura', 'Files') },
		{ key: 'receiptsFolder', label: t('faktura', 'Folder for invoices and receipts'), helper: t('faktura', 'In the files of the archive user, e.g. inside a team folder. Default: Faktura'), wide: true },
	]
}

/**
 *
 */
export function customerFields() {
	return [
		{ key: 'section-address', type: 'section', label: t('faktura', 'Address') },
		{ key: 'name', label: t('faktura', 'Name'), required: true, span: 4 },
		{
			key: 'kind',
			label: t('faktura', 'Customer type'),
			type: 'select',
			required: true,
			span: 2,
			options: [
				{ value: 'business', label: t('faktura', 'Business') },
				{ value: 'consumer', label: t('faktura', 'Consumer') },
				{ value: 'public', label: t('faktura', 'Public authority') },
			],
		},
		{ key: 'customerNumber', label: t('faktura', 'Customer number'), span: 2, helper: t('faktura', 'Leave empty for the next number') },
		{ key: 'contactName', label: t('faktura', 'Contact person'), span: 4 },
		{ key: 'street', label: t('faktura', 'Street'), wide: true },
		{ key: 'postalCode', label: t('faktura', 'Postal code'), span: 1 },
		{ key: 'city', label: t('faktura', 'City'), span: 3 },
		{ key: 'countryCode', label: t('faktura', 'Country'), type: 'select', options: countryOptions(), required: true, span: 2 },
		{ key: 'section-contact', type: 'section', label: t('faktura', 'Contact') },
		{ key: 'email', label: t('faktura', 'E-mail'), type: 'email' },
		{ key: 'phone', label: t('faktura', 'Phone'), type: 'tel' },
		{ key: 'notes', label: t('faktura', 'Notes'), type: 'textarea' },
		{ key: 'section-tax', type: 'section', label: t('faktura', 'Tax and e-invoice') },
		{ key: 'vatId', label: t('faktura', 'VAT ID'), hint: vatIdHint },
		{ key: 'buyerReference', label: t('faktura', 'Buyer reference / Leitweg-ID'), helper: t('faktura', 'Leitweg-ID for German authorities, order reference (Auftragsreferenz) for Austrian ones') },
		{ key: 'peppolId', label: t('faktura', 'Peppol ID'), helper: t('faktura', 'Peppol participant ID as scheme:ID, e.g. 9915:ATU12345678. Empty: derived from the VAT ID where possible') },
		{ key: 'supplierNumber', label: t('faktura', 'Our supplier number'), helper: t('faktura', 'Supplier number the customer assigned to you, required for e-invoices to the Austrian federal administration') },
		{ key: 'section-payment', type: 'section', label: t('faktura', 'Payment') },
		{ key: 'paymentTermsDays', label: t('faktura', 'Payment terms (days)'), type: 'number', helper: t('faktura', 'Empty: as set under Company settings, Numbers and texts') },
		{ key: 'debtorAccount', label: t('faktura', 'Debtor account'), helper: t('faktura', 'Only for personal debtor accounts in the accounting export; empty: assigned on the next export') },
		{ key: 'section-bank', type: 'section', label: t('faktura', 'Bank accounts') },
		{ key: 'bankAccounts', label: t('faktura', 'Bank accounts'), type: 'bankAccounts' },
	]
}

/** Fields of a vehicle */
export function vehicleFields() {
	return [
		{ key: 'section-vehicle', type: 'section', label: t('faktura', 'Vehicle') },
		{ key: 'plate', label: t('faktura', 'Licence plate'), required: true, span: 2, helper: t('faktura', 'e.g. B-AB 123') },
		{ key: 'name', label: t('faktura', 'Name'), span: 4, helper: t('faktura', 'e.g. VW Crafter, or who drives it') },
	]
}

/** @param {{ vatRates: Array, units: object }} options */
export function articleFields(options) {
	return [
		{ key: 'section-article', type: 'section', label: t('faktura', 'Article') },
		{ key: 'name', label: t('faktura', 'Name'), required: true, span: 4 },
		{ key: 'articleNumber', label: t('faktura', 'Article number'), span: 2 },
		{ key: 'description', label: t('faktura', 'Description'), type: 'textarea', helper: t('faktura', 'Printed below the name on the invoice line') },
		{ key: 'section-price', type: 'section', label: t('faktura', 'Price and tax') },
		{ key: 'unitPrice', label: t('faktura', 'Net unit price'), required: true, inputmode: 'decimal', span: 1.5 },
		{
			key: 'unitCode',
			label: t('faktura', 'Unit'),
			type: 'select',
			required: true,
			span: 1.5,
			options: Object.entries(options.units).map(([value, label]) => ({ value, label })),
		},
		{
			key: 'vatRateKey',
			label: t('faktura', 'VAT rate'),
			type: 'select',
			required: true,
			span: 3,
			options: options.vatRates.map((r) => ({ value: r.key, label: r.label })),
		},
	]
}

/**
 * Header line of the customer dialog, so the entry reads like a card while it is typed
 *
 * @param {object} c customer being edited
 * @return {{ title: string, subtitle: string }}
 */
export function customerPreview(c) {
	const kind = customerFields().find((f) => f.key === 'kind').options.find((o) => o.value === c.kind)?.label
	const place = [[c.postalCode, c.city].filter(Boolean).join(' '), c.countryCode].filter(Boolean).join(', ')
	return {
		title: c.name ?? '',
		subtitle: [c.customerNumber, kind, place, c.email].filter(Boolean).join(' · '),
	}
}

/**
 * Header line of the article dialog: net and gross price per unit
 *
 * @param {object} a article being edited
 * @param {{ vatRates: Array, units: object }} options company options
 * @param {string} currency ISO currency code
 * @return {{ title: string, subtitle: string }}
 */
export function articlePreview(a, options, currency) {
	const rate = options.vatRates.find((r) => r.key === a.vatRateKey)
	const unit = options.units[a.unitCode] ?? ''
	const net = Number(parseDecimal(a.unitPrice) ?? NaN)
	const parts = [a.articleNumber]
	if (String(a.unitPrice ?? '').trim() !== '' && Number.isFinite(net)) {
		const money = (v) => new Intl.NumberFormat(getCanonicalLocale(), { style: 'currency', currency }).format(v)
		parts.push(t('faktura', '{price} net per {unit}', { price: money(net), unit }))
		if (rate && Number(rate.rate) > 0) {
			parts.push(t('faktura', '{price} gross', { price: money(net * (1 + Number(rate.rate) / 100)) }))
		}
	}
	parts.push(rate?.label)
	return { title: a.name ?? '', subtitle: parts.filter(Boolean).join(' · ') }
}
