// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import PayDialog from './PayDialog.vue'
import { api } from '../api.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { expenses: { pay: vi.fn() } },
}))

const expense = { id: 7, supplierName: 'Druck GmbH', grossTotal: 120000, dueOn: '2026-04-01' }
const open = (props) => mount(PayDialog, { props: { companyId: 1, expense, ...props }, global: { stubs: { AppDialog: { props: ['buttons'], template: '<div><slot /><button v-for="b in buttons" :key="b.label" :class="b.variant" @click="b.callback()">{{ b.label }}</button></div>' } } } })

it('asks whether the rest is a cash discount', async () => {
	const wrapper = open()
	expect(wrapper.text()).not.toContain('cash discount')
	const amount = wrapper.findComponent({ name: 'AmountField' })
	await amount.vm.$emit('update:modelValue', '1176')
	expect(wrapper.text().replaceAll(',', '.')).toContain('24.00 EUR stays open')
	api.expenses.pay.mockRejectedValueOnce(Object.assign(new Error('x'), { fields: { amount: 'This is less than the invoice.' } }))
	await wrapper.find('button.primary').trigger('click')
	await flushPromises()
	expect(amount.props('error')).toBe('This is less than the invoice.')
	expect(wrapper.emitted('saved')).toBeUndefined()

	await wrapper.findComponent({ name: 'NcCheckboxRadioSwitch' }).vm.$emit('update:modelValue', true)
	expect(wrapper.text()).not.toContain('stays open')
	api.expenses.pay.mockResolvedValueOnce({ expense })
	await wrapper.find('button.primary').trigger('click')
	await flushPromises()
	expect(api.expenses.pay).toHaveBeenLastCalledWith(1, 7, expect.objectContaining({ amount: '1176', discount: true, paymentMethod: 'transfer' }))
	expect(wrapper.emitted('saved')).toEqual([[{ expense }]])
})

it('proposes what the part payments left open', () => {
	const wrapper = open({ unpaid: 70000 })
	expect(wrapper.findComponent({ name: 'AmountField' }).props('modelValue').replace(',', '.')).toBe('700.00')
	expect(wrapper.text().replaceAll(',', '.')).toContain('700.00 EUR still to pay')
})
