// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import TurnOfYear from './TurnOfYear.vue'
import YearChoice from './YearChoice.vue'
import { api } from '../api.js'

vi.mock('../api.js', () => ({ api: { expenses: { setYear: vi.fn(async () => ({})) } }, errorText: (e) => e.message }))

const expense = { id: 7, number: 'AB-1', supplierName: 'Vermieter', gross: 50000, paidOn: '2025-12-30', paidYear: 2025, otherYear: 2026, countYear: null, due: '2026-01-01', suggestedYear: 2026 }

it('asks for the year, names the one it was due in and saves the answer', async () => {
	const wrapper = mount(TurnOfYear, {
		props: { companyId: 1, canEdit: true, turn: { days: 15, byDueDate: true, open: 1, expenses: [expense] } },
	})
	expect(wrapper.text()).toContain('§ 19 EStG')
	const select = wrapper.findComponent(YearChoice).findComponent({ name: 'NcSelect' })
	expect(select.props('options').map((o) => o.label)).toEqual(['2025', '2026 (due in this year)'])
	select.vm.$emit('update:modelValue', 2026)
	await flushPromises()
	expect(api.expenses.setYear).toHaveBeenCalledWith(1, 7, 2026)
	expect(wrapper.emitted('changed')).toHaveLength(1)
})

it('shows nothing without such payments', () => {
	const wrapper = mount(TurnOfYear, { props: { companyId: 1, turn: { days: 10, byDueDate: false, open: 0, expenses: [] } } })
	expect(wrapper.text()).toBe('')
})
