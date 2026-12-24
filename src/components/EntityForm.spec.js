// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import EntityForm from './EntityForm.vue'

const fields = [
	{ key: 'name', label: 'Name', required: true },
	{ key: 'section', type: 'section', label: 'Tax' },
	{ key: 'vatId', label: 'VAT ID' },
]

describe('EntityForm', () => {
	it('marks required fields and shows server errors', () => {
		const wrapper = mount(EntityForm, { props: { fields, modelValue: { name: 'A' }, errors: { vatId: 'Invalid VAT ID' } } })
		expect(wrapper.text()).toContain('Name *')
		expect(wrapper.text()).toContain('Tax')
		expect(wrapper.text()).toContain('Invalid VAT ID')
	})

	it('emits a new object on input', async () => {
		const wrapper = mount(EntityForm, { props: { fields, modelValue: { name: 'A' } } })
		await wrapper.findAll('input')[1].setValue('ATU12345678')
		expect(wrapper.emitted('update:modelValue').at(-1)[0]).toEqual({ name: 'A', vatId: 'ATU12345678' })
	})

	it('keeps both changes when two fields change at once', () => {
		const wrapper = mount(EntityForm, { props: { fields, modelValue: {} } })
		const [name, vatId] = wrapper.findAll('input')
		name.setValue('B')
		vatId.setValue('ATU12345678')
		expect(wrapper.emitted('update:modelValue').at(-1)[0]).toEqual({ name: 'B', vatId: 'ATU12345678' })
	})
})

describe('EntityForm hints', () => {
	const hinted = [{ key: 'vatId', label: 'VAT ID', hint: (value) => (value === 'odd' ? 'Please check' : '') }]

	it('shows the hint for the value without marking an error', async () => {
		const wrapper = mount(EntityForm, { props: { fields: hinted, modelValue: { vatId: 'fine' } } })
		expect(wrapper.text()).not.toContain('Please check')
		await wrapper.setProps({ modelValue: { vatId: 'odd' } })
		expect(wrapper.text()).toContain('Please check')
		expect(wrapper.find('.entity-form__field--hint').exists()).toBe(true)
	})

	it('shows an error of the server instead of the hint', () => {
		const wrapper = mount(EntityForm, { props: { fields: hinted, modelValue: { vatId: 'odd' }, errors: { vatId: 'Invalid VAT ID' } } })
		expect(wrapper.text()).toContain('Invalid VAT ID')
		expect(wrapper.text()).not.toContain('Please check')
	})
})

describe('EntityForm sections', () => {
	const sectioned = [
		{ key: 'a', type: 'section', label: 'Address' },
		{ key: 'name', label: 'Name', span: 4 },
		{ key: 'b', type: 'section', label: 'Tax' },
		{ key: 'vatId', label: 'VAT ID', helper: 'e.g. ATU12345678' },
	]

	it('shows every section as a card with a navigation', () => {
		const wrapper = mount(EntityForm, { props: { fields: sectioned, modelValue: { name: 'A' }, sectioned: true } })
		expect(wrapper.findAll('.entity-form__nav-label').map((b) => b.text())).toEqual(['Address', 'Tax'])
		expect(wrapper.findAll('section').map((s) => s.attributes('aria-label'))).toEqual(['Address', 'Tax'])
		expect(wrapper.text()).toContain('VAT ID')
		// filled fields are counted per section
		expect(wrapper.find('.entity-form__nav-count').text()).toBe('1')
	})

	it('marks the section with an error and makes it active', async () => {
		const wrapper = mount(EntityForm, { props: { fields: sectioned, modelValue: {}, sectioned: true } })
		await wrapper.setProps({ errors: { vatId: 'Invalid VAT ID' } })
		await new Promise((resolve) => setTimeout(resolve))
		expect(wrapper.text()).toContain('Invalid VAT ID')
		const items = wrapper.findAll('.entity-form__nav-item')
		expect(items[1].find('.entity-form__nav-error').exists()).toBe(true)
		expect(items[1].attributes('aria-current')).toBe('true')
	})

	it('goes to the first wrong field of a long form', async () => {
		const wrapper = mount(EntityForm, { props: { fields: sectioned, modelValue: { name: 'A' } }, attachTo: document.body })
		await wrapper.setProps({ errors: { vatId: 'Required' } })
		await new Promise((resolve) => setTimeout(resolve))
		const field = wrapper.find('[data-key="vatId"]').element
		expect(field.contains(document.activeElement)).toBe(true)
		wrapper.unmount()
	})

	it('shows a helper text only while its field has the focus', async () => {
		const wrapper = mount(EntityForm, { props: { fields: sectioned, modelValue: {} } })
		expect(wrapper.text()).not.toContain('e.g. ATU12345678')
		const field = wrapper.find('[data-key="vatId"]')
		await (field.element.tagName === 'INPUT' ? field : field.find('input')).trigger('focusin')
		expect(wrapper.text()).toContain('e.g. ATU12345678')
	})
})
