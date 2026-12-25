// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { formatDecimal } from './format.js'
import { centsToDecimal } from './money.js'

/** Type of the note card per level */
export const SMALL_BUSINESS_CARD = { ok: 'info', warning: 'warning', exceeded: 'error' }

/**
 * Whether a draft is one of a small business, as the server decides when it is saved (TaxHistory::smallBusinessFor)
 *
 * @param {object|null} company company
 * @param {object} doc type and status of the document
 * @param {object} form its dates
 * @param {string} today date
 * @return {boolean}
 */
export function smallBusinessFor(company, doc, form, today) {
	const now = !!company?.smallBusiness
	const since = company?.smallBusinessSince
	const paper = !['invoice', 'credit_note'].includes(doc.type)
	const day = form.serviceDateTo || form.serviceDateFrom || (paper ? '' : form.issueDate) || today
	if (!since || doc.status === 'template' || day >= since) {
		return now
	}
	// Germany: a change within the year means that the limit was exceeded, so later payments are taxed
	return !now && (company.countryCode !== 'DE' || since.endsWith('-01-01'))
}

/**
 * Turnover of a small business against its limits
 *
 * @param {object|null} s status from the server, null for other companies
 * @return {string}
 */
export function smallBusinessText(s) {
	if (!s) {
		return ''
	}
	const amounts = {
		previous: s.year - 1,
		previousTurnover: formatDecimal(centsToDecimal(s.previousTurnover)),
		year: s.year,
		next: s.year + 1,
		turnover: formatDecimal(centsToDecimal(s.turnover)),
		limit: formatDecimal(centsToDecimal(s.limit)),
		previousLimit: formatDecimal(centsToDecimal(s.previousLimit)),
	}
	if (s.exceeded === 'previous') {
		return t('faktura', 'The turnover of {previous} was {previousTurnover} EUR, above the small business limit of {previousLimit} EUR. So VAT has to be charged since 1 January {year}: turn off "Small business" in the company settings. Invoices for supplies made in {previous} stay without VAT, also later: enter the date of supply.', amounts)
	}
	if (s.level === 'exceeded') {
		return t('faktura', 'Turnover {year}: {turnover} EUR. The small business limit of {limit} EUR is exceeded, so VAT has to be charged from the sale that crossed it: turn off "Small business" in the company settings.', amounts)
	}
	if (s.endsNextYear) {
		return s.countsWhenPaid
			? t('faktura', 'Small business turnover received in {year}: {turnover} of {limit} EUR. It is above {previousLimit} EUR, so VAT has to be charged from 1 January {next}.', amounts)
			: t('faktura', 'Small business turnover {year}: {turnover} of {limit} EUR. It is above {previousLimit} EUR, so VAT has to be charged from 1 January {next}.', amounts)
	}
	return s.countsWhenPaid
		? t('faktura', 'Small business turnover received in {year}: {turnover} of {limit} EUR (as recorded in Faktura).', amounts)
		: t('faktura', 'Small business turnover {year}: {turnover} of {limit} EUR (as recorded in Faktura).', amounts)
}
