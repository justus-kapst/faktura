// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import CsvImportDialog from './CsvImportDialog.vue'
import { confirmAction } from '../confirm.js'
import { canLeave } from '../store.js'

vi.mock('../confirm.js', () => ({ confirmAction: vi.fn(() => Promise.resolve(false)) }))

it('asks before it is left with a file', async () => {
	const wrapper = mount(CsvImportDialog, {
		props: { kind: 'customers', options: {}, send: vi.fn(() => Promise.resolve({ rows: [] })) },
		global: { stubs: { NcDialog: { template: '<div><slot /></div>' } } },
	})
	expect(await canLeave()).toBe(true)
	window.dispatchEvent(new Event('pointerdown'))
	const { buffer } = new TextEncoder().encode('Name\nMuster')
	await wrapper.vm.$.setupState.onFile({ target: { files: [{ name: 'kunden.csv', arrayBuffer: async () => buffer }] } })
	await flushPromises()
	expect(await canLeave()).toBe(false)
	expect(confirmAction).toHaveBeenCalledTimes(1)
	wrapper.unmount()
})

it('is not locked by a check that is outdated, and waits only for the import', async () => {
	let answer
	const send = vi.fn(() => new Promise((resolve) => {
		answer = resolve
	}))
	const wrapper = mount(CsvImportDialog, {
		props: { kind: 'customers', options: {}, send },
		global: { stubs: { NcDialog: { template: '<div><slot /></div>' } } },
	})
	window.dispatchEvent(new Event('pointerdown'))
	const { buffer } = new TextEncoder().encode('Name\nMuster')
	const dialog = wrapper.vm.$.setupState
	const loaded = dialog.onFile({ target: { files: [{ name: 'kunden.csv', arrayBuffer: async () => buffer }] } })
	await flushPromises()
	expect(send).toHaveBeenCalledOnce()
	// While it is checked: nothing is stored, so it asks right away
	expect(dialog.busy).toBe(true)
	expect(await canLeave()).toBe(false)

	for (const key of Object.keys(dialog.mapping)) {
		dialog.mapping[key] = null
	}
	await dialog.check()
	answer({ rows: [] })
	await loaded
	await flushPromises()
	expect(dialog.busy).toBe(false)
	wrapper.unmount()
})
