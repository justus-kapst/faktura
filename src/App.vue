<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcContent appName="faktura">
		<!-- Until a company exists there is nothing to navigate to: show only the setup form -->
		<NcAppNavigation v-if="currentCompany">
			<NcAppNavigationNew
				v-if="canEdit"
				:text="t('faktura', 'New invoice')"
				@click="newInvoice">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
			</NcAppNavigationNew>
			<template #list>
				<template v-for="group in navigation" :key="group.caption">
					<NcAppNavigationCaption v-if="group.caption" :name="group.caption" />
					<NcAppNavigationItem
						v-for="item in group.items"
						:key="item.view + (counters[item.view] ? '-counted' : '')"
						:name="item.name"
						:active="view === item.view"
						:href="'#/' + item.view"
						@click.prevent="go(item.view)">
						<template #icon>
							<NcIconSvgWrapper :path="item.icon" />
						</template>
						<template v-if="counters[item.view]" #counter>
							<NcCounterBubble :count="counters[item.view]" :type="item.view === 'dunning' ? 'highlighted' : ''" />
						</template>
					</NcAppNavigationItem>
				</template>
			</template>
			<template #footer>
				<div class="faktura-nav-footer">
					<NcSelect
						v-if="state.companies.length > 1"
						:inputLabel="t('faktura', 'Company')"
						:options="state.companies"
						:modelValue="currentCompany"
						label="name"
						:clearable="false"
						@update:modelValue="switchCompany" />
					<NcAppNavigationItem
						:name="t('faktura', 'Company settings')"
						:active="view === 'settings'"
						href="#/settings"
						@click.prevent="go('settings')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiCogOutline" />
						</template>
					</NcAppNavigationItem>
				</div>
			</template>
		</NcAppNavigation>
		<NcAppContent>
			<NcNoteCard
				v-if="currentCompany?.role === 'viewer' && !state.loading"
				type="info"
				class="faktura-readonly"
				:text="t('faktura', 'You have read-only access to this company.')" />
			<NcLoadingIcon v-if="state.loading" :size="44" class="faktura-loading" />
			<NcNoteCard v-else-if="loadError" type="error" :text="loadError" />
			<CompanySettings v-else-if="!currentCompany" :company="null" @saved="go('customers')" />
			<CompanySettings
				v-else-if="view === 'settings'"
				:key="'settings-' + state.companyId"
				:company="currentCompany"
				:tab="subView"
				@saved="afterSettingsSaved" />
			<OverviewView
				v-else-if="view === 'overview'"
				:key="'overview-' + state.companyId"
				:companyId="state.companyId"
				@go="go" />
			<MasterDataView
				v-else-if="view === 'customers'"
				:key="'customers-' + state.companyId"
				:title="t('faktura', 'Customers')"
				:newLabel="t('faktura', 'New customer')"
				:editTitle="t('faktura', 'Edit customer')"
				:emptyText="t('faktura', 'No customers yet')"
				:columns="customerColumns"
				:fields="customerFields()"
				:defaults="{ kind: 'business', countryCode: currentCompany.countryCode }"
				:service="customerService"
				importKind="customers"
				:importOptions="{ countryCode: currentCompany.countryCode }"
				:rowActions="customerActions"
				:preview="customerPreview" />
			<MasterDataView
				v-else-if="view === 'articles'"
				:key="'articles-' + state.companyId"
				:title="t('faktura', 'Articles')"
				:newLabel="t('faktura', 'New article')"
				:editTitle="t('faktura', 'Edit article')"
				:emptyText="t('faktura', 'No articles yet')"
				:columns="articleColumns"
				:fields="articleFields(state.options)"
				:defaults="{ unitCode: 'C62', vatRateKey: 'standard', unitPrice: '' }"
				:service="articleService"
				importKind="articles"
				:importOptions="state.options"
				:preview="(a) => articlePreview(a, state.options, currentCompany.currency || 'EUR')" />
			<MasterDataView
				v-else-if="view === 'vehicles'"
				:key="'vehicles-' + state.companyId"
				:title="t('faktura', 'Vehicles')"
				:newLabel="t('faktura', 'New vehicle')"
				:editTitle="t('faktura', 'Edit vehicle')"
				:emptyText="t('faktura', 'No vehicles yet')"
				:columns="vehicleColumns"
				:fields="vehicleFields()"
				:service="vehicleService"
				:preview="(v) => ({ title: v.plate ?? '', subtitle: v.name ?? '' })" />
			<ExpenseEditor
				v-else-if="view === 'expenses' && documentId"
				:id="documentId"
				:key="'expense-' + documentId"
				:companyId="state.companyId"
				:viewer="!canEdit"
				:smallBusiness="!!currentCompany.smallBusiness"
				:currency="currentCompany.currency || 'EUR'"
				:options="state.options"
				:backLabel="cashMonth ? t('faktura', 'Cash book') : ''"
				@close="back('expenses')"
				@open="(id) => go('expenses', id, cashMonth)"
				@asset="(lineId) => go('assets', lineId)"
				@fixedCost="go('fixed-costs')" />
			<ExpenseList
				v-else-if="view === 'expenses'"
				:key="'expenses-' + state.companyId"
				:companyId="state.companyId"
				:viewer="!canEdit"
				:currency="currentCompany.currency || 'EUR'"
				@open="(id) => go('expenses', id)" />
			<VatReturnReport
				v-else-if="view === 'vat-return'"
				:key="'vat-return-' + state.companyId"
				:companyId="state.companyId" />
			<AccountingExport
				v-else-if="view === 'accounting'"
				:key="'accounting-' + state.companyId"
				:companyId="state.companyId"
				:owner="currentCompany.role === 'owner'" />
			<AssetRegister
				v-else-if="view === 'assets'"
				:key="'assets-' + state.companyId"
				:companyId="state.companyId"
				:receiptLine="Number(documentId) || null"
				:viewer="!canEdit"
				:smallBusiness="!!currentCompany.smallBusiness"
				@receiptDone="go('assets')" />
			<CashBasisReport
				v-else-if="view === 'cash-basis'"
				:key="'cash-basis-' + state.companyId"
				:companyId="state.companyId" />
			<FixedCostList
				v-else-if="view === 'fixed-costs'"
				:key="'fixed-costs-' + state.companyId"
				:companyId="state.companyId"
				:viewer="!canEdit"
				:smallBusiness="!!currentCompany.smallBusiness"
				:currency="currentCompany.currency || 'EUR'"
				:vatRate="usualVatRate(state.options)"
				:options="state.options"
				@openExpense="(id) => go('expenses', id)"
				@changed="loadCounters" />
			<BankImport
				v-else-if="view === 'bank'"
				:key="'bank-' + state.companyId"
				:companyId="state.companyId"
				:entryId="documentId"
				:viewer="!canEdit"
				:owner="currentCompany.role === 'owner'"
				@openDocument="(id) => go('invoices', id)"
				@openExpense="(id) => go('expenses', id)" />
			<DocumentEditor
				v-else-if="documentId"
				:id="documentId"
				:key="'doc-' + documentId"
				:companyId="state.companyId"
				:options="state.options"
				:smallBusiness="!!currentCompany.smallBusiness"
				:backLabel="cashMonth ? t('faktura', 'Cash book') : ''"
				@close="back(view)"
				@open="(id, type) => go(type ? viewOf(type) : view, id)" />
			<RecurringList
				v-else-if="view === 'recurring'"
				:key="'recurring-' + state.companyId"
				:companyId="state.companyId"
				@open="(id) => go('recurring', id)"
				@openInvoice="(id) => go('invoices', id)" />
			<DunningList
				v-else-if="view === 'dunning'"
				:key="'dunning-' + state.companyId"
				:companyId="state.companyId"
				@open="(id) => go('dunning', id)" />
			<CashBook
				v-else-if="view === 'cash-book'"
				:key="'cash-book-' + state.companyId"
				:companyId="state.companyId"
				:viewer="!canEdit"
				:owner="currentCompany.role === 'owner'"
				:countryCode="currentCompany.countryCode"
				:initialMonth="cashMonth"
				@openDocument="(id, month) => go('invoices', id, month)"
				@openExpense="(id, month) => go('expenses', id, month)" />
			<DirectDebits
				v-else-if="view === 'sepa'"
				:key="'sepa-' + state.companyId"
				:companyId="state.companyId"
				:viewer="!canEdit"
				@openDocument="(id) => go('invoices', id)"
				@openSettings="go('settings')" />
			<DocumentList
				v-else
				:key="'documents-' + state.companyId"
				:companyId="state.companyId"
				:kind="DOCUMENT_TYPES[view] ? view : 'invoices'"
				@open="(id) => go(view, id)" />
		</NcAppContent>
	</NcContent>
