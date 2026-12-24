// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import ExpenseList from './ExpenseList.vue'
import { api } from '../api.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { expenses: { categories: vi.fn(() => Promise.resolve([])), list: vi.fn() } },
}))

it('shows the expenses of the year chosen last', async () => {
	const answers = []
	api.expenses.list.mockImplementation(() => new Promise((resolve) => {
		answers.push(resolve)
	}))
	const wrapper = mount(ExpenseList, { props: { companyId: 1 } })
	wrapper.findComponent({ name: 'NcSelect' }).vm.$emit('update:modelValue', 2020)
	await flushPromises()
	const row = (supplierName) => [{ id: 1, supplierName, status: 'draft', netTotal: 0, taxTotal: 0, grossTotal: 0, deductibleTax: 0, currency: 'EUR' }]
	answers[1](row('Second'))
	answers[0](row('First'))
	await flushPromises()
	expect(wrapper.text()).toContain('Second')
	expect(wrapper.text()).not.toContain('First')
})
