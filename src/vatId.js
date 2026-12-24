// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'

/**
 * German USt-IdNr.: ISO 7064 MOD 11,10 over all nine digits
 *
 * @param {string} digits nine digits
 */
function germanCheckDigitFits(digits) {
	let check = 5
	for (const digit of digits) {
		check = (((check || 10) * 2) % 11 + Number(digit)) % 10
	}
	return check === 1
}

/**
 * Austrian UID: digits weighted 1, 2, 1, 2, …, sum of the digits of the products
 *
 * @param {string} digits eight digits
 */
function austrianCheckDigitFits(digits) {
	let sum = 0
	for (let i = 0; i < 7; i++) {
		const product = Number(digits[i]) * (i % 2 === 0 ? 1 : 2)
		sum += Math.floor(product / 10) + product % 10
	}
	return (96 - sum) % 10 === Number(digits[7])
}

/**
 * Hint for a German or Austrian VAT ID with a wrong check digit, else an empty
 * string. Only a hint: the server accepts the number, so that a real one is
 * never refused. Incomplete numbers are left to the format check of the server.
 *
 * @param {*} value VAT ID as typed
 */
export function vatIdHint(value) {
	const id = String(value ?? '').replace(/[\s\p{Z}\p{C}\p{Pd}.]/gu, '').toUpperCase()
	const german = /^DE(\d{9})$/.exec(id)
	const austrian = /^ATU(\d{8})$/.exec(id)
	const wrong = (german && !germanCheckDigitFits(german[1])) || (austrian && !austrianCheckDigitFits(austrian[1]))
	return wrong ? t('faktura', 'The check digit does not match. Please check the number for typing errors.') : ''
}
