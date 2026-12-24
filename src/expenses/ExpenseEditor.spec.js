// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ExpenseEditor from './ExpenseEditor.vue'
import { api, ApiError } from '../api.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { expenses: { categories: vi.fn(() => Promise.resolve([])), create: vi.fn(), get: vi.fn(), fileUrl: () => '/file' }, vehicles: { list: vi.fn(() => Promise.resolve([])) } },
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
})
