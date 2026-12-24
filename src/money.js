// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Exact decimal arithmetic for the editor's live totals, using BigInt.
 * Mirrors the server (LineAmount, VatBreakdown): line nets are rounded
 * half-up to cents, VAT is computed per rate on the sum of line nets.
 * The server recalculates on save; these numbers are only a preview.
 */

import { getCanonicalLocale } from '@nextcloud/l10n'

const SCALE = 6n
const E6 = 10n ** SCALE

/**
 * @param {string|number|null|undefined} value decimal string, "," or "." as separator
 * @return {bigint|null} value × 10^6, or null if not a valid number
 */
export function parseE6(value) {
	if (value === null || value === undefined) {
		return null
	}
	const text = String(value).trim().replace(/[,٫]/, '.')
	const match = /^(-?)(\d+)(?:\.(\d{0,6}))?$/.exec(text)
	if (!match) {
		return null
	}
	const [, sign, int, frac = ''] = match
	const scaled = BigInt(int) * E6 + BigInt(frac.padEnd(6, '0'))
	return sign ? -scaled : scaled
}

/**
 * Splits a number as people type it into its parts. A single separator
 * followed by three digits groups thousands, unless it is the decimal
 * separator of the user's language: that is marked as unclear. Spaces only
 * group thousands, "12 50" is no number. "٫" is the Arabic decimal separator.
 *
 * @param {string|number|null|undefined} value typed text
 * @param {string} locale BCP 47 locale
 * @return {{sign: string, int: string, frac: string, unclear: boolean}|null} null if it is no number
 */
