// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// What goes wrong in everyday work with the cash book: amounts typed in many
// ways, double clicks, a lost connection, a closed dialog, unsuitable files,
// two people at once. In a company of its own, runs after the main flows.
import { expect, test } from '@playwright/test'
import { Buffer } from 'node:buffer'

const app = '/index.php/apps/faktura/'
const headers = { 'OCS-APIRequest': 'true' }
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64')

const iso = (date) => date.toLocaleDateString('sv-SE', { timeZone: 'Europe/Vienna' })
const today = iso(new Date())
const lastMonth = iso(new Date(Date.UTC(Number(today.slice(0, 4)), Number(today.slice(5, 7)) - 2, 1, 12))).slice(0, 7)
const monthName = (month) => new Date(month + '-15').toLocaleDateString('de-AT', { month: 'long', year: 'numeric' })

let companyId
let companyName

test.describe.configure({ mode: 'serial' })
test.use({ actionTimeout: 15_000 })

/**
 * Pattern for an amount, whatever is used to group thousands
 *
 * @param {string} amount e.g. "1200,00"
 */
const eur = (amount) => new RegExp('(^|[^\\d])' + amount.replace(/(\d)(?=\d{3},)/, '$1[.\\s\\u00a0\\u202f]?') + '\\s?EUR')

/**
 * @param {import('@playwright/test').Page} page browser page
 * @param {string} method HTTP method
 * @param {string} path below the company
 * @param {object} data body
 */
async function api(page, method, path, data) {
	const answer = await page.request.fetch(app + 'api/companies' + path, { method, headers, data })
	expect(answer.ok(), path + ' ' + await answer.text()).toBe(true)
	return answer.json()
}

const entries = async (page, month = today.slice(0, 7)) => (await api(page, 'GET', `/${companyId}/cash-book?month=${month}`)).entries
const dialog = (page, name) => page.getByRole('dialog', { name })
const amountField = (scope) => scope.getByRole('textbox', { name: /^Betrag/ })

/** @param {import('@playwright/test').Page} page browser page */
async function openBook(page) {
	await page.goto(app + '#/cash-book')
	await expect(page.getByRole('heading', { name: 'Kassenbuch', exact: true })).toBeVisible()
}

/**
 * @param {import('@playwright/test').Page} page browser page
 * @param {import('@playwright/test').Locator} scope open dialog
 * @param {RegExp} name kind of entry
 */
async function chooseType(page, scope, name) {
	await scope.getByRole('combobox', { name: 'Art der Buchung' }).click()
	await page.getByRole('option', { name }).click()
}

test.beforeEach(async ({ page }, testInfo) => {
	if (!companyId) {
		// A retry starts over with a company of its own
		companyName = 'Kasse Alltag' + (testInfo.retry ? ' ' + testInfo.retry : '')
		const company = await api(page, 'POST', '', { name: companyName, countryCode: 'AT', vatId: 'ATU12345675', street: 'Ring 1', postalCode: '1010', city: 'Wien' })
		companyId = company.id
	}
	await page.addInitScript((id) => localStorage.setItem('faktura.companyId', String(id)), companyId)
})

test('start: the amount is shown as it was understood and has to be confirmed', async ({ page }) => {
	await openBook(page)
	await expect(page.getByText('Das ist ein Kassenbuch, keine Registrierkasse')).toBeVisible()
	await expect(page.getByText(/^Österreich: Eine Registrierkasse mit Signatur/)).toBeVisible()
	const opening = page.getByRole('textbox', { name: 'Anfangsbestand' })
	const start = page.getByRole('button', { name: 'Kassenbuch beginnen' })
	await start.click()
	await expect(page.getByText('Pflichtfeld')).toBeVisible()
	await opening.fill('zwölf')
	await expect(page.getByText('Bitte den Betrag so eingeben')).toBeVisible()
	await opening.fill('1.200')
	await expect(page.getByText(/^\s*=/)).toContainText(eur('1200,00'))
	await page.getByLabel(/Beginn|Startdatum|erster Tag/i).first().fill(lastMonth + '-01')
	await start.click()
	const confirm = dialog(page, 'Kassenbuch beginnen?')
	await expect(confirm.getByText(eur('1200,00'))).toBeVisible()
	await expect(confirm.getByText('Das Kassenbuch ersetzt keine Registrierkasse.')).toBeVisible()
	await confirm.getByRole('button', { name: 'Abbrechen' }).click()
	await expect(opening).toHaveValue('1.200')
	await start.click()
	await confirm.getByRole('button', { name: 'Kassenbuch beginnen' }).click()
	await expect(page.locator('.cash-book__balance')).toContainText(eur('1200,00'))
})

test('a double click or Enter records one entry', async ({ page }) => {
	await openBook(page)
	await page.getByRole('button', { name: 'Geld rein' }).click()
	const sale = dialog(page, 'Geld rein')
	await sale.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(sale.getByText('Bitte die markierten Felder prüfen')).toBeVisible()
	await expect(sale.getByText('Pflichtfeld').first()).toBeVisible()
	await sale.getByRole('textbox', { name: 'Was wurde verkauft' }).fill('Tisch')
	await amountField(sale).fill('1.234,50 €')
	await sale.getByRole('button', { name: 'Buchung erfassen' }).dblclick()
	await expect(sale).toBeHidden()
	await expect(page.getByText(/erfasst\. Bestand heute: 2[.\s\u00a0\u202f]?434,50/)).toBeVisible()
	expect((await entries(page)).map((e) => e.amount)).toEqual([123450])

	await page.getByRole('button', { name: 'Geld rein' }).click()
	await sale.getByRole('textbox', { name: 'Was wurde verkauft' }).fill('Lampe')
	await amountField(sale).fill('12,5')
	await amountField(sale).press('Enter')
	await expect(sale).toBeHidden()
	expect((await entries(page)).map((e) => e.amount)).toEqual([123450, 1250])
})

