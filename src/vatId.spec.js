// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { vatIdHint } from './vatId.js'

describe('vatIdHint', () => {
	// DE136695976 and ATU13585627 are the examples of python-stdnum
	it.each(['DE136695976', 'de 136 695 976', 'DE 136 695 976', 'DE123456788', 'ATU13585627', 'atu 1358 5627', 'ATU12345675'])('accepts %s', (id) => {
		expect(vatIdHint(id)).toBe('')
	})

	it.each(['DE136695978', 'DE123456789', 'DE163695976', 'ATU13585626', 'ATU12345678', 'ATU31585627'])('warns about %s', (id) => {
		expect(vatIdHint(id)).toContain('check digit')
	})

	it.each([null, undefined, '', 'DE12345678', 'ATU1234567', '123456789', 'FR12345678901', 'CHE123456789'])('says nothing about %s', (id) => {
		expect(vatIdHint(id)).toBe('')
	})
})
