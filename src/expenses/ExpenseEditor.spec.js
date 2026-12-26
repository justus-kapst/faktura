// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ExpenseEditor from './ExpenseEditor.vue'
import { api, ApiError } from '../api.js'
import { confirmAction } from '../confirm.js'
import { localToday } from '../documents.js'
import { canLeave } from '../store.js'

vi.mock('../confirm.js', () => ({ confirmAction: vi.fn() }))
vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { expenses: { categories: vi.fn(() => Promise.resolve([])), create: vi.fn(), update: vi.fn(), get: vi.fn(), reverse: vi.fn(), book: vi.fn(), remove: vi.fn(), fileUrl: () => '/file' }, vehicles: { list: vi.fn(() => Promise.resolve([])) } },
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

	it('sends the revision it has read and books the one of its own save', async () => {
		await open({ status: 'draft', number: null }, { revision: 'r1' })
		api.expenses.update.mockResolvedValue({ ...await api.expenses.get(), revision: 'r2' })
		await click('Book')
		expect(api.expenses.update.mock.lastCall[2].revision).toBe('r1')
		api.expenses.book.mockResolvedValue(await api.expenses.get())
		await wrapper.findAll('.confirm__button')[1].trigger('click')
		await flushPromises()
		expect(api.expenses.book).toHaveBeenCalledWith(1, 7, 'r2', false)
	})

	it('books without a payment date as not paid yet and records the payment later', async () => {
		await open({ status: 'draft', number: null, paidOn: null })
		const draft = await api.expenses.get()
		api.expenses.update.mockResolvedValue(draft)
		await click('Book')
		expect(wrapper.find('.confirm').text()).toContain('booked as not paid yet')
		api.expenses.book.mockResolvedValue({ ...draft, expense: { ...draft.expense, status: 'booked', number: 'AB-1', dueOn: '2026-04-01' }, payable: true })
		await wrapper.findAll('.confirm__button')[1].trigger('click')
		await flushPromises()
		expect(api.expenses.book.mock.lastCall[3]).toBe(true)
		expect(wrapper.text()).toContain('Booked, but not paid yet. Due on')
		await click('Record payment')
		expect(wrapper.findComponent({ name: 'PayDialog' }).exists()).toBe(true)
	})

	it('says when an expense is only paid in part', async () => {
		await open({ status: 'booked', number: 'AB-1', paidOn: null, dueOn: '2026-04-01' }, { payable: true, parts: [{ id: 5, paidOn: '2026-03-20', amount: 4000 }] })
		expect(wrapper.text()).toContain('Booked, but not paid in full yet. Due on')
		expect(wrapper.text()).not.toContain('Booked, but not paid yet')
	})

	it('overwrites nothing that was changed elsewhere and loads it only on request', async () => {
		const elsewhere = 'This draft was changed in the meantime'
		await open({ status: 'draft', number: null }, { revision: 'r1' })
		api.expenses.update.mockRejectedValue(new ApiError('x', 409, 'changed', {}, [], { message: 'x' }))
		const supplier = () => wrapper.find('.expense__wide input')
		await supplier().setValue('Mine')
		await click('Save draft')
		await click('Book')
		expect(api.expenses.update).toHaveBeenCalledTimes(1)
		expect(wrapper.find('.confirm').exists()).toBe(false)
		expect(wrapper.text()).toContain(elsewhere)
		expect(supplier().element.value).toBe('Mine')

		const theirs = await api.expenses.get()
		api.expenses.get.mockResolvedValue({ ...theirs, expense: { ...theirs.expense, supplierName: 'Theirs' }, revision: 'r9' })
		await click('Load the current version')
		expect(supplier().element.value).toBe('Theirs')
		expect(wrapper.text()).not.toContain(elsewhere)
		await supplier().setValue('Now mine')
		await click('Save draft')
		expect(api.expenses.update.mock.lastCall[2]).toMatchObject({ supplierName: 'Now mine', revision: 'r9' })
	})

	it('goes on with its own save when only the answer to it was lost', async () => {
		await open({ status: 'draft', number: null }, { revision: 'r1' })
		const stored = await api.expenses.get()
		const supplier = () => wrapper.find('.expense__wide input')
		const sent = () => api.expenses.update.mock.calls.map(([, , data]) => [data.supplierName, data.revision])
		api.expenses.update.mockRejectedValueOnce(new ApiError('Bad gateway', 502))
		await supplier().setValue('One')
		await click('Save draft')
		await supplier().setValue('Two')
		api.expenses.update.mockResolvedValueOnce({ ...stored, revision: 'r2' })
		api.expenses.update.mockResolvedValueOnce({ ...stored, expense: { ...stored.expense, supplierName: 'Two' }, revision: 'r3' })
		await click('Save draft')
		expect(sent()).toEqual([['One', 'r1'], ['One', 'r1'], ['Two', 'r2']])
		expect(supplier().element.value).toBe('Two')

		// Somebody else changed it in between
		api.expenses.update.mockRejectedValueOnce(new ApiError('No connection', 0))
		await supplier().setValue('Three')
		await click('Save draft')
		api.expenses.update.mockRejectedValueOnce(new ApiError('x', 409, 'changed'))
		await supplier().setValue('Four')
		await click('Save draft')
		expect(sent().slice(3)).toEqual([['Three', 'r3'], ['Three', 'r3']])
		expect(wrapper.text()).toContain('This draft was changed in the meantime')
		expect(supplier().element.value).toBe('Four')
	})

	it('counts as changed when it was undone after a lost save', async () => {
		await open({ status: 'draft', number: null }, { revision: 'r1' })
		api.expenses.update.mockRejectedValueOnce(new ApiError('Bad gateway', 502))
		const supplier = wrapper.find('.expense__wide input')
		await supplier.setValue('One')
		await click('Save draft')
		await supplier.setValue('Baumarkt')
		confirmAction.mockResolvedValueOnce(false)
		expect(await canLeave()).toBe(false)
		expect(confirmAction).toHaveBeenCalledOnce()
	})

	it('deletes its own draft after a lost save, but not what somebody else changed', async () => {
		await open({ status: 'draft', number: null }, { revision: 'r1' })
		api.expenses.update.mockRejectedValueOnce(new ApiError('Bad gateway', 502))
		await wrapper.find('.expense__wide input').setValue('One')
		await click('Save draft')
		api.expenses.update.mockRejectedValueOnce(new ApiError('x', 409, 'changed'))
		await wrapper.vm.$.setupState.doRemove()
		expect(api.expenses.remove).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('This draft was changed in the meantime')
		api.expenses.update.mockResolvedValueOnce({ revision: 'r2' })
		await wrapper.vm.$.setupState.doRemove()
		expect(api.expenses.remove.mock.calls).toEqual([[1, 7, 'r2']])
	})

	const amounts = () => wrapper.findAllComponents({ name: 'AmountField' }).map((a) => a.props('error'))

	it('asks again when more was entered after it was left without saving', async () => {
		const supplier = wrapper.find('.expense__wide input')
		await supplier.setValue('Büro')
		confirmAction.mockResolvedValueOnce(true)
		expect(await canLeave()).toBe(true)
		expect(await canLeave()).toBe(true)
		expect(confirmAction).toHaveBeenCalledTimes(1)
		await supplier.setValue('Büro AG')
		confirmAction.mockResolvedValueOnce(false)
		expect(await canLeave()).toBe(false)
	})

	it('ignores categories that arrive late for the previous company', async () => {
		const answers = {}
		api.expenses.categories.mockImplementation((id) => new Promise((resolve) => {
			answers[id] = () => resolve([{ key: 'c' + id, label: 'Category ' + id }])
		}))
		await wrapper.setProps({ companyId: 2 })
		await wrapper.setProps({ companyId: 3 })
		answers[3]()
		answers[2]()
		await flushPromises()
		expect(wrapper.vm.$.setupState.categories.map((c) => c.key)).toEqual(['c3'])
		api.expenses.categories.mockResolvedValue([])
	})

	it('can be left without a question while nothing was entered', async () => {
		expect(await canLeave()).toBe(true)
		expect(confirmAction).not.toHaveBeenCalled()
	})

	it('does not drop a line that has a text but no amount', async () => {
		await wrapper.find('.eline__description input').setValue('Papier')
		await click('Save draft')
		expect(api.expenses.create).not.toHaveBeenCalled()
		expect(amounts()).toEqual(['Required'])
		expect(wrapper.text()).toContain('Please check the highlighted fields.')
	})

	it('marks the wrong line although a blank one is above it', async () => {
		await click('Line')
		await wrapper.findAll('.eline__amount input')[1].setValue('5')
		api.expenses.create.mockRejectedValue(new ApiError('Validation failed', 422, 'validation', { 'lines.0.amount': 'Invalid value' }))
		await click('Save draft')
		expect(amounts()).toEqual(['', 'Invalid value'])
		expect(api.expenses.create.mock.lastCall[1].lines).toHaveLength(1)
	})

	it('shows no form when the expense could not be loaded', async () => {
		wrapper.unmount()
		api.expenses.get.mockRejectedValueOnce(new ApiError('No connection', 0))
		wrapper = mount(ExpenseEditor, { props: { companyId: 1, id: 7 } })
		await flushPromises()
		expect(wrapper.text()).toContain('The server could')
		expect(wrapper.find('.expense').exists()).toBe(false)
		expect(wrapper.findAll('button').map((b) => b.text())).not.toContain('Save draft')
		expect(await canLeave()).toBe(true)
	})

	it('waits for a save under way before it is left, and creates the expense only once', async () => {
		let answer
		const running = (method) => method.mockReturnValueOnce(new Promise((resolve, reject) => {
			answer = { resolve, reject }
		}))
		await wrapper.find('.expense__wide input').setValue('Büro AG')
		// Refused: now something would be lost
		running(api.expenses.create)
		await click('Save draft')
		confirmAction.mockResolvedValueOnce(false)
		let left = canLeave()
		await flushPromises()
		expect(confirmAction).not.toHaveBeenCalled()
		answer.reject(new ApiError('No connection', 0))
		expect(await left).toBe(false)
		expect(confirmAction).toHaveBeenCalledTimes(1)

		// Saved: the chosen view is shown, not the new expense
		running(api.expenses.create)
		await click('Save draft')
		left = canLeave()
		await flushPromises()
		const saved = { expense: { id: 7, status: 'draft', supplierName: 'Büro AG' }, lines: [], fileName: null }
		answer.resolve(saved)
		expect(await left).toBe(true)
		expect(wrapper.emitted('open')).toBeUndefined()
		expect(confirmAction).toHaveBeenCalledTimes(1)

		// Still here after all: the same expense is changed
		api.expenses.update.mockResolvedValue(saved)
		await click('Save draft')
		expect(api.expenses.create).toHaveBeenCalledTimes(2)
		expect(api.expenses.update.mock.lastCall.slice(0, 2)).toEqual([1, 7])
		expect(wrapper.emitted('open')).toEqual([[7]])
	})

	it('locks the form while it is saved and asks nothing afterwards', async () => {
		let answer
		api.expenses.create.mockReturnValue(new Promise((resolve) => {
			answer = resolve
		}))
		await wrapper.find('.expense__wide input').setValue('Büro AG')
		await click('Save draft')
		expect(wrapper.find('.expense').attributes('inert')).toBeDefined()
		answer({ expense: { id: 7, status: 'draft', supplierName: 'Büro AG' }, lines: [], fileName: null })
		await flushPromises()
		expect(wrapper.find('.expense').attributes('inert')).toBeUndefined()
		expect(wrapper.emitted('open')).toEqual([[7]])
		expect(await canLeave()).toBe(true)
		expect(confirmAction).not.toHaveBeenCalled()
	})
})