test('input is not thrown away without asking', async ({ page }) => {
	await openBook(page)
	await page.getByRole('button', { name: 'Geld raus' }).click()
	const out = dialog(page, 'Geld raus')
	await out.getByRole('button', { name: 'Abbrechen' }).click()
	await expect(out).toBeHidden()

	await page.getByRole('button', { name: 'Geld raus' }).click()
	await amountField(out).fill('55')
	const ask = dialog(page, 'Eingaben verwerfen?')
	await out.getByRole('button', { name: 'Schließen' }).click()
	await ask.getByRole('button', { name: 'Abbrechen' }).click()
	await expect(ask).toBeHidden()
	await expect(amountField(out)).toHaveValue('55')
	await out.getByRole('button', { name: 'Abbrechen' }).click()
	await expect(ask).toBeVisible()
	await page.keyboard.press('Escape')
	await expect(ask).toBeHidden()
	await expect(amountField(out)).toHaveValue('55')
	await out.getByRole('button', { name: 'Abbrechen' }).click()
	await ask.getByRole('button', { name: 'Verwerfen' }).click()
	await expect(ask).toBeHidden()
	await expect(out).toBeHidden()
	expect(await entries(page)).toHaveLength(2)
})

test('a lost answer does not lead to a second entry', async ({ page }) => {
	await openBook(page)
	await page.getByRole('button', { name: 'Geld raus' }).click()
	const out = dialog(page, 'Geld raus')
	await chooseType(page, out, /Privatentnahme/)
	await amountField(out).fill('20')
	// The server records the entry, but its answer gets lost
	await page.route('**/cash-book/entries', async (route) => {
		await route.fetch()
		await route.abort()
	}, { times: 1 })
	await out.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(out.getByText('Die Verbindung wurde unterbrochen')).toBeVisible()
	await out.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(out).toBeHidden()
	expect((await entries(page)).map((e) => e.amount)).toEqual([123450, 1250, -2000])
})

test('changing the kind of entry keeps no wrong text and adds up the amounts', async ({ page }) => {
	await openBook(page)
	await page.getByRole('button', { name: 'Geld rein' }).click()
	const sale = dialog(page, 'Geld rein')
	await amountField(sale).fill('10')
	await sale.getByRole('button', { name: 'Weiterer Steuersatz' }).click()
	await amountField(sale).last().fill('5,50')
	await chooseType(page, sale, /Privateinlage/)
	await expect(amountField(sale)).toHaveValue('15,50')
	await sale.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(sale).toBeHidden()
	expect((await entries(page)).at(-1)).toMatchObject({ type: 'private_deposit', amount: 1550, text: 'Privateinlage' })
})

test('purchase with a photo; unsuitable files are explained', async ({ page }) => {
	await openBook(page)
	await page.getByRole('button', { name: 'Geld raus' }).click()
	const out = dialog(page, 'Geld raus')
	const file = out.locator('input[type=file]')
	await file.setInputFiles({ name: 'IMG_1.heic', mimeType: 'image/heic', buffer: Buffer.from('....ftypheic') })
	await expect(out.getByText('JPG, PNG, WebP und PDF')).toBeVisible()
	await file.setInputFiles({ name: 'gross.png', mimeType: 'image/png', buffer: Buffer.alloc(21 * 1024 * 1024, 1) })
	await expect(out.getByText('20 MB')).toBeVisible()
	await file.setInputFiles({ name: 'bon.png', mimeType: 'image/png', buffer: PNG })
	await expect(out.getByText(/bon.*\.png/)).toBeVisible()
	await out.getByRole('button', { name: 'Entfernen' }).click()
	await expect(out.getByText(/bon.*\.png/)).toBeHidden()
	await file.setInputFiles({ name: 'bon.png', mimeType: 'image/png', buffer: PNG })
	await expect(out.getByText(/bon.*\.png/)).toBeVisible()
	await out.getByRole('textbox', { name: 'Geschäft oder Lieferant' }).fill('Baumarkt')
	await out.getByRole('combobox', { name: 'Kategorie' }).click()
	await page.getByRole('option', { name: /Büro/ }).first().click()
	await out.getByRole('textbox', { name: 'Was wurde gekauft' }).fill('Schrauben')
	await amountField(out).fill('24')
	await out.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(out).toBeHidden()
	const row = page.getByRole('row', { name: /Baumarkt.*Schrauben/ })
	await expect(row.getByRole('img', { name: 'Mit Beleg' })).toBeVisible()
	const entry = (await entries(page)).at(-1)
	expect(entry).toMatchObject({ type: 'expense', amount: -2400, hasReceipt: true, taxes: [{ net: -2000, tax: -400 }] })

	// To the expense and back to the cash book
	await row.getByRole('button', { name: 'Aktionen' }).click()
	await page.getByRole('menuitem', { name: 'Ausgabe öffnen' }).click()
	await expect(page.getByText('Baumarkt').first()).toBeVisible()
	await page.getByRole('main').getByRole('button', { name: 'Kassenbuch', exact: true }).click()
	await expect(page.getByRole('heading', { name: 'Kassenbuch', exact: true })).toBeVisible()
})

