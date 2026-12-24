// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, it, vi } from 'vitest'
import { api } from './api.js'
import { selectCompany, state } from './store.js'

vi.mock('./api.js', () => ({ api: { companies: { options: vi.fn() } } }))

it('never offers the VAT rates of another company', async () => {
	const answers = {}
	api.companies.options.mockImplementation((id) => new Promise((resolve) => {
		answers[id] = () => resolve({ vatRates: [{ key: 'standard', rate: id === 1 ? '19' : '20' }], units: {} })
	}))
	const first = selectCompany(1)
	answers[1]()
	await first
	expect(state.options.vatRates[0].rate).toBe('19')

	const slow = selectCompany(2)
	expect(state.options.vatRates).toEqual([])
	const last = selectCompany(1)
	answers[1]()
	answers[2]()
	await Promise.all([slow, last])
	expect(state.options.vatRates[0].rate).toBe('19')
})
