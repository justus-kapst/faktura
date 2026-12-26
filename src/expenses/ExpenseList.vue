<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div
		class="expense-list"
		:class="{ 'expense-list--drop': dragging }"
		@dragover.prevent="onDragOver"
		@dragleave="onDragLeave"
		@drop.prevent="onDrop">
		<div class="expense-list__header">
			<h2>{{ t('faktura', 'Expenses') }}</h2>
			<NcTextField
				v-if="rows.length > 0"
				v-model="search"
				class="expense-list__search"
				:label="t('faktura', 'Search')"
				:placeholder="t('faktura', 'Supplier, number, amount')"
				trailingButtonIcon="close"
				:showTrailingButton="search !== ''"
				@trailingButtonClick="search = ''" />
			<NcSelect
				v-model="year"
				class="expense-list__year"
				:inputLabel="t('faktura', 'Year of payment')"
				:options="years"
				label="label"
				:clearable="false"
				@update:modelValue="load" />
			<NcButton v-if="!viewer" variant="primary" @click="$emit('open', 'new')">
				{{ t('faktura', 'New expense') }}
			</NcButton>
			<template v-if="!viewer">
				<NcButton variant="secondary" :disabled="importing" @click="fileInput.click()">
					{{ t('faktura', 'Upload receipts') }}
				</NcButton>
				<NcButton variant="secondary" :disabled="importing" @click="importFolder">
					{{ t('faktura', 'Import folder') }}
				</NcButton>
				<input
					ref="fileInput"
					type="file"
					multiple
					hidden
					accept=".pdf,.xml,.png,.jpg,.jpeg,.webp,.tif,.tiff,application/pdf,application/xml,text/xml,image/*"
					@change="onFiles">
				<NcLoadingIcon v-if="importing" :size="20" />
			</template>
		</div>
		<p v-if="!viewer" class="expense-list__hint">
			{{ t('faktura', 'Drop receipt files here to create drafts. E-invoices (ZUGFeRD, XRechnung) are read automatically.') }}
		</p>
		<NcNoteCard v-if="importMessage" :type="importMessage.type" :text="importMessage.text" />
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />
		<NcEmptyContent v-else-if="rows.length === 0" :name="year.value ? t('faktura', 'No expenses in this year') : t('faktura', 'No expenses yet')" />
		<div
			v-if="!error && rows.length > 0"
			class="expense-list__chips"
			role="group"
			:aria-label="t('faktura', 'Status')">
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
		<p v-if="!error && !loading && rows.length > 0 && visible.length === 0" class="expense-list__hint">
			{{ t('faktura', 'No expenses match the filter.') }}
		</p>
		<div v-if="!error && !loading && visible.length > 0" class="expense-list__scroll">
			<table v-stack-table class="expense-list__table">
				<thead>
					<tr>
						<th>{{ t('faktura', 'No.') }}</th>
						<th>{{ t('faktura', 'Paid on') }}</th>
						<th>{{ t('faktura', 'Supplier') }}</th>
						<th>{{ t('faktura', 'Receipt no.') }}</th>
						<th class="num">
							{{ t('faktura', 'Gross') }}
						</th>
						<th class="num">
							{{ t('faktura', 'Input tax') }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr
						v-for="row in visible"
						:key="row.id"
						:class="{ 'expense-list__reversed': reversed.has(row.id) }"
						@click="$emit('open', row.id)">
						<td class="expense-list__no">
							<a :href="'#/expenses/' + row.id" @click.prevent>{{ row.number ?? expenseStatusLabel(row.status) }}</a>
							<span v-if="row.reversesId" class="badge">{{ t('faktura', 'Reversal') }}</span>
							<span v-else-if="reversed.has(row.id)" class="badge">{{ t('faktura', 'Reversed') }}</span>
							<span v-else-if="row.discountOfId" class="badge">{{ t('faktura', 'Cash discount') }}</span>
							<span v-if="row.status === 'draft' && row.fixedCostId && !row.fileId" class="badge badge--warning">{{ t('faktura', 'Receipt missing') }}</span>
							<span v-else-if="row.status === 'draft' && row.fixedCostState === 'review'" class="badge badge--warning">{{ t('faktura', 'Please check') }}</span>
						</td>
						<td v-if="isUnpaid(row)">
							<span class="badge badge--first" :class="{ 'badge--warning': row.dueOn && row.dueOn < today }">{{ row.dueOn ? t('faktura', 'due on {date}', { date: formatDate(row.dueOn) }) : t('faktura', 'Unpaid') }}</span>
							<br v-if="row.open < row.grossTotal">
							<span v-if="row.open < row.grossTotal" class="badge badge--first">{{ t('faktura', '{amount} open', { amount: formatMoney(row.open, row.currency) }) }}</span>
						</td>
						<td v-else>
							{{ row.paidOn ? formatDate(row.paidOn) : '–' }}
						</td>
						<td class="expense-list__text">{{ row.supplierName || '–' }}</td>
						<td class="expense-list__text">{{ row.receiptNumber }}</td>
						<td class="num">
							{{ formatMoney(row.grossTotal, row.currency) }}
						</td>
						<td class="num">
							{{ formatMoney(row.deductibleTax, row.currency) }}
						</td>
					</tr>
				</tbody>
				<tfoot>
					<tr>
						<td colspan="4">
							{{ t('faktura', 'Booked total') }}
						</td>
						<td class="num">
							{{ formatMoney(sum('grossTotal'), currency) }}
						</td>
						<td class="num">
							{{ formatMoney(sum('deductibleTax'), currency) }}
						</td>
					</tr>
				</tfoot>
			</table>
		</div>
	</div>
</template>

<script setup>
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api, errorText } from '../api.js'
import { formatDate, localToday } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { expenseStatusLabel, filterExpenses, importSummary, isUnpaid, matchesExpense } from '../expenses.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	viewer: { type: Boolean, default: false },
	currency: { type: String, default: 'EUR' },
})
defineEmits(['open'])