</template>

<script setup>
import {
	mdiAccountMultipleOutline,
	mdiAlertCircleOutline,
	mdiAutorenew,
	mdiBankOutline,
	mdiBankTransferIn,
	mdiCalendarSyncOutline,
	mdiCarOutline,
	mdiCashRegister,
	mdiChartBoxOutline,
	mdiCogOutline,
	mdiExport,
	mdiFileDocumentEditOutline,
	mdiFileDocumentOutline,
	mdiLaptop,
	mdiPackageVariantClosed,
	mdiPercentBoxOutline,
	mdiPlus,
	mdiReceiptTextOutline,
	mdiTruckDeliveryOutline,
	mdiViewDashboardOutline,
} from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import AssetRegister from './assets/AssetRegister.vue'
import BankImport from './bank/BankImport.vue'
import CashBook from './cashbook/CashBook.vue'
import DocumentEditor from './documents/DocumentEditor.vue'
import DocumentList from './documents/DocumentList.vue'
import DunningList from './dunning/DunningList.vue'
import AccountingExport from './expenses/AccountingExport.vue'
import CashBasisReport from './expenses/CashBasisReport.vue'
import ExpenseEditor from './expenses/ExpenseEditor.vue'
import ExpenseList from './expenses/ExpenseList.vue'
import FixedCostList from './expenses/FixedCostList.vue'
import VatReturnReport from './expenses/VatReturnReport.vue'
import RecurringList from './recurring/RecurringList.vue'
import DirectDebits from './sepa/DirectDebits.vue'
import CompanySettings from './views/CompanySettings.vue'
import MasterDataView from './views/MasterDataView.vue'
import OverviewView from './views/OverviewView.vue'
import { api, errorText } from './api.js'
import { DOCUMENT_TYPES, viewOf } from './documents.js'
import { usualVatRate } from './expenses.js'
import { articleFields, articlePreview, customerFields, customerPreview, vehicleFields } from './fields.js'
import { formatDecimal } from './format.js'
import { canLeave, currentCompany, loadCompanies, returnTo, selectCompany, state } from './store.js'

