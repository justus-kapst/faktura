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
		payments: { list: vi.fn(), create: vi.fn(), charges: vi.fn(), keepOverpaid: vi.fn(), setOff: vi.fn(), writeOff: vi.fn() },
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
		overpaid: { surplus: Math.max(0, amounts.reduce((a, b) => a + b, 0) - 11900), charges: 0 },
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

	it('records money paid back, but not more than was paid too much', async () => {
		const wrapper = await open(state(0, 11900, 11900))
		expect(wrapper.find('form').exists()).toBe(false)
		await wrapper.findAll('.payments__actions nc-button-stub')[0].trigger('click')
		await pay(wrapper, '119,01')
		expect(api.payments.create).not.toHaveBeenCalled()

		api.payments.create.mockResolvedValue(state(0, 11900, 11900, -11900))
		await pay(wrapper, '119')
		expect(confirmAction).not.toHaveBeenCalled()
		expect(api.payments.create.mock.calls[0][2]).toMatchObject({ amount: '119', refund: true })
		expect(wrapper.find('form').exists()).toBe(false)
		expect(wrapper.find('.payments__excess').exists()).toBe(false)
		expect(wrapper.text()).toContain('Paid back')
	})

	it('sets a surplus off against the oldest open invoice of the customer', async () => {
		const plain = await open(state(0, 11900, 5000))
		expect(plain.findAll('.payments__actions nc-button-stub')).toHaveLength(3)

		const wrapper = await open({ ...state(0, 11900, 5000), offsetTargets: [{ id: 8, number: 'RE-2', openAmount: 8000 }, { id: 9, number: 'RE-3', openAmount: 100 }] })
		await wrapper.findAll('.payments__actions nc-button-stub')[1].trigger('click')
		expect(wrapper.vm.offsetText.replace(',', '.')).toMatch(/50\.00.*30.*RE-2/)
		api.payments.setOff.mockRejectedValueOnce(Object.assign(new Error('x'), { fields: { paidOn: 'On this day it was not yet paid too much' } }))
		const dialog = wrapper.findComponent('confirm-dialog-stub')
		await dialog.vm.$attrs.buttons[1].callback()
		await flushPromises()
		expect(wrapper.vm.offsetting.errors.paidOn).toBeTruthy()

		const done = state(0, 11900, 5000, -5000)
		done.payments[2] = { ...done.payments[2], method: 'offset', reference: 'RE-2' }
		api.payments.setOff.mockResolvedValue(done)
		dialog.vm.$attrs.buttons[1].callback()
		await flushPromises()
		expect(api.payments.setOff.mock.calls[1].slice(0, 2)).toEqual([1, 7])
		expect(api.payments.setOff.mock.calls[1][2]).toMatchObject({ targetId: 8 })
		expect(wrapper.find('confirm-dialog-stub').exists()).toBe(false)
		expect(wrapper.find('table').text()).toMatch(/Set-off\s*RE-2/)
		expect(wrapper.text()).not.toContain('Paid back')
	})

	it('keeps a small surplus, and shows it again', async () => {
		const wrapper = await open(state(0, 11910))
		api.payments.keepOverpaid.mockResolvedValue({ ...state(0, 11910), overpaidKept: 10 })
		const button = () => wrapper.findAll('.payments__actions nc-button-stub')[1]
		await button().trigger('click')
		await flushPromises()
		expect(api.payments.keepOverpaid).toHaveBeenLastCalledWith(1, 7, true)
		expect(wrapper.emitted('changed')).toBeTruthy()
		expect(wrapper.text()).toContain('You keep this amount')
		await button().trigger('click')
		expect(api.payments.keepOverpaid).toHaveBeenLastCalledWith(1, 7, false)
	})

	it('writes an uncollectible invoice off, and records what is paid after all', async () => {
		const wrapper = await open(state(11900))
		await wrapper.find('.payments__write-off').trigger('click')
		const dialog = wrapper.findComponent('confirm-dialog-stub')
		expect(dialog.attributes('name')).toContain('uncollectible')
		wrapper.vm.writingOff.reason = 'Insolvency'
		const written = { ...state(0, 11900), writtenOff: 11900 }
		written.payments = [{ id: 1, amount: 11900, paidOn: '2026-12-01', method: 'write_off', reference: 'Insolvency' }]
		api.payments.writeOff.mockResolvedValue(written)
		wrapper.vm.writeOff()
		await flushPromises()
		expect(api.payments.writeOff).toHaveBeenCalledWith(1, 7, expect.objectContaining({ amount: '119.00', reason: 'Insolvency' }))
		expect(wrapper.find('.badge').text()).toBe('Written off')
		expect(wrapper.find('.payments__write-off').exists()).toBe(false)
		expect(wrapper.find('form').exists()).toBe(false)

		// Without a question, as it is not more than the customer owes
		api.payments.list.mockResolvedValue(written)
		await wrapper.find('.payments__actions nc-button-stub').trigger('click')
		api.payments.create.mockResolvedValue(state(0, 11900))
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(confirmAction).not.toHaveBeenCalled()
		expect(api.payments.create).toHaveBeenCalledOnce()
		expect(wrapper.find('.badge').text()).toBe('Paid')
	})

	it('shows reminder fees apart from what was paid too much', async () => {
		const wrapper = await open({ ...state(0, 12500), overpaid: { surplus: 100, charges: 500 } })
		expect(wrapper.find('.payments__excess').text()).toContain('1')
		await wrapper.findAll('.payments__actions nc-button-stub')[2].trigger('click')
		await flushPromises()
		const dialog = wrapper.findComponent('confirm-dialog-stub')
		api.payments.charges.mockResolvedValue({ ...state(0, 12500), overpaid: { surplus: 0, charges: 600 } })
		wrapper.vm.charging.amount = '6'
		dialog.vm.$attrs.buttons[1].callback()
		await flushPromises()
		expect(api.payments.charges).toHaveBeenCalledWith(1, 7, '6')
		expect(wrapper.find('.payments__excess').exists()).toBe(false)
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
