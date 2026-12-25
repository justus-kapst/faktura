// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Nothing that was entered gets lost and no click goes nowhere, with the mouse
// and on a phone: the first click on a button below the lines, the back button
// with an open dialog, messages far away from the button that was pressed.
import { expect, test } from '@playwright/test'

const app = '/index.php/apps/faktura/'
const headers = { 'OCS-APIRequest': 'true' }
const lines = [{ name: 'Arbeit', quantity: '1', unitCode: 'C62', unitPrice: '100', vatRateKey: 'standard' }]

let companyId
let customerId

/**
 * @param {import('@playwright/test').Page} page browser page
 * @param {string} method HTTP method
 * @param {string} path below the companies
 * @param {object} data body
 */
async function api(page, method, path, data) {
	const answer = await page.request.fetch(app + 'api/companies' + path, { method, headers, data })
	expect(answer.ok(), path + ' ' + await answer.text()).toBe(true)
	return answer.json()
}

/**
 * The message is on the screen and nothing lies above it
 *
 * @param {import('@playwright/test').Locator} message the note
 */
async function expectSeen(message) {
	await expect(message).toBeInViewport({ ratio: 1 })
	await expect.poll(() => message.evaluate((el) => {
		const { left, top, width, height } = el.getBoundingClientRect()
		return el.contains(document.elementFromPoint(left + width / 2, top + height / 2))
	})).toBe(true)
}

