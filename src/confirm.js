// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { showConfirmation } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'

/**
 * Asks before an action, instead of the confirm() of the browser.
 *
 * @param {string} question what happens, shown as plain text
 * @param {string} action label of the confirming button, also the title
 * @return {Promise<boolean>} false as well when the dialog is closed with Escape or ×
 */
export function confirmAction(question, action) {
	return showConfirmation({
		name: action,
		text: question,
		labelConfirm: action,
		labelReject: t('faktura', 'Cancel'),
	}).catch(() => false)
}
