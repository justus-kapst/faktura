// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { flushPromises, mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import DesignSettings from './DesignSettings.vue'
import { api } from '../api.js'
import { confirmAction } from '../confirm.js'
import { canLeave } from '../store.js'

vi.mock('../confirm.js', () => ({ confirmAction: vi.fn(() => Promise.resolve(false)) }))
vi.mock('@nextcloud/dialogs', () => ({ getFilePickerBuilder: vi.fn(), showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../api.js', async (original) => ({
	...await original(),
	api: { companies: { design: vi.fn(), updateDesign: vi.fn(), logoUrl: () => '', designPreviewUrl: () => 'about:blank' } },
}))

it('asks before an invoice design is left that is not saved', async () => {
	const design = { layout: 'klar', accent: '#112233', logoPosition: 'right', footerText: '', customTemplate: '', font: 'lato', tagline: '', qrCode: true, foldMarks: true, hasLogo: false }
	api.companies.design.mockResolvedValue(design)
	const wrapper = mount(DesignSettings, { props: { companyId: 1, canEdit: true } })
	await flushPromises()
	window.dispatchEvent(new Event('pointerdown'))
	expect(await canLeave()).toBe(true)

	await wrapper.find('textarea').setValue('Thank you')
	expect(await canLeave()).toBe(false)

	api.companies.updateDesign.mockResolvedValue({ ...design, footerText: 'Thank you!' })
	await wrapper.findAll('button').find((b) => /^Save/.test(b.text())).trigger('click')
	await flushPromises()
	expect(await canLeave()).toBe(true)
	expect(confirmAction).toHaveBeenCalledTimes(1)
	wrapper.unmount()
})
