<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Import of customers or articles: choose a file, assign its columns, check, import -->
<template>
	<AppDialog
		:name="kind === 'articles' ? t('faktura', 'Import articles') : t('faktura', 'Import customers')"
		:input="[fileName, mapping]"
		:busy="importing"
		size="large"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<div class="csvimport">
			<p class="fk-dialog__intro">
				{{ t('faktura', 'CSV file with column titles in the first line, as other programs export it. From Excel: "Save as", then "CSV".') }}
			</p>
			<div>
				<NcButton :disabled="busy" @click="fileInput.click()">
					{{ fileName ? t('faktura', 'Choose another file') : t('faktura', 'Choose file') }}
				</NcButton>
				<input
					ref="fileInput"
					type="file"
					hidden
					accept=".csv,.txt,text/csv"
					@change="onFile">
			</div>
			<NcNoteCard v-if="error" type="error" :text="error" />
			<template v-if="rows.length">
				<p>
					<strong>{{ fileName }}</strong>: {{ n('faktura', '%n entry', '%n entries', rows.length) }}
				</p>
				<div class="csvimport__grid">
					<NcSelect
						v-for="field in fields"
						:key="field.key"
						:modelValue="columns.find((c) => c.value === mapping[field.key]) ?? null"
						:inputLabel="field.label + (field.required ? ' *' : '')"
						:options="columns"
						label="label"
						:placeholder="t('faktura', 'not in file')"
						@update:modelValue="(c) => { mapping[field.key] = c?.value; check() }" />
				</div>
				<p v-if="!ready" class="csvimport__muted">
					{{ kind === 'articles'
						? t('faktura', 'Please assign at least name and price.')
						: t('faktura', 'Please assign at least the name, or first and last name.') }}
				</p>
				<NcLoadingIcon v-else-if="busy && !result" :size="24" />
				<template v-else-if="result">
					<p role="status">
						{{ t('faktura', '{new} new, {exists} already there, {errors} with errors.', counts) }}
						<template v-if="counts.errors > 0">
							{{ t('faktura', 'Entries with errors are left out. You can correct them in the file and import it again: what is already there is not created twice.') }}
						</template>
					</p>
					<div class="csvimport__scroll">
						<table v-stack-table class="csvimport__table">
							<thead>
								<tr>
									<th>{{ t('faktura', 'Line') }}</th>
									<th>{{ t('faktura', 'Name') }}</th>
									<th>{{ kind === 'articles' ? t('faktura', 'Net unit price') : t('faktura', 'City') }}</th>
									<th>{{ t('faktura', 'Status') }}</th>
								</tr>
							</thead>
							<tbody>
								<tr v-for="row in shown" :key="row.index">
									<td>{{ row.index + 2 }}</td>
									<td>{{ row.name || '–' }}</td>
									<td>{{ kind === 'articles' ? articleText(entries[row.index]) : customerText(entries[row.index]) }}</td>
									<td :class="'csvimport__' + row.status">
										{{ statusText(row) }}
									</td>
								</tr>
							</tbody>
						</table>
					</div>
					<p v-if="result.rows.length > shown.length" class="csvimport__muted">
						{{ n('faktura', 'and %n more entry', 'and %n more entries', result.rows.length - shown.length) }}
					</p>
				</template>
			</template>
		</div>
	</AppDialog>
</template>

