// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { showConfirmation } from '@nextcloud/dialogs'
import { expect, it, vi } from 'vitest'
import { confirmAction } from './confirm.js'

vi.mock('@nextcloud/dialogs', () => ({ showConfirmation: vi.fn() }))

it('passes the answer on', async () => {
	for (const answer of [true, false]) {
		showConfirmation.mockResolvedValueOnce(answer)
		expect(await confirmAction('Delete it?', 'Delete')).toBe(answer)
	}
})

it('counts closing the dialog as no', async () => {
	showConfirmation.mockRejectedValueOnce(new Error('Dialog closed'))
	expect(await confirmAction('Delete it?', 'Delete')).toBe(false)
})
