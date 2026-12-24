// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { t } from '@nextcloud/l10n'
import { onBeforeUnmount, onMounted, watch } from 'vue'
import { confirmAction } from './confirm.js'
import { addDialogGuard } from './store.js'

const USER_EVENTS = ['pointerdown', 'keydown', 'input']

/**
 * For dialogs: asks before input is lost with the back button of the browser,
 * a link or when the tab is closed. Until the user does something, changes are
 * data that is still being loaded.
 *
 * @param {() => (object|boolean|string|null)} input what was entered; null while it is loading
 * @param {() => boolean} busy whether it is being saved: only the result tells whether anything can be lost
 */
export function guardInput(input, busy = () => false) {
	const current = () => JSON.stringify(input() ?? null)
	let before = current()
	let touched = false
	let removeGuard = null
	let waiting = []
	const goOn = () => {
		waiting.forEach((resolve) => resolve())
		waiting = []
	}
	const isDirty = () => current() !== before

	const onUserEvent = () => {
		touched = true
	}
	/** @param {BeforeUnloadEvent} event closing the tab with unsaved input */
	const onBeforeUnload = (event) => {
		if (isDirty()) {
			event.preventDefault()
		}
	}

	watch(current, (value) => {
		if (!touched || before === 'null') {
			before = value
		}
	}, { flush: 'sync' })

	watch(busy, (value) => value || goOn())

	onMounted(() => {
		removeGuard = addDialogGuard(async () => {
			if (busy()) {
				await new Promise((resolve) => {
					waiting.push(resolve)
				})
			}
			// Saved and closed meanwhile
			return !removeGuard || !isDirty() || confirmAction({
				title: t('faktura', 'Discard what was entered?'),
				lines: [t('faktura', 'What was entered in this window is not saved yet.')],
				action: t('faktura', 'Discard'),
				destructive: true,
			})
		})
		USER_EVENTS.forEach((name) => window.addEventListener(name, onUserEvent, true))
		window.addEventListener('beforeunload', onBeforeUnload)
	})
	onBeforeUnmount(() => {
		removeGuard?.()
		removeGuard = null
		goOn()
		USER_EVENTS.forEach((name) => window.removeEventListener(name, onUserEvent, true))
		window.removeEventListener('beforeunload', onBeforeUnload)
	})
}
