// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

// Phone layout (project "mobile", runs after the main flows so there is
// data): no view may be wider than the screen, lists are shown as cards
// and tab bars keep their full labels.
import { expect, test } from '@playwright/test'

const app = '/index.php/apps/faktura/'

const views = [
	'overview',
	'invoices',
	'quotes',
	'customers',
	'articles',
	'vehicles',
	'expenses',
	'recurring',
	'dunning',
	'bank',
	'cash-book',
	'sepa',
	'accounting',
	'assets',
	'fixed-costs',
	'cash-basis',
	'settings/company',
	'settings/design',
	'settings/dunning',
	'settings/mail',
	'settings/inbox',
	'settings/banksync',
	'settings/backup',
	'settings/members',
]

for (const view of views) {
	test(`${view} fits the screen`, async ({ page }) => {
		await page.goto(app + '#/' + view)
		await expect(page.locator('main h2').first()).toBeVisible()
		await page.waitForLoadState('networkidle')
		const overflow = await page.locator('#app-content-vue').evaluate((el) => el.scrollWidth - el.clientWidth)
		expect(overflow).toBeLessThanOrEqual(1)
	})
}

test('lists are cards with a label per value', async ({ page }) => {
	await page.goto(app + '#/invoices')
	const cell = page.locator('table.fk-stack tbody tr').first().locator('td[data-label="Kunde"]')
	await expect(cell).toBeVisible()
	await expect(page.locator('table.fk-stack thead')).toHaveCSS('position', 'absolute')
})

test('tab bars keep their labels', async ({ page }) => {
	await page.goto(app + '#/bank')
	for (const tab of await page.getByRole('tab').all()) {
		const cut = await tab.locator('.button-vue__text').evaluate((el) => el.scrollWidth > el.clientWidth + 1)
		expect(cut).toBe(false)
	}
})

test('the dialog for a fixed asset fits the screen', async ({ page }) => {
	await page.goto(app + '#/assets')
	await page.getByRole('button', { name: 'Neues Anlagegut' }).click()
	const dialog = page.getByRole('dialog', { name: 'Neues Anlagegut' })
	await expect(dialog.getByText('Art des Anlageguts')).toBeVisible()
	const width = page.viewportSize().width
	for (const field of await dialog.locator('.v-select, input:visible').all()) {
		const box = await field.boundingBox()
		expect(box.x + box.width).toBeLessThanOrEqual(width - 16)
	}
})