test('correcting an entry of last month names the consequences and can drop the receipt', async ({ page }) => {
	const sale = await api(page, 'POST', `/${companyId}/cash-book/entries`, { type: 'income', amount: '60', vatRate: '20', text: 'Sessel', date: lastMonth + '-03' })
	await openBook(page)
	await page.getByRole('combobox', { name: 'Monat' }).click()
	await page.getByRole('option').filter({ hasText: monthName(lastMonth) }).click()
	const row = page.getByRole('row', { name: new RegExp(sale.number) })
	await row.getByRole('button', { name: 'Aktionen' }).click()
	await page.getByRole('menuitem', { name: 'Stornieren' }).click()
	const reversal = dialog(page, sale.number + ' stornieren?')
	await expect(reversal.getByText('Umsatzsteuer-Voranmeldung')).toBeHidden()
	await reversal.getByLabel('Datum des Stornos').fill(today)
	await expect(reversal.getByText(/muss sie eventuell berichtigt|müssen Umsatzsteuer und Gewinn/)).toBeVisible()
	await reversal.getByRole('button', { name: 'Abbrechen' }).click()

	await row.getByRole('button', { name: 'Aktionen' }).click()
	await page.getByRole('menuitem', { name: 'Korrigieren' }).click()
	const fix = dialog(page, sale.number + ' korrigieren')
	await expect(fix.getByText('Wird im ' + monthName(lastMonth) + ' gebucht')).toBeVisible()
	await amountField(fix).fill('66')
	await fix.getByRole('button', { name: 'Korrigieren' }).click()
	await expect(fix.getByText('Pflichtfeld')).toBeVisible()
	await fix.getByRole('textbox', { name: 'Grund der Korrektur' }).fill('Zahlendreher')
	await fix.getByRole('button', { name: 'Korrigieren' }).click()
	await expect(fix).toBeHidden()
	expect((await entries(page, lastMonth)).map((e) => e.amount)).toEqual([6000, 6600, -6000])
})

test('cash count: nothing is recorded by accident or against an old balance', async ({ page }) => {
	await openBook(page)
	await page.getByRole('button', { name: 'Kassensturz' }).click()
	const count = dialog(page, 'Kassensturz')
	const record = count.getByRole('button', { name: 'Kassensturz erfassen' })
	await record.click()
	await expect(count.getByText('Pflichtfeld')).toBeVisible()
	const before = (await api(page, 'GET', `/${companyId}/cash-book`)).balance
	await count.getByRole('textbox', { name: 'Gezählter Betrag' }).fill(String(before / 100).replace('.', ','))
	await expect(count.getByText(/stimmt|Differenz/).first()).toBeVisible()
	// Someone else records something meanwhile
	await api(page, 'POST', `/${companyId}/cash-book/entries`, { type: 'to_bank', amount: '10', date: today })
	await record.click()
	await expect(count.getByText('Das Kassenbuch hat sich inzwischen geändert')).toBeVisible()
	await count.getByRole('textbox', { name: 'Gezählter Betrag' }).fill(String((before - 1000) / 100).replace('.', ','))
	await record.click()
	await expect(count).toBeHidden()
	await expect(page.getByText('stimmt mit dem Kassenbuch überein')).toBeVisible()
	const { counts } = await api(page, 'GET', `/${companyId}/cash-book`)
	expect(counts).toHaveLength(1)
	expect(counts[0]).toMatchObject({ difference: 0, booked: false })
	// An entry made afterwards is no cash difference, but it is pointed out until it is taken back
	const later = await api(page, 'POST', `/${companyId}/cash-book/entries`, { type: 'private_deposit', amount: '3', date: today })
	await page.reload()
	await expect(page.getByText('stimmt mit dem Kassenbuch überein')).toBeVisible()
	await expect(page.getByText('seitdem geändert')).toBeVisible()
	await api(page, 'POST', `/${companyId}/cash-book/entries/${later.id}/reverse`, { reason: 'Test' })
	await page.reload()
	await expect(page.getByText('stimmt mit dem Kassenbuch überein')).toBeVisible()
	await expect(page.getByText('seitdem geändert')).toBeHidden()
})

test('invoice paid in cash, paid back in cash, and back to the month', async ({ page }) => {
	const customer = await api(page, 'POST', `/${companyId}/customers`, { name: 'Huber GmbH', countryCode: 'AT', street: 'Weg 1', postalCode: '1010', city: 'Wien' })
	const draft = await api(page, 'POST', `/${companyId}/documents`, { type: 'invoice', customerId: customer.id, lines: [{ name: 'Arbeit', quantity: '1', unitCode: 'C62', unitPrice: '100', vatRateKey: 'standard' }] })
	await api(page, 'POST', `/${companyId}/documents/${draft.id}/finalize`)
	await page.goto(app + '#/invoices/' + draft.id)
	await page.getByRole('combobox', { name: 'Zahlungsart' }).click()
	await page.getByRole('option', { name: 'Bar', exact: true }).click()
	await amountField(page).fill('120')
	await page.getByRole('button', { name: 'Zahlung erfassen' }).click()
	await expect(page.getByText('Zahlung erfasst und ins Kassenbuch eingetragen')).toBeVisible()

	const credit = await api(page, 'POST', `/${companyId}/documents/${draft.id}/derive`, { type: 'credit_note' })
	const creditId = credit.id ?? credit.document.id
	await api(page, 'POST', `/${companyId}/documents/${creditId}/finalize`)
	await openBook(page)
	await page.goto(app + '#/invoices/' + creditId)
	await expect(page.getByText('Nur wenn Geld an den Kunden zurückgezahlt wurde')).toBeVisible()
	await page.getByRole('combobox', { name: 'Zahlungsart' }).click()
	await page.getByRole('option', { name: 'Bar', exact: true }).click()
	await page.getByRole('button', { name: 'Rückzahlung erfassen' }).click()
	await expect(page.getByText('Zahlung erfasst und ins Kassenbuch eingetragen')).toBeVisible()
	await expect.poll(async () => (await entries(page)).slice(-2).map((e) => e.amount)).toEqual([12000, -12000])

	await openBook(page)
	await page.getByRole('row', { name: /Huber/ }).first().getByRole('button', { name: 'Aktionen' }).click()
	await page.getByRole('menuitem', { name: 'Rechnung öffnen' }).click()
	await expect(page.getByRole('main').getByRole('button', { name: 'Kassenbuch', exact: true })).toBeVisible()
	await page.getByRole('main').getByRole('button', { name: 'Kassenbuch', exact: true }).click()
	await expect(page.getByRole('heading', { name: 'Kassenbuch', exact: true })).toBeVisible()
})

