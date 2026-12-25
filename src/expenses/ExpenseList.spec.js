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

it('opens an expense with a click anywhere on its row', async () => {
	api.expenses.list.mockResolvedValue([{ id: 7, supplierName: 'Papier GmbH', status: 'booked', number: 'AB-2026-0001', netTotal: 0, taxTotal: 0, grossTotal: 0, deductibleTax: 0, currency: 'EUR' }])
	const wrapper = mount(ExpenseList, { props: { companyId: 1 } })
	await flushPromises()
	await wrapper.findAll('tbody td')[2].trigger('click')
	await wrapper.find('tbody a').trigger('click')
	// The link is part of the row: it must not open twice
	expect(wrapper.emitted('open')).toEqual([[7], [7]])
})

it('filters what is still to pay', async () => {
	const row = { status: 'booked', netTotal: 0, taxTotal: 0, grossTotal: 0, deductibleTax: 0, currency: 'EUR' }
	api.expenses.list.mockResolvedValue([
		{ ...row, id: 1, supplierName: 'Paid', paidOn: '2026-03-01' },
		{ ...row, id: 2, supplierName: 'Open', paidOn: null, dueOn: '2020-01-31' },
		{ ...row, id: 3, supplierName: 'Draft', paidOn: null, status: 'draft' },
	])
	const wrapper = mount(ExpenseList, { props: { companyId: 1 } })
	await flushPromises()
	const chip = wrapper.findAll('.chip').find((c) => c.text().startsWith('To pay'))
	expect(chip.text()).toContain('1')
	await chip.trigger('click')
	expect(wrapper.findAll('tbody tr').map((r) => r.text())).toEqual([expect.stringContaining('Open')])
	expect(wrapper.find('.badge--warning').text()).toContain('due on')
})
