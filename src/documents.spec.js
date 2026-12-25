// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { daysBetween, expenseDateNotes, listStatus, localToday, numberPreview, openCents, paymentDateNotes } from './documents.js'

const invoice = (extra) => ({ type: 'invoice', status: 'final', paymentStatus: 'open', dueDate: '2026-12-24', grossTotal: 10000, paidTotal: 0, ...extra })

describe('daysBetween', () => {
	it('counts calendar days', () => {
		expect(daysBetween('2026-12-10', '2026-12-24')).toBe(14)
		expect(daysBetween('2026-12-24', '2026-12-10')).toBe(-14)
		expect(daysBetween('2026-03-28', '2026-03-30')).toBe(2)
	})
})

describe('questions about dates', () => {
	const day = (offset) => localToday(new Date(Date.now() + offset * 86400000))
	const asked = (notes) => notes.map((text) => ['in the future', 'long before', 'more than a year', 'The cash book starts'].findIndex((part) => text.includes(part)))

	it('asks about payment dates that are hardly right, not about prepayments', () => {
		const notes = (paidOn, documentDate = day(-10), method = 'transfer', start = null) => asked(paymentDateNotes({ paidOn, method }, documentDate, start))
		expect(notes(day(0))).toEqual([])
		expect(notes(day(-99))).toEqual([])
		expect(notes(day(-101))).toEqual([1])
		expect(notes('2006-12-24')).toEqual([1])
		expect(notes('2062-12-24')).toEqual([0])
		// An old invoice paid long ago
		expect(notes(day(-366), day(-380))).toEqual([])
		expect(notes(day(-367), day(-380))).toEqual([2])
		// Left to the server
		expect(notes('')).toEqual([])
		expect(notes('0026-12-24')).toEqual([])
		expect(notes('2100-12-24')).toEqual([0])
		expect(notes('2101-01-01')).toEqual([])
	})

	it('says that cash from before the cash book gets no entry there', () => {
		const notes = (method, start) => asked(paymentDateNotes({ paidOn: day(-5), method }, day(-10), start))
		expect(notes('cash', day(-4))).toEqual([3])
		expect(notes('cash', day(-5))).toEqual([])
		expect(notes('cash', null)).toEqual([])
		expect(notes('transfer', day(-4))).toEqual([])
	})

	it('asks about receipt date and payment of an expense together', () => {
		const notes = (receiptDate, paidOn) => asked(expenseDateNotes({ receiptDate, paidOn, paymentMethod: 'card' }))
		expect(notes('', '')).toEqual([])
		expect(notes(day(-366), day(-360))).toEqual([])
		expect(notes(day(-400), day(-10))).toEqual([2])
		expect(notes(day(1), day(2))).toEqual([0, 0])
		expect(notes('2206-01-01', '2206-01-01')).toEqual([])
		// Both old: one sentence, unless the payment is wrong in another way
		expect(notes(day(-400), day(-400))).toEqual([2])
		expect(expenseDateNotes({ receiptDate: day(-400), paidOn: day(-390), paymentMethod: 'card' })[0]).toMatch(/^The receipt date .+ and the payment date/)
		expect(notes(day(-400), day(-600))).toEqual([2, 1])
	})
})

describe('listStatus', () => {
	it('shows drafts and quote states as they are', () => {
		expect(listStatus(invoice({ status: 'draft' }), '2026-12-10').key).toBe('draft')
		expect(listStatus({ type: 'quote', status: 'accepted' }, '2026-12-10').key).toBe('accepted')
	})
	it('shows sent quotes as expired after their last day', () => {
		const quote = { type: 'quote', status: 'sent', validUntil: '2026-12-10' }
		expect(listStatus(quote, '2026-12-10').key).toBe('sent')
		expect(listStatus(quote, '2026-12-11').key).toBe('expired')
		expect(listStatus({ ...quote, status: 'accepted' }, '2026-12-11').key).toBe('accepted')
	})
	it('tells open invoices when they are due', () => {
		const s = listStatus(invoice(), '2026-12-10')
		expect(s.key).toBe('open')
		expect(s.label).toContain('14')
		expect(listStatus(invoice(), '2026-12-24').key).toBe('open')
	})
	it('marks invoices past their due date as overdue', () => {
		const s = listStatus(invoice({ paymentStatus: 'partial' }), '2026-12-27')
		expect(s.key).toBe('overdue')
		expect(s.label).toContain('3')
	})
	it('shows paid invoices as paid, even when past due', () => {
		expect(listStatus(invoice({ paymentStatus: 'paid' }), '2027-02-01').key).toBe('paid')
	})
	it('marks invoices with too much money', () => {
		expect(listStatus(invoice({ paymentStatus: 'paid', overpaid: 3000 }), '2027-02-01').key).toBe('overpaid')
		expect(listStatus(invoice({ paymentStatus: 'paid', overpaid: 0 }), '2027-02-01').key).toBe('paid')
		expect(listStatus(invoice({ paymentStatus: 'paid', writtenOff: 5000 }), '2027-02-01').key).toBe('written_off')
		expect(listStatus(invoice({ paymentStatus: 'partial', writtenOff: 5000 }), '2026-12-24').key).toBe('partial')
		expect(listStatus(invoice({ paymentStatus: 'paid', overpaid: 10, overpaidKept: 10 }), '2027-02-01').key).toBe('paid')
		expect(listStatus(invoice({ paymentStatus: 'paid', overpaid: 20, overpaidKept: 10 }), '2027-02-01').key).toBe('overpaid')
	})
	it('treats credit notes as issued documents without payment state', () => {
		expect(listStatus(invoice({ type: 'credit_note' }), '2027-02-01').key).toBe('final')
	})
})

describe('numberPreview', () => {
	it('fills in the date and the padded number', () => {
		expect(numberPreview('RE-{YYYY}-{NNNN}', 7, '2026-12-10')).toBe('RE-2026-0007')
		expect(numberPreview('{YY}{MM}/{N}', '123', '2026-03-10')).toBe('2603/123')
	})
	it('is empty for what the server refuses', () => {
		expect(numberPreview('RE-{YYYY}', 1, '2026-12-10')).toBe('')
		expect(numberPreview('{N}{N}', 1, '2026-12-10')).toBe('')
		expect(numberPreview('{DD}{N}', 1, '2026-12-10')).toBe('')
		expect(numberPreview('{N}', '', '2026-12-10')).toBe('')
		expect(numberPreview('{N}', 0, '2026-12-10')).toBe('')
	})
})

describe('openCents', () => {
	it('is the unpaid rest of final invoices only', () => {
		expect(openCents(invoice({ paidTotal: 2500 }))).toBe(7500)
		expect(openCents(invoice({ status: 'draft' }))).toBe(0)
		expect(openCents(invoice({ type: 'credit_note' }))).toBe(0)
	})
})
