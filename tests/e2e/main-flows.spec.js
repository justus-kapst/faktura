// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Main flows on a fresh installation, in order: set up the own company,
// add a customer, write and finalize an invoice, record its payment, book
// an expense, add an asset, check the cash-basis summary and its PDF.
import { expect, test } from '@playwright/test'

const app = '/index.php/apps/faktura/'
const year = new Date().getFullYear()

test.describe.configure({ mode: 'serial' })

/**
 * Pattern for an amount in EUR, whatever the locale uses to group thousands.
 *
 * @param {string} amount e.g. "1200,00"
 * @return {string} regular expression source
 */
function eur(amount) {
	const [int, frac] = amount.split(',')
	const grouped = int.replace(/\B(?=(\d{3})+$)/g, '[.\\s\u00a0\u202f]?')
	return grouped + ',' + frac + '\\s?EUR'
}

/**
 * @param {import('@playwright/test').Page} page
 * @param {string} hash route, e.g. "invoices"
 */
async function open(page, hash) {
	await page.goto(app + '#/' + hash)
	await expect(page.locator('main h2').first()).toBeVisible()
}

test('set up the own company', async ({ page }) => {
	await page.goto(app)
	await expect(page.getByRole('heading', { name: 'Eigene Firma einrichten' })).toBeVisible()
	await page.getByRole('textbox', { name: 'Firmenname *' }).fill('E2E Test e.U.')
	await page.getByRole('textbox', { name: 'Straße *' }).fill('Teststraße 1')
	await page.getByRole('textbox', { name: 'PLZ *' }).fill('1010')
	await page.getByRole('textbox', { name: 'Ort *' }).fill('Wien')
	await page.getByRole('textbox', { name: 'UID-Nummer' }).fill('ATU12345678')
	await page.getByRole('textbox', { name: 'IBAN' }).fill('AT611904300234573201')
	await page.getByRole('button', { name: 'Eigene Firma anlegen' }).click()
	await expect(page.getByRole('heading', { name: 'Kunden' })).toBeVisible()
})

test('add a customer', async ({ page }) => {
	await open(page, 'customers')
	await page.getByRole('button', { name: 'Neuer Kunde' }).click()
	const dialog = page.getByRole('dialog', { name: 'Neuer Kunde' })
	await dialog.getByRole('textbox', { name: 'Name *' }).fill('Kunde GmbH')
	await dialog.getByRole('textbox', { name: 'Straße' }).fill('Ring 2')
	await dialog.getByRole('textbox', { name: 'PLZ' }).fill('8010')
	await dialog.getByRole('textbox', { name: 'Ort' }).fill('Graz')
	await dialog.getByRole('button', { name: 'Speichern' }).click()
	await expect(dialog).toBeHidden()
	await expect(page.getByRole('row', { name: /K-00001.*Kunde GmbH/ })).toBeVisible()
})

