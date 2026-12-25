// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Main flows on a fresh installation, in order: set up the own company,
// add a customer, write and finalize an invoice, record its payment, book
// an expense, add an asset, check the cash-basis summary and its PDF.
import { expect, test } from '@playwright/test'
import { Buffer } from 'node:buffer'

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

	await expect(page.getByRole('textbox', { name: 'Betrag' })).toHaveValue('1200,00')
	await page.getByRole('button', { name: 'Zahlung erfassen' }).click()
	await expect(page.getByText(new RegExp('Offen: ' + eur('0,00')))).toBeVisible()
	const payment = page.getByRole('cell', { name: new RegExp(eur('1200,00')) })
	await expect(payment).toBeVisible()

	// The app asks before the payment is deleted; Escape keeps it
	const question = page.getByRole('dialog', { name: 'Zahlung löschen?' })
	await page.getByRole('button', { name: 'Zahlung löschen' }).click()
	await expect(question).toBeVisible()
	await page.keyboard.press('Escape')
	await expect(question).toBeHidden()
	await expect(payment).toBeVisible()
	await page.getByRole('button', { name: 'Zahlung löschen' }).click()
	await question.getByRole('button', { name: 'Zahlung löschen' }).click()
	await expect(payment).toBeHidden()
	await page.getByRole('button', { name: 'Zahlung erfassen' }).click()
	await expect(payment).toBeVisible()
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
	// the register shows its amounts without the currency
	await expect(page.getByRole('row', { name: /Laptop.*600,00.*1[.\s\u00a0\u202f]?200,00/ })).toBeVisible()
})

