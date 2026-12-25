<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="document-list">
		<div class="document-list__header">
			<h2>{{ texts.title }}</h2>
			<NcTextField
				v-if="rows.length > 0"
				v-model="search"
				class="document-list__search"
				:label="t('faktura', 'Search')"
				:placeholder="t('faktura', 'Number, customer, amount')"
				trailingButtonIcon="close"
				:showTrailingButton="search !== ''"
				@trailingButtonClick="search = ''" />
			<NcSelect
				v-if="severalYears"
				v-model="year"
				class="document-list__year"
				:inputLabel="t('faktura', 'Year')"
				:options="years"
				label="label"
				:clearable="false" />
			<template v-if="!isViewer">
				<NcButton
					v-for="type in newTypes"
					:key="type"
					variant="primary"
					@click="create(type)">
					<template #icon>
						<NcIconSvgWrapper :path="mdiPlus" />
					</template>
					{{ newLabel(type) }}
				</NcButton>
			</template>
		</div>
		<NcNoteCard
			v-if="smallBusiness && kind === 'invoices'"
			:type="SMALL_BUSINESS_CARD[smallBusiness.level]"
			:text="smallBusinessText(smallBusiness)" />
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading && rows.length === 0" :size="32" />
		<NcEmptyContent
			v-else-if="rows.length === 0"
			:name="texts.empty"
			:description="texts.hint">
			<template #icon>
				<NcIconSvgWrapper :path="kind === 'invoices' ? mdiFileDocumentOutline : mdiFileDocumentEditOutline" />
			</template>
			<template v-if="!isViewer && kind !== 'orders'" #action>
				<NcButton variant="primary" @click="create(DOCUMENT_TYPES[kind][0])">
					{{ kind === 'quotes' ? t('faktura', 'Write the first quote') : t('faktura', 'Write the first invoice') }}
				</NcButton>
			</template>
		</NcEmptyContent>
		<template v-else>
			<div v-if="kind === 'invoices'" class="document-list__kpis">
				<div class="kpi">
					<span>{{ severalYears ? t('faktura', 'Open, all years') : t('faktura', 'Open') }}</span>
					<strong>{{ money(sums.open) }}</strong>
				</div>
				<div class="kpi" :class="{ 'kpi--alert': sums.overdue > 0 }">
					<span>{{ t('faktura', 'Of which overdue') }}</span>
					<strong>{{ money(sums.overdue) }}</strong>
				</div>
				<div class="kpi">
					<span>{{ year?.value ? t('faktura', 'Invoiced in {year} (net)', { year: year.value }) : t('faktura', 'Invoiced in all years (net)') }}</span>
					<strong>{{ money(sums.invoiced) }}</strong>
				</div>
			</div>
			<div class="document-list__chips" role="group" :aria-label="t('faktura', 'Status')">
				<button
					v-for="chip in chips"
					:key="chip.value"
					type="button"
					class="chip"
					:class="{ 'chip--active': filter === chip.value }"
					:aria-pressed="filter === chip.value ? 'true' : 'false'"
					@click="filter = chip.value">
					{{ chip.label }}<span v-if="chip.count" class="chip__count">{{ chip.count }}</span>
				</button>
			</div>
			<p v-if="severalYears && ALL_YEARS.includes(filter)" class="muted">
				{{ t('faktura', 'Invoices of all years are shown here, whatever year is chosen.') }}
			</p>
			<p v-if="visible.length === 0" class="document-list__none">
				{{ t('faktura', 'No documents match the filter.') }}
			</p>
			<div v-else class="document-list__scroll">
				<table v-stack-table class="document-list__table">
					<thead>
						<tr>
							<th>{{ t('faktura', 'No.') }}</th>
							<th>{{ t('faktura', 'Customer') }}</th>
							<th>{{ t('faktura', 'Date') }}</th>
							<th v-if="kind !== 'orders'">
								{{ kind === 'invoices' ? t('faktura', 'Due') : t('faktura', 'Valid until') }}
							</th>
							<th class="num">
								{{ t('faktura', 'Total') }}
							</th>
							<th v-if="kind === 'invoices'" class="num">
								{{ t('faktura', 'Open') }}
							</th>
							<th>{{ t('faktura', 'Status') }}</th>
							<th><span class="hidden-visually">{{ t('faktura', 'Actions') }}</span></th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="row in visible" :key="row.id" @click="$emit('open', row.id)">
							<td>
								<a :href="'#/' + kind + '/' + row.id" @click.prevent>{{ row.number ?? t('faktura', 'Draft') }}</a>
								<span v-if="row.prepayment || row.type === 'credit_note' || kind === 'orders'" class="document-list__detail">{{ row.prepayment ? t('faktura', 'Down payment invoice') : typeLabel(row.type) }}</span>
							</td>
							<td class="document-list__customer">
								{{ row.customerName ?? '' }}
							</td>
							<td>{{ formatDate(row.issueDate) }}</td>
							<td v-if="kind !== 'orders'">
								{{ kind === 'quotes' ? formatDate(row.validUntil) : row.status === 'final' && row.type === 'invoice' ? formatDate(row.dueDate) : '' }}
							</td>
							<td class="num">
								{{ money(row.grossTotal, row.currency) }}
							</td>
							<td v-if="kind === 'invoices'" class="num">
								{{ row.type === 'invoice' && row.status === 'final' ? money(openCents(row), row.currency) : '' }}
							</td>
							<td>
								<span class="badge" :class="'badge--' + row.listStatus.key">{{ row.listStatus.label.split(' · ')[0] }}</span>
								<span v-if="row.listStatus.key === 'overpaid'" class="document-list__detail">{{ money(row.overpaid, row.currency) }}</span>
								<span v-if="row.listStatus.label.includes(' · ')" class="document-list__detail">{{ row.listStatus.label.split(' · ')[1] }}</span>
							</td>
							<td class="document-list__actions" @click.stop>
								<NcActions :ariaLabel="t('faktura', 'Actions')">
									<NcActionLink v-if="row.status !== 'draft'" :href="api.documents.pdfUrl(companyId, row.id)" target="_blank">
										{{ t('faktura', 'Open PDF') }}
									</NcActionLink>
									<NcActionLink v-if="row.status !== 'draft'" :href="api.documents.pdfUrl(companyId, row.id, true)">
										{{ t('faktura', 'Download PDF') }}
									</NcActionLink>
									<NcActionButton v-if="!isViewer && openCents(row) > 0" :disabled="busy" @click="markPaid(row)">
										{{ t('faktura', 'Mark as paid today') }}
									</NcActionButton>
									<NcActionButton v-if="!isViewer && row.type !== 'credit_note' && !row.prepayment" :disabled="busy" @click="copy(row)">
										{{ t('faktura', 'Copy to a new draft') }}
									</NcActionButton>
									<NcActionButton v-if="!isViewer && row.status === 'draft'" :disabled="busy" @click="removeDraft(row)">
										{{ t('faktura', 'Delete draft') }}
									</NcActionButton>
									<NcActionButton @click="$emit('open', row.id)">
										{{ t('faktura', 'Open') }}
									</NcActionButton>
								</NcActions>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</template>
	</div>