const today = localToday()
const thisYear = new Date().getFullYear()
const years = [
	{ value: null, label: t('faktura', 'All years') },
	...Array.from({ length: 8 }, (_, i) => ({ value: thisYear + 1 - i, label: String(thisYear + 1 - i) })),
]
const year = ref(years.find((y) => y.value === thisYear))
const search = ref('')
const filter = ref('all')
const rows = ref([])
const loading = ref(true)
const error = ref('')

const reversed = computed(() => new Set(rows.value.filter((r) => r.reversesId).map((r) => r.reversesId)))

const chips = computed(() => [
	['all', t('faktura', 'All')],
	['draft', t('faktura', 'Drafts')],
	['missing', t('faktura', 'Without receipt')],
	['unpaid', t('faktura', 'To pay')],
	['booked', t('faktura', 'Booked')],
].map(([value, label]) => ({
	value,
	label,
	count: ['draft', 'missing', 'unpaid'].includes(value) ? rows.value.filter((r) => matchesExpense(r, value)).length : 0,
})))

const visible = computed(() => filterExpenses(rows.value, filter.value, search.value))

/** @param {string} field amount field */
function sum(field) {
	return visible.value.filter((r) => r.status === 'booked').reduce((total, r) => total + r[field], 0)
}

const fileInput = ref(null)
const importing = ref(false)
const importMessage = ref(null)
const dragging = ref(false)

/** @param {{created: Array, skipped: Array}} result import result */
function showImport(result) {
	importMessage.value = importSummary(result)
	return load()
}

/** @param {File[]} files receipts to upload one after another */
async function upload(files) {
	if (files.length === 0 || props.viewer) {
		return
	}
	importing.value = true
	const result = { created: [], skipped: [] }
	for (const file of files) {
		try {
			const r = await api.expenses.upload(props.companyId, file)
			result.created.push(...r.created)
			result.skipped.push(...r.skipped)
		} catch (e) {
			result.skipped.push({ name: file.name, reason: 'error', message: errorText(e) })
		}
	}
	importing.value = false
	await showImport(result)
}

/** @param {Event} event change of the file input */
function onFiles(event) {
	const files = [...event.target.files]
	event.target.value = ''
	upload(files)
}

/** @param {DragEvent} event dragover */
function onDragOver(event) {
	if (!props.viewer && event.dataTransfer?.types?.includes('Files')) {
		dragging.value = true
	}
}

/** @param {DragEvent} event dragleave */
function onDragLeave(event) {
	if (!event.currentTarget.contains(event.relatedTarget)) {
		dragging.value = false
	}
}

/** @param {DragEvent} event drop */
function onDrop(event) {
	dragging.value = false
	upload([...(event.dataTransfer?.files ?? [])])
}

async function importFolder() {
	let path
	try {
		path = await getFilePickerBuilder(t('faktura', 'Choose a folder with receipts'))
			.setMultiSelect(false)
			.setMimeTypeFilter(['httpd/unix-directory'])
			.allowDirectories(true)
			.addButton({ label: t('faktura', 'Import'), variant: 'primary', callback: () => {} })
			.build()
			.pick()
	} catch {
		return
	}
	importing.value = true
	try {
		await showImport(await api.expenses.importPaths(props.companyId, [path]))
	} catch (e) {
		importMessage.value = { type: 'error', text: errorText(e) }
	} finally {
		importing.value = false
	}
}

let requestId = 0
async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	try {
		// The server also returns drafts without payment date in every year
		const result = await api.expenses.list(props.companyId, { year: year.value.value ?? undefined })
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

onMounted(load)
</script>

<style scoped>
.expense-list {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
}

.expense-list--drop {
	outline: 3px dashed var(--color-primary-element);
	outline-offset: -8px;
	background: var(--color-primary-element-light);
}

.expense-list__hint {
	color: var(--color-text-maxcontrast);
	margin: 4px 0 8px;
}

.expense-list__header {
	display: flex;
	align-items: flex-end;
	gap: 16px;
	flex-wrap: wrap;
}

.expense-list__header h2 {
	margin: 0 auto 8px 0;
}

.expense-list__year {
	min-width: 140px;
}

.expense-list__search {
	max-width: 280px;
}

.expense-list__chips {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin: 12px 0 4px;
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

.expense-list__scroll {
	overflow-x: auto;
}

.expense-list__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 12px;
}

.expense-list__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.expense-list__table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

/* Nextcloud keeps table cells on one line: these may wrap, so that the amounts stay in view */
.expense-list__table .expense-list__no,
.expense-list__table .expense-list__text {
	white-space: normal;
}

.expense-list__table .expense-list__text {
	min-width: 110px;
	overflow-wrap: anywhere;
}

.expense-list__no > * {
	display: inline-block;
	white-space: nowrap;
}

.expense-list__table tbody tr {
	cursor: pointer;
}

.expense-list__table tbody tr:hover {
	background-color: var(--color-background-hover);
}

.expense-list__table tfoot td {
	font-weight: bold;
	border-bottom: none;
}

.expense-list__table a {
	text-decoration: underline;
}

.expense-list__reversed td {
	color: var(--color-text-maxcontrast);
}

.num {
	text-align: end !important;
	font-variant-numeric: tabular-nums;
}

.badge {
	border-radius: var(--border-radius-pill);
	padding: 2px 10px;
	margin-inline-start: 6px;
	background-color: var(--color-background-dark);
}

.badge--first {
	margin-inline-start: 0;
}

.badge--warning {
	background-color: var(--color-warning);
	color: var(--color-warning-text, black);
}
</style>