test('search finds amounts however they are typed', async ({ page }) => {
	await api(page, 'POST', `/${companyId}/cash-book/entries`, { type: 'private_deposit', amount: '1', date: today })
	await openBook(page)
	const search = page.getByRole('searchbox', { name: 'In diesem Monat suchen' }).or(page.getByRole('textbox', { name: 'In diesem Monat suchen' }))
	for (const text of ['1234,50', '1.234,50', 'tisch']) {
		await search.fill(text)
		await expect(page.locator('.cash-book__table:not(.cash-book__categories) tbody tr')).toHaveCount(1)
	}
	await search.fill('gibt es nicht')
	await expect(page.getByText('Nichts gefunden.')).toBeVisible()
	await page.getByRole('combobox', { name: 'Monat' }).click()
	await page.getByRole('option').filter({ hasText: monthName(lastMonth) }).click()
	await expect(page.locator('.cash-book__table:not(.cash-book__categories) tbody tr')).toHaveCount(3)
})

test('closing a month shows what is closed; later corrections are dated today', async ({ page }) => {
	await openBook(page)
	await page.getByRole('button', { name: 'Monat abschließen' }).click()
	const close = dialog(page, monthName(lastMonth) + ' abschließen?')
	await expect(close.getByText('Anzahl Buchungen: 3')).toBeVisible()
	await expect(close.getByText('gibt es keinen Kassensturz')).toBeVisible()
	await close.getByRole('button', { name: 'Monat abschließen' }).dblclick()
	await expect(page.getByText('Abgeschlossen am')).toBeVisible()
	await page.getByRole('row', { name: /Sessel.*66/ }).first().getByRole('button', { name: 'Aktionen' }).click()
	await page.getByRole('menuitem', { name: 'Korrigieren' }).click()
	const fix = dialog(page, /korrigieren/)
	await expect(fix.getByText(/muss sie eventuell berichtigt|müssen Umsatzsteuer und Gewinn/)).toBeVisible()
	await amountField(fix).fill('60')
	await fix.getByRole('textbox', { name: 'Grund der Korrektur' }).fill('Preis falsch')
	await fix.getByRole('button', { name: 'Korrigieren' }).click()
	await expect(fix).toBeHidden()
	await expect(page.locator('.cash-book__month')).toContainText(monthName(today.slice(0, 7)))
	expect((await entries(page)).slice(-2).map((e) => [e.amount, e.date])).toEqual([[6000, today], [-6600, today]])
	expect(await entries(page, lastMonth)).toHaveLength(3)
})

test('server not reachable or logged out: old figures stay, a new try works', async ({ page }) => {
	await openBook(page)
	await expect(page.locator('.cash-book__balance')).toBeVisible()
	await page.route('**/cash-book?month=*', (route) => route.abort())
	await page.getByRole('combobox', { name: 'Monat' }).click()
	await page.getByRole('option').filter({ hasText: monthName(lastMonth) }).click()
	await expect(page.getByText('möglicherweise nicht aktuell')).toBeVisible()
	await expect(page.locator('.cash-book__balance')).toBeVisible()
	await page.unroute('**/cash-book?month=*')
	await page.getByRole('button', { name: 'Erneut versuchen' }).click()
	await expect(page.getByText('möglicherweise nicht aktuell')).toBeHidden()

	await page.route('**/cash-book/entries', (route) => route.fulfill({ status: 401, json: { message: 'Current user is not logged in' } }), { times: 1 })
	await page.getByRole('button', { name: 'Geld rein' }).click()
	const sale = dialog(page, 'Geld rein')
	await sale.getByRole('textbox', { name: 'Was wurde verkauft' }).fill('Bild')
	await amountField(sale).fill('5')
	await sale.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(sale.getByText('Die Anmeldung ist abgelaufen')).toBeVisible()
	await expect(amountField(sale)).toHaveValue('5')
})

test('a viewer sees everything and can change nothing', async ({ page, browser }) => {
	const password = 'Viewer-' + Date.now() + '-x'
	const user = 'kassenleser' + Date.now()
	expect((await page.request.post('/ocs/v2.php/cloud/users', { headers, form: { userid: user, password } })).ok()).toBe(true)
	await api(page, 'POST', `/${companyId}/members`, { userId: user, role: 'viewer' })
	const context = await browser.newContext({ storageState: { cookies: [], origins: [] } })
	const view = await context.newPage()
	await view.goto('/index.php/login')
	await view.locator('#user').fill(user)
	await view.locator('#password').fill(password)
	await view.locator('button[type=submit]').first().click()
	await view.waitForURL((url) => !url.pathname.includes('/login'))
	await view.goto(app + '#/cash-book')
	await expect(view.locator('.cash-book__balance')).toBeVisible()
	for (const name of ['Geld rein', 'Geld raus', 'Kassensturz', 'Monat abschließen']) {
		await expect(view.getByRole('button', { name, exact: true })).toHaveCount(0)
	}
	await view.getByRole('row', { name: /Tisch/ }).getByRole('button', { name: 'Aktionen' }).click()
	await expect(view.getByRole('menuitem', { name: 'Eigenbeleg (PDF)' }).or(view.getByRole('link', { name: 'Eigenbeleg (PDF)' })).first()).toBeVisible()
	await expect(view.getByRole('menuitem', { name: 'Stornieren' })).toHaveCount(0)
	const refused = await view.request.post(app + `api/companies/${companyId}/cash-book/entries`, { headers: { ...headers, requesttoken: await view.evaluate(() => document.head.dataset.requesttoken) }, data: { type: 'income', amount: '1', vatRate: '20', text: 'x', date: today } })
	expect(refused.status()).toBe(403)
	await context.close()
})