const allNavigation = [
	{ caption: '', items: [{ view: 'overview', name: t('faktura', 'Overview'), icon: mdiViewDashboardOutline }] },
	{
		caption: t('faktura', 'Sales'),
		items: [
			{ view: 'invoices', name: t('faktura', 'Invoices'), icon: mdiFileDocumentOutline },
			{ view: 'quotes', name: t('faktura', 'Quotes'), icon: mdiFileDocumentEditOutline },
			{ view: 'orders', name: t('faktura', 'Orders'), icon: mdiTruckDeliveryOutline },
			{ view: 'recurring', name: t('faktura', 'Recurring'), icon: mdiAutorenew },
			{ view: 'dunning', name: t('faktura', 'Overdue'), icon: mdiAlertCircleOutline },
			{ view: 'customers', name: t('faktura', 'Customers'), icon: mdiAccountMultipleOutline },
			{ view: 'articles', name: t('faktura', 'Articles'), icon: mdiPackageVariantClosed },
		],
	},
	{
		caption: t('faktura', 'Payments'),
		items: [
			{ view: 'bank', name: t('faktura', 'Bank'), icon: mdiBankOutline },
			{ view: 'cash-book', name: t('faktura', 'Cash book'), icon: mdiCashRegister },
			{ view: 'sepa', name: t('faktura', 'Direct debits'), icon: mdiBankTransferIn },
		],
	},
	{
		caption: t('faktura', 'Bookkeeping'),
		items: [
			{ view: 'expenses', name: t('faktura', 'Expenses'), icon: mdiReceiptTextOutline },
			{ view: 'fixed-costs', name: t('faktura', 'Fixed costs'), icon: mdiCalendarSyncOutline },
			{ view: 'assets', name: t('faktura', 'Fixed assets'), icon: mdiLaptop },
			{ view: 'vehicles', name: t('faktura', 'Vehicles'), icon: mdiCarOutline },
			{ view: 'cash-basis', name: t('faktura', 'Cash-basis summary'), icon: mdiChartBoxOutline },
			{ view: 'vat-return', name: t('faktura', 'VAT return'), icon: mdiPercentBoxOutline },
			{ view: 'accounting', name: t('faktura', 'Accounting export'), icon: mdiExport },
		],
	},
]

