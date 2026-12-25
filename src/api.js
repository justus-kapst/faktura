// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

/**
 * Thin wrapper around the app's JSON API. @nextcloud/axios adds the CSRF
 * request token automatically.
 *
 * Errors are normalised to ApiError with the server's field messages, so
 * forms can show them next to the inputs.
 */
export class ApiError extends Error {
	constructor(message, status, code, fields = {}, missing = [], body = {}) {
		super(message)
		this.status = status
		this.code = code
		this.fields = fields
		this.missing = missing
		/** full error response, for errors that carry extra data */
		this.body = body
	}
}

/**
 * Whether the error carries messages for single form fields.
 *
 * @param {Error} e failed request
 * @return {boolean}
 */
export function hasFieldErrors(e) {
	return Object.keys(e?.fields ?? {}).length > 0
}

/**
 * Text for a failed request that is shown to the user: the translated server
 * message, or a generic text when the server sent none (network error,
 * PHP error page, proxy timeout). Never empty, so no error stays silent.
 *
 * @param {Error} e failed request
 * @return {string}
 */
export function errorText(e) {
	if (!(e instanceof ApiError)) {
		return e?.message ? t('faktura', e.message) : t('faktura', 'Something went wrong. Please try again.')
	}
	if (e.code === 'network' && e.status === 0) {
		return t('faktura', 'The server cannot be reached. Please check the connection and try again.')
	}
	if (e.status === 401) {
		return t('faktura', 'The session has expired. Please reload the page and log in again.')
	}
	if (e.status === 413) {
		return t('faktura', 'The file is too large for the server.')
	}
	if (hasFieldErrors(e)) {
		// The message of the server only lists the names of the fields
		const texts = [...new Set(Object.values(e.fields).map((text) => t('faktura', text)))]
		return t('faktura', 'Please check the input: {list}', { list: texts.join(', ') }, undefined, { escape: false })
	}
	if (!e.body?.message) {
		return t('faktura', 'The server could not process the request (error {status}). Please try again later.', { status: e.status })
	}
	return t('faktura', e.message)
}

/**
 * Whether it is unknown if the server has carried out the request: the answer
 * was lost, or a proxy gave up waiting for it.
 *
 * @param {Error} e failed request
 * @return {boolean}
 */
export function answerLost(e) {
	return e instanceof ApiError && (e.status === 0 || [502, 503, 504].includes(e.status))
}

/**
 * Saves a draft with the revision it was read with. When the answer to a save
 * was lost, nobody knows whether it arrived. The next one then first sends the
 * same again: the server accepts that from whoever has stored it already, but
 * still refuses it when somebody else changed the draft since.
 *
 * @param {function(object): Promise<{revision: string}>} update sends the data, including "revision"
 * @return {function(object, string): Promise<object>} saves data that is based on a revision;
 * its "settle" returns the revision to delete the draft with
 */
export function draftSaver(update) {
	let lost = null
	const settle = async (revision) => {
		if (!lost || lost.revision !== revision) {
			return revision
		}
		try {
			return (await update(lost.sent)).revision
		} catch (e) {
			// It was never stored if something in it is wrong
			if (!hasFieldErrors(e)) {
				throw e
			}
			return lost.sent.revision
		}
	}
	const save = async (data, revision) => {
		const sent = { ...data, revision: await settle(revision) }
		try {
			const saved = await update(sent)
			lost = null
			return saved
		} catch (e) {
			if (answerLost(e)) {
				lost = { revision, sent }
			}
			throw e
		}
	}
	return Object.assign(save, { settle })
}

/**
 * Messages of the server are translated by their text. One with a number or a
 * name in it ("At most 35 characters") is looked up as "At most {1} characters",
 * one with details at the end as "Not listed in the manifest: {1}". So this has
 * to happen before anything shows it.
 *
 * @param {string} text message of the server
 * @return {string} translated, or the same text if there is nothing to insert
 */
