// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, expect, it, vi } from 'vitest'
import CashBasisReport from './CashBasisReport.vue'
import VatReturnReport from './VatReturnReport.vue'
import { api, ApiError } from '../api.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { cashBasis: { year: vi.fn(), pdfUrl: () => '', csvUrl: () => '' }, vatReturn: vi.fn(), chooseVatMonth: vi.fn() },
}))

const reports = [
	['cash-basis summary', CashBasisReport, api.cashBasis.year],
	['VAT return', VatReturnReport, api.vatReturn],
]
let answers

beforeEach(() => {
	answers = []
	for (const [, , call] of reports) {
		call.mockReset()
		call.mockImplementation(() => new Promise((resolve, reject) => {
			answers.push({ resolve, reject })
		}))
	}
})

/** @param {object} component report */
async function openAndChangeYear(component) {
	const wrapper = mount(component, { props: { companyId: 1 }, shallow: true })
	wrapper.findComponent({ name: 'NcSelect' }).vm.$emit('update:modelValue', 2020)
	await flushPromises()
	expect(answers).toHaveLength(2)
	return wrapper
}

it.each(reports)('%s: a late answer about another year is ignored', async (name, component) => {
	const wrapper = await openAndChangeYear(component)
	answers[0].reject(new ApiError('Late failure', 500, 'x', {}, [], { message: 'Late failure' }))
	await flushPromises()
	expect(wrapper.html()).not.toContain('Late failure')
	expect(wrapper.findComponent({ name: 'NcLoadingIcon' }).exists()).toBe(true)
	answers[1].reject(new ApiError('Right one', 500, 'x', {}, [], { message: 'Right one' }))
	await flushPromises()
	expect(wrapper.html()).toContain('Right one')
})

it.each(reports)('%s: shows the figures of the year chosen last', async (name, component) => {
	const wrapper = await openAndChangeYear(component)
	const last = { year: 2020 }
	// Only what is kept matters here, not how it is drawn
	const report = wrapper.vm.$.setupState
	answers[0].resolve({ year: 1999 })
	await flushPromises()
	expect(report.report).toBeNull()
	wrapper.unmount()
	answers[1].resolve(last)
	await flushPromises()
	expect(report.report).toEqual(last)
})

it('VAT return: suggests the month of the payment for a down payment without an official rule', async () => {
	vi.useFakeTimers({ now: new Date('2026-12-10T12:00:00'), toFake: ['Date'] })
	const down = { id: 7, number: 'AR-1', issuedOn: '2026-09-10', paidOn: '2026-10-05', finalOn: '2026-11-20', paid: true, month: '2026-10', chosen: false, base: 30000, field: '011' }
	const wrapper = mount(VatReturnReport, { props: { companyId: 1 }, shallow: true, global: { renderStubDefaultSlot: true } })
	const report = (choices) => ({ form: 'U 30', fields: [], unreported: [], vat: 0, inputVat: 0, payable: 0, year: 2026, downPayments: { waiting: [], choices } })
	answers[0].resolve(report([down, { ...down, id: 8, number: 'AR-2', paid: false, month: null, finalOn: null }]))
	await flushPromises()

	expect(wrapper.html()).toContain('on exports (KZ 011)')
	expect(wrapper.html()).toContain('Not paid in full yet')
	const month = wrapper.findAllComponents('.vat-return__month')
	expect(month).toHaveLength(1)
	expect(month[0].props('modelValue')).toBe('2026-10')
	const options = month[0].props('options')
	expect(options.map((o) => o.value)).toEqual(['2026-09', '2026-10', '2026-11', '2026-12'])
	expect(options[1].label).toContain('(payment)')
	expect(options[2].label).toContain('(final invoice)')

	api.chooseVatMonth.mockResolvedValue({})
	month[0].vm.$emit('update:modelValue', '2026-11')
	await flushPromises()
	expect(api.chooseVatMonth).toHaveBeenCalledWith(1, 7, '2026-11')
	expect(answers).toHaveLength(2)
	vi.useRealTimers()
})