test('a PDF opens beside the cash book', async ({ page }) => {
	await page.goto(app + '#/cash-book')
	await expect(page.locator('.cash-book__balance')).toBeVisible()
	await page.getByRole('button', { name: 'Export' }).click()
	const link = page.getByRole('menuitem', { name: /als PDF/ }).or(page.getByRole('link', { name: /als PDF/ })).first()
	const popup = page.waitForEvent('popup')
	await link.click()
	await popup
	await expect(page.locator('.cash-book__balance')).toBeVisible()
	const month = await page.request.get(app + `api/companies/${companyId}/cash-book/${today.slice(0, 7)}/pdf`)
	expect(month.headers()['content-disposition']).toMatch(/^inline/)
})

test('entries of others appear while the page is open', async ({ page }) => {
	await page.clock.install()
	await page.goto(app + '#/cash-book')
	await expect(page.locator('.cash-book__balance')).toBeVisible()
	await api(page, 'POST', `/${companyId}/cash-book/entries`, { type: 'private_deposit', amount: '1', text: 'Von nebenan', date: today })
	await page.clock.fastForward(40_000)
	await expect(page.getByRole('row', { name: /Von nebenan/ })).toBeVisible()
})

test('changing the month while the page refreshes itself does not leave it loading', async ({ page }) => {
	await page.clock.install()
	await openBook(page)
	await expect(page.locator('.cash-book__balance')).toBeVisible()
	let answer
	await page.route(`**/cash-book?month=${lastMonth}`, async (route) => {
		await new Promise((resolve) => {
			answer = resolve
		})
		await route.continue()
	}, { times: 1 })
	await page.getByRole('combobox', { name: 'Monat' }).click()
	await page.getByRole('option').filter({ hasText: monthName(lastMonth) }).click()
	await expect.poll(() => !!answer).toBe(true)
	await page.clock.fastForward(40_000)
	answer()
	await expect(page.locator('[aria-busy=true]')).toHaveCount(0)
	await expect(page.getByText('Endbestand', { exact: true })).toBeVisible()
})

test('vehicle costs ask for the licence plate; a new one is added by typing', async ({ page }) => {
	await page.goto(app + '#/cash-book')
	await page.getByRole('button', { name: 'Geld raus' }).click()
	const buy = dialog(page, 'Geld raus')
	const plate = buy.getByRole('combobox', { name: 'Fahrzeug (Kennzeichen)' })
	const category = async (name) => {
		await buy.getByRole('combobox', { name: 'Kategorie' }).click()
		await page.getByRole('option', { name }).click()
	}
	await buy.getByRole('textbox', { name: 'Geschäft oder Lieferant' }).fill('Tankstelle')
	await category(/^Büro/)
	await expect(plate).toHaveCount(0)
	await category(/^Kfz/)
	await expect(buy.getByText('Ohne Fahrzeug lassen sich die Kosten später nicht zuordnen')).toBeVisible()
	await plate.click()
	await plate.pressSequentially('w-ab 12')
	await page.getByRole('option', { name: 'Fahrzeug „w-ab 12“ anlegen' }).click()
	await expect(buy.getByText('W-AB 12')).toBeVisible()
	await expect(buy.getByText('Ohne Fahrzeug lassen sich')).toBeHidden()
	await amountField(buy).fill('12')
	await buy.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(buy).toBeHidden()
	await expect(page.getByRole('row', { name: /Tankstelle, W-AB 12/ })).toBeVisible()

	// The list: found however it is typed, the plate in use cannot change
	await page.goto(app + '#/vehicles')
	await page.getByRole('cell', { name: 'W-AB 12' }).click()
	const edit = dialog(page, 'Fahrzeug bearbeiten')
	await edit.getByRole('textbox', { name: 'Kennzeichen' }).fill('W-AB 13')
	await edit.getByRole('button', { name: 'Speichern' }).click()
	await expect(edit.getByText('Dieses Kennzeichen wird in Ausgaben verwendet')).toBeVisible()
	await edit.getByRole('textbox', { name: 'Kennzeichen' }).fill('W-AB 12')
	await edit.getByRole('textbox', { name: 'Name' }).fill('Crafter')
	await edit.getByRole('button', { name: 'Speichern' }).click()
	await expect(edit).toBeHidden()

	await page.goto(app + '#/cash-basis')
	await expect(page.getByRole('row', { name: /W-AB 12.*Crafter/ })).toBeVisible()
})

test('money back from a shop is a refund, not income; totals per category', async ({ page }) => {
	await openBook(page)
	await page.getByRole('button', { name: 'Geld rein' }).click()
	const back = dialog(page, 'Geld rein')
	await chooseType(page, back, /^Erstattung/)
	await expect(back.getByText('zählt nicht als Einnahme')).toBeVisible()
	await back.getByRole('textbox', { name: 'Geld zurück von' }).fill('Tankstelle')
	await back.getByRole('combobox', { name: 'Kategorie' }).click()
	await page.getByRole('option', { name: /^Werbung/ }).click()
	await amountField(back).fill('3')
	await back.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(back).toBeHidden()
	await expect(page.getByRole('row', { name: /Erstattung Tankstelle/ })).toBeVisible()
	const totals = page.locator('.cash-book__categories')
	await expect(totals.getByRole('row', { name: /Werbung/ })).toContainText('3,00')
	await expect(totals.getByRole('row', { name: /Bareinnahme/ })).toBeVisible()
	const refund = (await entries(page)).at(-1)
	expect([refund.type, refund.direction, refund.amount]).toEqual(['expense', 'in', 300])
})

