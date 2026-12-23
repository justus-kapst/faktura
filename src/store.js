// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { computed, reactive } from 'vue'
import { api } from './api.js'

const STORAGE_KEY = 'faktura.companyId'

/** App-wide state: the user's companies and the one currently selected. */
export const state = reactive({
	loading: true,
	companies: [],
	companyId: null,
	options: { vatRates: [], units: {} },
})

export const currentCompany = computed(() => state.companies.find((c) => c.id === state.companyId) ?? null)

/** Read-only member of the current company: write actions are hidden. */
export const isViewer = computed(() => currentCompany.value?.role === 'viewer')

/**
 *
 * @param id
 */
function remember(id) {
	try {
		window.localStorage.setItem(STORAGE_KEY, String(id))
	} catch {
		// private mode etc.: not remembering is fine
	}
}

/**
 *
 */
function remembered() {
	try {
		return Number(window.localStorage.getItem(STORAGE_KEY)) || null
	} catch {
		return null
	}
}

/**
 *
 */
export async function loadCompanies() {
	state.loading = true
	try {
		state.companies = await api.companies.list()
		const wanted = state.companyId ?? remembered()
		const id = state.companies.some((c) => c.id === wanted) ? wanted : (state.companies[0]?.id ?? null)
		await selectCompany(id)
	} finally {
		state.loading = false
	}
}

/**
 *
 * @param id
 */
export async function selectCompany(id) {
	if (id !== state.companyId) {
		// VAT rates of the previous company must not be offered
		state.options = { vatRates: [], units: {} }
	}
	state.companyId = id
	if (id === null) {
		return
	}
	remember(id)
	const options = await api.companies.options(id, 'de')
	if (state.companyId === id) {
		state.options = options
	}
}

/**
 *
 * @param company
 */
export function upsertCompany(company) {
	const index = state.companies.findIndex((c) => c.id === company.id)
	if (index === -1) {
		state.companies.push(company)
	} else {
		state.companies[index] = { ...state.companies[index], ...company }
	}
}

/*
 * Navigation guard: a view with unsaved work (the document editor) registers
 * a function that saves it. Navigation within the app awaits it and stays on
 * the view when it returns false.
 */
let leaveGuard = null

/** @param {(() => Promise<boolean>)|null} fn saves the view; resolves false to stay */
export function setLeaveGuard(fn) {
	leaveGuard = fn
}

/** @return {Promise<boolean>} true when the current view may be left */
export async function canLeave() {
	return leaveGuard ? await leaveGuard() : true
}

/**
 * Where to return after a detour, e.g. from the company settings back to the
 * invoice whose finalization needed the company address ("invoices/12").
 */
export const returnTo = { hash: null }
