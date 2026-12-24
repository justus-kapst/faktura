// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, expect, it, vi } from 'vitest'
import AssetRegister from './assets/AssetRegister.vue'
import DunningList from './dunning/DunningList.vue'
import AccountingExport from './expenses/AccountingExport.vue'
import FixedCostList from './expenses/FixedCostList.vue'
import RecurringList from './recurring/RecurringList.vue'
import DirectDebits from './sepa/DirectDebits.vue'
import { api } from './api.js'

vi.mock('./api.js', async (original) => ({ ...await original(), api: {} }))

let answers
/** A request that is answered when the test says so */
function later() {
	return new Promise((resolve, reject) => {
		answers.push({ resolve, reject })
	})
}

const now = (value) => () => Promise.resolve(value)
const settings = { chart: '', accountLength: 4, accounts: {}, consultantNumber: 1, clientNumber: 1 }

beforeEach(() => {
	answers = []
	Object.assign(api, {
		assets: { list: later, csvUrl: () => '', pdfUrl: () => '' },
		dunning: { overdue: later, settings: now({ auto: { mode: 'off' } }), pdfUrl: () => '' },
		fixedCosts: { list: later, missing: now([]), suggestions: now([]) },
		recurring: { list: later },
		customers: { list: now([]) },
		bank: { accounts: now([]) },
		sepa: { runs: later, mandates: later, candidates: later },
		accounting: {
			settings: now({ settings, formats: ['datev'], charts: {}, accounts: [] }),
			creditors: now([]),
			preview: later,
			downloadUrl: () => '',
		},
		expenses: { categories: now([]) },
	})
})

/**
 * @param {object} component list
 * @param {string} load name of its function that loads
 */
async function openAndLoadAgain(component, load) {
	const wrapper = mount(component, { props: { companyId: 1 }, shallow: true })
	await flushPromises()
	const state = wrapper.vm.$.setupState
	state[load]()
	await flushPromises()
	expect(answers).toHaveLength(2)
	return { wrapper, state }
}

const lists = [
	['assets', AssetRegister, 'load'],
	['overdue invoices', DunningList, 'load'],
	['fixed costs', FixedCostList, 'load'],
	['recurring invoices', RecurringList, 'load'],
	['direct debits', DirectDebits, 'load'],
	['accounting export', AccountingExport, 'loadPreview'],
]

it.each(lists)('%s: a late failure of an older request is not shown', async (name, component, load) => {
	const { state } = await openAndLoadAgain(component, load)
	answers[0].reject(new Error('Late failure'))
	await flushPromises()
	expect(state.error).toBe('')
	answers[1].reject(new Error('Right one'))
	await flushPromises()
	expect(state.error).toBe('Right one')
	expect(state.loading).toBe(false)
})

it.each([
	['overdue invoices', DunningList],
	['fixed costs', FixedCostList],
	['recurring invoices', RecurringList],
])('%s: a late answer does not replace the newer one', async (name, component) => {
	const { wrapper, state } = await openAndLoadAgain(component, 'load')
	// Only what is kept matters here, not how it is drawn
	wrapper.unmount()
	answers[1].resolve([{ id: 2 }])
	await flushPromises()
	answers[0].resolve([{ id: 1 }])
	await flushPromises()
	expect(state.rows).toEqual([{ id: 2 }])
})

it('accounting export: another period removes the figures and the error of the one before', async () => {
	const { state } = await openAndLoadAgain(AccountingExport, 'loadPreview')
	const figures = { count: 1, from: '2026-01-01', until: '2026-01-31', warnings: [] }
	answers[1].reject(new Error('No bookings'))
	await flushPromises()
	expect(state.error).toBe('No bookings')
	state.loadPreview()
	expect(state.error).toBe('')
	answers[2].resolve(figures)
	await flushPromises()
	expect(state.preview).toEqual(figures)
	answers[0].resolve({ ...figures, count: 9 })
	await flushPromises()
	expect(state.preview).toEqual(figures)
	state.loadPreview()
	expect(state.preview).toBeNull()
})

it('direct debits: when the invoices of another date cannot be loaded, it says so', async () => {
	const { state } = await openAndLoadAgain(DirectDebits, 'load')
	answers[1].resolve({ collectionDate: '2027-01-04', items: [{ documentId: 1, openAmount: 100 }], creditorMissing: false })
	await flushPromises()
	expect(state.candidates).toHaveLength(1)
	state.collectionDate = '2027-01-05'
	state.changeDate()
	answers[2].reject(new Error('Offline'))
	await flushPromises()
	expect(state.error).toBe('Offline')
	expect(state.candidates).toEqual([])
})