test('two equal sales one after the other are two entries', async ({ page }) => {
	await openBook(page)
	await page.getByRole('button', { name: 'Geld rein' }).click()
	const sale = dialog(page, 'Geld rein')
	for (const count of [1, 2]) {
		await sale.getByRole('textbox', { name: /^Was wurde verkauft/ }).fill('Kaffee & Kuchen')
		await amountField(sale).fill('5')
		await sale.getByRole('button', { name: 'Erfassen und weitere' }).click()
		await expect(amountField(sale)).toHaveValue('')
		expect((await entries(page)).filter((e) => e.text === 'Kaffee & Kuchen')).toHaveLength(count)
	}
})

test('the cash book can be turned off and on in the settings without losing entries', async ({ page }) => {
	const before = await entries(page)
	const link = page.getByRole('link', { name: 'Kassenbuch', exact: true })
	for (const shown of [false, true]) {
		await page.goto(app + '#/settings/company')
		await page.getByText('Kassenbuch verwenden', { exact: true }).click()
		await page.getByRole('button', { name: 'Speichern' }).click()
		await expect(page.getByText('Gespeichert', { exact: true }).first()).toBeVisible()
		await expect(link).toHaveCount(shown ? 1 : 0)
		// A full reload, so that the next round starts from what was stored
		await page.reload()
		await expect(page.getByText('Kassenbuch verwenden', { exact: true })).toBeVisible()
		await expect(link).toHaveCount(shown ? 1 : 0)
	}
	expect(await entries(page)).toEqual(before)
})

test('an invoice and a quote can be downloaded instead of sent', async ({ page }) => {
	const customer = await api(page, 'POST', `/${companyId}/customers`, { name: 'Abholer GmbH', street: 'Weg 1', postalCode: '1010', city: 'Wien', countryCode: 'AT' })
	const lines = [{ name: 'Arbeit', quantity: '1', unitCode: 'C62', unitPrice: '100', vatRateKey: 'standard' }]
	const invoice = await api(page, 'POST', `/${companyId}/documents`, { type: 'invoice', customerId: customer.id, lines })
	const quote = await api(page, 'POST', `/${companyId}/documents`, { type: 'quote', customerId: customer.id, lines })
	/** @param {import('@playwright/test').Locator} trigger that starts the download */
	const saved = async (trigger) => {
		// The browser of the tests also "downloads" the preview, which it cannot show
		const [download] = await Promise.all([page.waitForEvent('download', (d) => d.url().endsWith('?download=1')), trigger.click()])
		const chunks = await (await download.createReadStream()).toArray()
		expect(Buffer.concat(chunks).subarray(0, 5).toString()).toBe('%PDF-')
		return download.suggestedFilename()
	}

	await page.goto(app + '#/invoices/' + invoice.id)
	await page.getByRole('button', { name: 'Festschreiben', exact: true }).click()
	await saved(dialog(page, 'Beleg festschreiben').getByRole('button', { name: 'Festschreiben & herunterladen' }))
	const { number } = await api(page, 'GET', `/${companyId}/documents/${invoice.id}`)
	expect(await saved(page.getByRole('link', { name: 'PDF herunterladen' }))).toContain(number)

	// An empty quote must not use up a number
	const empty = await api(page, 'POST', `/${companyId}/documents`, { type: 'quote', lines: [] })
	await page.goto(app + '#/quotes/' + empty.id)
	await page.getByRole('button', { name: 'PDF herunterladen' }).click()
	await expect(page.getByText('Bitte zuerst einen Kunden wählen und mindestens eine Position eingeben.')).toBeVisible()
	expect((await api(page, 'GET', `/${companyId}/documents/${empty.id}`)).number).toBeNull()

	// A quote has no number yet: asked first, "Cancel" leaves the draft as it is
	await page.goto(app + '#/quotes/' + quote.id)
	const button = page.getByRole('button', { name: 'PDF herunterladen' })
	const question = dialog(page, 'Dieses Angebot herunterladen')
	// The empty quote stays on screen until it may be left
	await expect(page.getByText('Abholer GmbH').first()).toBeVisible()
	await button.click()
	await question.getByRole('button', { name: 'Abbrechen' }).click()
	expect((await api(page, 'GET', `/${companyId}/documents/${quote.id}`)).status).toBe('draft')
	await button.click()
	const fileName = await saved(question.getByRole('button', { name: 'Markieren & herunterladen' }))
	const sent = await api(page, 'GET', `/${companyId}/documents/${quote.id}`)
	expect(sent.status).toBe('sent')
	expect(sent.number).toBeTruthy()
	expect(fileName).toContain(sent.number)
})