test('cash-basis summary and year-end report', async ({ page }) => {
	await open(page, 'cash-basis')
	await expect(page.getByRole('row', { name: new RegExp('Einnahmen \\(netto\\).*' + eur('1000,00')) })).toBeVisible()
	await expect(page.getByRole('row', { name: new RegExp('Abschreibungen \\(AfA\\).*' + eur('600,00')) })).toBeVisible()
	await expect(page.getByRole('row', { name: /Büro, EDV, Arbeitsmittel|Sonstige Betriebsausgaben/ })).toContainText(new RegExp(eur('100,00')))
	// 1,000 income - 600 depreciation - 100 expense
	await expect(page.getByRole('row', { name: /^Gewinn(?! nach)/ })).toContainText(new RegExp(eur('300,00')))
	// basic profit allowance: 15 %
	await expect(page.getByRole('row', { name: /^Gewinn nach Freibeträgen/ })).toContainText(new RegExp(eur('255,00')))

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

test('keep a cash book', async ({ page }) => {
	await open(page, 'cash-book')
	await page.getByRole('textbox', { name: 'Anfangsbestand' }).fill('100')
	await page.getByRole('button', { name: 'Kassenbuch beginnen' }).click()
	await page.getByRole('dialog', { name: 'Kassenbuch beginnen?' }).getByRole('button', { name: 'Kassenbuch beginnen' }).click()
	await expect(page.getByText('Keine Kassenbewegungen in diesem Monat.')).toBeVisible()

	await page.getByRole('button', { name: 'Geld raus' }).click()
	const out = page.getByRole('dialog', { name: 'Geld raus' })
	await out.getByRole('combobox', { name: 'Art der Buchung' }).click()
	await page.getByRole('option', { name: /Privatentnahme/ }).click()
	await out.getByRole('textbox', { name: 'Betrag' }).fill('100,01')
	await out.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(out.getByText('Zu wenig Bargeld')).toBeVisible()
	await out.getByRole('textbox', { name: 'Betrag' }).fill('30,50')
	await out.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(out).toBeHidden()
	const row = page.getByRole('row', { name: /KB-\d{4}-0001/ })
	await expect(row).toContainText(new RegExp(eur('69,50')))

	await page.getByRole('button', { name: 'Kassensturz' }).click()
	const count = page.getByRole('dialog', { name: 'Kassensturz' })
	await count.getByRole('textbox', { name: 'Gezählter Betrag' }).fill('69,50')
	await count.getByRole('button', { name: 'Kassensturz erfassen' }).click()
	await expect(page.getByText('stimmt mit dem Kassenbuch überein')).toBeVisible()

	await row.getByRole('button', { name: 'Aktionen' }).click()
	await page.getByRole('menuitem', { name: 'Stornieren' }).click()
	await page.getByRole('dialog', { name: /KB-\d{4}-0001 stornieren/ }).getByRole('button', { name: 'Stornieren' }).click()
	await expect(page.getByText('Pflichtfeld')).toBeVisible()
	await page.getByRole('textbox', { name: 'Grund' }).fill('Falscher Betrag')
	await page.getByRole('dialog', { name: /KB-\d{4}-0001 stornieren/ }).getByRole('button', { name: 'Stornieren' }).click()
	await expect(page.getByRole('row', { name: /KB-\d{4}-0002/ })).toContainText(new RegExp(eur('100,00')))

	// Two sales in a row without leaving the dialog, one with two VAT rates
	await page.getByRole('button', { name: 'Geld rein' }).click()
	const sale = page.getByRole('dialog', { name: 'Geld rein' })
	await sale.getByRole('textbox', { name: 'Was wurde verkauft' }).fill('Regal, Frau Huber')
	await sale.getByRole('textbox', { name: 'Betrag inkl. USt' }).fill('120')
	await sale.getByRole('button', { name: 'Erfassen und weitere' }).click()
	await expect(sale.getByText(/KB-\d{4}-0003 erfasst/)).toBeVisible()
	await sale.getByRole('textbox', { name: 'Was wurde verkauft' }).fill('Buch und Bild')
	await sale.getByRole('button', { name: 'Weiterer Steuersatz' }).click()
	await sale.getByRole('textbox', { name: 'Betrag inkl. USt' }).first().fill('12')
	await sale.getByRole('textbox', { name: 'Betrag inkl. USt' }).last().fill('11')
	await sale.getByRole('button', { name: 'Buchung erfassen' }).click()
	await expect(sale).toBeHidden()
	await expect(page.getByRole('row', { name: /KB-\d{4}-0004/ })).toContainText(new RegExp(eur('243,00')))

	// Correct the first sale: reversal and new entry in one step
	await page.getByRole('row', { name: /Regal, Frau Huber/ }).getByRole('button', { name: 'Aktionen' }).click()
	await page.getByRole('menuitem', { name: 'Korrigieren' }).click()
	const fix = page.getByRole('dialog', { name: /KB-\d{4}-0003 korrigieren/ })
	await fix.getByRole('textbox', { name: 'Betrag inkl. USt' }).fill('102')
	await fix.getByRole('textbox', { name: 'Grund der Korrektur' }).fill('Zahlendreher')
	await fix.getByRole('button', { name: 'Korrigieren' }).click()
	await expect(fix).toBeHidden()
	await expect(page.getByRole('row', { name: /KB-\d{4}-0006/ })).toContainText(new RegExp(eur('225,00')))

	await page.getByRole('button', { name: 'Export' }).click()
	const csv = await page.request.get(await page.getByRole('link', { name: /^Ganzes Jahr/ }).getAttribute('href'))
	expect(await csv.text()).toContain('Regal, Frau Huber')
	const pdfUrl = await page.getByRole('link', { name: /als PDF/ }).getAttribute('href')
	const pdf = await page.request.get(pdfUrl)
	expect(pdf.headers()['content-type']).toContain('application/pdf')
	expect((await pdf.body()).subarray(0, 4).toString()).toBe('%PDF')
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

test('from the order confirmation over a down payment to the final invoice with cash discount', async ({ page }) => {
	const menu = async (name) => {
		await page.locator('main').getByRole('button', { name: 'Aktionen' }).first().click()
		await page.getByRole('menuitem', { name }).click()
	}
	const finalize = async () => {
		await page.getByRole('button', { name: 'Festschreiben', exact: true }).click()
		await page.getByRole('dialog', { name: 'Beleg festschreiben?' }).getByRole('button', { name: 'Nur festschreiben' }).click()
	}
	await open(page, 'orders')
	await page.getByRole('button', { name: 'Neue Auftragsbestätigung' }).first().click()
	await expect(page).toHaveURL(/#\/orders\/\d+/)
	const order = page.url()
	await page.getByRole('combobox', { name: 'Kunde *' }).click()
	await page.getByRole('option', { name: 'Kunde GmbH' }).click()
	await page.getByRole('textbox', { name: 'Beschreibung Zeile 1' }).fill('Montage')
	await page.getByRole('textbox', { name: 'Einzelpreis Zeile 1' }).fill('1000')
	await page.getByRole('button', { name: 'Als versendet markieren' }).click()
	await expect(page.getByRole('heading', { name: `Auftragsbestätigung AU-${year}-0001` })).toBeVisible()

	await menu('Anzahlungsrechnung erstellen')
	const ask = page.getByRole('dialog', { name: 'Anzahlungsrechnung erstellen' })
	await expect(ask).toContainText(new RegExp(eur('360,00')))
	await ask.getByRole('button', { name: 'Entwurf anlegen' }).click()
	await expect(page).toHaveURL(/#\/invoices\/\d+/)
	await finalize()
	await expect(page.getByRole('heading', { name: /^Anzahlungsrechnung RE-/ })).toBeVisible()
	await page.getByRole('button', { name: 'Zahlung erfassen' }).click()
	await expect(page.getByText(new RegExp('Offen: ' + eur('0,00')))).toBeVisible()

	// The paid down payment is taken off the final invoice
	await page.goto(order)
	await page.getByRole('button', { name: 'Rechnung erstellen' }).click()
	await expect(page.getByRole('textbox', { name: 'Beschreibung Zeile 2' })).toHaveValue(/Abzüglich Anzahlung/)
	await expect(page.getByRole('region', { name: 'Gesamt' })).toContainText(new RegExp(eur('840,00')))
	await page.getByText('Weitere Angaben').click()
	await page.getByRole('textbox', { name: 'Skonto in %' }).fill('3')
	await page.getByRole('spinbutton', { name: 'bei Zahlung binnen (Tagen)' }).fill('7')
	await expect(page.getByRole('region', { name: 'Gesamt' })).toContainText(new RegExp(eur('814,80')))
	await finalize()
	await page.getByRole('textbox', { name: 'Betrag' }).fill('814,80')
	await page.getByRole('checkbox', { name: /Mit Skonto/ }).check({ force: true })
	await page.getByRole('button', { name: 'Zahlung erfassen' }).click()
	await expect(page.getByText(new RegExp('Offen: ' + eur('0,00')))).toBeVisible()
})

test('import customers from a CSV file', async ({ page }) => {
	await open(page, 'customers')
	await page.getByRole('button', { name: 'Importieren' }).click()
	const dialog = page.getByRole('dialog', { name: 'Kunden importieren' })
	await dialog.locator('input[type=file]').setInputFiles({
		name: 'kunden.csv',
		mimeType: 'text/csv',
		buffer: Buffer.from('Firma;Straße;PLZ;Ort;Land\nImport Müller KG;Weg 1;4020;Linz;Österreich\nKunde GmbH;Ring 2;8010;Graz;AT\n'),
	})
	await expect(dialog).toContainText('1 neu, 1 schon vorhanden')
	await dialog.getByRole('button', { name: '1 Eintrag importieren' }).click()
	await expect(dialog).toBeHidden()
	await expect(page.getByRole('row', { name: /Import Müller KG.*4020 Linz/ })).toBeVisible()
})
