// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount, shallowMount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import App from './App.vue'
import { api } from './api.js'
import { state } from './store.js'

vi.mock('./api.js', () => ({
	api: {
		companies: { list: vi.fn(), options: vi.fn(), smallBusiness: vi.fn(() => Promise.resolve({ status: null })) },
		customers: { list: vi.fn() },
		articles: { list: vi.fn() },
		documents: { list: vi.fn(), pdfUrl: () => '/pdf' },
		dunning: { overdue: vi.fn(() => Promise.resolve([])) },
		bank: { entries: vi.fn(() => Promise.resolve([])) },
		cashBook: { income: vi.fn(() => Promise.resolve({})) },
		cashBasis: { year: vi.fn(() => Promise.resolve({ entries: [], expenseTotal: 0, profit: 0 })) },
		fixedCosts: { missing: vi.fn(() => Promise.resolve([])) },
		expenses: { unpaid: vi.fn(() => Promise.resolve([])) },
	},
}))

// NcContent needs the full Nextcloud page layout; render its slot only
const mountApp = () => mount(App, { global: { stubs: { NcContent: { template: '<div><slot /></div>' } } } })

enableAutoUnmount(afterEach)

describe('App', () => {
	beforeEach(() => {
		state.companyId = null
		window.location.hash = ''
	})

	it('asks to set up a company first', async () => {
		api.companies.list.mockResolvedValue([])
		const wrapper = mountApp()
		await flushPromises()
		expect(wrapper.text()).toContain('Set up your own company')
		expect(wrapper.text()).not.toContain('Invoices')
		expect(wrapper.text()).not.toContain('Company settings')
		const cashBook = wrapper.findAllComponents({ name: 'NcCheckboxRadioSwitch' }).find((c) => c.text().includes('Use the cash book'))
		expect(cashBook.props('modelValue')).toBe(true)
	})

	it.each([[true], [false]])('shows the cash book only to companies that use it (%s)', async (cashBook) => {
		api.companies.list.mockResolvedValue([{ id: 7, name: 'Muster IT', countryCode: 'AT', currency: 'EUR', role: 'owner', cashBook }])
		api.companies.options.mockResolvedValue({ vatRates: [], units: {} })
		api.documents.list.mockResolvedValue([])
		const wrapper = mountApp()
		await flushPromises()
		expect(wrapper.text()).toContain('Direct debits')
		expect(wrapper.text().includes('Cash book')).toBe(cashBook)
	})

	it('shows the customer list of the selected company', async () => {
		api.companies.list.mockResolvedValue([{ id: 7, name: 'Muster IT', countryCode: 'AT', currency: 'EUR', role: 'owner' }])
		api.companies.options.mockResolvedValue({ vatRates: [], units: {} })
		window.location.hash = '#/customers'
		api.customers.list.mockResolvedValue([{ id: 1, customerNumber: 'K-00001', name: 'Beispiel GmbH', postalCode: '1010', city: 'Wien', countryCode: 'AT' }])
		const wrapper = mountApp()
		await flushPromises()
		expect(api.customers.list).toHaveBeenCalledWith(7, undefined, false)
		expect(wrapper.text()).toContain('Beispiel GmbH')
		expect(wrapper.text()).toContain('1010 Wien')
	})

	it('opens the bank view for a transaction, not a document with its number', async () => {
		api.companies.list.mockResolvedValue([{ id: 7, name: 'Muster IT', countryCode: 'AT', currency: 'EUR', role: 'owner' }])
		api.companies.options.mockResolvedValue({ vatRates: [], units: {} })
		window.location.hash = '#/bank/5'
		const wrapper = shallowMount(App, { global: { stubs: { NcContent: { template: '<div><slot /></div>' }, NcAppContent: { template: '<div><slot /></div>' } } } })
		await flushPromises()
		expect(wrapper.findComponent({ name: 'DocumentEditor' }).exists()).toBe(false)
		expect(wrapper.findComponent({ name: 'BankImport' }).props('entryId')).toBe(5)
	})

	it('shows how many invoices are overdue right away', async () => {
		api.companies.list.mockResolvedValue([{ id: 7, name: 'Muster IT', countryCode: 'AT', currency: 'EUR', role: 'owner' }])
		api.companies.options.mockResolvedValue({ vatRates: [], units: {} })
		api.documents.list.mockResolvedValue([])
		api.dunning.overdue.mockResolvedValue([{ documentId: 1, openAmount: 100 }, { documentId: 2, openAmount: 100 }])
		const wrapper = mountApp()
		await flushPromises()
		expect(wrapper.findAllComponents({ name: 'NcCounterBubble' }).map((c) => c.props('count'))).toEqual([2])
		api.dunning.overdue.mockResolvedValue([])
	})

	it('starts with the overview', async () => {
		api.companies.list.mockResolvedValue([{ id: 7, name: 'Muster IT', countryCode: 'AT', currency: 'EUR', role: 'owner' }])
		api.companies.options.mockResolvedValue({ vatRates: [], units: {} })
		api.documents.list.mockResolvedValue([])
		const wrapper = mountApp()
		await flushPromises()
		expect(wrapper.text()).toContain('Overview')
		expect(wrapper.text()).toContain('Bank transactions to assign')
		expect(api.documents.list).toHaveBeenCalledWith(7, 'quote,order_confirmation,delivery_note')
	})

	it('lists invoices', async () => {
		window.location.hash = '#/invoices'
		api.companies.list.mockResolvedValue([{ id: 7, name: 'Muster IT', countryCode: 'AT', currency: 'EUR', role: 'owner' }])
		api.companies.options.mockResolvedValue({ vatRates: [], units: {} })
		api.documents.list.mockResolvedValue([{ id: 3, type: 'invoice', status: 'final', number: 'RE-2026-0001', customerName: 'Beispiel GmbH', issueDate: '2026-12-09', dueDate: '2026-12-23', grossTotal: 198000, netTotal: 165000, paidTotal: 0, paymentStatus: 'open', currency: 'EUR' }])
		const wrapper = mountApp()
		await flushPromises()
		expect(api.documents.list).toHaveBeenCalledWith(7, 'invoice,credit_note')
		expect(wrapper.text()).toContain('RE-2026-0001')
		expect(wrapper.text()).toContain('Company settings')
		expect(wrapper.text()).toMatch(/1[.,]980[.,]00 EUR/)
		// grouped navigation
		expect(wrapper.text()).toContain('Bookkeeping')
	})
})
