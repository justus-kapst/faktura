// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import QuestionDialog from './components/QuestionDialog.vue'
import { confirmAction } from './confirm.js'

vi.mock('@nextcloud/vue/functions/dialog', () => ({ spawnDialog: vi.fn() }))

const question = {
	title: 'Delete payment?',
	action: 'Delete payment',
	subject: { name: 'A & B', details: '01.12.2026', amount: '10,00 EUR' },
	lines: ['The invoice is open again.'],
	icon: 'M0 0',
	destructive: true,
}

/** @param {object} props differences to the question above */
function dialog(props = {}) {
	const AppDialog = { name: 'AppDialog', props: ['name', 'buttons'], emits: ['update:open'], template: '<div><slot /></div>' }
	const wrapper = mount(QuestionDialog, { props: { ...question, ...props }, global: { stubs: { AppDialog } } })
	return { wrapper, frame: wrapper.findComponent({ name: 'AppDialog' }) }
}

it('passes the answer on, and counts a closed dialog as no', async () => {
	for (const answer of [true, false]) {
		spawnDialog.mockResolvedValueOnce(answer)
		expect(await confirmAction(question)).toBe(answer)
	}
	expect(spawnDialog).toHaveBeenCalledWith(QuestionDialog, question)
	spawnDialog.mockRejectedValueOnce(new Error('Dialog was unmounted'))
	expect(await confirmAction(question)).toBe(false)
})

it('shows what it is about and what happens', () => {
	const { wrapper, frame } = dialog()
	expect(frame.props('name')).toBe('Delete payment?')
	for (const part of ['A & B', '01.12.2026', '10,00 EUR', 'The invoice is open again.']) {
		expect(wrapper.text()).toContain(part)
	}
})

it('has a red button only for destructive actions', () => {
	expect(dialog().frame.props('buttons')[1]).toMatchObject({ label: 'Delete payment', variant: 'error' })
	expect(dialog({ destructive: false }).frame.props('buttons')[1].variant).toBe('primary')
})

it('answers once, also when closing the dialog follows the button', () => {
	const { wrapper, frame } = dialog()
	frame.props('buttons')[1].callback()
	frame.vm.$emit('update:open', false)
	expect(wrapper.emitted('close')).toEqual([[true]])

	const closed = dialog()
	closed.frame.vm.$emit('update:open', false)
	expect(closed.wrapper.emitted('close')).toEqual([[false]])
})
