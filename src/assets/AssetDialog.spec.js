// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import AssetDialog from './AssetDialog.vue'
import { api, ApiError } from '../api.js'
import { confirmAction } from '../confirm.js'

vi.mock('../confirm.js', () => ({ confirmAction: vi.fn() }))
vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { assets: { update: vi.fn(), create: vi.fn(), remove: vi.fn(() => Promise.resolve()), candidates: vi.fn(() => Promise.resolve([])) } },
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

const rules = { lowValueLimit: 100000, firstYear: 'half_year', declining: [], cars: { minLife: 8, maxCost: 4000000, lifeLaw: '§ 8', costLaw: '§ 20' } }

it('asks before years that are over change', async () => {
	const AppDialog = { name: 'AppDialog', props: ['buttons'], template: '<div><slot /></div>' }
	const asset = { id: 3, name: 'Laptop', cost: 180000, acquiredOn: '2024-01-02', inServiceOn: '2024-01-02', usefulLifeYears: 3, method: 'linear', decliningRate: '0', privatePercent: '0', assetType: 'other', disposedOn: null, note: null }
	const wrapper = mount(AssetDialog, { props: { companyId: 1, asset, rules }, global: { stubs: { AppDialog } } })
	await flushPromises()
	const save = () => wrapper.findComponent(AppDialog).props('buttons').at(-1).callback()
	const refused = new ApiError('', 409, 'past_years', {}, [], { years: [{ year: 2024, before: 60000, after: 30000 }] })
	api.assets.update.mockRejectedValueOnce(refused)
	confirmAction.mockReset()
	confirmAction.mockResolvedValueOnce(false)
	await save()
	expect(wrapper.emitted('saved')).toBeUndefined()
	expect(confirmAction.mock.calls[0][0].lines[1]).toContain('2024')
	api.assets.update.mockRejectedValueOnce(refused).mockResolvedValueOnce({ id: 3 })
	confirmAction.mockResolvedValueOnce(true)
	await save()
	expect(api.assets.update).toHaveBeenLastCalledWith(1, 3, expect.objectContaining({ confirmPastYears: true }))
	expect(wrapper.emitted('saved')).toHaveLength(1)
})

it('takes the receipt line over it was opened for', async () => {
	const AppDialog = { name: 'AppDialog', props: ['buttons'], template: '<div><slot /></div>' }
	api.assets.candidates.mockResolvedValueOnce([{ expenseLineId: 7, description: 'Kombi', supplierName: 'Autohaus', receiptDate: '2026-02-03', cost: 3000000, net: 2500000, privatePercent: '0', category: 'depreciation' }])
	api.assets.create.mockResolvedValueOnce({ id: 4 })
	const wrapper = mount(AssetDialog, { props: { companyId: 1, rules, receiptLine: 7 }, global: { stubs: { AppDialog } } })
	await flushPromises()
	await wrapper.findComponent(AppDialog).props('buttons').at(-1).callback()
	expect(api.assets.create).toHaveBeenCalledWith(1, expect.objectContaining({ name: 'Kombi', expenseLineId: 7, acquiredOn: '2026-02-03' }))
})

it('sends the private shares of later years', async () => {
	const AppDialog = { name: 'AppDialog', props: ['buttons'], template: '<div><slot /></div>' }
	const asset = { id: 3, name: 'E-Auto', cost: 4000000, acquiredOn: '2026-03-01', inServiceOn: '2026-03-01', usefulLifeYears: 8, method: 'linear', decliningRate: '0', privatePercent: '20', privateByYear: [{ year: 2027, percent: '35.5' }], assetType: 'car_zero', disposedOn: null, note: null }
	api.assets.update.mockReset()
	api.assets.update.mockResolvedValueOnce({ id: 3 })
	const wrapper = mount(AssetDialog, { props: { companyId: 1, asset, rules }, global: { stubs: { AppDialog } } })
	await flushPromises()
	await wrapper.findAll('button').find((b) => b.text().includes('Other private share')).trigger('click')
	await wrapper.findComponent(AppDialog).props('buttons').at(-1).callback()
	expect(api.assets.update).toHaveBeenCalledWith(1, 3, expect.objectContaining({
		privatePercent: '20',
		privateByYear: [{ year: '2027', percent: '35.5' }, { year: '2028', percent: '35.5' }],
	}))
})