</template>

<script setup>
import { mdiFileDocumentEditOutline, mdiFileDocumentOutline, mdiPlus, mdiTrashCanOutline } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { useIsMobile } from '@nextcloud/vue/composables/useIsMobile'
import { computed, onMounted, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api, errorText } from '../api.js'
import { confirmAction } from '../confirm.js'
import { DOCUMENT_TYPES, formatDate, listStatus, localToday, openCents, statusLabel, typeLabel } from '../documents.js'
import { formatDecimal } from '../format.js'
import { centsToDecimal } from '../money.js'
import { SMALL_BUSINESS_CARD, smallBusinessText } from '../smallBusiness.js'
import { currentCompany, isViewer } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** "invoices" (invoices and credit notes), "quotes" or "orders" (order confirmations and delivery notes) */
	kind: { type: String, required: true },
})

const emit = defineEmits(['open'])

const isMobile = useIsMobile()

const texts = computed(() => ({
	quotes: {
		title: t('faktura', 'Quotes'),
		empty: t('faktura', 'No quotes yet'),
		hint: t('faktura', 'A quote can later be turned into an invoice with one click.'),
	},
	orders: {
		title: t('faktura', 'Orders and delivery notes'),
		empty: t('faktura', 'No order confirmations or delivery notes yet'),
		hint: t('faktura', 'They can also be created from a quote, and later turned into an invoice.'),
	},
	invoices: {
		title: t('faktura', 'Invoices'),
		empty: t('faktura', 'No invoices yet'),
		hint: t('faktura', 'Invoices are stored as PDF with an embedded e-invoice in your files.'),
	},
}[props.kind]))

/** @param {string} type document type */
function newLabel(type) {
	return {
		invoice: t('faktura', 'New invoice'),
		quote: t('faktura', 'New quote'),
		order_confirmation: t('faktura', 'New order confirmation'),
		delivery_note: t('faktura', 'New delivery note'),
	}[type]
}

const rows = ref([])
const smallBusiness = ref(null)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const search = ref('')
const filter = ref('all')
const year = ref(null)
const today = ref(localToday())
/** New invoices have their button at the top of the navigation, which is closed on phones and small windows */
const newTypes = computed(() => {
	if (props.kind !== 'invoices') {
		return DOCUMENT_TYPES[props.kind]
	}
	// An empty list has its own button
	return isMobile.value && rows.value.length > 0 ? ['invoice'] : []
})
/** What is still to be paid, or paid back, does not end with the year: these filters ignore it */
const ALL_YEARS = ['open', 'overdue', 'overpaid', 'written_off']

