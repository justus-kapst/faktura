// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { mount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import CompanySettings from './CompanySettings.vue'

afterEach(() => vi.restoreAllMocks())

it.each([
	['Europe/Berlin', 'DE'],
	['Europe/Busingen', 'DE'],
	['Europe/Vienna', 'AT'],
	['UTC', 'AT'],
	[undefined, 'AT'],
])('preselects the country of a new company by the time zone (%s)', (timeZone, country) => {
	vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({ timeZone })
	const wrapper = mount(CompanySettings, { props: { company: null }, shallow: true })
	expect(wrapper.findComponent({ name: 'EntityForm' }).props('modelValue').countryCode).toBe(country)
	wrapper.unmount()
})
