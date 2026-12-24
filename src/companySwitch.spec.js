// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import App from './App.vue'
import { api } from './api.js'
import { confirmAction } from './confirm.js'
import { state } from './store.js'

vi.mock('./api.js', async (original) => {
	// every method answers with an empty list unless the test says otherwise
	const group = () => new Proxy({}, { get: (t, k) => (t[k] ??= vi.fn(() => Promise.resolve([]))) })
	return { ...await original(), api: new Proxy({}, { get: (t, k) => (t[k] ??= group()) }) }
})

vi.mock('./confirm.js', () => ({ confirmAction: vi.fn(() => Promise.resolve(false)) }))

enableAutoUnmount(afterEach)

const options = (rate) => ({ vatRates: [{ key: 'standard', rate, category: 'S', label: rate + ' %' }], units: { C62: 'Stk.' } })
const draft = { id: 5, type: 'invoice', status: 'draft', currency: 'EUR', title: 'Web', customerId: 3, lines: [], language: 'de' }

/** @param {string} hash route to start with, in company 1 */
async function openApp(hash) {
	window.location.hash = hash
	const wrapper = mount(App, { global: { stubs: { NcContent: { template: '<div><slot /></div>' } } } })
	await flushPromises()
	return wrapper
}

/**
 * Chooses company 2 in the navigation
 *
 * @param {import('@vue/test-utils').VueWrapper} wrapper the app
 */
async function chooseSecond(wrapper) {
	wrapper.findAllComponents({ name: 'NcSelect' }).find((s) => s.props('inputLabel') === 'Company').vm.$emit('update:modelValue', state.companies[1])
	await flushPromises()
}

describe('leaving a view', () => {
	beforeEach(() => {
		vi.clearAllMocks()
		window.localStorage.clear()
		state.companyId = null
		api.companies.list.mockResolvedValue([1, 2].map((id) => ({ id, name: 'Firma ' + id, countryCode: 'DE', currency: 'EUR', role: 'owner' })))
		api.companies.options.mockResolvedValue(options('19'))
		api.documents.get.mockResolvedValue(draft)
		api.documents.update.mockResolvedValue(draft)
	})

	it('loads the settings of the new company', async () => {
		api.dunning.settings.mockImplementation((id) => Promise.resolve({ interestRate: 'rate-of-' + id, levels: [{ name: 'L', days: 7, fee: '0', deadlineDays: 7, text: '' }], auto: { mode: 'off', maxLevel: 0, hour: 9 } }))
		const wrapper = await openApp('#/settings/dunning')
		await chooseSecond(wrapper)
		await wrapper.findAll('button').find((b) => b.text().includes('Save reminder settings')).trigger('click')
		await flushPromises()
		expect(api.dunning.updateSettings).toHaveBeenCalledWith(2, expect.objectContaining({ interestRate: 'rate-of-2' }))
	})

	it('saves the open draft in its own company and shows the list of the new one', async () => {
		const wrapper = await openApp('#/invoices/5')
		await wrapper.find('input.doc__title').setValue('Website')
		await chooseSecond(wrapper)
		expect(api.documents.update.mock.calls.map((c) => [c[0], c[1], c[2].title])).toEqual([[1, 5, 'Website']])
		expect(state.companyId).toBe(2)
		expect(window.location.hash).toBe('#/invoices')
		expect(wrapper.find('.document-list').exists()).toBe(true)
		expect(api.documents.get).not.toHaveBeenCalledWith(2, expect.anything())
	})

	it('takes a new expense with what was typed to the new company', async () => {
		const wrapper = await openApp('#/expenses/new')
		await wrapper.find('.expense__wide input').setValue('Büro AG')
		await chooseSecond(wrapper)
		expect(confirmAction).not.toHaveBeenCalled()
		expect(state.companyId).toBe(2)
		expect(window.location.hash).toBe('#/expenses/new')
		expect(wrapper.find('.expense__wide input').element.value).toBe('Büro AG')
		expect(api.expenses.categories).toHaveBeenLastCalledWith(2)
	})

	it('asks about a new expense when the user may only read in the new company', async () => {
		const wrapper = await openApp('#/expenses/new')
		state.companies[1].role = 'viewer'
		await wrapper.find('.expense__wide input').setValue('Büro AG')
		await chooseSecond(wrapper)
		expect(confirmAction).toHaveBeenCalledTimes(1)
		expect(state.companyId).toBe(1)
	})

	it('does not open an expense of the old company that was still being saved', async () => {
		const wrapper = await openApp('#/expenses/new')
		await wrapper.find('.expense__wide input').setValue('Büro AG')
		let answer
		api.expenses.create.mockReturnValueOnce(new Promise((resolve) => {
			answer = resolve
		}))
		await wrapper.findAll('button').find((b) => b.text() === 'Save draft').trigger('click')
		await chooseSecond(wrapper)
		answer({ expense: { id: 7, status: 'draft', supplierName: 'Büro AG' }, lines: [], fileName: null })
		await flushPromises()
		await vi.waitFor(() => expect(window.location.hash).toBe('#/expenses'))
		expect(api.expenses.get).not.toHaveBeenCalled()
		expect(confirmAction).not.toHaveBeenCalled()
	})

	it('stays when the open draft cannot be saved', async () => {
		const wrapper = await openApp('#/invoices/5')
		api.documents.update.mockRejectedValue(new Error('No connection'))
		await wrapper.find('input.doc__title').setValue('Website')
		await chooseSecond(wrapper)
		expect(state.companyId).toBe(1)
		expect(wrapper.find('input.doc__title').element.value).toBe('Website')
		expect(wrapper.find('.vs__selected').text()).toContain('Firma 1')
	})

	it('asks before an expense is lost, also with the back button of the browser', async () => {
		const wrapper = await openApp('#/expenses/new')
		await wrapper.find('.expense__wide input').setValue('Büro AG')
		confirmAction.mockResolvedValue(false)
		await wrapper.find('a[href="#/customers"]').trigger('click')
		await flushPromises()
		expect(wrapper.find('.expense__wide input').element.value).toBe('Büro AG')

		window.location.hash = '#/articles'
		await vi.waitFor(() => expect(confirmAction).toHaveBeenCalledTimes(2))
		await flushPromises()
		expect(window.location.hash).toBe('#/expenses/new')
		expect(wrapper.find('.expense__wide input').element.value).toBe('Büro AG')

		confirmAction.mockResolvedValue(true)
		await wrapper.find('a[href="#/customers"]').trigger('click')
		await flushPromises()
		expect(wrapper.find('.expense-editor').exists()).toBe(false)
	})
})
