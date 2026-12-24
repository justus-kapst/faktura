// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ExpenseEditor from './ExpenseEditor.vue'
import { api, ApiError } from '../api.js'
import { localToday } from '../documents.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { expenses: { categories: vi.fn(() => Promise.resolve([])), create: vi.fn(), update: vi.fn(), get: vi.fn(), reverse: vi.fn(), fileUrl: () => '/file' }, vehicles: { list: vi.fn(() => Promise.resolve([])) } },
}))

enableAutoUnmount(afterEach)

describe('ExpenseEditor', () => {
	let wrapper
	beforeEach(async () => {
		vi.clearAllMocks()
		wrapper = mount(ExpenseEditor, { props: { companyId: 1, id: 'new' } })
		await flushPromises()
	})
	const click = async (text) => {
		await wrapper.findAll('button').find((b) => b.text() === text).trigger('click')
		await flushPromises()
	}

	it('uses the usual VAT rate when the options arrive after the form', async () => {
		api.expenses.create.mockResolvedValue({ expense: { id: 7, status: 'draft' }, lines: [], fileName: null })
		await wrapper.find('.eline__amount input').setValue('119')
		await wrapper.setProps({ options: { vatRates: [{ key: 'standard', rate: '19' }] } })
		await click('Save draft')
		expect(api.expenses.create.mock.calls[0][1].lines[0].vatRate).toBe('19')
	})

	it('marks the amount that is wrong, below a line without an amount', async () => {
		await click('Line')
		await wrapper.findAll('.eline__amount input')[1].setValue('12,3,4')
		await click('Save draft')
		expect(api.expenses.create).not.toHaveBeenCalled()
		expect(wrapper.findAll('.eline')[1].text()).toContain('Invalid number')

		api.expenses.create.mockRejectedValue(new ApiError('Invalid input: lines.0.vatRate', 422, 'validation', { 'lines.0.vatRate': 'Out of range' }, [], { message: 'x' }))
		await wrapper.findAll('.eline__amount input')[1].setValue('12')
		await click('Save draft')
		expect(wrapper.text()).toContain('Out of range')
		expect(wrapper.text()).not.toContain('lines.0')
	})

	it('keeps what was typed when the company changes, with the usual rate of its country', async () => {
		api.expenses.create.mockResolvedValue({ expense: { id: 7, status: 'draft' }, lines: [], fileName: null })
		await wrapper.setProps({ options: { vatRates: [{ key: 'standard', rate: '19' }] } })
		await wrapper.find('.eline__amount input').setValue('120')
		await wrapper.setProps({ companyId: 2, options: { vatRates: [] } })
		await wrapper.setProps({ options: { vatRates: [{ key: 'standard', rate: '20' }] } })
		await click('Save draft')
		expect(api.expenses.create.mock.calls[0]).toMatchObject([2, { lines: [{ amount: '120', vatRate: '20' }] }])
	})

	it('hints at a VAT rate that is a typing error', async () => {
		await wrapper.setProps({ options: { vatRates: [{ key: 'standard', rate: '19' }], knownVatRates: ['19', '7', '16', '5'] } })
		const rate = wrapper.findAll('.eline__small input')[0]
		await rate.setValue('19')
		expect(wrapper.text()).not.toContain('not a usual VAT rate')
		await rate.setValue('1,9')
		expect(wrapper.text()).toContain('1,9 % is not a usual VAT rate')
	})

	const day = (offset) => localToday(new Date(Date.now() + offset * 86400000))
	/**
	 * @param {object} expense stored expense
	 * @param {object} data rest of the answer
	 */
	async function open(expense, data = {}) {
		const full = { id: 7, number: 'AB-1', status: 'booked', supplierName: 'Baumarkt', receiptDate: '2026-06-11', paidOn: '2026-06-11', netTotal: 100, taxTotal: 19, grossTotal: 119, deductibleTax: 19, ...expense }
		api.expenses.get.mockResolvedValue({ expense: full, lines: [], fileName: null, ...data })
		wrapper.unmount()
		wrapper = mount(ExpenseEditor, { props: { companyId: 1, id: 7 }, global: { stubs: { ConfirmDialog: { props: ['name', 'buttons'], template: '<div class="confirm"><slot /><button v-for="b in buttons" :key="b.label" class="confirm__button" @click="b.callback()">{{ b.label }}</button></div>' } } } })
		await flushPromises()
	}
	const button = (text) => wrapper.findAll('button').find((b) => b.text() === text)

	it('shows a reversed expense and its reversal as such, without a button to reverse', async () => {
		await open({}, { reversibleFrom: '2026-06-11' })
		expect(wrapper.find('.editorbar__pill').text()).toBe('Booked')
		expect(button('Reverse')).toBeDefined()

		await open({}, { reversedBy: { id: 8, number: 'AB-2' }, reversibleFrom: null })
		expect(wrapper.find('.editorbar__pill').text()).toBe('Reversed')
		expect(button('Reverse')).toBeUndefined()
		const link = wrapper.find('.expense-editor__link')
		expect(link.text()).toBe('Open reversal AB-2')
		await link.trigger('click')
		expect(wrapper.emitted('open')[0]).toEqual([8])

		await open({ id: 8, number: 'AB-2', reversesId: 7 }, { reversibleFrom: null })
		expect(wrapper.find('.editorbar__pill').text()).toBe('Reversal')
		expect(button('Reverse')).toBeUndefined()
		await wrapper.find('.expense-editor__link').trigger('click')
		expect(wrapper.emitted('open')[0]).toEqual([7])
	})

	it('offers only days on which an expense can be reversed, and shows the message of the server at the date', async () => {
		await open({}, { reversibleFrom: '2026-06-11' })
		await click('Reverse')
		let date = wrapper.find('.confirm input[type="date"]')
		expect([date.element.min, date.element.max, date.element.value]).toEqual(['2026-06-11', localToday(), localToday()])
		api.expenses.reverse.mockRejectedValue(new ApiError('Invalid input', 422, 'validation', { date: 'Must not be in the future' }))
		await wrapper.findAll('.confirm__button')[1].trigger('click')
		await flushPromises()
		expect(wrapper.find('.confirm').text()).toContain('Must not be in the future')

		// In the cash book: its own day, but not before the receipt
		await open({ paidOn: '2026-06-10' }, { reversibleFrom: '2026-06-11', cashEntry: { number: 'KB-1', date: '2026-06-10', closed: false } })
		await click('Reverse')
		expect(wrapper.find('.confirm input[type="date"]').element.value).toBe('2026-06-11')

		// Dated in the future: today is always possible
		await open({ receiptDate: day(5), paidOn: day(5) }, { reversibleFrom: day(0) })
		await click('Reverse')
		date = wrapper.find('.confirm input[type="date"]')
		expect([date.element.min, date.element.max, date.element.value]).toEqual([day(0), day(0), day(0)])
	})

	it('asks before booking an expense dated in the future', async () => {
		for (const [dates, hints] of [[{ receiptDate: day(0), paidOn: day(-40) }, 0], [{ receiptDate: day(2), paidOn: day(0) }, 1], [{ receiptDate: day(2), paidOn: day(3) }, 2]]) {
			await open({ status: 'draft', number: null, ...dates })
			api.expenses.update.mockResolvedValue(await api.expenses.get())
			await click('Book')
			expect(wrapper.find('.confirm').text().split('is in the future').length - 1).toBe(hints)
		}
	})
})
