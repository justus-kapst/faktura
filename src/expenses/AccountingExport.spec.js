// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, shallowMount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import AccountingExport from './AccountingExport.vue'
import { api } from '../api.js'

vi.mock('../api.js', () => ({
	api: {
		accounting: { settings: vi.fn(), preview: vi.fn(), creditors: vi.fn(async () => []), downloadUrl: () => '/download' },
		expenses: { categories: vi.fn(async () => []) },
	},
	errorText: (e) => e.message,
}))

const button = { props: ['href', 'disabled'], template: '<a v-if="href" class="link" /><button v-else :disabled="disabled" />' }

describe('download buttons of the accounting export', () => {
	const settings = { chart: 'SKR03', consultantNumber: 1234567, clientNumber: 815, accountLength: 4, fiscalYearStartMonth: 1, accounts: {} }
	const links = async (s, count) => {
		api.accounting.settings.mockResolvedValue({ settings: s, charts: {}, formats: ['datev'] })
		api.accounting.preview.mockResolvedValue({ count, warnings: [], from: '2026-11-01', until: '2026-11-30' })
		const wrapper = shallowMount(AccountingExport, { props: { companyId: 1 }, global: { stubs: { NcButton: button }, directives: { stackTable: {} } } })
		await flushPromises()
		return wrapper.findAll('a.link').length
	}

	beforeEach(() => vi.clearAllMocks())

	it('are links only when there is something to download', async () => {
		expect(await links(settings, 3)).toBe(2)
		expect(await links(settings, 0)).toBe(0)
	})

	it('are no links without the numbers DATEV needs, which would open an error page', async () => {
		expect(await links({ ...settings, consultantNumber: null }, 3)).toBe(0)
	})
})
