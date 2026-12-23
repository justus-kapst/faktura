// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { n, t } from '@nextcloud/l10n'

/**
 * Explanation of a failed check, by the error kind the server reports.
 *
 * @param {string|null} kind connect, tls, login, mailbox, folder, access, settings, internal
 * @return {string}
 */
export function errorHint(kind) {
	switch (kind) {
		case 'connect':
			return t('faktura', 'The mail server cannot be reached. Check the server name and port.')
		case 'tls':
			return t('faktura', 'The encrypted connection failed. Check the encryption setting; for servers with their own certificate turn off "Verify certificate".')
		case 'login':
			return t('faktura', 'The login was refused. Check user name and password; many providers need an app password for this.')
		case 'mailbox':
			return t('faktura', 'The mail folder does not exist or cannot be used.')
		case 'folder':
			return t('faktura', 'The folder was not found in your files.')
		case 'access':
			return t('faktura', 'The user of this source no longer has write access to the company.')
		case 'settings':
			return t('faktura', 'The settings are incomplete. Open and save them again.')
		default:
			return t('faktura', 'The check failed. Details are in the Nextcloud log.')
	}
}

/**
 * Short summary of the last run, e.g. "2 new drafts, 1 duplicate".
 *
 * @param {object|null} result lastResult of a source
 * @return {string}
 */
export function resultSummary(result) {
	if (!result) {
		return ''
	}
	const parts = []
	parts.push(n('faktura', '%n new draft', '%n new drafts', result.imported ?? 0))
	if (result.duplicates) {
		parts.push(n('faktura', '%n duplicate skipped', '%n duplicates skipped', result.duplicates))
	}
	if (result.failed) {
		parts.push(n('faktura', '%n failed', '%n failed', result.failed))
	}
	if (result.more) {
		parts.push(t('faktura', 'more are waiting for the next check'))
	}
	return parts.join(', ')
}

/**
 * Status label of an inbox item.
 *
 * @param {object} item item from the history
 * @return {string}
 */
export function itemStatus(item) {
	if (item.status === 'imported') {
		return item.expenseId ? t('faktura', 'Draft created') : t('faktura', 'Already a receipt')
	}
	if (item.status === 'reminded') {
		return t('faktura', 'Reminder to fetch the invoice')
	}
	if (item.status === 'duplicate') {
		return t('faktura', 'Duplicate, skipped')
	}
	if (item.status === 'running') {
		return t('faktura', 'Being imported')
	}
	if (item.status === 'retry') {
		return t('faktura', 'Interrupted, tried again at the next check')
	}
	if (item.message === 'died') {
		return t('faktura', 'Failed: the server stopped twice while reading this file. Please add it by hand.')
	}
	if (item.message === 'too_large') {
		return t('faktura', 'Mail too large')
	}
	return t('faktura', 'Failed: {message}', { message: item.message ?? '' })
}

/**
 * Splits server field errors "settings.host" / "settings.rules.0.from" for the form.
 *
 * @param {object} fields field errors of the API
 * @return {{form: object, rules: object}}
 */
export function splitErrors(fields) {
	const form = {}
	const rules = {}
	for (const [key, message] of Object.entries(fields ?? {})) {
		const rule = key.match(/^settings\.rules\.(\d+)\.(\w+)$/)
		if (rule) {
			rules[rule[1] + '.' + rule[2]] = message
		} else {
			form[key.replace(/^settings\./, '')] = message
		}
	}
	return { form, rules }
}
