// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, expect, it, vi } from 'vitest'
import CashBasisReport from './CashBasisReport.vue'
import VatReturnReport from './VatReturnReport.vue'
import { api, ApiError } from '../api.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { cashBasis: { year: vi.fn(), pdfUrl: () => '', csvUrl: () => '' }, vatReturn: vi.fn() },
}))

const reports = [
	['cash-basis summary', CashBasisReport, api.cashBasis.year],
	['VAT return', VatReturnReport, api.vatReturn],
]
let answers

beforeEach(() => {
	answers = []
	for (const [, , call] of reports) {
		call.mockReset()
		call.mockImplementation(() => new Promise((resolve, reject) => {
			answers.push({ resolve, reject })
		}))
	}
})

/** @param {object} component report */
async function openAndChangeYear(component) {
	const wrapper = mount(component, { props: { companyId: 1 }, shallow: true })
	wrapper.findComponent({ name: 'NcSelect' }).vm.$emit('update:modelValue', 2020)
	await flushPromises()
	expect(answers).toHaveLength(2)
	return wrapper
}

it.each(reports)('%s: a late answer about another year is ignored', async (name, component) => {
	const wrapper = await openAndChangeYear(component)
	answers[0].reject(new ApiError('Late failure', 500, 'x', {}, [], { message: 'Late failure' }))
	await flushPromises()
	expect(wrapper.html()).not.toContain('Late failure')
	expect(wrapper.findComponent({ name: 'NcLoadingIcon' }).exists()).toBe(true)
	answers[1].reject(new ApiError('Right one', 500, 'x', {}, [], { message: 'Right one' }))
	await flushPromises()
	expect(wrapper.html()).toContain('Right one')
})

it.each(reports)('%s: shows the figures of the year chosen last', async (name, component) => {
	const wrapper = await openAndChangeYear(component)
	const last = { year: 2020 }
	// Only what is kept matters here, not how it is drawn
	const report = wrapper.vm.$.setupState
	answers[0].resolve({ year: 1999 })
	await flushPromises()
	expect(report.report).toBeNull()
	wrapper.unmount()
	answers[1].resolve(last)
	await flushPromises()
	expect(report.report).toEqual(last)
})
