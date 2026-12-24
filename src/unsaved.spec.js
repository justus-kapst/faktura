// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { enableAutoUnmount, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import AppDialog from './components/AppDialog.vue'
import QuestionDialog from './components/QuestionDialog.vue'
import { confirmAction } from './confirm.js'
import { vReveal } from './reveal.js'
import { addDialogGuard, canLeave, setLeaveGuard } from './store.js'

vi.mock('./confirm.js', () => ({ confirmAction: vi.fn() }))

enableAutoUnmount(afterEach)

/** @param {*} input what can be entered in the dialog */
const open = (input) => mount(AppDialog, { props: { name: 'Test', input }, global: { stubs: { NcDialog: { template: '<div><slot /></div>' } } } })
const type = () => window.dispatchEvent(new Event('input'))
const closingAsks = () => !window.dispatchEvent(new Event('beforeunload', { cancelable: true }))

describe('a dialog with input', () => {
	beforeEach(() => vi.clearAllMocks())

	it('asks before it is left, and only while something was entered', async () => {
		const form = reactive({ name: '' })
		const wrapper = open(form)
		expect(await canLeave()).toBe(true)
		type()
		form.name = 'Muster'
		expect(closingAsks()).toBe(true)
		confirmAction.mockResolvedValueOnce(false)
		expect(await canLeave()).toBe(false)
		confirmAction.mockResolvedValueOnce(true)
		expect(await canLeave()).toBe(true)
		expect(confirmAction).toHaveBeenCalledTimes(2)

		form.name = ''
		expect(await canLeave()).toBe(true)
		expect(closingAsks()).toBe(false)
		form.name = 'Muster'
		wrapper.unmount()
		expect(await canLeave()).toBe(true)
		expect(closingAsks()).toBe(false)
		expect(confirmAction).toHaveBeenCalledTimes(2)
	})

	it('waits for the result while it is being saved', async () => {
		const form = reactive({ name: '' })
		const wrapper = open(form)
		type()
		form.name = 'Muster'
		await wrapper.setProps({ busy: true })
		// Refused by the server: still there, so it is asked
		let answer = canLeave()
		await Promise.resolve()
		expect(confirmAction).not.toHaveBeenCalled()
		confirmAction.mockResolvedValueOnce(false)
		await wrapper.setProps({ busy: false })
		expect(await answer).toBe(false)
		expect(confirmAction).toHaveBeenCalledTimes(1)

		// Saved: the dialog closes and nothing is lost
		await wrapper.setProps({ busy: true })
		answer = canLeave()
		await Promise.resolve()
		wrapper.unmount()
		expect(await answer).toBe(true)
		expect(confirmAction).toHaveBeenCalledTimes(1)
	})

	it('does not take loaded data for input', async () => {
		const form = reactive({ iban: '' })
		open(form)
		form.iban = 'DE02'
		expect(await canLeave()).toBe(true)

		const wrapper = open(null)
		type()
		await wrapper.setProps({ input: { to: 'a@example.com' } })
		expect(await canLeave()).toBe(true)
		expect(confirmAction).not.toHaveBeenCalled()
	})

	it('asks the dialog opened last first', async () => {
		const asked = []
		const removers = ['below', 'above'].map((name) => addDialogGuard(async () => asked.push(name)))
		expect(await canLeave()).toBe(true)
		expect(asked).toEqual(['above', 'below'])
		removers.forEach((remove) => remove())
	})

	it('answers an open question with no when the view is left, but not the question whether to leave', async () => {
		const question = () => mount(QuestionDialog, { props: { title: '?', action: 'Delete' }, global: { stubs: { NcDialog: true } } })
		const open = question()
		expect(await canLeave()).toBe(true)
		expect(open.emitted('close')).toEqual([[false]])
		open.unmount()

		let leave
		let answer
		setLeaveGuard(() => new Promise((resolve) => {
			leave = question()
			answer = resolve
		}))
		const both = [canLeave()]
		await vi.waitFor(() => expect(leave).toBeDefined())
		both.push(canLeave())
		await Promise.resolve()
		expect(leave.emitted('close')).toBeUndefined()
		answer(true)
		expect(await Promise.all(both)).toEqual([true, true])
		setLeaveGuard(null)
	})

	it('asks once although the back button is pressed twice, then asks the view', async () => {
		const view = vi.fn(() => Promise.resolve(false))
		setLeaveGuard(view)
		const form = reactive({ name: '' })
		open(form)
		type()
		form.name = 'Muster'
		let answer
		confirmAction.mockReturnValueOnce(new Promise((resolve) => {
			answer = resolve
		}))
		const both = [canLeave(), canLeave()]
		answer(true)
		expect(await Promise.all(both)).toEqual([false, false])
		expect(confirmAction).toHaveBeenCalledTimes(1)
		expect(view).toHaveBeenCalledTimes(1)
		setLeaveGuard(null)
	})
})

it('brings a message into view when it appears or changes', async () => {
	const scrollIntoView = vi.fn()
	const Message = { props: ['message', 'other'], directives: { reveal: vReveal }, template: '<div><p v-if="message" ref="p" v-reveal="message.background ? null : message">{{ message.text }}{{ other }}</p></div>' }
	Element.prototype.scrollIntoView = scrollIntoView
	const wrapper = mount(Message, { props: { message: { text: 'a', background: true } } })
	expect(scrollIntoView).not.toHaveBeenCalled()
	await wrapper.setProps({ message: { text: 'a' } })
	expect(scrollIntoView).toHaveBeenCalledTimes(1)
	await wrapper.setProps({ other: 'x' })
	expect(scrollIntoView).toHaveBeenCalledTimes(1)
	await wrapper.setProps({ message: { text: 'a' } })
	expect(scrollIntoView).toHaveBeenCalledTimes(2)
	delete Element.prototype.scrollIntoView
})
