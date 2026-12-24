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
 * a function that saves it, and every open dialog one that asks. Navigation
 * within the app awaits them and stays on the view when one returns false.
 */
let leaveGuard = null
const dialogGuards = []
let leaving = null

/** @param {(() => Promise<boolean>)|null} fn saves the view; resolves false to stay */
export function setLeaveGuard(fn) {
	leaveGuard = fn
}

/**
 * @param {() => Promise<boolean>} fn asks before a dialog is left; resolves false to stay
 * @return {() => void} removes it again
 */
export function addDialogGuard(fn) {
	dialogGuards.push(fn)
	return () => dialogGuards.splice(dialogGuards.indexOf(fn), 1)
}

/** @return {Promise<boolean>} true when the current view may be left */
export function canLeave() {
	// The back button pressed again while the question is open does not ask twice
	leaving ??= askGuards().finally(() => {
		leaving = null
	})
	return leaving
}

/** Asks the dialogs first, the last one opened before the others, then the view */
async function askGuards() {
	for (const guard of [...dialogGuards].reverse()) {
		if (!(await guard())) {
			return false
		}
	}
	return leaveGuard ? await leaveGuard() : true
}

/**
 * Where to return after a detour, e.g. from the company settings back to the
 * invoice whose finalization needed the company address ("invoices/12").
 */
export const returnTo = { hash: null }
