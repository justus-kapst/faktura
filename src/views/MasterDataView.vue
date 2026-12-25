<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- List + search + edit dialog, shared by customers and articles. -->
<template>
	<div class="master-data">
		<div class="master-data__header">
			<h2>{{ title }}</h2>
			<NcTextField
				v-model="query"
				class="master-data__search"
				type="search"
				:label="t('faktura', 'Search')"
				trailingButtonIcon="close"
				:showTrailingButton="query !== ''"
				@trailingButtonClick="query = ''" />
			<NcCheckboxRadioSwitch v-model="showArchived" type="switch">
				{{ t('faktura', 'Show archived') }}
			</NcCheckboxRadioSwitch>
			<NcButton v-if="!isViewer && importKind" @click="importing = true">
				{{ t('faktura', 'Import') }}
			</NcButton>
			<NcButton v-if="!isViewer" variant="primary" @click="edit(null)">
				{{ newLabel }}
			</NcButton>
		</div>

		<NcNoteCard v-if="loadError" type="error" :text="loadError" />
		<NcLoadingIcon v-else-if="loading && rows.length === 0" :size="32" />
		<NcEmptyContent v-else-if="rows.length === 0" v-bind="emptyState" />
		<table v-else v-stack-table class="master-data__table">
			<thead>
				<tr>
					<th v-for="col in columns" :key="col.key" :class="{ num: col.numeric }">
						{{ col.label }}
					</th>
					<th class="actions" />
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="row in rows"
					:key="row.id"
					:class="{ archived: row.archived }"
					@click="edit(row)">
					<td v-for="col in columns" :key="col.key" :class="{ num: col.numeric }">
						{{ col.format ? col.format(row) : row[col.key] }}
					</td>
					<td class="actions" @click.stop>
						<NcActions v-if="!isViewer">
							<NcActionButton @click="edit(row)">
								{{ t('faktura', 'Edit') }}
							</NcActionButton>
							<NcActionButton
								v-for="action in rowActions.filter((a) => !a.visible || a.visible(row))"
								:key="action.label"
								@click="runAction(action, row)">
								{{ action.label }}
							</NcActionButton>
							<NcActionButton @click="remove(row)">
								{{ t('faktura', 'Delete') }}
							</NcActionButton>
						</NcActions>
					</td>
				</tr>
			</tbody>
		</table>

		<EntityDialog
			v-if="editing"
			v-model="editing"
			:name="isViewer ? title : (editing.id ? editTitle : newLabel)"
			:fields="fields"
			:errors="errors"
			:error="saveError"
			:preview="preview(editing)"
			:placeholder="newLabel"
			:archivable="!!editing.id && !isViewer"
			:readonly="isViewer"
			isForm
			:buttons="dialogButtons"
			@submit="save"
			@update:open="(open) => { if (!open) editing = null }" />
		<CsvImportDialog
			v-if="importing"
			:kind="importKind"
			:options="importOptions"
			:send="service.import"
			@close="importing = false"
			@imported="importing = false; load()" />
	</div>
</template>

<script setup>
import { mdiTrashCanOutline } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import EntityDialog from '../components/EntityDialog.vue'
import CsvImportDialog from '../import/CsvImportDialog.vue'
import { errorText } from '../api.js'
import { confirmAction } from '../confirm.js'
import { inputDecimal } from '../format.js'
import { sendDecimal } from '../money.js'
import { isViewer } from '../store.js'

const props = defineProps({
	title: { type: String, required: true },
	newLabel: { type: String, required: true },
	editTitle: { type: String, required: true },
	emptyText: { type: String, required: true },
	columns: { type: Array, required: true },
	fields: { type: Array, required: true },
	defaults: { type: Object, default: () => ({}) },
	/** { list(q, archived), create(data), update(id, data), remove(id), import(rows, dryRun)? } */
	service: { type: Object, required: true },
	/** Extra actions per row: { label, visible(row)?, run(row) }; the list reloads afterwards */
	rowActions: { type: Array, default: () => [] },
	/** "customers" or "articles": offers the import of CSV files */
	importKind: { type: String, default: '' },
	/** defaults and choices of the company for the import */
	importOptions: { type: Object, default: () => ({}) },
	/** (entry) => { title, subtitle } for the dialog header */
	preview: { type: Function, default: (entry) => ({ title: entry.name ?? '', subtitle: '' }) },
})

const rows = ref([])
/** Nothing is listed, but there are archived entries */
const onlyArchived = ref(false)
const query = ref('')
const showArchived = ref(false)
const loading = ref(false)
const loadError = ref('')
const editing = ref(null)
const errors = ref({})
const saveError = ref('')
const saving = ref(false)
const importing = ref(false)

