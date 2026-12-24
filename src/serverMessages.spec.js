// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import axios from '@nextcloud/axios'
import { register } from '@nextcloud/l10n'
import { beforeAll, expect, it, vi } from 'vitest'
import german from '../l10n/de.json'
import { api, errorText } from './api.js'

vi.mock('@nextcloud/axios', () => ({ default: { request: vi.fn() } }))

beforeAll(() => register('faktura', german.translations))

/** @param {object} data error answer of the server */
async function failure(data) {
	axios.request.mockRejectedValueOnce({ message: 'x', response: { status: data.fields ? 422 : 409, data } })
	return api.companies.list().catch((e) => e)
}

it('translates messages of the server with a number or a name in them', async () => {
	const e = await failure({ error: 'validation', message: 'Invalid input: bic', fields: { bic: 'At most 11 characters', iban: 'At most 2 decimal places', name: 'Required' } })
	expect(e.fields.bic).toBe('Höchstens 11 Zeichen')
	expect(errorText(e)).toBe('Bitte die Eingabe prüfen: Höchstens 11 Zeichen, Höchstens 2 Nachkommastellen, Pflichtfeld')

	expect(errorText(await failure({ error: 'vat', message: 'Line 3: VAT rate does not match category "S".' }))).toBe('Zeile 3: Der Steuersatz passt nicht zur Steuerkategorie „S“.')
	expect(errorText(await failure({ error: 'vat', message: 'Line 3: small businesses must not charge VAT (category E, 0 %).' }))).toContain('Zeile 3: Kleinunternehmer')
	expect(errorText(await failure({ error: 'cash_receipt_changed', message: 'The receipt "Bon 12 "neu".pdf" was changed in the archive after it was recorded. Restore the original version in Nextcloud Files (Versions) or from a backup.' }))).toContain('Der Beleg „Bon 12 "neu".pdf“ wurde')
})

it('translates messages with details at the end, which may be messages themselves', async () => {
	const e = await failure({ error: 'validation', message: 'x', fields: { 'documentIds.0': 'RE-2026-7: Already paid', keep: 'Must be between 0 and 365' } })
	expect(Object.values(e.fields)).toEqual(['RE-2026-7: Bereits bezahlt', 'Muss zwischen 0 und 365 liegen'])
	const text = async (message) => errorText(await failure({ error: 'x', message }))
	expect(await text('The e-mail could not be delivered to: a@example.com, b@example.com')).toBe('Die E-Mail konnte nicht zugestellt werden an: a@example.com, b@example.com')
	expect(await text('BZSt (eVatR) answered: evatr-0005 the VAT ID is malformed')).toBe('Das BZSt (eVatR) hat geantwortet: evatr-0005, die USt-IdNr. ist falsch aufgebaut')
	expect(await text('The backup is damaged or incomplete: Missing: a.json; Row count of "faktura_payments" does not match')).toBe('Die Sicherung ist beschädigt oder unvollständig: Fehlt: a.json; Die Anzahl der Zeilen in „faktura_payments“ stimmt nicht')
})

it('leaves other messages as they are', async () => {
	expect(errorText(await failure({ error: 'x', message: 'Unknown thing "a" 5' }))).toBe('Unknown thing "a" 5')
	expect(errorText(await failure({ error: 'x', message: 'Unknown: b; c 5' }))).toBe('Unknown: b; c 5')
})
