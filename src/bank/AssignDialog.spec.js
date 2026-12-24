// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import AssignDialog from './AssignDialog.vue'
import { api } from '../api.js'
import { confirmAction } from '../confirm.js'
import { canLeave } from '../store.js'

vi.mock('../confirm.js', () => ({ confirmAction: vi.fn(() => Promise.resolve(false)) }))
vi.mock('../api.js', async (original) => ({ ...await original(), api: { bank: { openDocuments: vi.fn() } } }))

enableAutoUnmount(afterEach)

let wrapper
beforeEach(async () => {
	let answer
	api.bank.openDocuments.mockReturnValue(new Promise((resolve) => {
		answer = resolve
	}))
	wrapper = mount(AssignDialog, {
		props: { companyId: 1, entry: { id: 1, amount: 200000, currency: 'EUR' }, initial: [{ documentId: 4, amount: 200000 }] },
		global: { stubs: { NcDialog: { template: '<div><slot /></div>' } } },
	})
	// a click while the documents are still loading
	window.dispatchEvent(new Event('pointerdown'))
	answer([{ id: 4, number: 'R1', customerName: 'A', type: 'invoice', openAmount: 200000, currency: 'EUR' }])
	await flushPromises()
})

it('asks before it is left only when something was entered', async () => {
	expect(await canLeave()).toBe(true)
	expect(confirmAction).not.toHaveBeenCalled()
	await wrapper.find('.assign__row input[inputmode="decimal"]').setValue('5')
	expect(await canLeave()).toBe(false)
})