it('VAT return: shows what is left of the year after the recorded payments', async () => {
	const wrapper = mount(VatReturnReport, { props: { companyId: 1 }, shallow: true, global: { renderStubDefaultSlot: true } })
	answers[0].resolve({ form: 'U 1', year: 2025, to: '2025-12-31', fields: [], unreported: [], payable: 50000, currency: 'EUR', earlierYears: [{ document: 'GS-1', date: '2025-01-10', base: -10000, tax: -2000 }], annual: { country: 'AT', advance: 60000, final: 0, open: -10000, recorded: 4 } })
	await flushPromises()
	expect(wrapper.html()).toContain('Annual VAT return (U 1)')
	expect(wrapper.html()).toContain('Refund to expect')
	expect(wrapper.html()).toContain('GS-1')
	expect(wrapper.html()).not.toContain('The year is not over yet')
	expect(wrapper.html()).not.toContain('USt 2 A')
})

it('VAT return: lists credit notes that wait for the refund', async () => {
	const wrapper = mount(VatReturnReport, { props: { companyId: 1 }, global: { stubs: { NcSelect: true, VatPayments: true } } })
	answers[0].resolve({ form: 'UStVA', year: 2025, fields: [], unreported: [], currency: 'EUR', drafts: { count: 0, gross: 0 }, pendingRefunds: [{ number: 'GS-1', date: '2025-02-05', amount: 79000 }] })
	await flushPromises()
	expect(wrapper.text()).toMatch(/GS-1 · .*790.* not paid back by the end of the period/)
})

it('VAT return: names the invoices whose figures an update changed', async () => {
	const wrapper = mount(VatReturnReport, { props: { companyId: 1 }, global: { stubs: { NcSelect: true, VatPayments: true } } })
	const changed = { since: 1798200000, documents: [{ invoice: 'RE-1', creditNotes: ['GS-1', 'GS-2'] }] }
	answers[0].resolve({ form: 'U 30', year: 2025, fields: [], unreported: [], currency: 'EUR', drafts: { count: 0, gross: 0 }, changed })
	await flushPromises()
	expect(wrapper.text()).toContain('RE-1 · GS-1 · GS-2')
	expect(wrapper.text()).toContain('Since version 0.13')
})

it('VAT return: shows 0 where credit notes are higher than the turnover, and says why', async () => {
	const wrapper = mount(VatReturnReport, { props: { companyId: 1 }, global: { stubs: { NcSelect: true, VatPayments: true } } })
	const fields = [{ key: '000', label: 'KZ 000', base: 0, tax: 0, cut: 0 }, { key: '016', label: 'KZ 016', base: 0, tax: 0, cut: -25000 }, { key: '095', label: 'KZ 095', base: 0, tax: 0 }]
	answers[0].resolve({ form: 'U 30', year: 2025, fields, unreported: [], currency: 'EUR', drafts: { count: 0, gross: 0 }, payableField: '095' })
	await flushPromises()
	expect(wrapper.text()).toMatch(/so enter 0.*KZ 016: .*250/)
	const rows = wrapper.findAll('tbody tr').map((tr) => tr.findAll('td').map((td) => td.text().replace(/[^\d.,]/g, '')).slice(1))
	expect(rows.map((r) => r.map((v) => v !== ''))).toEqual([[true, false], [true, false], [false, true]])
})

it('VAT return: names the assets whose input tax is corrected, and those left to the user', async () => {
	const wrapper = mount(VatReturnReport, { props: { companyId: 1 }, global: { stubs: { NcSelect: true, VatPayments: true } } })
	const assets = [
		{ asset: 'Laptop', tax: 60000, amount: 12000, reason: 'change' },
		{ asset: 'Regal', tax: 50000, amount: -30000, reason: 'supply' },
		{ asset: 'Tisch', tax: null, amount: null, reason: 'unknown_tax' },
	]
	answers[0].resolve({ form: 'U 1', year: 2026, fields: [], unreported: [], currency: 'EUR', drafts: { count: 0, gross: 0 }, inputTaxCorrections: { country: 'AT', assets, amount: -18000, stock: 'vat' } })
	await flushPromises()
	const text = wrapper.text()
	expect(text).toMatch(/Laptop · .*120.* deducted in addition · of .*600/)
	expect(text).toMatch(/Regal · .*300.* to pay back .* the rest at once/)
	expect(text).toContain('Tisch: the VAT on the purchase is not known')
	expect(text).toContain('§ 12 Abs. 11 UStG, KZ 063')
	expect(text).not.toContain('§ 15a')
})
