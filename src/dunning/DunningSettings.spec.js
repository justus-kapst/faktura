// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import DunningSettings from './DunningSettings.vue'
import { api } from '../api.js'

vi.mock('@nextcloud/l10n', async (original) => ({ ...await original(), getCanonicalLocale: () => 'de-DE' }))
vi.mock('../api.js', async (original) => ({
	...await original(),
	api: {
		dunning: { settings: vi.fn(), updateSettings: vi.fn(), autoState: vi.fn(() => Promise.resolve({ lastRun: null })) },
		documents: { mailServer: vi.fn(() => Promise.resolve({})) },
	},
}))

it('shows and sends the fee as it is understood', async () => {
	const settings = { interestRate: null, levels: [{ name: 'Mahnung', days: 7, fee: '5.5', deadlineDays: 7, text: null }], auto: null }
	api.dunning.settings.mockResolvedValue(settings)
	api.dunning.updateSettings.mockResolvedValue(settings)
	const wrapper = mount(DunningSettings, { props: { companyId: 1, canEdit: true } })
	await flushPromises()
	const fee = wrapper.findComponent({ name: 'AmountField' })
	expect(fee.find('input').element.value).toBe('5,5')
	for (const [text, sent] of [['1.500', '1500'], ['1.234,50', '1234.50'], ['', ''], ['1,500', '1,500']]) {
		await fee.find('input').setValue(text)
		await wrapper.findAll('button').find((b) => b.text() === 'Save reminder settings').trigger('click')
		await flushPromises()
		expect(api.dunning.updateSettings.mock.lastCall[1].levels[0].fee, text).toBe(sent)
	}
})