test('a quote for a new customer without leaving it, then copied', async ({ page }) => {
	await page.goto(app + '#/settings/documents')
	await page.getByRole('spinbutton', { name: 'Angebote gelten (Tage)' }).fill('30')
	await page.getByRole('textbox', { name: 'Muster Korrekturen' }).fill('RE-{YYYY}-{NNNN}')
	await page.getByRole('button', { name: 'Speichern' }).click()
	await expect(page.getByText('Korrekturen: Dieses Muster hat schon ein anderer Nummernkreis').first()).toBeVisible()
	await page.getByRole('textbox', { name: 'Muster Korrekturen' }).fill('RK-{YYYY}-{NNNN}')
	await page.getByRole('button', { name: 'Speichern' }).click()
	await expect(page.getByText('Gespeichert', { exact: true }).first()).toBeVisible()

	const quote = await api(page, 'POST', `/${companyId}/documents`, { type: 'quote', lines: [{ name: 'Arbeit', quantity: '1', unitCode: 'C62', unitPrice: '100', vatRateKey: 'standard' }] })
	await page.goto(app + '#/quotes/' + quote.id)
	await page.getByRole('combobox', { name: 'Kunde *' }).fill('Laufkunde')
	await page.getByRole('option', { name: 'Kunde „Laufkunde“ anlegen' }).click()
	const create = dialog(page, 'Neuer Kunde')
	await expect(create.getByRole('textbox', { name: 'Name *' })).toHaveValue('Laufkunde')
	await create.getByRole('button', { name: 'Speichern' }).click()
	await expect(create).toBeHidden()
	await page.getByRole('button', { name: 'Als versendet markieren' }).click()
	await expect(page.getByRole('button', { name: 'Annehmen & Rechnung erstellen' })).toBeVisible()
	const sent = await api(page, 'GET', `/${companyId}/documents/${quote.id}`)
	expect(sent.validUntil > sent.issueDate).toBe(true)

	await page.goto(app + '#/quotes')
	await page.getByRole('row', { name: new RegExp(sent.number) }).getByRole('button', { name: 'Aktionen' }).click()
	await page.getByRole('menuitem', { name: 'In neuen Entwurf kopieren' }).click()
	await expect(page.getByRole('heading', { name: 'Angebot', exact: true })).toBeVisible()
	await expect(page).not.toHaveURL(new RegExp(`quotes/${quote.id}$`))
	await expect(page.getByText('Laufkunde').first()).toBeVisible()
})

test('an expense is not reversed before its receipt date; afterwards it says so', async ({ page }) => {
	const receipt = lastMonth + '-11'
	const { expense } = await api(page, 'POST', `/${companyId}/expenses`, {
		supplierName: 'Papier Huber',
		receiptDate: receipt,
		paidOn: receipt,
		paymentMethod: 'transfer',
		lines: [{ category: 'office', amount: '119', vatRate: '19' }],
	})
	await api(page, 'POST', `/${companyId}/expenses/${expense.id}/book`)
	await page.goto(app + '#/expenses/' + expense.id)
	const bar = page.locator('.editorbar')
	await expect(bar.getByText('Gebucht')).toBeVisible()
	await bar.getByRole('button', { name: 'Stornieren' }).click()
	const question = dialog(page, 'Ausgabe stornieren?')
	const date = question.getByLabel('Datum des Stornos')
	await expect(date).toHaveValue(today)
	await expect(date).toHaveAttribute('min', receipt)
	await expect(date).toHaveAttribute('max', today)
	await date.fill(lastMonth + '-10')
	await question.getByRole('button', { name: 'Stornieren' }).click()
	await expect(question.getByText('Ein Storno darf nicht vor dem Belegdatum')).toBeVisible()
	await date.fill(receipt)
	await question.getByRole('button', { name: 'Stornieren' }).click()
	await expect(question).toBeHidden()

	await expect(bar.getByText('Storno', { exact: true })).toBeVisible()
	await page.getByRole('link', { name: 'Stornierte Ausgabe öffnen' }).click()
	await expect(bar.getByText('Storniert', { exact: true })).toBeVisible()
	await expect(page.getByRole('link', { name: /^Storno .+ öffnen$/ })).toBeVisible()
	await expect(bar.getByRole('button', { name: 'Stornieren' })).toHaveCount(0)
})

test('an invoice dated in another year asks before it is finalized', async ({ page }) => {
	const customer = await api(page, 'POST', `/${companyId}/customers`, { name: 'Datum GmbH', street: 'Weg 1', postalCode: '1010', city: 'Wien', countryCode: 'AT' })
	const lines = [{ name: 'Arbeit', quantity: '1', unitCode: 'C62', unitPrice: '100', vatRateKey: 'standard' }]
	const draft = async (issueDate) => (await api(page, 'POST', `/${companyId}/documents`, { type: 'invoice', customerId: customer.id, issueDate, lines })).id
	const question = dialog(page, 'Beleg festschreiben')
	for (const [date, asked] of [[today, false], [`${Number(today.slice(0, 4)) - 1}-06-30`, true]]) {
		await page.goto(app + '#/invoices/' + await draft(date))
		await page.getByRole('button', { name: 'Festschreiben', exact: true }).click()
		await expect(question).toBeVisible()
		await expect(question.getByText('liegt in einem anderen Jahr')).toHaveCount(asked ? 1 : 0)
		await question.getByRole('button', { name: 'Abbrechen' }).click()
	}
})

test('a payment with a mistyped year is asked about before it is recorded', async ({ page }) => {
	const customer = await api(page, 'POST', `/${companyId}/customers`, { name: 'Zahlung GmbH', street: 'Weg 1', postalCode: '1010', city: 'Wien', countryCode: 'AT' })
	const draft = await api(page, 'POST', `/${companyId}/documents`, { type: 'invoice', customerId: customer.id, lines: [{ name: 'Arbeit', quantity: '1', unitCode: 'C62', unitPrice: '100', vatRateKey: 'standard' }] })
	await api(page, 'POST', `/${companyId}/documents/${draft.id}/finalize`)
	const paid = async () => (await api(page, 'GET', `/${companyId}/documents/${draft.id}/payments`)).payments.length
	await page.goto(app + '#/invoices/' + draft.id)
	const date = page.getByLabel('Bezahlt am')
	const question = dialog(page, 'Stimmt diese Zahlung?')
	for (const [day, text] of [['2062-12-24', 'liegt in der Zukunft'], ['2006-12-24', 'liegt lange vor dem Belegdatum']]) {
		await date.fill(day)
		await page.getByRole('button', { name: 'Zahlung erfassen' }).click()
		await expect(question.getByText(text)).toBeVisible()
		await question.getByRole('button', { name: 'Abbrechen' }).click()
		await expect(question).toBeHidden()
	}
	expect(await paid()).toBe(0)
	await date.fill(today)
	await page.getByRole('button', { name: 'Zahlung erfassen' }).click()
	await expect.poll(paid).toBe(1)
})

