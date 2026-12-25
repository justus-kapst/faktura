// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { showError } from '@nextcloud/dialogs'
import { register, unregister } from '@nextcloud/l10n'
import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DocumentEditor from './DocumentEditor.vue'
import { api, ApiError } from '../api.js'
import { canLeave, state } from '../store.js'

vi.mock('@nextcloud/vue/functions/dialog', () => ({ spawnDialog: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('../api.js', async (original) => ({
	...await original(),
	api: {
		documents: { get: vi.fn(), downPayment: vi.fn(), update: vi.fn(), remove: vi.fn(), copy: vi.fn(), finalize: vi.fn(), check: vi.fn(), smallBusinessChecked: vi.fn(() => Promise.resolve({})), pdfUrl: () => '/pdf', xmlUrl: () => '/xml' },
		customers: { list: vi.fn(() => Promise.resolve([])), create: vi.fn() },
		articles: { list: vi.fn(() => Promise.resolve([])) },
	},
}))

enableAutoUnmount(afterEach)

const options = { vatRates: [{ key: 'standard', rate: '20', category: 'S', label: '20 %' }], units: { C62: 'Stk.' } }
const line = { articleId: null, name: 'Arbeit', description: '', quantity: '1', unitCode: 'C62', unitPrice: '100', discountPercent: '0', vatRateKey: 'standard', orderPosition: null }
const draft = (data = {}) => ({ id: 5, type: 'invoice', status: 'draft', currency: 'EUR', title: 'Web', customerId: null, language: 'de', lines: [line], grossTotal: 12000, revision: 'r1', ...data })
const changed = () => new ApiError('The document was changed in the meantime. Please reload and check it.', 409, 'changed', {}, [], { message: 'x' })

describe('DocumentEditor', () => {
	let wrapper
	/** @param {object} data of the draft */
	async function open(data, props = {}) {
		api.documents.get.mockResolvedValue(draft(data))
		wrapper = mount(DocumentEditor, { props: { companyId: 1, id: 5, options, ...props } })
		await flushPromises()
	}
	const type = (text) => wrapper.find('input.doc__title').setValue(text)
	const click = async (text) => {
		await wrapper.findAll('button').find((b) => b.text() === text).trigger('click')
		await flushPromises()
	}

	beforeEach(() => {
		vi.clearAllMocks()
		api.documents.update.mockImplementation((company, id, data) => Promise.resolve(draft({ ...data, revision: data.revision + '+' })))
		api.documents.check.mockResolvedValue({})
	})
	afterEach(() => vi.useRealTimers())

	it('sends the revision it has read, then the one of its own last save', async () => {
		await open()
		await type('One')
		await click('Save')
		await type('Two')
		await click('Save')
		expect(api.documents.update.mock.calls.map((c) => c[2].revision)).toEqual(['r1', 'r1+'])
	})

	it('goes on with its own save when only the answer to it was lost', async () => {
		await open()
		const sent = () => api.documents.update.mock.calls.map(([, , data]) => [data.title, data.revision])
		api.documents.update.mockRejectedValueOnce(new ApiError('Bad gateway', 502))
		await type('One')
		await click('Save')
		await type('Two')
		await click('Save')
		await type('Three')
		await click('Save')
		expect(sent()).toEqual([['One', 'r1'], ['One', 'r1'], ['Two', 'r1+'], ['Three', 'r1++']])
		expect(wrapper.text()).not.toContain('This draft was changed in the meantime')
	})

	it('saves the text from before again when it was undone after a lost save', async () => {
		await open()
		api.documents.update.mockRejectedValueOnce(new ApiError('Bad gateway', 502))
		await type('One')
		await click('Save')
		await type('Web')
		expect(await canLeave()).toBe(true)
		expect(api.documents.update.mock.calls.map(([, , data]) => [data.title, data.revision])).toEqual([['One', 'r1'], ['One', 'r1'], ['Web', 'r1+']])
	})

	it('deletes its own draft after a lost save, but not what somebody else changed', async () => {
		await open()
		api.documents.update.mockRejectedValueOnce(new ApiError('Bad gateway', 502))
		await type('One')
		await click('Save')
		spawnDialog.mockResolvedValue(true)
		api.documents.update.mockRejectedValueOnce(changed())
		await wrapper.vm.$.setupState.remove()
		expect(api.documents.remove).not.toHaveBeenCalled()
		expect(wrapper.text()).toContain('This draft was changed in the meantime')
		await wrapper.vm.$.setupState.remove()
		expect(api.documents.remove.mock.calls).toEqual([[1, 5, 'r1+']])
	})

	it('shows the standard rate for lines from the time as a small business', async () => {
		await open({ lines: [{ ...line, vatRateKey: null }] })
		expect(wrapper.find('.totals').text()).toMatch(/120[.,]00/)
	})

	it('goes by the day of the supply after a change of the small business setting', async () => {
		Object.assign(state, { companies: [{ id: 1, countryCode: 'AT', smallBusiness: false, smallBusinessSince: '2027-01-01' }], companyId: 1 })
		await open({ issueDate: '2026-12-20' })
		expect(wrapper.find('.totals').text()).toMatch(/100[.,]00/)
		expect(wrapper.text()).toContain('No VAT, because the supply was made while the company was still a small business.')
		wrapper.vm.$.setupState.form.serviceDateTo = '2027-01-05'
		await flushPromises()
		expect(wrapper.find('.totals').text()).toMatch(/120[.,]00/)
		wrapper.unmount()
		Object.assign(state, { companies: [{ id: 1, countryCode: 'AT', smallBusiness: true, smallBusinessSince: '2027-01-01' }], companyId: 1 })
		await open({ issueDate: '2026-12-20' }, { smallBusiness: true })
		expect(wrapper.find('.totals').text()).toMatch(/120[.,]00/)
		expect(wrapper.text()).toContain('With VAT, because the supply was made before the company became a small business.')
		Object.assign(state, { companies: [], companyId: null })
	})

	it('lets the user overrule the small business limit after a question', async () => {
		api.documents.check.mockRejectedValueOnce(new ApiError('Above', 409, 'small_business_previous'))
		await open({ customerId: 9 }, { smallBusiness: true })
		expect(wrapper.text()).toContain('The turnover of the year before was above the small business limit')
		spawnDialog.mockResolvedValueOnce(false)
		await click('May still be without VAT')
		expect(api.documents.smallBusinessChecked).not.toHaveBeenCalled()
		spawnDialog.mockResolvedValueOnce(true)
		await click('May still be without VAT')
		expect(api.documents.smallBusinessChecked.mock.calls).toEqual([[1, 5]])
		expect(wrapper.text()).toContain('All data for the invoice and e-invoice is complete.')
	})

	it('creates a customer without leaving the document and selects it', async () => {
		await open()
		await click('New customer')
		const dialog = wrapper.findComponent({ name: 'EntityDialog' })
		dialog.vm.$emit('update:modelValue', { ...dialog.props('modelValue'), name: 'Neu GmbH' })
		await flushPromises()
		api.customers.create.mockResolvedValue({ id: 9, name: 'Neu GmbH', customerNumber: 'K-1' })
		await dialog.vm.$attrs.buttons[1].callback()
		await flushPromises()
		expect(api.customers.create.mock.lastCall[1]).toMatchObject({ kind: 'business', name: 'Neu GmbH' })
		expect(wrapper.find('.custcard').text()).toContain('Neu GmbH')
		await click('Save')
		expect(api.documents.update.mock.lastCall[2]).toMatchObject({ customerId: 9 })
	})

	it('keeps the link of a deducted down payment and the cash discount when saving', async () => {
		await open({ discountPercent: '3', discountDays: 7, lines: [line, { ...line, name: 'Down payment', unitPrice: '-30', deductsDocumentId: 4 }] })
		await type('Final')
		await click('Save')
		const sent = api.documents.update.mock.lastCall[2]
		expect(sent).toMatchObject({ discountPercent: '3', discountDays: '7' })
		expect(sent.lines[1]).toMatchObject({ deductsDocumentId: 4, unitPrice: '-30' })
	})

	it('names a down payment that is not deducted', async () => {
		await open({ openDownPayments: [{ id: 4, number: 'RE-4', reason: 'The down payment invoice is not paid in full yet.' }] })
		expect(wrapper.text()).toContain('RE-4')
		expect(wrapper.text()).toContain('The down payment invoice is not paid in full yet.')
	})

	it('offers no cash discount on a delivery note', async () => {
		await open({ type: 'delivery_note' })
		expect(wrapper.text()).not.toContain('Cash discount')
		expect(wrapper.text()).toContain('Prices are not printed on the delivery note.')
	})

	it('asks for the validity of quotes only', async () => {
		await open()
		expect(wrapper.text()).not.toContain('Valid until')
		wrapper.unmount()
		await open({ type: 'quote', validUntil: '2026-12-31' })
		expect(wrapper.find('input[aria-label="Valid until"]').element.value).toBe('2026-12-31')
	})

	it('stops saving when the draft was changed elsewhere and loads it only on request', async () => {
		vi.useFakeTimers()
		await open()
		api.documents.update.mockRejectedValue(changed())
		await type('Mine')
		await vi.advanceTimersByTimeAsync(2000)
		expect(wrapper.text()).toContain('This draft was changed in the meantime')
		await type('Mine too')
		await vi.advanceTimersByTimeAsync(5000)
		await click('Save')
		expect(api.documents.update).toHaveBeenCalledTimes(1)
		expect(wrapper.find('input.doc__title').element.value).toBe('Mine too')

		api.documents.get.mockResolvedValue(draft({ title: 'Theirs', revision: 'r9' }))
		await click('Load the current version')
		expect(wrapper.find('input.doc__title').element.value).toBe('Theirs')
		expect(wrapper.text()).not.toContain('This draft was changed in the meantime')
		api.documents.update.mockResolvedValue(draft())
		await type('Now mine')
		await click('Save')
		expect(api.documents.update.mock.lastCall[2]).toMatchObject({ title: 'Now mine', revision: 'r9' })
	})

	it('does not finalize a draft that was changed elsewhere', async () => {
		await open()
		api.documents.finalize.mockRejectedValue(changed())
		await click('Finalize')
		wrapper.findComponent({ name: 'NcDialog' }).props('buttons').find((b) => b.label === 'Finalize only').callback()
		await flushPromises()
		expect(api.documents.finalize).toHaveBeenCalledWith(1, 5, 'r1')
		expect(wrapper.text()).toContain('Load the current version')
	})

	it('says in the language of the user that the files are missing, and stores them on "Try again"', async () => {
		register('faktura', { 'Files not stored.': 'Dateien nicht abgelegt.' })
		await open()
		const final = { ...draft({ status: 'final', number: 'RE-1', revision: 'r2' }), pdfFileId: null, warning: 'Files not stored.' }
		api.documents.finalize.mockResolvedValue(final)
		await click('Finalize')
		wrapper.findComponent({ name: 'NcDialog' }).props('buttons').find((b) => b.label === 'Finalize only').callback()
		await flushPromises()
		expect(wrapper.text()).toContain('Dateien nicht abgelegt.')
		const frame = wrapper.find('iframe').element

		api.documents.finalize.mockResolvedValue({ ...final, pdfFileId: 7, warning: null })
		await click('Try again')
		expect(api.documents.finalize).toHaveBeenLastCalledWith(1, 5, undefined)
		expect(wrapper.text()).not.toContain('Dateien nicht abgelegt.')
		expect(wrapper.text()).toContain('Finalized as RE-1')
		expect(wrapper.find('iframe').element).not.toBe(frame)
		unregister('faktura')
	})

	it('can be left after asking when the draft no longer exists', async () => {
		await open()
		api.documents.update.mockRejectedValue(new ApiError('Not found', 404, 'not_found', {}, [], { message: 'Not found' }))
		await type('Mine')
		spawnDialog.mockResolvedValueOnce(false)
		expect(await canLeave()).toBe(false)
		expect(wrapper.text()).toContain('This draft does not exist any more')
		spawnDialog.mockResolvedValueOnce(true)
		expect(await canLeave()).toBe(true)
		wrapper.unmount()
		expect(api.documents.update).toHaveBeenCalledTimes(1)
	})

	it('waits for a save under way when left with the browser, then saves the rest', async () => {
		vi.useFakeTimers()
		await open()
		let answer
		api.documents.update.mockImplementationOnce((company, id, data) => new Promise((resolve) => {
			answer = () => resolve(draft({ ...data, revision: 'r2' }))
		}))
		await type('One')
		await vi.advanceTimersByTimeAsync(2000)
		await type('One and two')
		wrapper.unmount()
		await flushPromises()
		expect(api.documents.update).toHaveBeenCalledTimes(1)
		answer()
		await flushPromises()
		expect(api.documents.update).toHaveBeenCalledTimes(2)
		expect(api.documents.update.mock.lastCall[2]).toMatchObject({ title: 'One and two', revision: 'r2' })
		expect(showError).not.toHaveBeenCalled()
	})

	it('saves an input that was taken back while a save was under way', async () => {
		vi.useFakeTimers()
		await open({ title: 'Old' })
		let answer
		api.documents.update.mockImplementationOnce((company, id, data) => new Promise((resolve) => {
			answer = () => resolve(draft({ ...data, revision: 'r2' }))
		}))
		await type('New')
		await vi.advanceTimersByTimeAsync(2000)
		await type('Old')
		const left = canLeave()
		answer()
		expect(await left).toBe(true)
		expect(api.documents.update.mock.lastCall[2]).toMatchObject({ title: 'Old', revision: 'r2' })
	})

	it('does not save again when the save under way had everything', async () => {
		vi.useFakeTimers()
		await open()
		let answer
		api.documents.update.mockImplementationOnce((company, id, data) => new Promise((resolve) => {
			answer = () => resolve(draft({ ...data, revision: 'r2' }))
		}))
		await type('One')
		await vi.advanceTimersByTimeAsync(2000)
		wrapper.unmount()
		answer()
		await flushPromises()
		expect(api.documents.update).toHaveBeenCalledTimes(1)
		expect(showError).not.toHaveBeenCalled()
	})

	it('shows errors of all fields and can be left all the same', async () => {
		await open()
		await type('Mine')
		const fields = { buyerReference: 'At most 64 characters', title: 'At most 255 characters', customerId: 'Invalid value', 'lines.0.vatRateKey': 'Invalid value' }
		api.documents.update.mockRejectedValue(new ApiError('Validation failed', 422, 'validation', fields))
		spawnDialog.mockResolvedValueOnce(true)
		expect(await canLeave()).toBe(true)
		await flushPromises()
		expect(wrapper.text()).toContain('At most 64 characters')
		expect(wrapper.text()).toContain('At most 255 characters')
		expect(wrapper.text()).toContain('Invalid value')
		expect(wrapper.find('details.more').element.open).toBe(true)
		expect(wrapper.find('.linegrid__line select.invalid').exists()).toBe(true)
	})

	it('gives the reason when left after a conflict while finalizing', async () => {
		await open()
		api.documents.finalize.mockRejectedValue(new ApiError('The document is already finalized.', 409, 'status', {}, [], { message: 'x' }))
		await click('Finalize')
		wrapper.findComponent({ name: 'NcDialog' }).props('buttons').find((b) => b.label === 'Finalize only').callback()
		await flushPromises()
		expect(wrapper.text()).toContain('Load the current version')
		await type('More')
		spawnDialog.mockResolvedValueOnce(true)
		await canLeave()
		expect(spawnDialog.mock.lastCall[1].lines[0]).toContain('The document is already finalized.')
	})

	it('marks the line on screen that is wrong and says why it cannot be saved', async () => {
		await open({ lines: [] })
		await click('Line')
		await wrapper.findAll('[data-field=name]')[1].setValue('Anfahrt')
		api.documents.update.mockRejectedValue(new ApiError('Validation failed', 422, 'validation', { 'lines.0.unitPrice': 'Required' }))
		spawnDialog.mockResolvedValueOnce(false)
		expect(await canLeave()).toBe(false)
		await flushPromises()
		expect(wrapper.findAll('.linegrid__line').map((l) => l.findAll('.invalid').length)).toEqual([0, 1])
		expect(wrapper.text()).toContain('Please check the highlighted fields.')
		expect(spawnDialog.mock.lastCall[1].lines[0]).toContain('Please check the highlighted fields.')
	})

	it('translates the warning when the files could not be stored', async () => {
		register('faktura', { '"{1}" exists but is not a folder.': '„{1}“ ist kein Ordner.' })
		await open()
		api.documents.finalize.mockResolvedValue(draft({ status: 'final', number: 'RE-1', warning: '"Rechnungen" exists but is not a folder.' }))
		await click('Finalize')
		wrapper.findComponent({ name: 'NcDialog' }).props('buttons').find((b) => b.label === 'Finalize only').callback()
		await flushPromises()
		expect(wrapper.text()).toContain('„Rechnungen“ ist kein Ordner.')
	})

	it('says that an invoice without items cannot be finalized', async () => {
		await open({ lines: [], customerId: 3 })
		expect(wrapper.text()).toContain('Add at least one item.')
		await click('Finalize')
		expect(wrapper.text()).toContain('There are no items yet')
		expect(api.documents.check).toHaveBeenCalledTimes(1)
		expect(wrapper.findComponent({ name: 'NcDialog' }).exists()).toBe(false)
	})

	it('keeps the message when an autosave was still waiting', async () => {
		await open({ customerId: 3 })
		vi.useFakeTimers()
		api.documents.update.mockRejectedValue(new ApiError('Validation failed', 422, 'validation', { 'lines.0.name': 'At most 255 characters' }))
		await wrapper.find('[data-field="name"]').setValue('x'.repeat(300))
		await click('Finalize')
		await vi.advanceTimersByTimeAsync(5000)
		expect(wrapper.find('.notecard--error').text()).toBe('Please check the highlighted fields.')
		expect(wrapper.find('.linegrid__error').text()).toBe('At most 255 characters')
	})

	it('asks before a typed down payment is lost, but not once it is created', async () => {
		await open({ type: 'quote', status: 'accepted', number: 'AN-1' })
		const { openDownPayment, createDownPayment } = wrapper.vm.$.setupState
		await openDownPayment()
		await flushPromises()
		window.dispatchEvent(new Event('input'))
		wrapper.vm.$.setupState.downPayment.percent = '40'
		await flushPromises()
		spawnDialog.mockResolvedValueOnce(false)
		expect(await canLeave()).toBe(false)

		api.documents.downPayment.mockResolvedValue({ id: 6, type: 'invoice' })
		let left
		wrapper.vm.$.vnode.props.onOpen = () => {
			left = canLeave()
		}
		await createDownPayment()
		expect(api.documents.downPayment).toHaveBeenCalledWith(1, 5, '40')
		expect(await left).toBe(true)
		expect(spawnDialog).toHaveBeenCalledTimes(1)
	})

	it('asks before a draft is deleted', async () => {
		await open()
		spawnDialog.mockResolvedValueOnce(false).mockResolvedValueOnce(true)
		await wrapper.vm.$.setupState.remove()
		expect(api.documents.remove).not.toHaveBeenCalled()
		await wrapper.vm.$.setupState.remove()
		expect(api.documents.remove).toHaveBeenCalledWith(1, 5, 'r1')
	})

	it('shows why a document cannot be opened', async () => {
		api.documents.get.mockRejectedValue(new ApiError('Not found', 404, 'not_found', {}, [], { message: 'Not found' }))
		wrapper = mount(DocumentEditor, { props: { companyId: 1, id: 5, options } })
		await flushPromises()
		expect(wrapper.text()).toContain('Not found')
	})

	it('asks about an unusual date before finalizing', async () => {
		const stubs = { ConfirmDialog: { props: ['name', 'buttons'], template: '<div class="confirm"><slot /></div>' } }
		api.documents.get.mockResolvedValue(draft({ customerId: 3, issueDate: '2026-01-03' }))
		wrapper = mount(DocumentEditor, { props: { companyId: 1, id: 5, options }, global: { stubs } })
		await flushPromises()
		api.documents.check.mockResolvedValue({ ok: true, dateNotes: [] })
		await click('Finalize')
		expect(wrapper.find('.confirm').text()).not.toContain('Is that right?')
		api.documents.check.mockResolvedValue({ ok: true, dateNotes: [{ kind: 'year', date: '2025-01-03' }, { kind: 'before', date: '2025-01-03', number: 'RE-7', issued: '2025-06-30' }] })
		await click('Finalize')
		expect(wrapper.find('.confirm').text()).toContain('is in another year')
		expect(wrapper.find('.confirm').text()).toContain('is before the date of RE-7')
	})

	it('says that the cash discount falls away with a direct debit mandate', async () => {
		const data = { customerId: 3, discountPercent: '2', discountDays: 10 }
		await open(data)
		expect(wrapper.text()).toContain('2 % cash discount until')
		wrapper.unmount()
		await open({ ...data, directDebit: true })
		expect(wrapper.text()).not.toContain('2 % cash discount until')
		expect(wrapper.text()).toContain('The customer has a SEPA mandate.')
		wrapper.unmount()
		await open({ ...data, directDebit: true, paymentMeans: 'transfer' })
		expect(wrapper.text()).toContain('2 % cash discount until')
		expect(wrapper.text()).not.toContain('no cash discount')
	})

	it('names the cash discount before a credit note is finalized', async () => {
		const stubs = { ConfirmDialog: { props: ['name', 'buttons'], template: '<div class="confirm"><slot /></div>' }, NcNoteCard: { props: ['text'], template: '<p>{{ text }}</p>' } }
		api.documents.get.mockResolvedValue(draft({ customerId: 3, grossTotal: 119000 }))
		wrapper = mount(DocumentEditor, { props: { companyId: 1, id: 5, options }, global: { stubs } })
		await flushPromises()
		const texts = async (hint) => {
			api.documents.check.mockResolvedValue({ ok: true, dateNotes: [], hints: [hint] })
			await click('Finalize')
			return wrapper.find('.confirm').text()
		}
		expect(await texts({ kind: 'discount', discount: 2380, refund: 116620 })).toContain('that is what was received')
		expect(await texts({ kind: 'discount', discount: 2380, refund: 119000 })).toContain('please lower their prices first')
	})
})
