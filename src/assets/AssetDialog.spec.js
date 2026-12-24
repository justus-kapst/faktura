// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import AssetDialog from './AssetDialog.vue'
import { api } from '../api.js'
import { confirmAction } from '../confirm.js'

vi.mock('../confirm.js', () => ({ confirmAction: vi.fn() }))
vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { assets: { remove: vi.fn(() => Promise.resolve()), candidates: vi.fn(() => Promise.resolve([])) } },
}))

it('asks before a fixed asset is deleted', async () => {
	const AppDialog = { name: 'AppDialog', props: ['buttons'], template: '<div><slot /></div>' }
	const asset = { id: 3, name: 'Laptop', cost: 180000, acquiredOn: '2026-01-02', inServiceOn: '2026-01-02', usefulLifeYears: 3, method: 'linear', decliningRate: '0', disposedOn: null, note: null }
	const wrapper = mount(AssetDialog, { props: { companyId: 1, asset, rules: { lowValueLimit: 100000, firstYear: 'half_year', declining: [] } }, global: { stubs: { AppDialog } } })
	await flushPromises()
	const remove = () => wrapper.findComponent(AppDialog).props('buttons')[0].callback()
	confirmAction.mockResolvedValueOnce(false).mockResolvedValueOnce(true)
	await remove()
	expect(api.assets.remove).not.toHaveBeenCalled()
	await remove()
	expect(api.assets.remove).toHaveBeenCalledWith(1, 3)
})