/**
 * Small businesses usually file no advance VAT return, so its entry is hidden
 * unless the company settings ask for it (e.g. reverse charge as recipient).
 * The cash book is shown to companies that use it.
 */
const navigation = computed(() => {
	const company = currentCompany.value
	const hideVatReturn = !!company?.smallBusiness && !company?.showVatReturn
	return allNavigation.map((group) => ({
		...group,
		items: group.items.filter((item) => !(hideVatReturn && item.view === 'vat-return') && !(item.view === 'cash-book' && !company?.cashBook)),
	}))
})

/** Badges in the navigation: things waiting for the user */
const counters = reactive({ dunning: 0, bank: 0, 'fixed-costs': 0 })

/**
 * Refreshes the navigation badges; failures only hide them
 */
async function loadCounters() {
	const id = state.companyId
	if (!id) {
		return
	}
	const [overdue, open, missing] = await Promise.allSettled([api.dunning.overdue(id), api.bank.entries(id, 'open'), api.fixedCosts.missing(id)])
	counters.dunning = overdue.status === 'fulfilled' ? overdue.value.length : 0
	counters.bank = open.status === 'fulfilled' ? open.value.length : 0
	counters['fixed-costs'] = missing.status === 'fulfilled' ? missing.value.length : 0
}

const view = ref('overview')
const subView = ref('')
const canEdit = computed(() => currentCompany.value?.role !== 'viewer')
const documentId = ref(null)
const loadError = ref('')

/** Address of the view on screen */
let shown = ''

/**
 * The address changed: back button, link or go(). The open view may save or ask
 * first, as in go().
 */
async function onHashChange() {
	if (window.location.hash === shown) {
		return
	}
	if (await canLeave()) {
		fromHash()
	} else if (window.location.hash !== shown) {
		// A new entry: the one gone back to stays in the history
		window.history.pushState(window.history.state, '', shown || '#/')
		shown = window.location.hash
	}
}

/**
 * Shows the view of the address
 */
