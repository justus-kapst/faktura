// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { showError } from '@nextcloud/dialogs'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import PaymentPanel from './PaymentPanel.vue'
import { api, ApiError } from '../api.js'

vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../api.js', async (original) => ({
	...await original(),
	api: {
		payments: { list: vi.fn(), create: vi.fn() },
		dunning: { history: vi.fn(() => Promise.resolve([])) },
		bank: { accounts: vi.fn(() => Promise.resolve([])) },
	},
}))

enableAutoUnmount(afterEach)

const open = { payments: [], paidTotal: 0, paymentStatus: 'open', openAmount: 200000 }
let wrapper

/** @param {string} amount typed amount */
async function pay(amount) {
	await wrapper.find('.payments__form input').setValue(amount)
	await wrapper.find('.payments__form').trigger('submit')
	await flushPromises()
}

beforeEach(async () => {
	vi.clearAllMocks()
	api.payments.list.mockResolvedValue(open)
	wrapper = mount(PaymentPanel, { props: { companyId: 1, document: { id: 5, type: 'invoice', number: 'RE-1', currency: 'EUR', grossTotal: 200000 } } })
	await flushPromises()
})

it('says that the payment may be recorded when the answer got lost, and loads the list', async () => {
	api.payments.create.mockRejectedValueOnce(new ApiError('No connection', 0))
	await pay('10')
	expect(showError).toHaveBeenCalledWith(expect.stringContaining('may have been recorded already'))
	expect(api.payments.list).toHaveBeenCalledTimes(3)
})
