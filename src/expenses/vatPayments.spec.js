// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, expect, it, vi } from 'vitest'
import VatPaymentDialog from './VatPaymentDialog.vue'
import { api } from '../api.js'
import { mayCountInYearBefore, periodOptions, vatPaymentToForm } from './vatPayments.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { vatPayments: { create: vi.fn(), update: vi.fn() } },
}))

beforeEach(() => api.vatPayments.create.mockReset().mockResolvedValue({}))

it.each([
	['2027-01-08', 2026, '12', true],
	['2027-01-08', 2026, '11', true],
	['2027-01-12', 2026, 'Q4', true],
	['2027-01-08', 2026, '10', false],
	['2027-01-08', 2026, 'year', false],
	['2027-02-10', 2026, '12', false],
	['2026-01-08', 2026, '12', false],
])('payment on %s for %s/%s: year to be chosen %s', (paidOn, vatYear, period, expected) => {
	expect(mayCountInYearBefore({ paidOn, vatYear, period })).toBe(expected)
})

it('offers the special prepayment only in Germany', () => {
	expect(periodOptions('DE').some((o) => o.value === 'special')).toBe(true)
	expect(periodOptions('AT').some((o) => o.value === 'special')).toBe(false)
})

it('shows a refund as a positive amount', () => {
	expect(vatPaymentToForm({ paidOn: '2026-05-01', amount: -12050, vatYear: 2026, period: '03', countYear: 2026, note: null }))
		.toMatchObject({ refund: true, note: '' })
})

/**
 * @param {object} props dialog props
 * @param {object} values form values
 */
async function save(props, values) {
	const wrapper = mount(VatPaymentDialog, { props: { companyId: 1, year: 2026, country: 'DE', ...props }, shallow: true, global: { renderStubDefaultSlot: true } })
	const vm = wrapper.vm.$.setupState
	Object.assign(vm.form, { amount: '100', paidOn: '2027-01-08', period: '12', ...values })
	await vm.save()
	await flushPromises()
	return wrapper
}

it('leaves the year open until the user has chosen it, where it changes the profit', async () => {
	const wrapper = await save({}, {})
	expect(wrapper.html()).toContain('In which year does this payment count')
	expect(api.vatPayments.create.mock.calls[0][1].countYear).toBeNull()
})

it('does not ask for the year where the payment changes no profit', async () => {
	const wrapper = await save({ country: 'AT' }, {})
	expect(wrapper.html()).not.toContain('In which year does this payment count')
	expect(api.vatPayments.create.mock.calls[0][1].countYear).toBe(2027)
})
