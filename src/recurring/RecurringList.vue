<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="recurring-list">
		<div class="recurring-list__header">
			<h2>{{ t('faktura', 'Recurring invoices') }}</h2>
		</div>
		<p class="recurring-list__hint">
			{{ t('faktura', 'To set up a recurring invoice, open an invoice or quote and choose "Repeat".') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />
		<NcEmptyContent v-else-if="rows.length === 0" :name="t('faktura', 'No recurring invoices yet')" />
		<table v-else v-stack-table class="recurring-list__table">
			<thead>
				<tr>
					<th>{{ t('faktura', 'Customer') }}</th>
					<th>{{ t('faktura', 'Title') }}</th>
					<th>{{ t('faktura', 'Frequency') }}</th>
					<th>{{ t('faktura', 'Next invoice') }}</th>
					<th class="num">
						{{ t('faktura', 'Total') }}
					</th>
					<th>{{ t('faktura', 'Status') }}</th>
					<th />
				</tr>
			</thead>
			<tbody>
				<tr v-for="row in rows" :key="row.id">
					<td>{{ customerName(row) }}</td>
					<td>{{ row.template?.title ?? '' }}</td>
					<td>{{ frequencyLabel(row.frequency) }}</td>
					<td>{{ row.nextDate ? formatDate(row.nextDate) : '–' }}</td>
					<td class="num">
						{{ row.template ? formatMoney(row.template.grossTotal, row.template.currency) : '' }}
					</td>
					<td>
						<span v-if="!row.active" class="badge">{{ t('faktura', 'Paused') }}</span>
						<span v-else-if="!row.nextDate" class="badge">{{ t('faktura', 'Ended') }}</span>
						<span v-else class="badge badge--final">{{ t('faktura', 'Active') }}</span>
						<div class="recurring-list__mode">
							{{ modeLabel(row.mode) }}
						</div>
						<div v-for="error in row.errors" :key="error" class="recurring-list__error">
							{{ errorMessage(error) }}
						</div>
					</td>
					<td class="recurring-list__actions">
						<NcActions forceMenu>
							<NcActionButton v-if="row.template" @click="$emit('open', row.template.id)">
								{{ t('faktura', 'Edit items and texts') }}
							</NcActionButton>
							<NcActionButton v-if="!isViewer" @click="editing = row">
								{{ t('faktura', 'Edit schedule') }}
							</NcActionButton>
							<NcActionButton v-if="!isViewer" @click="toggle(row)">
								{{ row.active ? t('faktura', 'Pause') : t('faktura', 'Resume') }}
							</NcActionButton>
							<NcActionButton v-if="row.lastDocumentId" @click="$emit('openInvoice', row.lastDocumentId)">
								{{ t('faktura', 'Open last invoice') }}
							</NcActionButton>
							<NcActionButton v-if="!isViewer" closeAfterClick @click="remove(row)">
								{{ t('faktura', 'Delete schedule') }}
							</NcActionButton>
						</NcActions>
					</td>
				</tr>
			</tbody>
		</table>

		<RecurringDialog
			v-if="editing"
			:companyId="companyId"
			:profile="editing"
			@close="editing = null"
			@saved="onSaved" />
	</div>
</template>

<script setup>
import { mdiTrashCanOutline } from '@mdi/js'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import RecurringDialog from './RecurringDialog.vue'
import { api, errorText, withValues } from '../api.js'
import { confirmAction } from '../confirm.js'
import { formatDate, missingDataText } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { frequencyLabel, modeLabel, warnSkipped } from '../recurring.js'
import { isViewer } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
})
defineEmits(['open', 'openInvoice'])

const rows = ref([])
const customers = ref({})
const loading = ref(true)
const error = ref('')
const editing = ref(null)

/** @param {object} row schedule */
function customerName(row) {
	return customers.value[row.template?.customerId] ?? ''
}

/** @param {string} error stored message; missing data as "Missing data: buyer.street, buyer.city" */
function errorMessage(error) {
	const missing = error.match(/^Missing data: ([a-z_.]+(?:, [a-z_.]+)*)$/)
	return missing ? missingDataText(missing[1].split(', ')) : t('faktura', withValues(error))
}

let requestId = 0

async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	try {
		const [list, customerList] = await Promise.all([
			api.recurring.list(props.companyId),
			api.customers.list(props.companyId, '', true),
		])
		if (id === requestId) {
			rows.value = list
			customers.value = Object.fromEntries(customerList.map((c) => [c.id, c.name]))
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

/** @param {object} saved updated schedule */
function onSaved(saved) {
	editing.value = null
	rows.value = rows.value.map((r) => (r.id === saved.id ? saved : r))
}

/** @param {object} row schedule */
async function toggle(row) {
	try {
		onSaved(warnSkipped(await api.recurring.update(props.companyId, row.id, { ...row, active: !row.active })))
	} catch (e) {
		showError(errorText(e))
	}
}

/** @param {object} row schedule */
async function remove(row) {
	if (!await confirmAction({
		title: t('faktura', 'Delete recurring invoice?'),
		subject: {
			name: customerName(row) || t('faktura', 'Recurring invoices'),
			details: [row.template?.title, frequencyLabel(row.frequency)].filter(Boolean).join(' · '),
			amount: row.template ? formatMoney(row.template.grossTotal, row.template.currency) : '',
		},
		lines: [t('faktura', 'No more invoices are created from it. Invoices already created are kept.')],
		action: t('faktura', 'Delete'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return
	}
	try {
		await api.recurring.remove(props.companyId, row.id)
		rows.value = rows.value.filter((r) => r.id !== row.id)
	} catch (e) {
		showError(errorText(e))
	}
}

onMounted(load)
</script>

<style scoped>
.recurring-list {
	/* leave room for the navigation toggle button in the top left corner */
	padding: 16px 24px 48px 56px;
}

.recurring-list__header h2 {
	margin: 0 0 8px;
}

.recurring-list__hint,
.recurring-list__mode {
	color: var(--color-text-maxcontrast);
}

.recurring-list__error {
	color: var(--color-error-text);
	max-width: 320px;
}

.recurring-list__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 12px;
}

.recurring-list__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.recurring-list__table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
}

.recurring-list__actions {
	width: 44px;
}

.num {
	text-align: end !important;
	font-variant-numeric: tabular-nums;
}

.badge {
	border-radius: var(--border-radius-pill);
	padding: 2px 10px;
	background-color: var(--color-background-dark);
	white-space: nowrap;
}

.badge--final {
	background-color: var(--color-success);
	color: var(--color-success-text, white);
}
</style>