/** Rows with their display status, newest first as delivered by the API */
const decorated = computed(() => rows.value.map((row) => ({ ...row, listStatus: listStatus(row, today.value) })))

/** Years with documents; drafts without a date count to the current year */
const years = computed(() => {
	const all = new Set(decorated.value.map(rowYear))
	all.add(today.value.slice(0, 4))
	return [{ value: '', label: t('faktura', 'All years') }, ...[...all].sort().reverse().map((y) => ({ value: y, label: y }))]
})

const severalYears = computed(() => years.value.length > 2)

/** @param {object} row list row */
function rowYear(row) {
	return (row.issueDate ?? today.value).slice(0, 4)
}

const inYear = computed(() => decorated.value.filter((row) => !year.value?.value || rowYear(row) === year.value.value))

/** @param {string} key chip value */
function rowsFor(key) {
	return (ALL_YEARS.includes(key) ? decorated.value : inYear.value).filter((row) => matches(row, key))
}

/** Rare, so these filters only show up when there is something behind them */
const rareChips = computed(() => [['overpaid', t('faktura', 'Overpaid')], ['written_off', t('faktura', 'Written off')]]
	.filter(([key]) => filter.value === key || rowsFor(key).length > 0))

const chipDefs = computed(() => props.kind === 'quotes'
	? [['all', t('faktura', 'All')], ['draft', statusLabel('draft')], ['sent', statusLabel('sent')], ['accepted', statusLabel('accepted')], ['rejected', statusLabel('rejected')]]
	: props.kind === 'orders'
		? [['all', t('faktura', 'All')], ['draft', t('faktura', 'Drafts')], ['sent', statusLabel('sent')]]
		: [['all', t('faktura', 'All')], ['draft', t('faktura', 'Drafts')], ['open', t('faktura', 'Open')], ['overdue', t('faktura', 'Past due')], ['paid', t('faktura', 'Paid')], ...rareChips.value])

/**
 * @param {object} row decorated row
 * @param {string} key chip value
 */
function matches(row, key) {
	if (key === 'all') {
		return true
	}
	if (key === 'open') {
		return ['open', 'partial', 'overdue'].includes(row.listStatus.key)
	}
	if (key === 'paid') {
		return ['paid', 'overpaid'].includes(row.listStatus.key)
	}
	if (key === 'sent') {
		return ['sent', 'expired'].includes(row.listStatus.key)
	}
	return row.listStatus.key === key
}

const chips = computed(() => chipDefs.value.map(([value, label]) => ({
	value,
	label,
	count: value === 'all' || value === 'paid' || value === 'accepted' || value === 'rejected' ? 0 : rowsFor(value).length,
})))

const visible = computed(() => {
	const q = search.value.trim().toLowerCase()
	return rowsFor(filter.value).filter((row) => !q || [
		row.number,
		row.customerName,
		formatDecimal(centsToDecimal(row.grossTotal)),
		centsToDecimal(row.grossTotal),
	].some((v) => String(v ?? '').toLowerCase().includes(q)))
})

const sums = computed(() => {
	const invoices = decorated.value.filter((r) => r.type === 'invoice' && r.status === 'final')
	return {
		open: invoices.reduce((s, r) => s + openCents(r), 0),
		overdue: invoices.filter((r) => r.listStatus.key === 'overdue').reduce((s, r) => s + openCents(r), 0),
		invoiced: inYear.value.filter((r) => r.status === 'final').reduce((s, r) => s + (r.type === 'credit_note' ? -1 : 1) * (r.netTotal ?? 0), 0),
	}
})

/**
 * @param {number} cents amount in minor units
 * @param {string} [currency] ISO code
 */
function money(cents, currency) {
	return formatDecimal(centsToDecimal(cents)) + ' ' + (currency ?? currentCompany.value?.currency ?? 'EUR')
}

let requestId = 0
/**
 *
 */
async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	today.value = localToday()
	loadSmallBusiness()
	try {
		const result = await api.documents.list(props.companyId, DOCUMENT_TYPES[props.kind].join(','))
		if (id === requestId) {
			rows.value = result
		}
	} catch (e) {
		if (id === requestId) {
			error.value = errorText(e)
		}
	} finally {
		if (id === requestId) {
			loading.value = false
		}
	}
}

/** Hint about the small business limit; the list works without it */
async function loadSmallBusiness() {
	if (props.kind === 'invoices') {
		try {
			smallBusiness.value = (await api.companies.smallBusiness(props.companyId)).status
		} catch {
			// only a hint
		}
	}
}

