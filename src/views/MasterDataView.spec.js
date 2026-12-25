// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import MasterDataView from './MasterDataView.vue'
import { state } from '../store.js'

vi.mock('@nextcloud/vue/functions/dialog', () => ({ spawnDialog: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn() }))

enableAutoUnmount(afterEach)

const fields = [{ key: 'name', label: 'Name' }]
const service = { list: vi.fn(), remove: vi.fn() }
const EntityDialog = { name: 'EntityDialog', props: ['modelValue', 'buttons'], emits: ['update:modelValue', 'submit'], template: '<div class="entity-dialog" />' }

/** @param {string} role of the user */
async function open(role = 'owner') {
	state.companies = [{ id: 1, name: 'A', role }]
	state.companyId = 1
	service.list.mockResolvedValue([{ id: 4, name: 'Schraube' }])
	const wrapper = mount(MasterDataView, { props: { title: 'Articles', newLabel: 'New', editTitle: 'Edit', emptyText: '-', columns: [{ key: 'name', label: 'Name' }], fields, service }, global: { stubs: { EntityDialog } } })
	await flushPromises()
	return wrapper
}

describe('MasterDataView', () => {
	beforeEach(() => vi.clearAllMocks())

	it('asks before an entry is deleted', async () => {
		const wrapper = await open()
		spawnDialog.mockResolvedValueOnce(false)
		await wrapper.vm.$.setupState.remove({ id: 4, name: 'Schraube' })
		expect(service.remove).not.toHaveBeenCalled()
		spawnDialog.mockResolvedValueOnce(true)
		service.remove.mockResolvedValue({ deleted: true })
		await wrapper.vm.$.setupState.remove({ id: 4, name: 'Schraube' })
		expect(service.remove).toHaveBeenCalledWith(4)
	})

	it('says that there are only archived entries', async () => {
		const wrapper = await open()
		service.list.mockImplementation(async (q, archived) => archived ? [{ id: 4, name: 'Schraube', archived: true }] : [])
		await wrapper.vm.$.setupState.load()
		await flushPromises()
		expect(wrapper.text()).toContain('There are only archived entries')
		service.list.mockResolvedValue([])
		await wrapper.vm.$.setupState.load()
		await flushPromises()
		expect(wrapper.text()).not.toContain('There are only archived entries')
	})

	it('offers a viewer nothing to save', async () => {
		const wrapper = await open('viewer')
		await wrapper.find('tbody tr').trigger('click')
		const labels = wrapper.findComponent({ name: 'EntityDialog' }).props('buttons').map((b) => b.label)
		expect(labels).toEqual(['Close'])
	})
})