function fromHash() {
	shown = window.location.hash
	const [name, id] = window.location.hash.replace(/^#\/?/, '').split('/')
	view.value = name || 'overview'
	// Settings have sections (#/settings/design), all other views document ids
	subView.value = name === 'settings' ? (id ?? 'company') : ''
	documentId.value = name !== 'settings' && id ? (id === 'new' ? 'new' : Number(id)) : null
}

/** Month of the cash book to return to after looking at an entry's invoice or expense */
const cashMonth = ref(null)

/**
 * Navigates within the app, after the current view had the chance to save
 *
 * @param {string} name view name
 * @param {number|string|null} id document id
 * @param {string|null} fromCashBook month of the cash book the user comes from, to return there
 */
async function go(name, id = null, fromCashBook = null) {
	if (!(await canLeave())) {
		return
	}
	cashMonth.value = fromCashBook
	window.location.hash = '/' + name + (id ? '/' + id : '')
	shown = window.location.hash
	view.value = name
	subView.value = name === 'settings' ? (id ?? 'company') : ''
	documentId.value = name === 'settings' ? null : id
	loadCounters()
}

/**
 * Leaves a document: to the cash book if it was opened there, else to its list
 *
 * @param {string} list view name
 */
function back(list) {
	return cashMonth.value ? go('cash-book', null, cashMonth.value) : go(list)
}

/**
 * Switches to another company, after the current view had the chance to save.
 * An open document or expense belongs to the old company, so its list is shown;
 * a new expense stays with what was typed, unless the user may only read there.
 *
 * @param {object|null} company chosen company
 */
async function switchCompany(company) {
	const newExpense = view.value === 'expenses' && documentId.value === 'new' && company?.role !== 'viewer'
	if (!company || company.id === state.companyId || !(newExpense || await canLeave())) {
		return
	}
	returnTo.hash = null
	cashMonth.value = null
	if (documentId.value && !newExpense) {
		// replaced, so that "back" does not look for the document in the new company
		window.history.replaceState(window.history.state, '', '#/' + view.value)
		shown = window.location.hash
		documentId.value = null
	}
	try {
		await selectCompany(company.id)
	} catch (e) {
		showError(errorText(e))
	}
}

/**
 * Creates an invoice draft and opens it (main action of the navigation)
 */
async function newInvoice() {
	if (!(await canLeave())) {
		return
	}
	try {
		const doc = await api.documents.create(state.companyId, { type: 'invoice', lines: [] })
		go('invoices', doc.id)
	} catch (e) {
		showError(errorText(e))
	}
}

/**
 * Company saved: return to where the user came from, e.g. the invoice that needed the address
 */
function afterSettingsSaved() {
	if (returnTo.hash) {
		const [name, id] = returnTo.hash.split('/')
		returnTo.hash = null
		go(name, id ? Number(id) : null)
	}
}

watch(() => state.companyId, loadCounters)

onMounted(async () => {
	fromHash()
	window.addEventListener('hashchange', onHashChange)
	try {
		await loadCompanies()
	} catch (error) {
		loadError.value = errorText(error)
	}
})
onUnmounted(() => window.removeEventListener('hashchange', onHashChange))

const customerService = computed(() => {
	const id = state.companyId
	return {
		list: (q, archived) => api.customers.list(id, q, archived),
		create: (data) => api.customers.create(id, data),
		update: (rowId, data) => api.customers.update(id, rowId, data),
		remove: (rowId) => api.customers.remove(id, rowId),
		import: (rows, dryRun) => api.customers.import(id, rows, dryRun),
	}
})

const articleService = computed(() => {
	const id = state.companyId
	return {
		list: (q, archived) => api.articles.list(id, q, archived),
		create: (data) => api.articles.create(id, data),
		update: (rowId, data) => api.articles.update(id, rowId, data),
		remove: (rowId) => api.articles.remove(id, rowId),
		import: (rows, dryRun) => api.articles.import(id, rows, dryRun),
	}
})

const vehicleService = computed(() => {
	const id = state.companyId
	return {
		list: (q, archived) => api.vehicles.list(id, q, archived),
		create: (data) => api.vehicles.create(id, data),
		update: (rowId, data) => api.vehicles.update(id, rowId, data),
		remove: (rowId) => api.vehicles.remove(id, rowId),
	}
})

const customerColumns = [
	{ key: 'customerNumber', label: t('faktura', 'No.') },
	{ key: 'name', label: t('faktura', 'Name') },
	{ key: 'city', label: t('faktura', 'City'), format: (r) => [r.postalCode, r.city].filter(Boolean).join(' ') },
	{ key: 'countryCode', label: t('faktura', 'Country') },
	{ key: 'email', label: t('faktura', 'E-mail') },
	{ key: 'vatId', label: t('faktura', 'VAT ID'), format: (r) => [r.vatId, viesLabel(r)].filter(Boolean).join(' · ') },
]

/**
 * Short state of the last VIES check
 *
 * @param {object} row customer
 */
function viesLabel(row) {
	const vies = row.viesResult ? JSON.parse(row.viesResult) : null
	if (!vies || vies.vatId !== row.vatId) {
		return ''
	}
	const date = new Date(vies.checkedAt * 1000).toLocaleDateString()
	if (vies.source === 'evatr') {
		return vies.valid ? t('faktura', 'valid (BZSt {date})', { date }) : t('faktura', 'INVALID (BZSt {date})', { date })
	}
	return vies.valid ? t('faktura', 'valid (VIES {date})', { date }) : t('faktura', 'INVALID (VIES {date})', { date })
}

/**
 * Result of the qualified confirmation (A = matches, B = differs, D = not provided)
 *
 * @param {object} q codes per field
 */
function qualifiedText(q) {
	if (!q) {
		return ''
	}
	const labels = { name: t('faktura', 'name'), street: t('faktura', 'street'), postalCode: t('faktura', 'postal code'), city: t('faktura', 'city') }
	const differs = Object.keys(labels).filter((k) => q[k] === 'B').map((k) => labels[k])
	const matches = Object.keys(labels).filter((k) => q[k] === 'A').map((k) => labels[k])
	if (differs.length) {
		return t('faktura', 'Differs from the registered data: {fields}.', { fields: differs.join(', ') })
	}
	return matches.length ? t('faktura', 'Matches the registered data: {fields}.', { fields: matches.join(', ') }) : ''
}

const customerActions = [{
	label: t('faktura', 'Check VAT ID (VIES / BZSt)'),
	visible: (row) => !!row.vatId && !row.vatId.toUpperCase().startsWith('CH'),
	run: async (row) => {
		try {
			const checked = await api.customers.vies(state.companyId, row.id)
			const vies = JSON.parse(checked.viesResult)
			if (vies.source === 'evatr') {
				const text = qualifiedText(vies.qualified)
				if (vies.valid) {
					showSuccess(t('faktura', 'VAT ID {vatId} is valid (BZSt confirmation).', { vatId: vies.vatId }) + (text ? ' ' + text : ''))
				} else {
					showError(t('faktura', 'VAT ID {vatId} is not valid according to the BZSt.', { vatId: vies.vatId }))
				}
			} else if (vies.valid) {
				showSuccess(t('faktura', 'VAT ID {vatId} is valid: {name}', { vatId: vies.vatId, name: vies.name ?? '–' })
					+ (vies.requesterRejected ? ' ' + t('faktura', 'Your own VAT ID was not accepted by VIES, so there is no consultation number.') : ''))
			} else {
				showError(t('faktura', 'VAT ID {vatId} is not valid according to VIES.', { vatId: vies.vatId }))
			}
		} catch (e) {
			showError(errorText(e))
		}
	},
}]

const vehicleColumns = [
	{ key: 'plate', label: t('faktura', 'Licence plate') },
	{ key: 'name', label: t('faktura', 'Name') },
]

const articleColumns = computed(() => [
	{ key: 'articleNumber', label: t('faktura', 'No.') },
	{ key: 'name', label: t('faktura', 'Name') },
	{ key: 'unitCode', label: t('faktura', 'Unit'), format: (r) => state.options.units[r.unitCode] ?? r.unitCode },
	{ key: 'unitPrice', label: t('faktura', 'Net price'), numeric: true, format: (r) => formatDecimal(r.unitPrice) + ' ' + (currentCompany.value?.currency ?? '') },
	{ key: 'vatRateKey', label: t('faktura', 'VAT'), format: (r) => state.options.vatRates.find((v) => v.key === r.vatRateKey)?.label ?? r.vatRateKey },
])
</script>

<style>
/* Dialog buttons keep their full label: wrap to a new row instead of
   shrinking and cutting the text with an ellipsis. */
.dialog__actions {
	flex-wrap: wrap;
	row-gap: 8px;
}

.dialog__actions .button-vue {
	flex-shrink: 0;
	max-width: 100%;
}
</style>

<style scoped>
.faktura-loading {
	margin-top: 30vh;
}

.faktura-readonly {
	margin: 12px 24px 0 56px;
}

.faktura-nav-footer {
	padding: 8px;
}

/*
 * The navigation body above the list only holds the "New invoice" button.
 * Nextcloud styles it with overflow-y: scroll, which shows an empty
 * scrollbar next to the button where scrollbars are always visible (Windows).
 */
:deep(.app-navigation__body) {
	overflow: visible;
}
</style>