test('two windows with the same expense draft do not overwrite each other', async ({ page }) => {
	const input = { supplierName: 'Papier Huber', receiptDate: today, paidOn: today, paymentMethod: 'transfer', lines: [{ category: 'office', amount: '119', vatRate: '19' }] }
	const { expense } = await api(page, 'POST', `/${companyId}/expenses`, input)
	await page.goto(app + '#/expenses/' + expense.id)
	const amount = page.locator('.eline__amount input')
	await amount.fill('999')
	// The other window; the draft counts as changed by a person from the next second on
	await page.waitForTimeout(1100)
	await api(page, 'PUT', `/${companyId}/expenses/${expense.id}`, { ...input, lines: [{ category: 'office', amount: '888', vatRate: '19' }] })
	await page.getByRole('button', { name: 'Entwurf speichern' }).click()
	await expect(page.getByText('Dieser Entwurf wurde inzwischen geändert')).toBeVisible()
	expect((await api(page, 'GET', `/${companyId}/expenses/${expense.id}`)).expense.grossTotal).toBe(88800)
	await page.getByRole('button', { name: 'Aktuelle Version laden' }).click()
	await expect(amount).toHaveValue(/^888/)
	await amount.fill('777')
	await page.getByRole('button', { name: 'Entwurf speichern' }).click()
	await expect.poll(async () => (await api(page, 'GET', `/${companyId}/expenses/${expense.id}`)).expense.grossTotal).toBe(77700)
})

test('a draft whose saving was not confirmed can be edited and saved on', async ({ page }) => {
	const { expense } = await api(page, 'POST', `/${companyId}/expenses`, { supplierName: 'Papier', receiptDate: today, paidOn: today, lines: [{ category: 'office', amount: '10', vatRate: '0' }] })
	const invoice = await api(page, 'POST', `/${companyId}/documents`, { type: 'invoice', title: 'Alt', lines: [] })
	const expenses = `/${companyId}/expenses/${expense.id}`
	const documents = `/${companyId}/documents/${invoice.id}`
	// The draft counts as changed by a person from the next second on
	await page.waitForTimeout(1100)
	const save = page.getByRole('button', { name: /^(Entwurf speichern|Speichern)$/ })
	for (const [view, path, field, stored] of [
		['#/expenses/' + expense.id, expenses, page.locator('.expense__wide input').first(), (d) => d.expense.supplierName],
		['#/invoices/' + invoice.id, documents, page.locator('input.doc__title'), (d) => d.title],
	]) {
		await page.goto(app + view)
		let lost = 0
		const url = '**/api/companies' + path
		await page.route(url, async (route) => {
			if (route.request().method() !== 'PUT' || lost) {
				return route.fallback()
			}
			lost++
			await route.fetch()
			return route.fulfill({ status: 502, body: 'Bad gateway' })
		})
		await field.fill('Erste')
		await save.click()
		await expect(page.getByText('Fehler 502')).toBeVisible()
		expect(stored(await api(page, 'GET', path))).toBe('Erste')
		await field.fill('Zweite')
		await save.click()
		await expect.poll(async () => stored(await api(page, 'GET', path))).toBe('Zweite')
		await expect(field).toHaveValue('Zweite')
		await expect(page.getByText('Dieser Entwurf wurde inzwischen geändert')).toBeHidden()
		await page.unroute(url)
	}
})

test('switching the company saves the open draft where it belongs and shows the list of the other company', async ({ page }, testInfo) => {
	const otherName = 'Zweite Firma' + (testInfo.retry ? ' ' + testInfo.retry : '')
	const other = await api(page, 'POST', '', { name: otherName, countryCode: 'DE', street: 'Weg 2', postalCode: '10115', city: 'Berlin' })
	const draft = await api(page, 'POST', `/${companyId}/documents`, { type: 'invoice', lines: [{ name: 'Arbeit', quantity: '1', unitCode: 'C62', unitPrice: '100', vatRateKey: 'standard' }] })
	const choose = async (name) => {
		await page.getByRole('combobox', { name: 'Firma', exact: true }).click()
		await page.getByRole('option', { name, exact: true }).click()
	}
	await page.goto(app + '#/invoices/' + draft.id)
	const price = page.getByRole('textbox', { name: 'Einzelpreis Zeile 1' })
	await price.fill('1.500')
	await choose(otherName)
	await expect(page.getByText('Noch keine Rechnungen')).toBeVisible()
	await expect(page).toHaveURL(/#\/invoices$/)
	expect((await api(page, 'GET', `/${companyId}/documents/${draft.id}`)).lines[0].unitPrice).toBe('1500')

	// A new expense stays with what was typed
	const footer = page.locator('.faktura-nav-footer')
	const supplier = page.getByRole('textbox', { name: 'Lieferant', exact: true })
	await page.goto(app + '#/expenses/new')
	await supplier.fill('Büro')
	await choose(companyName)
	await expect(footer).toContainText(companyName)
	await expect(supplier).toHaveValue('Büro')
	await page.getByRole('button', { name: 'Entwurf speichern' }).click()
	await expect(page).toHaveURL(/#\/expenses\/\d+$/)

	// Input that cannot be saved is asked about, and "Cancel" stays in the company
	await supplier.fill('Büro & Co')
	await choose(otherName)
	const question = dialog(page, 'Ohne Speichern verlassen')
	await question.getByRole('button', { name: 'Abbrechen' }).click()
	await expect(supplier).toHaveValue('Büro & Co')
	await expect(footer).toContainText(companyName)
	await choose(otherName)
	await question.getByRole('button', { name: 'Ohne Speichern verlassen' }).click()
	await expect(page.getByText('Keine Ausgaben in diesem Jahr')).toBeVisible()
	expect(await api(page, 'GET', `/${other.id}/expenses`)).toHaveLength(0)
})
