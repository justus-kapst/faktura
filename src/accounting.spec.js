// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { accountGroups, exportWarning } from './accounting.js'

describe('accountGroups', () => {
	it('groups the account keys of a chart', () => {
		const groups = accountGroups(
			{ debtors: '10000', bank: '1200', revenue_19: '8400', revenue_ic_supply: '8125', bad_debts_19: '2406', bad_debts_0: '2400', expense_office: '4930', bu_input_19: '9' },
			[{ key: 'office', label: 'Office' }],
		)
		expect(groups.map((g) => g.items.map((i) => i.key))).toEqual([
			['debtors', 'bank'],
			['revenue_19', 'revenue_ic_supply'],
			['bad_debts_19', 'bad_debts_0', 'expense_office'],
			['bu_input_19'],
		])
		expect(groups[1].items[0].label).toBe('Revenue 19 %')
		expect(groups[2].items.map((i) => i.label)).toEqual(['Uncollectible invoices 19 %', 'Uncollectible invoices without VAT', 'Office'])
	})

	it('leaves out empty groups', () => {
		expect(accountGroups({ debtors: '20000' }, []).length).toBe(1)
	})

	it('describes warnings', () => {
		expect(exportWarning({ code: 'no_revenue_account', document: 'RE-1 (S 16 %)' })).toContain('RE-1')
	})
})

describe('warnings about VAT', () => {
	it('names the document', () => {
		expect(exportWarning({ code: 'no_tax_key', document: 'E-1 (20 %)' })).toContain('E-1 (20 %)')
		expect(exportWarning({ code: 'vat_when_refunded', document: 'GS-1' })).toContain('GS-1: the customer had already paid')
		expect(exportWarning({ code: 'overpaid', document: 'RE-1 (5,00 EUR)' })).toContain('RE-1 (5,00 EUR)')
		expect(exportWarning({ code: 'overpaid_vat', document: 'RE-1 (119,00 EUR, 19,00 EUR)' })).toContain('RE-1 (119,00 EUR, 19,00 EUR)')
		expect(exportWarning({ code: 'reverse_charge', document: 'E-3 (Cloud Ltd)' })).toContain('E-3 (Cloud Ltd)')
		expect(exportWarning({ code: 'foreign_vat_rate', document: 'E-2 (19 %)' })).toContain('E-2 (19 %)')
	})

	it('has a label for the fixed assets account', () => {
		expect(accountGroups({ fixed_assets: '0490' }, [])[0].items[0].label).not.toBe('fixed_assets')
	})
})

describe('debtor account warnings', () => {
	it('explains assignment and length', () => {
		expect(exportWarning({ code: 'debtors_to_assign', document: '2' })).toContain('2')
		expect(exportWarning({ code: 'debtor_length', document: '1234' })).toContain('1234')
		expect(exportWarning({ code: 'creditors_to_assign', document: '3' })).toContain('3')
		expect(exportWarning({ code: 'creditor_length', document: '7001' })).toContain('7001')
	})
})
