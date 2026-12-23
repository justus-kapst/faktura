// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DocumentList from './DocumentList.vue'
import { api } from '../api.js'
import { localToday } from '../documents.js'

vi.mock('../api.js', () => ({
	api: {
		documents: { list: vi.fn(), pdfUrl: () => '/pdf' },
		companies: { smallBusiness: vi.fn(() => Promise.resolve({ status: null })) },
	},
	errorText: (e) => e.message,
}))

enableAutoUnmount(afterEach)

const year = Number(localToday().slice(0, 4))
const invoice = (data) => ({ id: 1, type: 'invoice', status: 'final', number: 'RE-1', grossTotal: 10000, netTotal: 10000, paidTotal: 0, paymentStatus: 'open', currency: 'EUR', issueDate: year + '-01-01', dueDate: '2999-01-01', ...data })
const lastYear = invoice({ id: 2, number: 'RE-OLD', grossTotal: 50000, issueDate: (year - 1) + '-12-01', dueDate: (year - 1) + '-12-15' })

describe('DocumentList', () => {
	beforeEach(() => vi.clearAllMocks())

	it('counts open and overdue invoices of all years, the list follows the year', async () => {
		api.documents.list.mockResolvedValue([invoice(), lastYear])
		const wrapper = mount(DocumentList, { props: { companyId: 1, kind: 'invoices' } })
		await flushPromises()
		expect(wrapper.findAll('.kpi strong').map((k) => k.text().replace(',', '.'))).toEqual(['600.00 EUR', '500.00 EUR', '100.00 EUR'])
		expect(wrapper.text()).toContain('Open, all years')
		expect(wrapper.find('tbody').text()).not.toContain('RE-OLD')
		const overdue = wrapper.findAll('.chip').find((c) => c.text().startsWith('Past due'))
		expect(overdue.find('.chip__count').text()).toBe('1')
		await overdue.trigger('click')
		expect(wrapper.find('tbody').text()).toContain('RE-OLD')
		expect(wrapper.text()).toContain('Invoices of all years are shown here')
	})

	it('does not show invoices that arrive late under "Quotes"', async () => {
		const answers = {}
		api.documents.list.mockImplementation((id, type) => new Promise((resolve) => {
			answers[type] = resolve
		}))
		const wrapper = mount(DocumentList, { props: { companyId: 1, kind: 'invoices' } })
		await wrapper.setProps({ kind: 'quotes' })
		answers.quote([])
		answers['invoice,credit_note']([invoice()])
		await flushPromises()
		expect(wrapper.text()).toContain('No quotes yet')
		expect(wrapper.text()).not.toContain('RE-1')
	})
})
