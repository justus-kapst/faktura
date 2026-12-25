// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, shallowMount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import RecurringList from './RecurringList.vue'
import { api } from '../api.js'

vi.mock('../api.js', async (original) => ({ ...await original(), api: { recurring: { list: vi.fn() }, customers: { list: vi.fn() } } }))

it('names missing data in words of the app', async () => {
	api.recurring.list.mockResolvedValue([{ id: 1, active: true, nextDate: '2027-02-01', mode: 'finalize', frequency: 'monthly', template: { id: 2, customerId: 3, grossTotal: 12000, currency: 'EUR' }, errors: ['Missing data: buyer.street, buyer.postal_code', 'Not completed'] }])
	api.customers.list.mockResolvedValue([])
	const wrapper = shallowMount(RecurringList, { props: { companyId: 1 } })
	await flushPromises()
	expect(wrapper.findAll('.recurring-list__error').map((e) => e.text())).toEqual(['Before finalizing, please add: street of the customer, postal code of the customer.', 'Not completed'])
})
