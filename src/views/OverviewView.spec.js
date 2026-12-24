// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import OverviewView from './OverviewView.vue'

vi.mock('../api.js', () => ({
	api: {
		documents: { list: () => Promise.resolve([]) },
		dunning: { overdue: () => Promise.reject(new Error('x')) },
		bank: { entries: () => Promise.reject(new Error('x')) },
		cashBook: { income: () => Promise.resolve({}) },
	},
	errorText: (e) => e.message,
}))

it('does not call it "Nothing overdue" when the list could not be loaded', async () => {
	const text = mount(OverviewView, { props: { companyId: 1 } })
	await flushPromises()
	expect(text.text()).toContain('Not everything could be loaded')
	expect(text.text()).not.toContain('Nothing overdue.')
	expect(text.text()).not.toContain('All assigned')
	expect(text.text()).toContain('No drafts.')
})
