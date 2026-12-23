// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { formatDecimal } from './format.js'
import { centsToDecimal } from './money.js'

/** Type of the note card per level */
export const SMALL_BUSINESS_CARD = { ok: 'info', warning: 'warning', exceeded: 'error' }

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
		year: s.year,
		next: s.year + 1,
		turnover: formatDecimal(centsToDecimal(s.turnover)),
		limit: formatDecimal(centsToDecimal(s.limit)),
		previousLimit: formatDecimal(centsToDecimal(s.previousLimit)),
	}
	if (s.level === 'exceeded') {
		return t('faktura', 'Turnover {year}: {turnover} EUR. The small business limit is exceeded (this or last year). Sales have to be charged with VAT: please check with your tax advisor and turn off "Small business".', amounts)
	}
	if (s.endsNextYear) {
		return t('faktura', 'Small business turnover {year}: {turnover} of {limit} EUR. It is above {previousLimit} EUR, so VAT has to be charged from 1 January {next}.', amounts)
	}
	return t('faktura', 'Small business turnover {year}: {turnover} of {limit} EUR (as recorded in Faktura).', amounts)
}