test('write, finalize and get paid for an invoice', async ({ page }) => {
	await open(page, 'invoices')
	await page.getByRole('button', { name: 'Neue Rechnung' }).first().click()
	await expect(page).toHaveURL(/#\/invoices\/\d+/)

	await page.getByRole('combobox', { name: 'Kunde *' }).click()
	await page.getByRole('option', { name: 'Kunde GmbH' }).click()
	await page.getByRole('textbox', { name: 'Beschreibung Zeile 1' }).fill('Beratung')
	await page.getByRole('textbox', { name: 'Menge Zeile 1' }).fill('2')
	await page.getByRole('textbox', { name: 'Einzelpreis Zeile 1' }).fill('500')
	await expect(page.getByRole('region', { name: 'Gesamt' })).toContainText(new RegExp(eur('1200,00')))

	await page.getByRole('button', { name: 'Festschreiben', exact: true }).click()
	const confirm = page.getByRole('dialog', { name: 'Beleg festschreiben?' })
	await confirm.getByRole('button', { name: 'Nur festschreiben' }).click()
	await expect(page.getByRole('heading', { name: `Rechnung RE-${year}-0001` })).toBeVisible()
	await expect(page.getByRole('link', { name: 'PDF öffnen' })).toBeVisible()

	// The archived PDF is a real PDF
	const pdfUrl = await page.getByRole('link', { name: 'PDF öffnen' }).getAttribute('href')
	const pdf = await page.request.get(pdfUrl)
	expect(pdf.ok()).toBe(true)
	expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-')

	await expect(page.getByRole('textbox', { name: 'Betrag' })).toHaveValue('1200.00')
	await page.getByRole('button', { name: 'Zahlung erfassen' }).click()
	await expect(page.getByText(new RegExp('Offen: ' + eur('0,00')))).toBeVisible()
	await expect(page.getByRole('cell', { name: new RegExp(eur('1200,00')) })).toBeVisible()
})

test('book an expense', async ({ page }) => {
	await open(page, 'expenses')
	await page.getByRole('button', { name: 'Neue Ausgabe' }).click()
	await expect(page.getByRole('heading', { name: 'Neue Ausgabe' })).toBeVisible()
	const today = new Date().toISOString().slice(0, 10)
	await page.getByRole('textbox', { name: 'Lieferant', exact: true }).fill('Büro AG')
	await page.getByRole('textbox', { name: 'Belegdatum' }).fill(today)
	await page.getByRole('textbox', { name: 'Bezahlt am' }).fill(today)
	await page.getByRole('textbox', { name: 'Beschreibung' }).fill('Papier')
	await page.getByRole('textbox', { name: 'Brutto' }).fill('120')

	// "Book" on a new expense saves it and then asks for the confirmation
	await page.getByRole('button', { name: 'Festschreiben' }).click()
	const confirm = page.getByRole('dialog', { name: 'Ausgabe festschreiben?' })
	await confirm.getByRole('button', { name: 'Festschreiben' }).click()
	await expect(confirm).toBeHidden()
	await expect(page.getByText('Ausgabe festgeschrieben')).toBeVisible()
})

test('add a fixed asset', async ({ page }) => {
	await open(page, 'assets')
	await page.getByRole('button', { name: 'Neues Anlagegut' }).click()
	const dialog = page.getByRole('dialog', { name: 'Neues Anlagegut' })
	await dialog.getByRole('textbox', { name: 'Name' }).fill('Laptop')
	await dialog.getByRole('textbox', { name: 'Angeschafft am' }).fill(`${year}-03-01`)
	await dialog.getByRole('textbox', { name: 'Anschaffungskosten' }).fill('1800')
	await dialog.getByRole('button', { name: 'Speichern' }).click()
	await expect(dialog).toBeHidden()
	// linear over 3 years, put into service in the first half: a full year
	await expect(page.getByRole('row', { name: new RegExp('Laptop.*' + eur('600,00') + '.*' + eur('1200,00')) })).toBeVisible()
})

test('cash-basis summary and year-end report', async ({ page }) => {
	await open(page, 'cash-basis')
	await expect(page.getByRole('row', { name: new RegExp('Zahlungseingänge \\(netto\\).*' + eur('1000,00')) })).toBeVisible()
	await expect(page.getByRole('row', { name: new RegExp('Abschreibungen \\(AfA\\).*' + eur('600,00')) })).toBeVisible()
	await expect(page.getByRole('row', { name: /Büro, EDV, Arbeitsmittel|Sonstige Betriebsausgaben/ })).toContainText(new RegExp(eur('100,00')))
	// 1,000 income - 600 depreciation - 100 expense
	await expect(page.getByRole('row', { name: /Gewinn/ })).toContainText(new RegExp(eur('300,00')))

	const href = await page.getByRole('link', { name: 'Jahresabschluss (PDF)' }).getAttribute('href')
	const pdf = await page.request.get(href)
	expect(pdf.ok()).toBe(true)
	expect(pdf.headers()['content-type']).toContain('application/pdf')
	expect((await pdf.body()).subarray(0, 5).toString()).toBe('%PDF-')
})

test('set up a fixed cost', async ({ page }) => {
	await open(page, 'fixed-costs')
	await page.getByRole('button', { name: 'Neue Fixkosten' }).click()
	const dialog = page.getByRole('dialog', { name: 'Neue Fixkosten' })
	await dialog.getByRole('textbox', { name: /^Lieferant/ }).fill('A1 Telekom Austria AG')
	await dialog.getByRole('textbox', { name: 'Name des Vertrags' }).fill('Handy')
	await dialog.getByRole('textbox', { name: /^Brutto/ }).fill('29,90')
	await dialog.getByRole('textbox', { name: /^Privat/ }).fill('20')
	// a start in the future: nothing is created yet
	await dialog.getByRole('textbox', { name: /^Erste Fälligkeit/ }).fill(`${year + 1}-01-05`)
	await dialog.getByRole('textbox', { name: 'Ende der aktuellen Laufzeit' }).fill(`${year + 1}-12-31`)
	await dialog.getByRole('textbox', { name: 'Kündigungsfrist' }).fill('3')
	await expect(dialog.getByText(`30.09.${year + 1}`)).toBeVisible()
	await dialog.getByRole('button', { name: 'Speichern' }).click()
	await expect(dialog).toBeHidden()
	await expect(page.getByRole('row', { name: new RegExp('Handy.*' + eur('29,90') + '.*' + eur('358,80')) })).toBeVisible()
})

test('book the fuel of a vehicle; its plate is added by typing', async ({ page }) => {
	await open(page, 'expenses')
	await page.getByRole('button', { name: 'Neue Ausgabe' }).click()
	const today = new Date().toISOString().slice(0, 10)
	await page.getByRole('textbox', { name: 'Lieferant', exact: true }).fill('Tankstelle')
	await page.getByRole('textbox', { name: 'Belegdatum' }).fill(today)
	await page.getByRole('textbox', { name: 'Bezahlt am' }).fill(today)
	const plate = page.getByRole('combobox', { name: 'Fahrzeug (Kennzeichen)' })
	await expect(plate).toHaveCount(0)
	await page.getByRole('combobox', { name: 'Kategorie' }).click()
	await page.getByRole('option', { name: /^Kfz/ }).click()
	await expect(page.getByText('Ohne Fahrzeug lassen sich die Kosten später nicht zuordnen')).toBeVisible()
	await plate.click()
	await plate.pressSequentially('w-ab 12')
	await page.getByRole('option', { name: 'Fahrzeug „w-ab 12“ anlegen' }).click()
	await expect(page.getByText('W-AB 12')).toBeVisible()
	await page.getByRole('textbox', { name: 'Brutto' }).fill('60')
	await page.getByRole('button', { name: 'Festschreiben' }).click()
	await page.getByRole('dialog', { name: 'Ausgabe festschreiben?' }).getByRole('button', { name: 'Festschreiben' }).click()
	await expect(page.getByText('Ausgabe festgeschrieben')).toBeVisible()

	// A plate in use cannot change, its name can
	await open(page, 'vehicles')
	await page.getByRole('cell', { name: 'W-AB 12' }).click()
	const edit = page.getByRole('dialog', { name: 'Fahrzeug bearbeiten' })
	await edit.getByRole('textbox', { name: 'Kennzeichen' }).fill('W-AB 13')
	await edit.getByRole('button', { name: 'Speichern' }).click()
	await expect(edit.getByText('Dieses Kennzeichen wird in Ausgaben verwendet')).toBeVisible()
	await edit.getByRole('textbox', { name: 'Kennzeichen' }).fill('W-AB 12')
	await edit.getByRole('textbox', { name: 'Name' }).fill('Crafter')
	await edit.getByRole('button', { name: 'Speichern' }).click()
	await expect(edit).toBeHidden()

	await open(page, 'cash-basis')
	await expect(page.getByRole('row', { name: /W-AB 12.*Crafter/ })).toBeVisible()
})