function readTyped(value, locale) {
	const raw = String(value ?? '')
	const text = raw.replace(/[\s\u00a0\u202f'’]|€|EUR/gi, '').replace(/[.,٫][-–]+$/, '').replace(/^[−–]/, '-')
	const match = /^(-?)([\d.,٫]+)$/.exec(text)
	if (!match || !/\d/.test(text) || /\d{4}[\s'’]+\d|\d[\s'’]+(?!\d{3}(?!\d))\d|[.,٫]\d*[\s'’]+\d/.test(raw)) {
		return null
	}
	const [, sign, digits] = match
	const last = Math.max(...['.', ',', '٫'].map((c) => digits.lastIndexOf(c)))
	const used = new Set(digits.replace(/\d/g, ''))
	const count = digits.replace(/\d/g, '').length
	let int = digits
	let frac = ''
	let unclear = false
	if (used.size === 2 || (count === 1 && !/^[1-9]\d{0,2}[.,]\d{3}$/.test(digits))) {
		int = digits.slice(0, last)
		frac = digits.slice(last + 1)
		if (int.includes(digits[last])) {
			return null
		}
	} else if (count === 1) {
		const decimal = new Intl.NumberFormat(locale).formatToParts(1.5).find((p) => p.type === 'decimal')?.value
		if (digits[last] === decimal) {
			int = digits.slice(0, last)
			frac = digits.slice(last + 1)
			unclear = true
		}
	}
	if (!/^(\d*|\d{1,3}([.,]\d{3})+)$/.test(int)) {
		return null
	}
	return { sign, int: int.replace(/[.,]/g, '') || '0', frac, unclear }
}

/**
 * Amount of money as people type it: "1.234,50", "1 234,50 €", "12.5", "5,-".
 * "1,200" in a language with a decimal comma may mean 1200 or 1.20 and is
 * refused, so that nobody pays a thousandth.
 *
 * @param {string|number|null|undefined} value typed text
 * @param {string} locale BCP 47 locale
 * @return {string|null} decimal string for the server, null if it is no amount or not clear
 */
export function parseAmount(value, locale = getCanonicalLocale()) {
	const typed = readTyped(value, locale)
	if (!typed || typed.unclear || typed.frac.length > 2) {
		return null
	}
	return typed.sign + typed.int + (typed.frac ? '.' + typed.frac : '')
}

/**
 * Price, quantity or percentage as people type it. Like parseAmount(), but
 * with up to six decimals, so "1,125" is a price with three decimals.
 *
 * @param {string|number|null|undefined} value typed text
 * @param {string} locale BCP 47 locale
 * @return {string|null} decimal string, null if it is no number
 */
export function parseDecimal(value, locale = getCanonicalLocale()) {
	const typed = readTyped(String(value ?? '').replace('%', ''), locale)
	if (!typed || typed.frac.length > 6) {
		return null
	}
	return typed.sign + typed.int + (typed.frac ? '.' + typed.frac : '')
}

/**
 * Typed number for a request. What cannot be read is sent as it is, so that
 * the server names the wrong field.
 *
 * @param {string|number|null|undefined} value typed text
 * @return {string}
 */
export function sendDecimal(value) {
	return parseDecimal(value) ?? String(value ?? '').trim()
}

/**
 * @param {string|number|null|undefined} value typed number, see parseDecimal()
 * @return {bigint|null} value × 10^6
 */
export function typedE6(value) {
	return parseE6(parseDecimal(value))
}

/**
 * @param {string|number|null|undefined} value typed amount, see parseAmount()
 * @return {number|null} cents
 */
export function amountCents(value) {
	const e6 = parseE6(parseAmount(value))
	return e6 === null ? null : Number(e6 / 10000n)
}

/**
 * Divides and rounds half away from zero (commercial rounding).
 *
 * @param {bigint} numerator dividend
 * @param {bigint} denominator positive divisor
 */
function divRound(numerator, denominator) {
	const negative = numerator < 0n
	const abs = negative ? -numerator : numerator
	const result = (abs * 2n + denominator) / (2n * denominator)
	return negative ? -result : result
}

/**
 * Share of an amount, like CashDiscount::of() on the server.
 *
 * @param {bigint} cents amount
 * @param {string} percent decimal string
 * @return {bigint} cents, rounded half away from zero
 */
export function percentOf(cents, percent) {
	return divRound(cents * (parseE6(percent) ?? 0n), 100n * E6)
}

/**
 * Net amount of a line in cents.
 *
 * @param {string} quantity decimal string
 * @param {string} unitPrice decimal string
 * @param {string} discountPercent decimal string
 * @return {bigint|null}
 */
export function lineNetCents(quantity, unitPrice, discountPercent = '0') {
	const q = parseE6(quantity)
	const p = parseE6(unitPrice)
	const d = parseE6(discountPercent || '0')
	if (q === null || p === null || d === null) {
		return null
	}
	// q·p·(100 − d)/100 in euros = exact / (10^18 · 100); in cents: exact / 10^18
	const exact = q * p * (100n * E6 - d)
	return divRound(exact, E6 * E6 * E6)
}

/**
 * Net amount of a line whose numbers are still as the user typed them.
 *
 * @param {string} quantity typed quantity
 * @param {string} unitPrice typed price
 * @param {string} discountPercent typed discount, may be empty
 * @return {bigint|null} cents
 */
export function typedLineNet(quantity, unitPrice, discountPercent) {
	return lineNetCents(parseDecimal(quantity), parseDecimal(unitPrice), parseDecimal(discountPercent || '0') ?? 'x')
}

/**
 * VAT groups and totals in cents.
 *
 * @param {Array<{net: bigint, category: string, rate: string}>} lines nets in cents
 */
export function totals(lines) {
	const groups = new Map()
	for (const line of lines) {
		const key = line.category + '|' + line.rate
		const group = groups.get(key) ?? { category: line.category, rate: line.rate, base: 0n }
		group.base += line.net
		groups.set(key, group)
	}
	let net = 0n
	let tax = 0n
	const result = []
	for (const group of groups.values()) {
		const rate = parseE6(group.rate) ?? 0n
		const groupTax = divRound(group.base * rate, 100n * E6)
		net += group.base
		tax += groupTax
		result.push({ ...group, tax: groupTax })
	}
	return { groups: result, net, tax, gross: net + tax }
}

/**
 * Cents as decimal string, e.g. 12345n → "123.45".
 *
 * @param {bigint|number} cents amount in cents
 */
export function centsToDecimal(cents) {
	const value = BigInt(cents)
	const negative = value < 0n
	const abs = negative ? -value : value
	return (negative ? '-' : '') + (abs / 100n).toString() + '.' + (abs % 100n).toString().padStart(2, '0')
}
