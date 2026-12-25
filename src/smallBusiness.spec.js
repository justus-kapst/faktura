// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, it } from 'vitest'
import { smallBusinessFor, smallBusinessText } from './smallBusiness.js'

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

it('goes by the day of the supply after a change', () => {
	const at = { countryCode: 'AT', smallBusiness: false, smallBusinessSince: '2027-01-01' }
	const draft = { type: 'invoice', status: 'draft' }
	const small = (company, form, doc = draft) => smallBusinessFor(company, doc, form, '2027-01-08')
	expect(small(at, { issueDate: '2026-12-20' })).toBe(true)
	expect(small(at, { issueDate: '2027-01-08', serviceDateTo: '2026-12-20' })).toBe(true)
	expect(small(at, { issueDate: '2026-12-20', serviceDateTo: '2027-01-02' })).toBe(false)
	expect(small(at, {})).toBe(false)
	expect(small(at, { issueDate: '2026-12-20' }, { type: 'quote', status: 'draft' })).toBe(false)
	expect(small(at, { issueDate: '2026-12-20' }, { type: 'invoice', status: 'template' })).toBe(false)
	expect(small({ ...at, smallBusiness: true }, { issueDate: '2026-12-20' })).toBe(false)
	// Above the limit within the year: only Germany taxes what is paid later
	expect(small({ ...at, smallBusinessSince: '2026-12-22' }, { issueDate: '2026-12-20' })).toBe(true)
	expect(small({ ...at, countryCode: 'DE', smallBusinessSince: '2026-12-22' }, { issueDate: '2026-12-20' })).toBe(false)
	expect(small({ ...at, countryCode: 'DE' }, { issueDate: '2026-12-20' })).toBe(true)
	expect(small({ smallBusiness: true, smallBusinessSince: null }, { issueDate: '2020-01-01' })).toBe(true)
})
