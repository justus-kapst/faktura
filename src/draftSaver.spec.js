// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { expect, it } from 'vitest'
import { ApiError, draftSaver } from './api.js'

/** Behaves like the server: refuses an old revision, unless the same is stored already */
function server() {
	const s = { stored: 'a', failure: null, sent: [] }
	s.update = async ({ text, revision }) => {
		s.sent.push(text)
		const failure = s.failure
		s.failure = null
		if (text === 'wrong') {
			throw failure === 'after' ? new ApiError('x', 504) : new ApiError('x', 422, 'validation', { text: 'Invalid value' })
		}
		if (failure === 'before') {
			throw new ApiError('x', 0)
		}
		if (revision !== s.stored && text !== s.stored) {
			throw new ApiError('x', 409, 'changed')
		}
		s.stored = text
		if (failure === 'after') {
			throw new ApiError('x', 504)
		}
		return { revision: s.stored }
	}
	s.save = draftSaver(s.update)
	return s
}

it('saves again after answers were lost, whether or not the data arrived', async () => {
	for (const first of ['before', 'after']) {
		for (const second of ['before', 'after']) {
			const s = server()
			s.failure = first
			await expect(s.save({ text: 'b' }, 'a')).rejects.toThrow()
			s.failure = second
			await expect(s.save({ text: 'c' }, 'a')).rejects.toThrow()
			expect(await s.save({ text: 'd' }, 'a')).toEqual({ revision: 'd' })
			// Nothing is sent twice any more
			s.sent = []
			await s.save({ text: 'e' }, 'd')
			expect(s.sent).toEqual(['e'])
		}
	}
})

it('does not get stuck on data the server would have refused', async () => {
	const s = server()
	s.failure = 'after'
	await expect(s.save({ text: 'wrong' }, 'a')).rejects.toThrow()
	expect(await s.save({ text: 'b' }, 'a')).toEqual({ revision: 'b' })
})

it('does not overwrite what somebody else stored in the meantime', async () => {
	const s = server()
	s.failure = 'after'
	await expect(s.save({ text: 'b' }, 'a')).rejects.toThrow()
	s.stored = 'theirs'
	await expect(s.save({ text: 'c' }, 'a')).rejects.toMatchObject({ code: 'changed' })
	expect(s.stored).toBe('theirs')
	// Loaded again: based on their version now
	expect(await s.save({ text: 'd' }, 'theirs')).toEqual({ revision: 'd' })
})
