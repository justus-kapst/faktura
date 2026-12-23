// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import MandateDialog from './MandateDialog.vue'
import { api } from '../api.js'

vi.mock('../api.js', () => ({
	api: { customers: { list: vi.fn() }, sepa: { createMandate: vi.fn(() => Promise.resolve({})) } },
	errorText: (e) => e.message,
}))

const first = { id: 1, name: 'Kunde A', kind: 'business', bankAccounts: [{ iban: 'DE89370400440532013000', holder: 'Kunde A' }] }
const second = { id: 2, name: 'Kunde B', kind: 'business', bankAccounts: [{ iban: 'DE02120300000000202051', holder: 'Kunde B' }] }
const withoutAccount = { id: 3, name: 'Kunde C', kind: 'business', bankAccounts: [] }

describe('MandateDialog', () => {
	let wrapper
	beforeEach(async () => {
		vi.clearAllMocks()
		api.customers.list.mockResolvedValue([first, second, withoutAccount])
		wrapper = mount(MandateDialog, { props: { companyId: 1 }, global: { stubs: { AppDialog: { props: ['buttons'], template: '<div><slot /></div>' } } } })
		await flushPromises()
	})

	/** @param {object} customer chosen customer */
	async function choose(customer) {
		wrapper.findAllComponents({ name: 'NcSelect' })[0].vm.$emit('update:modelValue', customer)
		await flushPromises()
	}

	/** @return {Promise<object>} what is sent */
	async function saved() {
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		return api.sepa.createMandate.mock.calls.at(-1)[1]
	}

	it('takes name and account of the customer chosen last', async () => {
		await choose(first)
		await choose(second)
		expect(await saved()).toMatchObject({ customerId: 2, debtorName: 'Kunde B', debtorIban: 'DE02 1203 0000 0000 2020 51', saveAccount: false })
	})

	it('leaves no account of the previous customer when the new one has none', async () => {
		await choose(first)
		await choose(withoutAccount)
		expect(await saved()).toMatchObject({ customerId: 3, debtorName: 'Kunde C', debtorIban: '' })
	})

	it('keeps an IBAN typed before the customer was chosen', async () => {
		await wrapper.findAll('input').find((i) => i.element.value === '' && i.element.type === 'text' && wrapper.find(`label[for="${i.element.id}"]`).text() === 'IBAN').setValue('AT611904300234573201')
		await choose(first)
		expect(await saved()).toMatchObject({ debtorName: 'Kunde A', debtorIban: 'AT611904300234573201' })
	})
})