export function withValues(text) {
	if (typeof text !== 'string' || t('faktura', text) !== text) {
		return text
	}
	const values = {}
	const pattern = text.replace(/"(.+)"|\d+/g, (found, quoted) => {
		const key = Object.keys(values).length + 1
		values[key] = quoted ?? found
		return quoted === undefined ? `{${key}}` : `"{${key}}"`
	})
	if (t('faktura', pattern) !== pattern) {
		return t('faktura', pattern, values, undefined, { escape: false })
	}
	const [, start, end] = text.match(/^(.+?): (.+)$/s) ?? []
	if (!start) {
		return text
	}
	// The details may be messages themselves: "RE-7: Already paid"
	const details = end.split('; ').map((part) => t('faktura', withValues(part))).join('; ')
	return t('faktura', start + ': {1}', { 1: details }, undefined, { escape: false })
}

const url = (path) => generateUrl('/apps/faktura/api' + path)

/**
 *
 * @param method
 * @param path
 * @param data
 * @param params
 */
async function request(method, path, data, params) {
	try {
		const response = await axios.request({ method, url: url(path), data, params })
		return response.data
	} catch (error) {
		const body = error.response?.data ?? {}
		const fields = Object.fromEntries(Object.entries(body.fields ?? {}).map(([field, text]) => [field, withValues(text)]))
		throw new ApiError(withValues(body.message) ?? error.message, error.response?.status ?? 0, body.error ?? 'network', fields, body.missing ?? [], body)
	}
}

/**
 * Form data of a statement upload.
 *
 * @param {File} file statement file
 * @param {object|null} mapping CSV column mapping
 * @param {number|null} bankAccountId own account
 * @return {FormData}
 */
function statementForm(file, mapping, bankAccountId) {
	const form = new FormData()
	form.append('file', file)
	if (bankAccountId) {
		form.append('bankAccountId', String(bankAccountId))
	}
	if (mapping) {
		form.append('mapping', JSON.stringify(mapping))
	}
	return form
}

