// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import CompanySettings from './CompanySettings.vue'
import { api } from '../api.js'
import { confirmAction } from '../confirm.js'
import { canLeave } from '../store.js'

vi.mock('../confirm.js', () => ({ confirmAction: vi.fn(() => Promise.resolve(false)) }))

afterEach(() => vi.restoreAllMocks())

it.each([
	['Europe/Berlin', 'DE'],
	['Europe/Busingen', 'DE'],
	['Europe/Vienna', 'AT'],
	['UTC', 'AT'],
	[undefined, 'AT'],
])('preselects the country of a new company by the time zone (%s)', (timeZone, country) => {
	vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({ timeZone })
	const wrapper = mount(CompanySettings, { props: { company: null }, shallow: true })
	expect(wrapper.findComponent({ name: 'EntityForm' }).props('modelValue').countryCode).toBe(country)
	wrapper.unmount()
})

it('asks before company data is left that is not saved', async () => {
	confirmAction.mockClear()
	const company = { id: 1, name: 'Muster', countryCode: 'AT', street: 'Ring 1', postalCode: '1010', city: 'Wien', phone: null, role: 'owner' }
	const wrapper = mount(CompanySettings, { props: { company }, shallow: true })
	const form = () => wrapper.findComponent({ name: 'EntityForm' })
	const type = (data) => form().vm.$emit('update:modelValue', { ...form().props('modelValue'), ...data })
	window.dispatchEvent(new Event('pointerdown'))
	expect(await canLeave()).toBe(true)

	await type({ phone: '1' })
	expect(await canLeave()).toBe(false)
	await type({ phone: '' })
	expect(await canLeave()).toBe(true)
	expect(confirmAction).toHaveBeenCalledTimes(1)

	// discarded with a switch of the tab: it is not there again later
	await type({ name: 'Other' })
	confirmAction.mockResolvedValueOnce(true)
	expect(await canLeave()).toBe(true)
	await wrapper.setProps({ tab: 'members' })
	expect(await canLeave()).toBe(true)
	await wrapper.setProps({ tab: 'company' })
	expect(form().props('modelValue').name).toBe('Muster')

	// the answer decides whether anything is lost while it is being saved
	await type({ name: 'Third' })
	let answer
	vi.spyOn(api.companies, 'update').mockReturnValue(new Promise((resolve) => {
		answer = resolve
	}))
	vi.spyOn(api.companies, 'options').mockResolvedValue({ vatRates: [], units: {} })
	await wrapper.find('form').trigger('submit')
	const left = canLeave()
	answer({ ...company, name: 'Third' })
	await wrapper.setProps({ company: { ...company, name: 'Third' } })
	await flushPromises()
	expect(await left).toBe(true)
	expect(confirmAction).toHaveBeenCalledTimes(2)
	wrapper.unmount()
})

it('asks before the data of a new company is left', async () => {
	confirmAction.mockClear()
	const wrapper = mount(CompanySettings, { props: { company: null }, shallow: true })
	const form = wrapper.findComponent({ name: 'EntityForm' })
	window.dispatchEvent(new Event('pointerdown'))
	expect(await canLeave()).toBe(true)
	await form.vm.$emit('update:modelValue', { ...form.props('modelValue'), name: 'Muster' })
	expect(await canLeave()).toBe(false)
	wrapper.unmount()
	expect(await canLeave()).toBe(true)
})
