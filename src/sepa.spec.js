// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { collectionDay, collectionDays, defaultSelection, formatIban, nextBooking, returnReasonLabel, selectedTotal } from './sepa.js'

const items = [
	{ documentId: 1, dueDate: '2026-12-10', openAmount: 12000, blockedReason: null },
	{ documentId: 2, dueDate: '2026-12-31', openAmount: 6000, blockedReason: null },
	{ documentId: 3, dueDate: null, openAmount: 500, blockedReason: null },
	{ documentId: 4, dueDate: '2026-12-01', openAmount: 100, blockedReason: 'revoked' },
]

describe('sepa', () => {
	it('preselects collectible invoices due by the collection date', () => {
		expect(defaultSelection(items, '2026-12-14')).toEqual([1, 3])
	})

	it('collects the invoices of a new mandate together on the latest day', () => {
		const first = (documentId, collectionDate, id = 1, sequenceType = 'FRST') => ({ documentId, collectionDate, mandate: { id, sequenceType }, blockedReason: null })
		const all = [first(1, '2026-12-14'), first(2, '2026-12-28'), first(3, '2026-12-30', 2), first(4, '2026-12-31', 1, 'RCUR')]
		expect(collectionDay(all[0], all, [1, 2, 3])).toBe('2026-12-28')
		expect(collectionDay(all[0], all, [1, 3])).toBe('2026-12-14')
		expect(collectionDay(all[1], all, [1])).toBe('2026-12-28')
		expect(collectionDay({ ...all[0], mandate: { id: 1, sequenceType: 'RCUR' } }, all, [1, 2])).toBe('2026-12-14')
	})

	it('names the first and the last collection day of a file', () => {
		const run = { collectionDate: '2026-12-14', items: [{ collectionDate: '2026-12-17' }, { collectionDate: null }, { collectionDate: '2026-12-15' }] }
		expect(collectionDays(run)).toEqual({ first: '2026-12-14', last: '2026-12-17' })
		expect(collectionDays({ collectionDate: '2026-12-14', items: [] })).toEqual({ first: '2026-12-14', last: '2026-12-14' })
	})

	it('books a file in steps', () => {
		const run = { collectionDate: '2026-12-14', items: [
			{ id: 1, collectionDate: '2026-12-14', bookedOn: '2026-12-14' },
			{ id: 2, collectionDate: '2026-12-15', returnedOn: '2026-12-16' },
			{ id: 3, collectionDate: '2026-12-15' },
			{ id: 4, collectionDate: '2026-12-17' },
		] }
		const now = nextBooking(run, '2026-12-16')
		expect([now.from, now.items.map((i) => i.id), now.later]).toEqual(['2026-12-15', [3], true])
		expect(nextBooking(run, '2026-12-17').later).toBe(false)
		// Nothing to book before the next collection, although one was returned
		expect(nextBooking({ ...run, items: [run.items[0], run.items[1], run.items[3]] }, '2026-12-16').from).toBe('2026-12-17')
		expect(nextBooking({ ...run, items: [run.items[1]] }, '2026-12-16')).toEqual({ from: '2026-12-15', items: [], later: false })
	})

	it('sums the selected open amounts', () => {
		expect(selectedTotal(items, [1, 2])).toBe(18000)
		expect(selectedTotal(items, [])).toBe(0)
	})

	it('groups an IBAN in blocks of four', () => {
		expect(formatIban('AT611904300234573201')).toBe('AT61 1904 3002 3457 3201')
		expect(formatIban('')).toBe('')
	})
})

describe('returnReasonLabel', () => {
	it('shows code and text', () => {
		expect(returnReasonLabel('MD06')).toBe('MD06 – Refund requested by the debtor')
	})
	it('keeps unknown codes and ignores empty ones', () => {
		expect(returnReasonLabel('XY99')).toBe('XY99')
		expect(returnReasonLabel(null)).toBe('')
	})
})