/** @param {string} type document type */
async function create(type) {
	try {
		const doc = await api.documents.create(props.companyId, { type, lines: [] })
		emit('open', doc.id)
	} catch (e) {
		error.value = errorText(e)
	}
}

/**
 * Records a payment of the open amount with today's date
 *
 * @param {object} row list row
 */
async function markPaid(row) {
	busy.value = true
	try {
		await api.payments.create(props.companyId, row.id, {
			amount: centsToDecimal(openCents(row)),
			paidOn: localToday(),
			method: 'transfer',
			reference: '',
			bankAccountId: null,
		})
		showSuccess(t('faktura', '{number} is marked as paid.', { number: row.number }))
		await load()
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

/** @param {object} row list row */
async function copy(row) {
	busy.value = true
	try {
		emit('open', (await api.documents.copy(props.companyId, row.id)).id)
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

/** @param {object} row list row */
async function removeDraft(row) {
	if (!await confirmAction({
		title: t('faktura', 'Delete this draft?'),
		subject: { name: row.number ?? t('faktura', 'Draft'), details: row.customerName ?? '', amount: money(row.grossTotal, row.currency) },
		action: t('faktura', 'Delete'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return
	}
	busy.value = true
	try {
		await api.documents.remove(props.companyId, row.id)
		await load()
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

watch(() => [props.companyId, props.kind], () => {
	rows.value = []
	filter.value = 'all'
	search.value = ''
	load()
})
onMounted(() => {
	const current = today.value.slice(0, 4)
	year.value = { value: current, label: current }
	load()
})
</script>

<style scoped>
.document-list {
	/* leave room for the navigation toggle button in the top left corner */
	padding: 16px 24px 48px 56px;
}

.document-list__header {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 12px 16px;
	margin-bottom: 16px;
}

.document-list__header h2 {
	margin: 0 auto 0 0;
}

.document-list__search {
	max-width: 280px;
	margin: 0 !important;
}

.document-list__year {
	min-width: 140px;
}

.document-list__kpis {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(180px, 100%), 1fr));
	gap: 12px;
	margin-bottom: 16px;
}

.kpi {
	background-color: var(--color-background-hover);
	border-radius: var(--border-radius-large);
	padding: 8px 16px;
}

.kpi span {
	display: block;
	color: var(--color-text-maxcontrast);
}

.kpi strong {
	font-size: 1.4em;
	font-variant-numeric: tabular-nums;
	white-space: nowrap;
}

.kpi--alert strong {
	color: var(--color-error-text, var(--color-error));
}

.document-list__chips {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-bottom: 8px;
}

.chip {
	border: 1px solid var(--color-border-dark);
	border-radius: var(--border-radius-pill);
	background: none;
	padding: 2px 12px;
	min-height: 32px;
	margin: 0;
	font-weight: normal;
	cursor: pointer;
}

.chip--active {
	border-color: var(--color-primary-element);
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-weight: bold;
}

.chip__count {
	margin-inline-start: 6px;
	color: var(--color-text-maxcontrast);
}

.document-list__none {
	color: var(--color-text-maxcontrast);
	padding: 16px 0;
}

.document-list__scroll {
	container: document-list / inline-size;
	overflow-x: auto;
}

.document-list__table {
	width: 100%;
	border-collapse: collapse;
}

.document-list__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
	white-space: nowrap;
}

.document-list__table td {
	padding: 4px 8px;
	border-bottom: 1px solid var(--color-border);
	white-space: nowrap;
}

/* Small laptops: closer together, so the actions stay in view */
@container document-list (max-width: 900px) {
	.document-list__table th,
	.document-list__table td {
		padding-inline: 4px;
	}
}

/* A long name wraps instead of pushing the amounts out of the view */
.document-list__table .document-list__customer {
	min-width: 140px;
	white-space: normal;
	overflow-wrap: break-word;
}

.document-list__detail {
	display: block;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.document-list__table td a {
	color: inherit;
}

.document-list__table tbody tr {
	cursor: pointer;
}

.document-list__table tbody tr:hover {
	background-color: var(--color-background-hover);
}

.document-list__actions {
	width: 44px;
}

.num {
	text-align: end !important;
	font-variant-numeric: tabular-nums;
}

.muted {
	color: var(--color-text-maxcontrast);
}

.badge {
	border-radius: var(--border-radius-pill);
	padding: 2px 10px;
	background-color: var(--color-background-dark);
	white-space: nowrap;
}

.badge--open,
.badge--sent {
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

.badge--partial,
.badge--overpaid {
	background-color: var(--color-warning);
	color: var(--color-warning-text, black);
}

.badge--paid,
.badge--accepted,
.badge--final {
	background-color: var(--color-success);
	color: var(--color-success-text, #fff);
}

.badge--expired,
.badge--overdue,
.badge--rejected {
	background-color: var(--color-error);
	color: var(--color-error-text, #fff);
}
</style>
