// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { ApiError, errorText, hasFieldErrors } from './api.js'
import { mailBlocked } from './mail.js'

describe('errorText', () => {
	it('shows the server message', () => {
		const e = new ApiError('Only finalized invoices and credit notes can be sent.', 409, 'not_final', {}, [], { message: 'Only finalized invoices and credit notes can be sent.' })
		expect(errorText(e)).toBe('Only finalized invoices and credit notes can be sent.')
	})

	it('is never empty, also without a message from the server', () => {
		expect(errorText(new ApiError('Request failed with status code 502', 502, 'network', {}, [], {})))
			.toBe('The server could not process the request (error 502). Please try again later.')
		expect(errorText(new ApiError('Network Error', 0, 'network'))).toContain('cannot be reached')
		expect(errorText(new Error(''))).not.toBe('')
	})

	it('translates the messages of the fields instead of listing their names', () => {
		const e = new ApiError('Invalid input: lines.0.amount', 422, 'validation', { 'lines.0.amount': 'Invalid number' }, [], { message: 'Invalid input: lines.0.amount' })
		expect(errorText(e)).toBe('Please check the input: Invalid number')
	})

	it('treats an empty field list as no field errors', () => {
		// ApiError always has fields = {}; a truthy check made mail errors silent
		expect(hasFieldErrors(new ApiError('x', 409, 'mail'))).toBe(false)
		expect(hasFieldErrors(new ApiError('x', 422, 'validation', { to: 'Required' }))).toBe(true)
	})
})

describe('mailBlocked', () => {
	it('blocks sending only when no mail server can work', () => {
		expect(mailBlocked({ state: 'missing' })).toBe(true)
		expect(mailBlocked({ state: 'disabled' })).toBe(true)
		expect(mailBlocked({ state: 'unverified' })).toBe(false)
		expect(mailBlocked({ state: 'ok' })).toBe(false)
		expect(mailBlocked(null)).toBe(false)
	})
})

describe('sender account helpers', () => {
	it('suggests ports and the SMTP server', async () => {
		const { defaultPort, smtpHostFor } = await import('./mail.js')
		expect(defaultPort('smtp', 'starttls')).toBe(587)
		expect(defaultPort('smtp', 'ssl')).toBe(465)
		expect(defaultPort('imap', 'ssl')).toBe(993)
		expect(smtpHostFor('imap.world4you.com')).toBe('smtp.world4you.com')
		expect(smtpHostFor('mail.example.org')).toBe('smtp.example.org')
	})

	it('shows the IMAP fields only with a sent copy', async () => {
		const { mailAccountFields } = await import('./mail.js')
		const keys = (form) => mailAccountFields(form, false).map((f) => f.key)
		expect(keys({ saveSent: false })).not.toContain('imapHost')
		expect(keys({ saveSent: true })).toContain('sentFolder')
	})
})