<script setup>
import { showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import AppDialog from '../components/AppDialog.vue'
import { errorText } from '../api.js'
import { formatDecimal } from '../format.js'
import { decodeText, guessMapping, importFields, isWorkbook, parseCsv, toEntries } from './csvImport.js'

const props = defineProps({
	/** "customers" or "articles" */
	kind: { type: String, required: true },
	/** { countryCode, units, vatRates } of the company */
	options: { type: Object, required: true },
	/** (rows, dryRun) => result of the server */
	send: { type: Function, required: true },
})
const emit = defineEmits(['close', 'imported'])

const MAX_SHOWN = 100

const fields = importFields(props.kind)
const fileInput = ref(null)
const fileName = ref('')
const header = ref([])
const rows = ref([])
const mapping = ref({})
const result = ref(null)
const error = ref('')
const busy = ref(false)
/** not the check before, which stores nothing */
const importing = ref(false)

const columns = computed(() => header.value.map((label, value) => ({ value, label: label || t('faktura', 'Column {n}', { n: value + 1 }) })))
const has = (key) => mapping.value[key] !== undefined && mapping.value[key] !== null
const ready = computed(() => (props.kind === 'articles' ? has('name') && has('unitPrice') : has('name') || has('firstName') || has('lastName')))
const entries = computed(() => toEntries(props.kind, rows.value, mapping.value, props.options))
const count = (status) => result.value?.rows.filter((r) => r.status === status).length ?? 0
const counts = computed(() => ({ new: count('new'), exists: count('exists'), errors: count('error') }))
/** Errors first: they need a look */
const shown = computed(() => [...(result.value?.rows ?? [])]
	.sort((a, b) => (b.status === 'error') - (a.status === 'error') || a.index - b.index)
	.slice(0, MAX_SHOWN))

/** @param {object} entry article */
function articleText(entry) {
	return /^-?\d+(\.\d+)?$/.test(entry.unitPrice) ? formatDecimal(entry.unitPrice) : entry.unitPrice
}

/** @param {object} entry customer */
function customerText(entry) {
	return [entry.postalCode, entry.city].filter(Boolean).join(' ') || '–'
}

/** @param {object} row checked row */
function statusText(row) {
	if (row.status === 'error') {
		return Object.entries(row.errors)
			.map(([key, text]) => (fields.find((f) => f.key === key || (f.key === 'iban' && key.startsWith('bankAccounts')))?.label ?? key) + ': ' + t('faktura', text))
			.join(', ')
	}
	return row.status === 'exists' ? t('faktura', 'already there') : t('faktura', 'new')
}

/** @param {Event} event file input change */
async function onFile(event) {
	const file = event.target.files[0]
	event.target.value = ''
	if (!file) {
		return
	}
	fileName.value = file.name
	error.value = ''
	header.value = []
	rows.value = []
	result.value = null
	const buffer = await file.arrayBuffer()
	if (isWorkbook(buffer)) {
		error.value = t('faktura', 'This is an Excel workbook. Please save it as CSV there and choose that file.')
		return
	}
	const [first, ...rest] = parseCsv(decodeText(buffer))
	if (!first || rest.length === 0) {
		error.value = t('faktura', 'The file contains no entries')
		return
	}
	header.value = first
	rows.value = rest
	mapping.value = guessMapping(first, fields)
	await check()
}

let requestId = 0
/** Dry run on the server, again after each change of the columns */
async function check() {
	const id = ++requestId
	error.value = ''
	if (!ready.value) {
		result.value = null
		busy.value = false
		return
	}
	busy.value = true
	try {
		const checked = await props.send(entries.value, true)
		if (id === requestId) {
			result.value = checked
		}
	} catch (e) {
		if (id === requestId) {
			result.value = null
			error.value = errorText(e)
		}
	} finally {
		if (id === requestId) {
			busy.value = false
		}
	}
}

async function run() {
	busy.value = true
	importing.value = true
	error.value = ''
	try {
		const done = await props.send(entries.value, false)
		showSuccess(n('faktura', '%n entry imported', '%n entries imported', done.created))
		emit('imported')
	} catch (e) {
		error.value = errorText(e)
	} finally {
		busy.value = false
		importing.value = false
	}
}

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: counts.value.new ? n('faktura', 'Import %n entry', 'Import %n entries', counts.value.new) : t('faktura', 'Import'),
		variant: 'primary',
		disabled: busy.value || !ready.value || counts.value.new === 0,
		callback: () => {
			run()
			return false
		},
	},
])
</script>

<style scoped>
.csvimport {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}

.csvimport__grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(min(200px, 100%), 1fr));
	gap: 8px 16px;
}

/* The select brings a minimum width of its own that is wider than a column */
.csvimport__grid :deep(.v-select.select) {
	min-width: 0;
	width: 100%;
}

.csvimport__muted,
.csvimport__exists {
	color: var(--color-text-maxcontrast);
}

.csvimport__error {
	color: var(--color-error-text, var(--color-error));
}

.csvimport__scroll {
	max-height: 320px;
	overflow: auto;
}

.csvimport__table {
	width: 100%;
	border-collapse: collapse;
}

.csvimport__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}

.csvimport__table th,
.csvimport__table td {
	padding: 6px 8px;
	border-bottom: 1px solid var(--color-border);
	white-space: normal;
	overflow-wrap: anywhere;
}
</style>
