// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import PaymentPanel from './PaymentPanel.vue'
import { api } from '../api.js'
import { confirmAction } from '../confirm.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: {
		payments: { list: vi.fn(), create: vi.fn() },
		dunning: { history: vi.fn(async () => []) },
		bank: { accounts: vi.fn(async () => []) },
	},
}))
vi.mock('../confirm.js', () => ({ confirmAction: vi.fn() }))

function state(openAmount, ...amounts) {
	return {
		payments: amounts.map((amount, id) => ({ id, amount, paidOn: '2026-12-01', method: 'transfer' })),
		paidTotal: amounts.reduce((a, b) => a + b, 0),
		paymentStatus: openAmount ? 'open' : 'paid',
		openAmount,
		cashBookIds: [],
	}
}

describe('PaymentPanel', () => {
	const open = async (result) => {
		api.payments.list.mockResolvedValue(result)
		const wrapper = shallowMount(PaymentPanel, { props: { companyId: 1, document: { id: 7, type: 'invoice', number: 'RE-1', grossTotal: 11900, currency: 'EUR', dueDate: '2020-01-01' } } })
		await flushPromises()
		return wrapper
	}
	const pay = async (wrapper, amount) => {
		await wrapper.findComponent('.payments__form amount-field-stub').vm.$emit('update:modelValue', amount)
		await wrapper.find('form').trigger('submit')
		await flushPromises()
	}

	beforeEach(() => vi.clearAllMocks())

	it('asks before more than the open amount is recorded', async () => {
		const wrapper = await open(state(11900))
		api.payments.create.mockResolvedValue(state(0, 1190000))
		confirmAction.mockResolvedValue(false)
		await pay(wrapper, '11900')
		expect(confirmAction).toHaveBeenCalledOnce()
		expect(api.payments.create).not.toHaveBeenCalled()

		confirmAction.mockResolvedValue(true)
		await pay(wrapper, '11900')
		expect(api.payments.create).toHaveBeenCalledOnce()
		expect(wrapper.find('.payments__excess').text()).toContain('11')
	})

	it('asks once for everything that is unusual about a payment', async () => {
		const wrapper = await open({ ...state(11900), cashBookStart: '2026-07-01' })
		api.payments.create.mockResolvedValue(state(0, 11900))
		confirmAction.mockResolvedValue(false)
		await wrapper.findComponent('nc-text-field-stub[type="date"]').vm.$emit('update:modelValue', '2062-12-24')
		await pay(wrapper, '119')
		expect(confirmAction.mock.lastCall[0].lines).toEqual([expect.stringContaining('is in the future')])

		await wrapper.findComponent('nc-text-field-stub[type="date"]').vm.$emit('update:modelValue', '2006-12-24')
		await wrapper.findComponent('nc-select-stub').vm.$emit('update:modelValue', 'cash')
		await pay(wrapper, '120')
		expect(confirmAction).toHaveBeenCalledTimes(2)
		expect(confirmAction.mock.lastCall[0].lines).toEqual([expect.stringContaining('too much'), expect.stringContaining('more than a year ago'), expect.stringContaining('gets no entry there')])
		expect(api.payments.create).not.toHaveBeenCalled()
	})

	it('does not ask for the open amount or less', async () => {
		const wrapper = await open(state(11900))
		api.payments.create.mockResolvedValue(state(0, 11900))
		await pay(wrapper, '119,00')
		expect(confirmAction).not.toHaveBeenCalled()
		expect(api.payments.create).toHaveBeenCalledOnce()
		expect(wrapper.find('.payments__excess').exists()).toBe(false)
	})

	it('does not ask when the customer takes the cash discount', async () => {
		const wrapper = await open({ ...state(11900), discountAmount: 238, discountUntil: '2026-12-15' })
		api.payments.create.mockResolvedValue(state(0, 11662, 238))
		await wrapper.findComponent('nc-checkbox-radio-switch-stub').vm.$emit('update:modelValue', true)
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(confirmAction).not.toHaveBeenCalled()
		expect(api.payments.create.mock.calls[0][2]).toMatchObject({ amount: '116.62', withDiscount: true })
	})

	it('asks when somebody else has recorded the payment in the meantime', async () => {
		const wrapper = await open(state(11900))
		api.payments.list.mockResolvedValue(state(0, 11900))
		confirmAction.mockResolvedValue(false)
		await pay(wrapper, '119,00')
		expect(confirmAction).toHaveBeenCalledOnce()
		expect(api.payments.create).not.toHaveBeenCalled()
	})
})