for (const phone of [false, true]) {
	test.describe(phone ? 'phone' : 'desktop', () => {
		test.use(phone ? { viewport: { width: 390, height: 844 }, hasTouch: true } : { viewport: { width: 1400, height: 700 } })

		/** @param {import('@playwright/test').Locator} target button */
		const press = (target) => (phone ? target.tap() : target.click())
		const error = (scope) => scope.locator('.notecard--error')

		test.beforeEach(async ({ page }) => {
			if (!companyId) {
				companyId = (await api(page, 'POST', '', { name: 'Eingaben', countryCode: 'AT', vatId: 'ATU12345675', street: 'Ring 1', postalCode: '1010', city: 'Wien' })).id
				customerId = (await api(page, 'POST', `/${companyId}/customers`, { name: 'Muster GmbH', street: 'Weg 1', postalCode: '1010', city: 'Wien', countryCode: 'AT' })).id
				await api(page, 'POST', `/${companyId}/cash-book`, { startDate: new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Vienna' }), openingBalance: '100' })
			}
			await page.addInitScript((id) => localStorage.setItem('faktura.companyId', String(id)), companyId)
		})

		const openDraft = async (page, rows = lines) => {
			const draft = await api(page, 'POST', `/${companyId}/documents`, { type: 'invoice', customerId, lines: rows })
			await page.goto(app + '#/invoices/' + draft.id)
			await expect(page.getByRole('textbox', { name: 'Beschreibung Zeile 1', exact: true })).toBeVisible()
			return draft
		}

		test('the first click below an open line counts', async ({ page }) => {
			await openDraft(page)
			const name = page.locator('.linegrid [data-field="name"]')
			const details = page.locator('.linegrid__details')
			await press(name.first())
			await expect(details.first()).toBeVisible()
			await press(page.locator('.linegrid__add').getByRole('button', { name: 'Zeile' }))
			await expect(name).toHaveCount(2)
			await expect(name.nth(1)).toBeFocused()
			await expect(details.nth(0)).toBeHidden()
			await expect(details.nth(1)).toBeVisible()

			await press(page.getByRole('button', { name: 'Rabattspalte' }))
			await expect(page.getByRole('textbox', { name: 'Rabatt Zeile 1' })).toBeVisible()
			await expect(details.nth(1)).toBeHidden()
		})

		test('the back button asks before a dialog with input is closed', async ({ page }) => {
			const question = page.getByRole('dialog', { name: 'Eingaben verwerfen?' })
			await page.goto(app + '#/overview')
			for (const [view, button, title, label, text] of [
				['customers', 'Neuer Kunde', 'Neuer Kunde', /^Name/, 'Huber'],
				['cash-book', 'Geld raus', 'Geld raus', /^Betrag/, '12,50'],
				['fixed-costs', 'Neue Fixkosten', 'Neue Fixkosten', /^Lieferant/, 'Strom AG'],
			]) {
				await page.goto(app + '#/' + view)
				await press(page.getByRole('button', { name: button }).first())
				const dialog = page.getByRole('dialog', { name: title })
				const field = dialog.getByRole('textbox', { name: label }).first()
				await field.fill(text)
				await page.goBack()
				await question.getByRole('button', { name: 'Abbrechen' }).click()
				await expect(question).toBeHidden()
				await expect(field).toHaveValue(text)
				expect(page.url(), view).toContain('#/' + view)
				await page.goto(app + '#/overview')
				await question.getByRole('button', { name: 'Verwerfen' }).click()
				await expect(page.getByRole('dialog')).toHaveCount(0)
				await expect(page).toHaveURL(/#\/overview$/)
			}

			// Nothing entered, nothing asked
			await page.goto(app + '#/customers')
			await press(page.getByRole('button', { name: 'Neuer Kunde' }).first())
			await expect(page.getByRole('dialog', { name: 'Neuer Kunde' })).toBeVisible()
			await page.goBack()
			await expect(page.getByRole('dialog')).toHaveCount(0)
		})

		test('the back button asks before numbers and texts are left', async ({ page }) => {
			const question = page.getByRole('dialog', { name: 'Eingaben verwerfen?' })
			await page.goto(app + '#/overview')
			await page.goto(app + '#/settings/documents')
			const days = page.getByRole('spinbutton', { name: 'Zahlungsziel (Tage)' })
			// The other device has saved its own in the same company
			const value = phone ? '22' : '21'
			await days.fill(value)
			await page.goBack()
			await question.getByRole('button', { name: 'Abbrechen' }).click()
			await expect(days).toHaveValue(value)
			await press(page.locator('.document-settings').getByRole('button', { name: 'Speichern' }))
			await expect(page.getByText('Gespeichert').first()).toBeVisible()
			await page.goBack()
			await expect(page).toHaveURL(/#\/overview$/)
			await expect(page.getByRole('dialog')).toHaveCount(0)
		})

		test('staying keeps the way back, and there is one question at a time', async ({ page }) => {
			const question = page.getByRole('dialog', { name: 'Eingaben verwerfen?' })
			await page.goto(app + '#/overview')
			await page.goto(app + '#/articles')
			await page.goto(app + '#/customers')
			await press(page.getByRole('button', { name: 'Neuer Kunde' }).first())
			const customer = page.getByRole('dialog', { name: 'Neuer Kunde' })
			await customer.getByRole('textbox', { name: /^Name/ }).first().fill('Huber')
			await page.goBack()
			await question.getByRole('button', { name: 'Abbrechen' }).click()
			await expect(question).toHaveCount(0)
			await customer.getByRole('button', { name: 'Abbrechen' }).click()
			await expect(page.getByRole('dialog')).toHaveCount(0)
			await page.goBack()
			await expect(page).toHaveURL(/#\/articles$/)

			await page.goto(app + '#/cash-book')
			await press(page.getByRole('button', { name: 'Geld raus' }).first())
			const out = page.getByRole('dialog', { name: 'Geld raus' })
			await out.getByRole('textbox', { name: /^Betrag/ }).first().fill('12,50')
			await out.getByRole('button', { name: 'Abbrechen' }).click()
			await expect(question).toBeVisible()
			await page.goBack()
			await expect(page).toHaveURL(/#\/articles$/)
			await expect(question).toHaveCount(1)
			await question.getByRole('button', { name: 'Verwerfen' }).click()
			await expect(page.getByRole('dialog')).toHaveCount(0)
			await expect(page.getByRole('button', { name: 'Neuer Artikel' }).first()).toBeVisible()
		})

		test('company data, reminder settings and design are not lost without a question', async ({ page }) => {
			const question = page.getByRole('dialog', { name: 'Eingaben verwerfen?' })
			const tab = (name) => page.locator('.company-settings__tabs').getByRole('link', { name, exact: true })
			await page.goto(app + '#/settings/company')
			const phoneNumber = page.getByRole('textbox', { name: 'Telefon' })
			await phoneNumber.fill('0123')
			await press(tab('Rechnungsdesign'))
			await question.getByRole('button', { name: 'Abbrechen' }).click()
			await expect(page).toHaveURL(/#\/settings\/company$/)
			await expect(phoneNumber).toHaveValue('0123')
			await press(tab('Rechnungsdesign'))
			await question.getByRole('button', { name: 'Verwerfen' }).click()

			const footer = page.locator('.design textarea').first()
			await footer.fill('Danke')
			await press(tab('Mahnungen'))
			await question.getByRole('button', { name: 'Verwerfen' }).click()

			await press(page.getByRole('button', { name: 'Stufe hinzufügen' }))
			await press(tab('Firma'))
			await question.getByRole('button', { name: 'Verwerfen' }).click()
			await expect(phoneNumber).toHaveValue('')

			// Saved: no question
			await phoneNumber.fill('0456')
			await press(page.getByRole('button', { name: 'Speichern', exact: true }))
			await expect(page.getByText('Gespeichert').first()).toBeVisible()
			await press(tab('Rechnungsdesign'))
			await expect(footer).toBeVisible()
			await expect(question).toHaveCount(0)
			await page.goto(app + '#/settings/company')
			await phoneNumber.fill('')
			await press(page.getByRole('button', { name: 'Speichern', exact: true }))
			await expect(page.getByText('Gespeichert').first()).toBeVisible()
		})

		test('the question before deleting goes away with its view', async ({ page }) => {
			await page.goto(app + '#/overview')
			await page.goto(app + '#/customers')
			await page.locator('tbody tr').first().getByRole('button').last().click()
			await page.getByRole('menuitem', { name: 'Löschen' }).click()
			await expect(page.getByRole('dialog', { name: 'Diesen Eintrag löschen?' })).toBeVisible()
			await page.goBack()
			await expect(page).toHaveURL(/#\/overview$/)
			await expect(page.getByRole('dialog')).toHaveCount(0)
			expect((await api(page, 'GET', `/${companyId}/customers`)).map((c) => c.id)).toContain(customerId)
		})

		test('a reversed expense leads to the reversal without a question', async ({ page }) => {
			const day = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Vienna' })
			const { expense } = await api(page, 'POST', `/${companyId}/expenses`, { supplierName: 'Büro AG', receiptDate: day, paidOn: day, paymentMethod: 'transfer', amountsAreGross: true, lines: [{ category: 'office', amount: '12', vatRate: '20' }] })
			await api(page, 'POST', `/${companyId}/expenses/${expense.id}/book`)
			await page.goto(app + '#/expenses/' + expense.id)
			await press(page.getByRole('button', { name: 'Stornieren' }).first())
			const dialog = page.getByRole('dialog', { name: /stornieren/i })
			await dialog.getByRole('textbox', { name: 'Grund' }).fill('Tippfehler')
			await dialog.getByRole('button', { name: 'Stornieren' }).click()
			await expect(page).toHaveURL(new RegExp(`#/expenses/(?!${expense.id}$)\\d+$`))
			await expect(page.getByRole('dialog')).toHaveCount(0)
		})

		test('an invoice that cannot be finalized says so where it is seen', async ({ page, context }) => {
			const draft = await openDraft(page, Array(12).fill(lines[0]))
			const finalize = page.getByRole('button', { name: 'Festschreiben', exact: true })
			const last = page.getByRole('textbox', { name: 'Beschreibung Zeile 12' })
			await expect(page.getByText('Alle Angaben für Rechnung und E-Rechnung sind vollständig.')).toBeAttached()

			await last.scrollIntoViewIfNeeded()
			await context.setOffline(true)
			await press(finalize)
			await expect(error(page)).toContainText('Der Server ist nicht erreichbar')
			await expectSeen(error(page))
			await context.setOffline(false)

			await last.fill('x'.repeat(300))
			await press(finalize)
			await expect(error(page)).toContainText('markierten Felder')
			await expectSeen(error(page))
			const reason = page.locator('.linegrid__error')
			await expect(reason).toHaveText('Höchstens 255 Zeichen')
			// Below the numbers of its line, also where the description has a row of its own
			const size = page.viewportSize()
			for (const width of phone ? [size.width] : [1050, 1200, 1300, size.width]) {
				await page.setViewportSize({ ...size, width })
				await expect.poll(async () => {
					const price = await page.getByRole('textbox', { name: 'Einzelpreis Zeile 12' }).boundingBox()
					return (await reason.boundingBox()).y - price.y - price.height
				}, String(width)).toBeGreaterThanOrEqual(0)
			}

			// Still there after the time of an autosave
			await page.waitForTimeout(2000)
			await expectSeen(error(page))

			// Again, although the same message is still there
			await last.scrollIntoViewIfNeeded()
			await press(finalize)
			await expectSeen(error(page))
			expect((await api(page, 'GET', `/${companyId}/documents/${draft.id}`)).status).toBe('draft')
		})

		test('an autosave without connection does not scroll away from the line', async ({ page, context }) => {
			await openDraft(page, Array(12).fill(lines[0]))
			const last = page.getByRole('textbox', { name: 'Beschreibung Zeile 12' })
			await last.scrollIntoViewIfNeeded()
			await context.setOffline(true)
			await last.fill('Material')
			await expect(error(page)).toBeAttached()
			await expect(last).toBeInViewport()
			await expect(error(page)).not.toBeInViewport()
			await context.setOffline(false)
			await page.keyboard.press('Control+s')
			await expect(error(page)).toHaveCount(0)
		})

		test('an expense and dialogs show their message where it is seen', async ({ page, context }) => {
			await page.goto(app + '#/expenses/new')
			const add = page.locator('.expense__actions').getByRole('button', { name: 'Zeile' })
			for (let i = 0; i < 6; i++) {
				await add.click()
			}
			const description = page.locator('.eline__description input').last()
			await description.fill('x'.repeat(300))
			await page.locator('.eline__amount input').last().fill('5')
			await press(page.getByRole('button', { name: 'Festschreiben', exact: true }))
			await expect(page.getByText('Höchstens 255 Zeichen')).toBeVisible()
			await expectSeen(error(page))
			await page.locator('.expense').evaluate((el) => el.scrollIntoView({ block: 'end' }))
			await context.setOffline(true)
			await press(page.getByRole('button', { name: 'Festschreiben', exact: true }))
			await expect(error(page)).toContainText('Der Server ist nicht erreichbar')
			await expectSeen(error(page))
			await context.setOffline(false)
			await page.goto(app + '#/fixed-costs')
			await page.getByRole('button', { name: 'Ohne Speichern verlassen' }).click()

			await press(page.getByRole('button', { name: 'Neue Fixkosten' }).first())
			const dialog = page.getByRole('dialog', { name: 'Neue Fixkosten' })
			await dialog.getByRole('textbox', { name: /^Lieferant/ }).fill('Strom AG')
			await dialog.getByRole('textbox', { name: /^Notizen/ }).scrollIntoViewIfNeeded()
			await press(dialog.getByRole('button', { name: 'Speichern' }))
			await expect(error(dialog)).toContainText('markierten Felder')
			await expectSeen(error(dialog))
		})
	})
}
