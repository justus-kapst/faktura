// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { showWarning } from '@nextcloud/dialogs'
import { expect, it, vi } from 'vitest'
import { formatDate } from './format.js'
import { warnSkipped } from './recurring.js'

vi.mock('@nextcloud/dialogs', () => ({ showWarning: vi.fn() }))

it('says which days are left out, and only then', () => {
	const saved = { id: 1, skipped: null }
	expect(warnSkipped(saved)).toBe(saved)
	expect(showWarning).not.toHaveBeenCalled()
	warnSkipped({ id: 1, skipped: { from: '2027-06-01', to: '2027-06-14' } })
	expect(showWarning).toHaveBeenCalledTimes(1)
	expect(showWarning.mock.calls[0][0]).toContain(`${formatDate('2027-06-01')} to ${formatDate('2027-06-14')}`)
})