/** Fields with a number that is typed with the separators of the user's language */
const decimalFields = computed(() => props.fields.filter((f) => f.inputmode === 'decimal'))

const emptyState = computed(() => {
	if (query.value) {
		return { name: t('faktura', 'Nothing found') }
	}
	return onlyArchived.value
		? { name: t('faktura', 'There are only archived entries'), description: t('faktura', 'Turn on "Show archived" to see them.') }
		: { name: props.emptyText }
})

const dialogButtons = computed(() => [
	{ label: isViewer.value ? t('faktura', 'Close') : t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { editing.value = null } },
	// The submit event saves; save() closes the dialog itself, so it stays open with the server's errors
	{ label: t('faktura', 'Save'), type: 'submit', variant: 'primary', disabled: saving.value, callback: () => false },
].slice(0, isViewer.value ? 1 : 2))

/**
 * @param {object} action entry of rowActions
 * @param {object} row table row
 */
async function runAction(action, row) {
	try {
		await action.run(row)
	} finally {
		load()
	}
}

let timer = null
let requestId = 0
/**
 *
 */
async function load() {
	const id = ++requestId
	loading.value = true
	loadError.value = ''
	try {
		const result = await props.service.list(query.value || undefined, showArchived.value)
		const archived = result.length || query.value || showArchived.value ? [] : await props.service.list(undefined, true)
		if (id === requestId) {
			onlyArchived.value = archived.length > 0
			rows.value = result
		}
	} catch (error) {
		if (id === requestId) {
			loadError.value = errorText(error)
		}
	} finally {
		if (id === requestId) {
			loading.value = false
		}
	}
}

watch(query, () => {
	clearTimeout(timer)
	timer = setTimeout(load, 250)
})
watch(showArchived, load)
watch(() => props.service, load)
onMounted(load)

/**
 *
 * @param {object|null} row list row
 */
function edit(row) {
	errors.value = {}
	saveError.value = ''
	editing.value = row ? { ...row } : { ...props.defaults }
	for (const { key } of decimalFields.value) {
		editing.value[key] = inputDecimal(editing.value[key])
	}
}

/**
 *
 */
async function save() {
	if (isViewer.value) {
		return
	}
	saving.value = true
	errors.value = {}
	saveError.value = ''
	try {
		const data = { ...editing.value }
		for (const { key } of decimalFields.value) {
			data[key] = sendDecimal(data[key])
		}
		if (data.id) {
			await props.service.update(data.id, data)
		} else {
			await props.service.create(data)
		}
		editing.value = null
		showSuccess(t('faktura', 'Saved'))
		await load()
	} catch (error) {
		errors.value = error.fields ?? {}
		saveError.value = Object.keys(errors.value).length ? t('faktura', 'Please check the highlighted fields.') : errorText(error)
	} finally {
		saving.value = false
	}
}

/**
 *
 * @param {object|null} row list row
 */
async function remove(row) {
	if (!await confirmAction({
		title: t('faktura', 'Delete this entry?'),
		subject: { name: props.preview(row).title },
		action: t('faktura', 'Delete'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return
	}
	try {
		const result = await props.service.remove(row.id)
		showSuccess(result.deleted === false ? t('faktura', 'Still in use, archived instead') : t('faktura', 'Deleted'))
		await load()
	} catch (error) {
		showError(errorText(error))
	}
}
</script>

<style scoped>
.master-data {
	/* leave room for the navigation toggle button in the top left corner */
	padding: 16px 24px 48px 56px;
}

.master-data__header {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 12px 16px;
	margin-bottom: 16px;
}

.master-data__header h2 {
	margin: 0 auto 0 0;
}

.master-data__search {
	max-width: 280px;
}

.master-data__table {
	width: 100%;
	border-collapse: collapse;
}

.master-data__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.master-data__table td {
	padding: 8px;
	/* Nextcloud keeps table cells on one line; long names and addresses may wrap */
	white-space: normal;
	overflow-wrap: break-word;
	border-bottom: 1px solid var(--color-border);
}

.master-data__table td:first-child {
	white-space: nowrap;
}

.master-data__table tbody tr {
	cursor: pointer;
}

.master-data__table tbody tr:hover {
	background-color: var(--color-background-hover);
}

.master-data__table tr.archived {
	color: var(--color-text-maxcontrast);
}

.num {
	text-align: end !important;
	font-variant-numeric: tabular-nums;
	white-space: nowrap !important;
}

.actions {
	width: 44px;
}
</style>
