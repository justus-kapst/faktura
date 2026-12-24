// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import DocumentSettings from './DocumentSettings.vue'
import { api } from '../api.js'
import { confirmAction } from '../confirm.js'
import { canLeave } from '../store.js'

vi.mock('../confirm.js', () => ({ confirmAction: vi.fn(() => Promise.resolve(false)) }))
vi.mock('../api.js', async (original) => ({ ...await original(), api: { companies: { documentSettings: vi.fn(), updateDocumentSettings: vi.fn() } } }))

it('asks before numbers and texts are left that are not saved', async () => {
	const settings = { numberRanges: [{ type: 'invoice', pattern: '{NNNN}', next: 1 }], paymentTermsDays: 14, texts: {}, mailExamples: {} }
	let answer
	api.companies.documentSettings.mockReturnValue(new Promise((resolve) => {
		answer = resolve
	}))
	const wrapper = mount(DocumentSettings, { props: { company: { id: 1 }, canEdit: true } })
	// a click while the settings are still loading
	window.dispatchEvent(new Event('pointerdown'))
	answer(settings)
	await flushPromises()
	expect(await canLeave()).toBe(true)

	await wrapper.findAll('input')[1].setValue('500')
	expect(await canLeave()).toBe(false)
	expect(confirmAction).toHaveBeenCalledTimes(1)

	// the server may answer with other values than were typed
	api.companies.updateDocumentSettings.mockResolvedValue({ ...settings, paymentTermsDays: 30 })
	await wrapper.find('form').trigger('submit')
	await flushPromises()
	expect(await canLeave()).toBe(true)
	expect(confirmAction).toHaveBeenCalledTimes(1)
	wrapper.unmount()
})
