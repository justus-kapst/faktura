// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { itemStatus, resultSummary, splitErrors } from './inbox.js'

describe('inbox helpers', () => {
	it('summarises a run', () => {
		expect(resultSummary(null)).toBe('')
		expect(resultSummary({ imported: 2, duplicates: 1, failed: 0, more: false })).toBe('2 new drafts, 1 duplicate skipped')
		expect(resultSummary({ imported: 0, duplicates: 0, failed: 1, more: true })).toBe('0 new drafts, 1 failed, more are waiting for the next check')
	})

	it('labels items', () => {
		expect(itemStatus({ status: 'imported', expenseId: 5 })).toBe('Draft created')
		expect(itemStatus({ status: 'failed', message: 'too_large' })).toBe('Mail too large')
		expect(itemStatus({ status: 'running' })).toBe('Being imported')
		expect(itemStatus({ status: 'retry' })).toContain('next check')
		expect(itemStatus({ status: 'failed', message: 'died' })).toContain('stopped twice')
		expect(itemStatus({ status: 'failed', message: 'boom' })).toBe('Failed: boom')
	})

	it('splits field errors', () => {
		expect(splitErrors({ name: 'Required', 'settings.host': 'Enter', 'settings.rules.1.subject': 'Invalid regular expression' }))
			.toEqual({ form: { name: 'Required', host: 'Enter' }, rules: { '1.subject': 'Invalid regular expression' } })
	})
})
