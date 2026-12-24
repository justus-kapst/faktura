// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import CompanySettings from './CompanySettings.vue'

const locale = vi.hoisted(() => ({ value: '' }))
vi.mock('@nextcloud/l10n', async (original) => ({ ...await original(), getCanonicalLocale: () => locale.value }))

it('preselects Germany for German settings', () => {
	for (const [name, country] of [['de', 'DE'], ['de-DE', 'DE'], ['en-DE', 'DE'], ['de-AT', 'AT'], ['en-US', 'AT']]) {
		locale.value = name
		const wrapper = mount(CompanySettings, { props: { company: null }, shallow: true })
		expect(wrapper.findComponent({ name: 'EntityForm' }).props('modelValue').countryCode, name).toBe(country)
		wrapper.unmount()
	}
})
