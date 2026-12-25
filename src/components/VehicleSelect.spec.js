// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import VehicleSelect from './VehicleSelect.vue'
import { api } from '../api.js'

vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { vehicles: { list: vi.fn(() => Promise.resolve([])), create: vi.fn(() => new Promise(() => {})) } },
}))

it('does not leave the form locked when it is removed while a plate is being added', async () => {
	const onBusy = vi.fn()
	const wrapper = mount(VehicleSelect, { props: { companyId: 1, onBusy } })
	await flushPromises()
	wrapper.vm.$.setupState.choose({ plate: 'B-AB 123', isNew: true })
	expect(api.vehicles.create).toHaveBeenCalledOnce()
	wrapper.unmount()
	expect(onBusy.mock.calls).toEqual([[true], [false]])
})

it('does not offer archived vehicles, but says that there are some', async () => {
	api.vehicles.list.mockResolvedValueOnce([{ id: 1, plate: 'B-AB 123', name: null, archived: true }])
	const NcSelect = { props: ['options'], template: '<div>{{ options.length }} <slot name="no-options" /></div>' }
	const wrapper = mount(VehicleSelect, { props: { companyId: 1 }, global: { stubs: { NcSelect } } })
	await flushPromises()
	expect(wrapper.text()).toMatch(/^0 /)
	expect(wrapper.text()).toContain('There are only archived vehicles.')
})
