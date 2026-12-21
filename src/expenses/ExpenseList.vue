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
			<NcSelect
				v-model="year"
				class="expense-list__year"
				:inputLabel="t('faktura', 'Year of payment')"
				:options="years"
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
		<NcEmptyContent v-else-if="rows.length === 0" :name="t('faktura', 'No expenses in this year')" />
		<div v-else class="expense-list__scroll">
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
					<tr v-for="row in rows" :key="row.id" :class="{ 'expense-list__reversed': reversed.has(row.id) }">
						<td>
							<a href="#" @click.prevent="$emit('open', row.id)">{{ row.number ?? expenseStatusLabel(row.status) }}</a>
							<span v-if="row.reversesId" class="badge">{{ t('faktura', 'Reversal') }}</span>
							<span v-else-if="reversed.has(row.id)" class="badge">{{ t('faktura', 'Reversed') }}</span>
							<span v-if="row.status === 'draft' && row.fixedCostId && !row.fileId" class="badge badge--warning">{{ t('faktura', 'Receipt missing') }}</span>
							<span v-else-if="row.status === 'draft' && row.fixedCostState === 'review'" class="badge badge--warning">{{ t('faktura', 'Please check') }}</span>
						</td>
						<td>{{ row.paidOn ? formatDate(row.paidOn) : '–' }}</td>
						<td>{{ row.supplierName || '–' }}</td>
						<td>{{ row.receiptNumber }}</td>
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
import { api, errorText } from '../api.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { expenseStatusLabel, importSummary } from '../expenses.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	viewer: { type: Boolean, default: false },
	currency: { type: String, default: 'EUR' },
})
defineEmits(['open'])

const thisYear = new Date().getFullYear()
const years = Array.from({ length: 8 }, (_, i) => thisYear + 1 - i)
const year = ref(thisYear)
const rows = ref([])
const loading = ref(true)
const error = ref('')

const reversed = computed(() => new Set(rows.value.filter((r) => r.reversesId).map((r) => r.reversesId)))

/** @param {string} field amount field */
function sum(field) {
	return rows.value.filter((r) => r.status === 'booked').reduce((total, r) => total + r[field], 0)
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

async function load() {
	loading.value = true
	try {
		// The server also returns drafts without payment date in every year
		rows.value = await api.expenses.list(props.companyId, { year: year.value })
	} catch (e) {
		error.value = errorText(e)
	} finally {
		loading.value = false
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

.badge--warning {
	background-color: var(--color-warning);
	color: var(--color-warning-text, black);
}
</style>
