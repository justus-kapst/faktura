// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import OverviewView from './OverviewView.vue'
import { api } from '../api.js'

vi.mock('../api.js', () => ({
	api: {
		documents: { list: () => Promise.resolve([]) },
		dunning: { overdue: () => Promise.reject(new Error('x')) },
		bank: { entries: () => Promise.reject(new Error('x')) },
		companies: { smallBusiness: vi.fn(() => Promise.resolve({ status: null })) },
		expenses: { unpaid: vi.fn(() => Promise.resolve([])) },
		cashBook: { income: () => Promise.resolve({}) },
	},
	errorText: (e) => e.message,
}))

it('does not call it "Nothing overdue" when the list could not be loaded', async () => {
	const text = mount(OverviewView, { props: { companyId: 1 } })
	await flushPromises()
	expect(text.text()).toContain('Not everything could be loaded')
	expect(text.text()).not.toContain('Nothing overdue.')
	expect(text.text()).not.toContain('All assigned')
	expect(text.text()).toContain('No drafts.')
})

it('warns about the small business limit', async () => {
	api.companies.smallBusiness.mockResolvedValueOnce({ status: { year: 2027, turnover: 0, previousTurnover: 5600000, limit: 6050000, previousLimit: 5500000, level: 'exceeded', exceeded: 'previous' } })
	const wrapper = mount(OverviewView, { props: { companyId: 1 } })
	await flushPromises()
	expect(wrapper.text()).toContain('The turnover of 2026')
})

it('names payments without VAT after the small business limit was exceeded', async () => {
	api.companies.smallBusiness.mockResolvedValueOnce({ status: null, untaxed: [{ number: 'RE-7', date: '2026-09-01', amount: 500000 }] })
	const wrapper = mount(OverviewView, { props: { companyId: 1 } })
	await flushPromises()
	expect(wrapper.text()).toMatch(/RE-7 · .*5.?000/)
	expect(wrapper.text()).toContain('UStAE 19.7')
})

it('lists supplier invoices that are still to pay', async () => {
	api.expenses.unpaid.mockResolvedValueOnce([
		{ id: 5, supplierName: 'Druck GmbH', receiptNumber: 'D-1', grossTotal: 12000, currency: 'EUR', dueOn: '2020-01-31' },
		{ id: 6, supplierName: 'Papier GmbH', number: 'AB-2', grossTotal: 3000, currency: 'EUR', dueOn: null },
	])
	const wrapper = mount(OverviewView, { props: { companyId: 1 } })
	await flushPromises()
	const section = wrapper.findAll('section').find((s) => s.text().includes('Still to pay'))
	expect(section.findAll('li')).toHaveLength(2)
	expect(section.find('.list__meta--alert').exists()).toBe(true)
	expect(section.text().replaceAll(',', '.')).toContain('150.00')
	await section.find('a').trigger('click')
	expect(wrapper.emitted('go')).toEqual([['expenses', 5]])
})
