// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, it } from 'vitest'
import { smallBusinessText } from './smallBusiness.js'

const status = { year: 2027, turnover: 1000000, previousTurnover: 5600000, limit: 6050000, previousLimit: 5500000, level: 'ok', exceeded: null, endsNextYear: false, countsWhenPaid: false }

it('says which year was above the limit', () => {
	expect(smallBusinessText(null)).toBe('')
	const previous = smallBusinessText({ ...status, level: 'exceeded', exceeded: 'previous' })
	expect(previous).toContain('The turnover of 2026')
	expect(previous).toContain('since 1 January 2027')
	expect(smallBusinessText({ ...status, level: 'exceeded', exceeded: 'current' })).toContain('Turnover 2027')
})

it('says what counts', () => {
	expect(smallBusinessText(status)).toContain('Small business turnover 2027')
	expect(smallBusinessText({ ...status, countsWhenPaid: true })).toContain('received in 2027')
	expect(smallBusinessText({ ...status, endsNextYear: true, level: 'warning' })).toContain('from 1 January 2028')
})
