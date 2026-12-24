// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import QuestionDialog from './components/QuestionDialog.vue'

/**
 * Asks before an action, instead of the confirm() of the browser. All texts
 * are shown as plain text.
 *
 * @param {object} question what to ask
 * @param {string} question.title the question, e.g. "Delete payment?"
 * @param {string} question.action label of the confirming button
 * @param {{name: string, details?: string, amount?: string}} [question.subject] what it is about
 * @param {string[]} [question.lines] what happens, one paragraph each
 * @param {{href: string, label: string}} [question.link] something to look at before answering, opened in a new tab
 * @param {string} [question.icon] icon of the button (path of @mdi/js)
 * @param {boolean} [question.destructive] red button
 * @return {Promise<boolean>} false as well when the dialog is closed with Escape or ×
 */
export function confirmAction(question) {
	return spawnDialog(QuestionDialog, question).then((answer) => answer === true, () => false)
}