export const api = {
	companies: {
		list: () => request('get', '/companies'),
		create: (data) => request('post', '/companies', data),
		update: (id, data) => request('put', `/companies/${id}`, data),
		design: (id) => request('get', `/companies/${id}/design`),
		updateDesign: (id, data) => request('put', `/companies/${id}/design`, data),
		setLogo: (id, path) => request('post', `/companies/${id}/design/logo`, { path }),
		removeLogo: (id) => request('delete', `/companies/${id}/design/logo`),
		logoUrl: (id) => url(`/companies/${id}/design/logo`),
		/**
		 * URL of a PDF sample invoice with the given (unsaved) settings
		 *
		 * @param {number} id company
		 * @param {object} data design settings
		 */
		storeDesignPreview: (id, data) => request('post', `/companies/${id}/design/preview`, data),
		designPreviewUrl: (id, data) => url(`/companies/${id}/design/preview`) + '?' + new URLSearchParams(data),
		documentSettings: (id) => request('get', `/companies/${id}/document-settings`),
		updateDocumentSettings: (id, data) => request('put', `/companies/${id}/document-settings`, data),
		smallBusiness: (id) => request('get', `/companies/${id}/small-business`),
		firstVatDay: (id) => request('get', `/companies/${id}/first-vat-day`),
		options: (id, language) => request('get', `/companies/${id}/options`, undefined, { language }),
	},
	customers: {
		list: (companyId, q, archived = false) => request('get', `/companies/${companyId}/customers`, undefined, { q, archived }),
		create: (companyId, data) => request('post', `/companies/${companyId}/customers`, data),
		update: (companyId, id, data) => request('put', `/companies/${companyId}/customers/${id}`, data),
		remove: (companyId, id) => request('delete', `/companies/${companyId}/customers/${id}`),
		import: (companyId, rows, dryRun) => request('post', `/companies/${companyId}/customer-import`, { rows, dryRun }),
		vies: (companyId, id) => request('post', `/companies/${companyId}/customers/${id}/vies`),
	},
	documents: {
		list: (companyId, type, status) => request('get', `/companies/${companyId}/documents`, undefined, { type, status }),
		get: (companyId, id) => request('get', `/companies/${companyId}/documents/${id}`),
		create: (companyId, data) => request('post', `/companies/${companyId}/documents`, data),
		// "revision" as read: the server refuses with the code "changed" if the draft is another one by now
		update: (companyId, id, data) => request('put', `/companies/${companyId}/documents/${id}`, data),
		remove: (companyId, id, revision) => request('delete', `/companies/${companyId}/documents/${id}`, undefined, { revision }),
		finalize: (companyId, id, revision) => request('post', `/companies/${companyId}/documents/${id}/finalize`, { revision }),
		smallBusinessChecked: (companyId, id) => request('post', `/companies/${companyId}/documents/${id}/small-business-checked`),
		check: (companyId, id) => request('get', `/companies/${companyId}/documents/${id}/check`),
		setStatus: (companyId, id, status) => request('post', `/companies/${companyId}/documents/${id}/status`, { status }),
		copy: (companyId, id) => request('post', `/companies/${companyId}/documents/${id}/copy`),
		derive: (companyId, id, type) => request('post', `/companies/${companyId}/documents/${id}/derive`, { type }),
		downPayment: (companyId, id, percent) => request('post', `/companies/${companyId}/documents/${id}/down-payment`, { percent }),
		pdfUrl: (companyId, id, download = false) => url(`/companies/${companyId}/documents/${id}/pdf`) + (download ? '?download=1' : ''),
		mailSuggestion: (companyId, id) => request('get', `/companies/${companyId}/documents/${id}/mail`),
		mailServer: (companyId) => request('get', `/companies/${companyId}/mail-server`),
		sendMail: (companyId, id, data) => request('post', `/companies/${companyId}/documents/${id}/mail`, data),
		xmlUrl: (companyId, id) => url(`/companies/${companyId}/documents/${id}/xml`),
		ebInterfaceUrl: (companyId, id) => url(`/companies/${companyId}/documents/${id}/ebinterface`),
		ublUrl: (companyId, id, profile = 'peppol') => url(`/companies/${companyId}/documents/${id}/ubl`) + `?profile=${profile}`,
		ublCheck: (companyId, id, profile = 'peppol') => request('get', `/companies/${companyId}/documents/${id}/ubl`, undefined, { profile, check: 1 }),
	},
	mailAccount: {
		get: (companyId) => request('get', `/companies/${companyId}/mail-account`),
		save: (companyId, data) => request('put', `/companies/${companyId}/mail-account`, data),
		test: (companyId, data) => request('post', `/companies/${companyId}/mail-account/test`, data),
	},
	inbox: {
		list: (companyId) => request('get', `/companies/${companyId}/inbox-sources`),
		defaults: (companyId, type) => request('get', `/companies/${companyId}/inbox-defaults/${type}`),
		create: (companyId, data) => request('post', `/companies/${companyId}/inbox-sources`, data),
		update: (companyId, id, data) => request('put', `/companies/${companyId}/inbox-sources/${id}`, data),
		remove: (companyId, id) => request('delete', `/companies/${companyId}/inbox-sources/${id}`),
		run: (companyId, id, rescan = false) => request('post', `/companies/${companyId}/inbox-sources/${id}/run`, { rescan }),
		items: (companyId, id) => request('get', `/companies/${companyId}/inbox-sources/${id}/items`),
		test: (companyId, settings, password, id = null) => request('post', `/companies/${companyId}/inbox-test`, { settings, password, id }),
	},
	bankSync: {
		get: (companyId) => request('get', `/companies/${companyId}/bank-sync`),
		save: (companyId, data) => request('put', `/companies/${companyId}/bank-sync/settings`, data),
		test: (companyId) => request('post', `/companies/${companyId}/bank-sync/test`),
		institutions: (companyId, country) => request('get', `/companies/${companyId}/bank-sync/institutions`, undefined, { country }),
		connect: (companyId, institution, country, psuType) => request('post', `/companies/${companyId}/bank-sync/connections`, { institution, country, psuType }),
		reconnect: (companyId, id) => request('post', `/companies/${companyId}/bank-sync/connections/${id}/reconnect`),
		assign: (companyId, id, accounts) => request('put', `/companies/${companyId}/bank-sync/connections/${id}/accounts`, { accounts }),
		sync: (companyId, id) => request('post', `/companies/${companyId}/bank-sync/connections/${id}/sync`),
		syncAll: (companyId) => request('post', `/companies/${companyId}/bank-sync/sync`),
		remove: (companyId, id) => request('delete', `/companies/${companyId}/bank-sync/connections/${id}`),
	},
	backup: {
		get: (companyId) => request('get', `/companies/${companyId}/backup`),
		save: (companyId, data) => request('put', `/companies/${companyId}/backup`, data),
		run: (companyId) => request('post', `/companies/${companyId}/backup/run`),
		verify: (companyId, fileId) => request('post', `/companies/${companyId}/backup/${fileId}/verify`),
		downloadUrl: (companyId) => url(`/companies/${companyId}/backup/download`),
	},
	assets: {
		list: (companyId, year) => request('get', `/companies/${companyId}/assets`, undefined, { year }),
		candidates: (companyId) => request('get', `/companies/${companyId}/assets/candidates`),
		create: (companyId, data) => request('post', `/companies/${companyId}/assets`, data),
		update: (companyId, id, data) => request('put', `/companies/${companyId}/assets/${id}`, data),
		remove: (companyId, id) => request('delete', `/companies/${companyId}/assets/${id}`),
	},
	restore: {
		check: (path) => request('post', '/restore/check', { path }),
		run: (path) => request('post', '/restore', { path }),
	},
	members: {
		list: (companyId) => request('get', `/companies/${companyId}/members`),
		add: (companyId, userId, role) => request('post', `/companies/${companyId}/members`, { userId, role }),
		setRole: (companyId, userId, role) => request('put', `/companies/${companyId}/members/${encodeURIComponent(userId)}`, { role }),
		setArchive: (companyId, userId) => request('put', `/companies/${companyId}/members/${encodeURIComponent(userId)}`, { archive: true }),
		remove: (companyId, userId) => request('delete', `/companies/${companyId}/members/${encodeURIComponent(userId)}`),
		/**
		 * Nextcloud users matching the search (core autocomplete, respects the sharing settings)
		 *
		 * @param {string} search part of the name
		 */
		searchUsers: async (search) => {
			const response = await axios.get(generateOcsUrl('core/autocomplete/get'), {
				params: { search, itemType: ' ', itemId: ' ', shareTypes: [0], limit: 10 },
			})
			return response.data.ocs.data.map((u) => ({ id: u.id, label: u.label }))
		},
	},
	payments: {
		list: (companyId, documentId) => request('get', `/companies/${companyId}/documents/${documentId}/payments`),
		create: (companyId, documentId, data) => request('post', `/companies/${companyId}/documents/${documentId}/payments`, data),
		remove: (companyId, documentId, id) => request('delete', `/companies/${companyId}/documents/${documentId}/payments/${id}`),
		setYear: (companyId, documentId, id, year) => request('put', `/companies/${companyId}/documents/${documentId}/payments/${id}/count-year`, { year }),
		charges: (companyId, documentId, amount) => request('put', `/companies/${companyId}/documents/${documentId}/paid-charges`, { amount }),
		keepOverpaid: (companyId, documentId, keep) => request('put', `/companies/${companyId}/documents/${documentId}/overpaid-kept`, { keep }),
		writeOff: (companyId, documentId, data) => request('post', `/companies/${companyId}/documents/${documentId}/write-off`, data),
		setOff: (companyId, documentId, data) => request('post', `/companies/${companyId}/documents/${documentId}/set-off`, data),
		reverse: (companyId, documentId, paymentId, reason) => request('post', `/companies/${companyId}/documents/${documentId}/payments/${paymentId}/reverse`, { reason }),
	},
	dunning: {
		overdue: (companyId) => request('get', `/companies/${companyId}/dunning`),
		settings: (companyId) => request('get', `/companies/${companyId}/dunning/settings`),
		updateSettings: (companyId, data) => request('put', `/companies/${companyId}/dunning/settings`, data),
		history: (companyId, documentId) => request('get', `/companies/${companyId}/documents/${documentId}/dunnings`),
		create: (companyId, documentId) => request('post', `/companies/${companyId}/documents/${documentId}/dunnings`),
		/**
		 * letter of the next reminder, without issuing it
		 *
		 * @param companyId
		 * @param documentId
		 */
		previewUrl: (companyId, documentId) => url(`/companies/${companyId}/documents/${documentId}/dunnings/preview`),
		pdfUrl: (companyId, id) => url(`/companies/${companyId}/dunnings/${id}/pdf`),
		mailSuggestion: (companyId, id) => request('get', `/companies/${companyId}/dunnings/${id}/mail`),
		sendMail: (companyId, id, data) => request('post', `/companies/${companyId}/dunnings/${id}/mail`, data),
		autoState: (companyId) => request('get', `/companies/${companyId}/dunning/auto`),
		approve: (companyId, documentIds) => request('post', `/companies/${companyId}/dunning/approve`, { documentIds }),
		block: (companyId, documentId, blocked) => request('put', `/companies/${companyId}/documents/${documentId}/dunning-block`, { blocked }),
	},
	bank: {
		/**
		 * @param {number} companyId company
		 * @param {File} file statement file
		 * @param {object|null} mapping CSV column mapping (null: stored one)
		 * @param {boolean} saveMapping store the mapping for next time
		 * @param {number|null} bankAccountId own account of the statement (null: by IBAN or the only one)
		 * @param {number[]} skip indexes of transactions (from the preview) not to import
		 */
		upload: (companyId, file, mapping = null, saveMapping = false, bankAccountId = null, skip = []) => {
			const form = statementForm(file, mapping, bankAccountId)
			if (mapping) {
				form.append('saveMapping', saveMapping ? '1' : '0')
			}
			// Also when empty: without it the server leaves out all possible duplicates
			form.append('skip', JSON.stringify(skip))
			return request('post', `/companies/${companyId}/bank/imports`, form)
		},
		/**
		 * Dry run: what the upload would import (new / already imported / possibly imported).
		 *
		 * @param {number} companyId company
		 * @param {File} file statement file
		 * @param {object|null} mapping CSV column mapping (null: stored one)
		 * @param {number|null} bankAccountId own account of the statement
		 */
		preview: (companyId, file, mapping = null, bankAccountId = null) => request('post', `/companies/${companyId}/bank/imports/preview`, statementForm(file, mapping, bankAccountId)),
		history: (companyId) => request('get', `/companies/${companyId}/bank/imports`),
		entries: (companyId, status) => request('get', `/companies/${companyId}/bank/entries`, undefined, { status }),
		openDocuments: (companyId) => request('get', `/companies/${companyId}/bank/open-documents`),
		confirm: (companyId, id, allocations) => request('post', `/companies/${companyId}/bank/entries/${id}/confirm`, { allocations }),
		returnDebit: (companyId, id) => request('post', `/companies/${companyId}/bank/entries/${id}/return-debit`),
		expenses: (companyId, id) => request('get', `/companies/${companyId}/bank/entries/${id}/expenses`),
		assignExpense: (companyId, id, expenseId = null) => request('post', `/companies/${companyId}/bank/entries/${id}/expense`, { expenseId }),
		ignore: (companyId, id) => request('post', `/companies/${companyId}/bank/entries/${id}/ignore`),
		reopen: (companyId, id) => request('post', `/companies/${companyId}/bank/entries/${id}/reopen`),
		csvMapping: (companyId, bankAccountId = null) => request('get', `/companies/${companyId}/bank/csv-mapping`, undefined, bankAccountId ? { bankAccountId } : undefined),
		saveCsvMapping: (companyId, mapping) => request('put', `/companies/${companyId}/bank/csv-mapping`, mapping),
		accounts: (companyId) => request('get', `/companies/${companyId}/bank/accounts`),
		createAccount: (companyId, data) => request('post', `/companies/${companyId}/bank/accounts`, data),
		updateAccount: (companyId, id, data) => request('put', `/companies/${companyId}/bank/accounts/${id}`, data),
	},
	sepa: {
		mandates: (companyId, customerId) => request('get', `/companies/${companyId}/sepa/mandates`, undefined, { customerId }),
		createMandate: (companyId, data) => request('post', `/companies/${companyId}/sepa/mandates`, data),
		updateMandate: (companyId, id, data) => request('put', `/companies/${companyId}/sepa/mandates/${id}`, data),
		revokeMandate: (companyId, id) => request('post', `/companies/${companyId}/sepa/mandates/${id}/revoke`),
		removeMandate: (companyId, id) => request('delete', `/companies/${companyId}/sepa/mandates/${id}`),
		candidates: (companyId, collectionDate) => request('get', `/companies/${companyId}/sepa/candidates`, undefined, { collectionDate }),
		runs: (companyId) => request('get', `/companies/${companyId}/sepa/runs`),
		createRun: (companyId, data) => request('post', `/companies/${companyId}/sepa/runs`, data),
		cancelRun: (companyId, id) => request('post', `/companies/${companyId}/sepa/runs/${id}/cancel`),
		markRunPaid: (companyId, id, paidOn) => request('post', `/companies/${companyId}/sepa/runs/${id}/paid`, { paidOn }),
		xmlUrl: (companyId, id) => url(`/companies/${companyId}/sepa/runs/${id}/xml`),
	},
	recurring: {
		list: (companyId) => request('get', `/companies/${companyId}/recurring`),
		create: (companyId, data) => request('post', `/companies/${companyId}/recurring`, data),
		update: (companyId, id, data) => request('put', `/companies/${companyId}/recurring/${id}`, data),
		remove: (companyId, id) => request('delete', `/companies/${companyId}/recurring/${id}`),
	},
	fixedCosts: {
		list: (companyId) => request('get', `/companies/${companyId}/fixed-costs`),
		create: (companyId, data) => request('post', `/companies/${companyId}/fixed-costs`, data),
		update: (companyId, id, data) => request('put', `/companies/${companyId}/fixed-costs/${id}`, data),
		remove: (companyId, id) => request('delete', `/companies/${companyId}/fixed-costs/${id}`),
		missing: (companyId) => request('get', `/companies/${companyId}/fixed-costs/missing-receipts`),
		suggestions: (companyId) => request('get', `/companies/${companyId}/fixed-costs/suggestions`),
		dismiss: (companyId, key) => request('post', `/companies/${companyId}/fixed-costs/suggestions/dismiss`, { key }),
	},
	vehicles: {
		list: (companyId, q, archived = false) => request('get', `/companies/${companyId}/vehicles`, undefined, { q, archived }),
		create: (companyId, data) => request('post', `/companies/${companyId}/vehicles`, data),
		update: (companyId, id, data) => request('put', `/companies/${companyId}/vehicles/${id}`, data),
		remove: (companyId, id) => request('delete', `/companies/${companyId}/vehicles/${id}`),
	},
	articles: {
		list: (companyId, q, archived = false) => request('get', `/companies/${companyId}/articles`, undefined, { q, archived }),
		create: (companyId, data) => request('post', `/companies/${companyId}/articles`, data),
		update: (companyId, id, data) => request('put', `/companies/${companyId}/articles/${id}`, data),
		remove: (companyId, id) => request('delete', `/companies/${companyId}/articles/${id}`),
		import: (companyId, rows, dryRun) => request('post', `/companies/${companyId}/article-import`, { rows, dryRun }),
	},
	expenses: {
		list: (companyId, params) => request('get', `/companies/${companyId}/expenses`, undefined, params),
		categories: (companyId) => request('get', `/companies/${companyId}/expense-categories`),
		get: (companyId, id) => request('get', `/companies/${companyId}/expenses/${id}`),
		create: (companyId, data) => request('post', `/companies/${companyId}/expenses`, data),
		// "revision" as read, see documents
		update: (companyId, id, data) => request('put', `/companies/${companyId}/expenses/${id}`, data),
		remove: (companyId, id, revision) => request('delete', `/companies/${companyId}/expenses/${id}`, undefined, { revision }),
		book: (companyId, id, revision, unpaid = false) => request('post', `/companies/${companyId}/expenses/${id}/book`, { revision, unpaid }),
		unpaid: (companyId) => request('get', `/companies/${companyId}/unpaid-expenses`),
		pay: (companyId, id, data) => request('post', `/companies/${companyId}/expenses/${id}/payment`, data),
		unpay: (companyId, id) => request('delete', `/companies/${companyId}/expenses/${id}/payment`),
		reverse: (companyId, id, date, reason) => request('post', `/companies/${companyId}/expenses/${id}/reverse`, { date, reason }),
		setYear: (companyId, id, year) => request('put', `/companies/${companyId}/expenses/${id}/count-year`, { year }),
		fileUrl: (companyId, id) => url(`/companies/${companyId}/expenses/${id}/file`),
		travelAllowance: (companyId, data) => request('post', `/companies/${companyId}/travel-allowance`, data),
		importPaths: (companyId, paths) => request('post', `/companies/${companyId}/expense-import`, { paths }),
		/**
		 * @param {number} companyId company
		 * @param {File} file receipt to store in the inbox folder
		 */
		upload: (companyId, file) => {
			const form = new FormData()
			form.append('file', file)
			return request('post', `/companies/${companyId}/expense-upload`, form)
		},
		scan: (companyId, filePath) => request('post', `/companies/${companyId}/receipt-scan`, { filePath }),
		scanResult: (companyId, taskId) => request('get', `/companies/${companyId}/receipt-scan/${taskId}`),
	},
	vatReturn: (companyId, year, period) => request('get', `/companies/${companyId}/vat-return/${year}/${period}`),
	chooseVatMonth: (companyId, documentId, month) => request('put', `/companies/${companyId}/documents/${documentId}/vat-month`, { month }),
	vatPayments: {
		list: (companyId, year) => request('get', `/companies/${companyId}/vat-payments/${year}`),
		create: (companyId, data) => request('post', `/companies/${companyId}/vat-payments`, data),
		update: (companyId, id, data) => request('put', `/companies/${companyId}/vat-payments/${id}`, data),
		remove: (companyId, id) => request('delete', `/companies/${companyId}/vat-payments/${id}`),
	},
	cashBasis: {
		year: (companyId, year) => request('get', `/companies/${companyId}/cash-basis/${year}`),
		csvUrl: (companyId, year) => url(`/companies/${companyId}/cash-basis/${year}/csv`),
		pdfUrl: (companyId, year) => url(`/companies/${companyId}/cash-basis/${year}/pdf`),
	},
	cashBook: {
		month: (companyId, month) => request('get', `/companies/${companyId}/cash-book`, undefined, month ? { month } : undefined),
		income: (companyId, from) => request('get', `/companies/${companyId}/cash-book/income`, undefined, { from }),
		start: (companyId, data) => request('post', `/companies/${companyId}/cash-book`, data),
		add: (companyId, data) => request('post', `/companies/${companyId}/cash-book/entries`, data),
		reverse: (companyId, id, date, reason) => request('post', `/companies/${companyId}/cash-book/entries/${id}/reverse`, { date, reason }),
		correct: (companyId, id, data) => request('post', `/companies/${companyId}/cash-book/entries/${id}/correct`, data),
		uploadReceipt: (companyId, file) => {
			const form = new FormData()
			form.append('file', file)
			return request('post', `/companies/${companyId}/cash-book/receipts`, form)
		},
		voucherUrl: (companyId, id) => url(`/companies/${companyId}/cash-book/entries/${id}/voucher`),
		dayPdfUrl: (companyId, date) => url(`/companies/${companyId}/cash-book/days/${date}/pdf`),
		csvUrl: (companyId, from, until) => url(`/companies/${companyId}/cash-book/export`) + `?from=${from}&until=${until}`,
		fileUrl: (companyId, id) => url(`/companies/${companyId}/cash-book/entries/${id}/file`),
		count: (companyId, data) => request('post', `/companies/${companyId}/cash-book/counts`, data),
		close: (companyId, month) => request('post', `/companies/${companyId}/cash-book/${month}/close`),
		pdfUrl: (companyId, month) => url(`/companies/${companyId}/cash-book/${month}/pdf`),
	},
	accounting: {
		settings: (companyId) => request('get', `/companies/${companyId}/accounting-settings`),
		saveSettings: (companyId, data) => request('put', `/companies/${companyId}/accounting-settings`, data),
		creditors: (companyId) => request('get', `/companies/${companyId}/accounting-creditors`),
		updateCreditor: (companyId, id, account) => request('put', `/companies/${companyId}/accounting-creditors/${id}`, { account }),
		preview: (companyId, format, year, period) => request('get', `/companies/${companyId}/accounting-export/${format}/${year}/${period}/preview`),
		downloadUrl: (companyId, format, year, period, receipts = false) => url(`/companies/${companyId}/accounting-export/${format}/${year}/${period}`) + (receipts ? '?receipts=1' : ''),
	},
}
