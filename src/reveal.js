// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * v-reveal="message": scrolls a message into view when it appears or changes.
 * Messages stand at the top, the button that was pressed may be far below.
 *
 * @param {HTMLElement} el the message
 * @param {{value: object|string|null, oldValue: object|string|null}} binding the message; nothing happens while it is empty
 */
function reveal(el, { value, oldValue }) {
	if (value && value !== oldValue) {
		el.scrollIntoView?.({ block: 'center' })
	}
}

export const vReveal = { mounted: reveal, updated: reveal }
