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

it('asks since when a change of the VAT method counts', async () => {
	const company = { id: 1, name: 'Muster', countryCode: 'AT', vatCashBasis: true, vatCashBasisSince: null, smallBusiness: false, smallBusinessSince: null, role: 'owner' }
	const wrapper = mount(CompanySettings, { props: { company }, shallow: true })
	const form = () => wrapper.findComponent({ name: 'EntityForm' })
	const type = async (data) => {
		await form().vm.$emit('update:modelValue', { ...form().props('modelValue'), ...data })
		await flushPromises()
	}
	const shown = () => form().props('fields').map((f) => f.key).filter((key) => key.endsWith('Since'))
	const notes = () => wrapper.findAllComponents({ name: 'NcNoteCard' }).map((n) => n.props('type'))
	expect(shown()).toEqual([])
	await type({ vatCashBasis: false })
	expect(shown()).toEqual(['vatCashBasisSince'])
	expect(form().props('modelValue').vatCashBasisSince).toMatch(/^20\d\d-01-01$/)
	expect(notes()).toEqual(['info'])
	await type({ vatCashBasisSince: '' })
	expect(notes()).toEqual(['warning'])
	await type({ vatCashBasis: true })
	expect(shown()).toEqual([])
	expect(form().props('modelValue').vatCashBasisSince).toBe(null)
	expect(notes()).toEqual([])
	wrapper.unmount()
})

it('suggests the first day with VAT, or asks for it', async () => {
	const company = { id: 1, name: 'Muster', countryCode: 'AT', street: 'Ring 1', postalCode: '1010', city: 'Wien', vatCashBasis: true, smallBusiness: true, smallBusinessSince: null, role: 'owner' }
	const ask = vi.spyOn(api.companies, 'firstVatDay')
	const update = vi.spyOn(api.companies, 'update')
	const wrapper = mount(CompanySettings, { props: { company }, shallow: true })
	const form = () => wrapper.findComponent({ name: 'EntityForm' })
	const since = () => form().props('modelValue').smallBusinessSince
	const type = async (data) => {
		await form().vm.$emit('update:modelValue', { ...form().props('modelValue'), ...data })
		await flushPromises()
	}
	const notes = () => wrapper.findAllComponents({ name: 'NcNoteCard' }).map((n) => n.props('text')).join('|')
	ask.mockResolvedValueOnce({ day: '2026-08-16', reason: 'limit', countsWhenPaid: false })
	await type({ smallBusiness: false })
	expect(since()).toBe('2026-08-16')
	expect(notes()).toContain('Earlier supplies stay without VAT')
	await type({ smallBusiness: true })
	expect(since()).toBe(null)
	expect(notes()).toBe('')

	// Not known, also when the server does not answer: no day, and none may be left out
	for (const answer of [() => Promise.resolve({ day: null, reason: 'unknown', countsWhenPaid: false }), () => Promise.reject(new Error('offline'))]) {
		ask.mockImplementationOnce(answer)
		await type({ smallBusiness: false })
		expect(since()).toBe(null)
		expect(notes()).toContain('Please enter the first day with VAT.')
		await wrapper.find('form').trigger('submit')
		await flushPromises()
		expect(form().props('errors')).toEqual({ smallBusinessSince: 'Required' })
		expect(update).not.toHaveBeenCalled()
		await type({ smallBusiness: true })
	}
	wrapper.unmount()
})

it('says which drafts are recalculated when the limit was exceeded', async () => {
	const texts = async (countryCode, smallBusinessSince) => {
		vi.spyOn(api.companies, 'firstVatDay').mockResolvedValue({ day: smallBusinessSince, reason: 'limit', countsWhenPaid: countryCode === 'DE' })
		const company = { id: 1, name: 'Muster', countryCode, smallBusiness: true, smallBusinessSince: null, role: 'owner' }
		const wrapper = mount(CompanySettings, { props: { company }, shallow: true })
		const form = wrapper.findComponent({ name: 'EntityForm' })
		await form.vm.$emit('update:modelValue', { ...form.props('modelValue'), smallBusiness: false })
		await flushPromises()
		const text = wrapper.findAllComponents({ name: 'NcNoteCard' }).map((n) => n.props('text')).join('|')
		wrapper.unmount()
		return [text.includes('also drafts for supplies made before'), text.includes('keep the old one')]
	}
	expect(await texts('DE', '2026-08-16')).toEqual([true, false])
	expect(await texts('DE', '2026-01-01')).toEqual([false, true])
	expect(await texts('AT', '2026-08-16')).toEqual([false, true])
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
