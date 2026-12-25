// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import FixedCostDialog from './FixedCostDialog.vue'

vi.mock('../components/AppDialog.vue', () => ({ default: { template: '<div><slot /></div>' } }))

enableAutoUnmount(afterEach)

it('points out a rate that is not usual in the country', () => {
	const options = { knownVatRates: ['19', '7', '16', '5'] }
	const hint = (vatRate) => mount(FixedCostDialog, { props: { companyId: 1, vatRate, options } }).text().includes('is not a usual VAT rate')
	expect(hint('20')).toBe(true)
	expect(hint('19')).toBe(false)
})
