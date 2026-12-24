// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import LineGrid from './LineGrid.vue'
import { formatDecimal } from '../format.js'

enableAutoUnmount(afterEach)

const line = (name, unitPrice = '10', extra = {}) => ({ key: name, articleId: null, name, description: '', quantity: '1', unitCode: 'C62', unitPrice, discountPercent: '', vatRateKey: 'standard', orderPosition: '', ...extra })

/**
 * @param {object[]} lines initial lines
 * @param {object} props further props
 */
function mountGrid(lines, props = {}) {
	const model = ref(lines)
	const wrapper = mount(LineGrid, {
		attachTo: document.body,
		props: {
			lines: model.value,
			'onUpdate:lines': (v) => { model.value = v },
			editable: true,
			units: { C62: 'Stk.', HUR: 'Std.' },
			vatRates: [{ key: 'standard', category: 'S', rate: '20' }],
			...props,
		},
	})
	return { wrapper, model }
}

describe('LineGrid', () => {
	it('shows the net amount of each line', () => {
		const { wrapper } = mountGrid([line('A', '95', { quantity: '3,5' })])
		expect(wrapper.find('.linegrid__amount').text()).toMatch(/332[.,]50/)
	})

	it('reads a price with thousands separator', () => {
		const { wrapper } = mountGrid([line('A', formatDecimal('1200.50'))])
		expect(wrapper.find('.linegrid__amount').text()).toBe(formatDecimal('1200.50'))
		expect(wrapper.find('.invalid').exists()).toBe(false)
	})

	it('adds a line on Enter in the last line', async () => {
		const { wrapper, model } = mountGrid([line('A')])
		await wrapper.find('[data-field="quantity"]').trigger('keydown', { key: 'Enter' })
		await flushPromises()
		expect(model.value).toHaveLength(2)
		expect(document.activeElement).toBe(wrapper.findAll('[data-field="name"]')[1].element)
	})

	it('keeps the details open until the click is through', async () => {
		const { wrapper } = mountGrid([line('A')])
		const open = () => wrapper.find('.linegrid__line').classes('linegrid__line--open')
		const name = wrapper.find('[data-field="name"]').element
		const button = wrapper.find('.linegrid__add button').element
		name.focus()
		await flushPromises()
		expect(open()).toBe(true)

		button.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
		name.blur()
		await flushPromises()
		expect(open()).toBe(true)
		button.dispatchEvent(new MouseEvent('mouseup', { bubbles: true }))
		expect(open()).toBe(true)
		await vi.waitFor(() => expect(open()).toBe(false))

		// with the keyboard at once
		name.focus()
		name.blur()
		await flushPromises()
		expect(open()).toBe(false)
	})

	it('says what is wrong with a line', () => {
		const { wrapper } = mountGrid([line('A'), line('B')], { errors: { 'lines.1.name': 'At most 255 characters' } })
		expect(wrapper.findAll('.linegrid__line').map((l) => l.find('.linegrid__error').exists())).toEqual([false, true])
		expect(wrapper.find('.linegrid__error').text()).toBe('At most 255 characters')
	})

	it('moves a line with Alt+arrow', async () => {
		const { wrapper, model } = mountGrid([line('A'), line('B')])
		await wrapper.findAll('[data-field="name"]')[1].trigger('keydown', { key: 'ArrowUp', altKey: true })
		expect(model.value.map((l) => l.name)).toEqual(['B', 'A'])
	})

	it('shows the discount column only when used or asked for', async () => {
		const { wrapper } = mountGrid([line('A')])
		expect(wrapper.findAll('.linegrid__head > span').map((s) => s.text())).not.toContain('Discount')
		const withDiscount = mountGrid([line('A', '10', { discountPercent: '5' })]).wrapper
		expect(withDiscount.findAll('.linegrid__head > span').map((s) => s.text())).toContain('Discount')
	})

	it('hides the VAT column for small businesses', () => {
		const { wrapper } = mountGrid([line('A')], { smallBusiness: true })
		expect(wrapper.findAll('.linegrid__head > span').map((s) => s.text())).not.toContain('VAT')
	})

	it('has no inputs to change when read-only', () => {
		const { wrapper } = mountGrid([line('A')], { editable: false })
		expect(wrapper.find('[data-field="name"]').attributes('disabled')).toBeDefined()
		expect(wrapper.find('.linegrid__add').exists()).toBe(false)
	})
})
