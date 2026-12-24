// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import FixedCostDialog from './FixedCostDialog.vue'
import TripDialog from './TripDialog.vue'
import { api } from '../api.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: {
		expenses: { categories: vi.fn(() => Promise.resolve([])), travelAllowance: vi.fn(() => Promise.resolve({ lines: [], note: '' })) },
		fixedCosts: { create: vi.fn(() => Promise.resolve({})) },
		vehicles: { list: vi.fn(() => Promise.resolve([])) },
	},
}))

const AppDialog = { props: ['buttons'], template: '<div><slot /></div>' }
const open = (component, props = {}) => mount(component, { props: { companyId: 1, ...props }, global: { stubs: { AppDialog } } })
const field = (wrapper, label) => wrapper.findAllComponents({ name: 'NcTextField' }).find((f) => f.props('label') === label)

describe('expense dialogs', () => {
	beforeEach(() => vi.clearAllMocks())

	it('refuses kilometres it cannot use instead of taking none', async () => {
		const wrapper = open(TripDialog)
		const km = field(wrapper, 'Kilometres by private car')
		for (const text of ['120.5', 'about 50', '-3']) {
			await km.find('input').setValue(text)
			await wrapper.find('form').trigger('submit')
			expect(km.props('helperText'), text).toBe('Please enter whole kilometres, for example 120.')
		}
		expect(api.expenses.travelAllowance).not.toHaveBeenCalled()
		await km.find('input').setValue('120')
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(api.expenses.travelAllowance.mock.lastCall[1].km).toBe(120)
	})

	it('scrolls to the same message each time', async () => {
		const scrollIntoView = vi.fn()
		Element.prototype.scrollIntoView = scrollIntoView
		const wrapper = open(FixedCostDialog)
		await field(wrapper, 'Notice period').find('input').setValue('3 months')
		for (const times of [1, 2]) {
			wrapper.findComponent(AppDialog).props('buttons').at(-1).callback()
			await flushPromises()
			expect(scrollIntoView).toHaveBeenCalledTimes(times)
		}
		delete Element.prototype.scrollIntoView
	})

	it('refuses a notice period that is no number', async () => {
		const wrapper = open(FixedCostDialog)
		const notice = field(wrapper, 'Notice period')
		await wrapper.findComponent({ name: 'AmountField' }).find('input').setValue('50')
		const save = () => wrapper.findComponent(AppDialog).props('buttons').at(-1).callback()
		await notice.find('input').setValue('3 months')
		save()
		await flushPromises()
		expect(notice.props('helperText')).toBe('Please enter a whole number.')
		expect(api.fixedCosts.create).not.toHaveBeenCalled()
		await notice.find('input').setValue('3')
		save()
		await flushPromises()
		expect(api.fixedCosts.create.mock.lastCall[1]).toMatchObject({ noticeValue: 3, renewalMonths: null })
	})
})
