<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="sepa">
		<div class="sepa__head">
			<h2>{{ t('faktura', 'SEPA direct debits') }}</h2>
			<NcButton
				v-if="!viewer && tab === 'mandates'"
				variant="primary"
				@click="editing = { mandate: null }">
				{{ t('faktura', 'New mandate') }}
			</NcButton>
		</div>

		<div class="sepa__tabs fk-tabs" role="tablist">
			<NcButton
				v-for="item in tabs"
				:key="item.value"
				role="tab"
				:aria-selected="tab === item.value"
				:variant="tab === item.value ? 'primary' : 'tertiary'"
				@click="tab = item.value">
				{{ item.label }}
			</NcButton>
		</div>

		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />

		<!-- New direct debit file -->
		<template v-else-if="tab === 'collect'">
			<NcNoteCard v-if="creditorMissing.length" type="warning">
				<p>{{ t('faktura', 'Direct debits need the IBAN and the SEPA creditor ID of the company.') }}</p>
				<NcButton variant="secondary" @click="$emit('openSettings')">
					{{ t('faktura', 'Open company settings') }}
				</NcButton>
			</NcNoteCard>
			<p class="sepa__muted">
				{{ t('faktura', 'Upload the file to your online banking at least one business day before the collection date. Customers must be notified of the amount and date in advance (pre-notification, 14 days unless agreed otherwise, e.g. on the invoice).') }}
			</p>
			<div class="sepa__form">
				<NcTextField
					v-model="collectionDate"
					type="date"
					:label="t('faktura', 'Collection date')"
					:error="!!fieldErrors.collectionDate"
					:helperText="fieldErrors.collectionDate ? t('faktura', fieldErrors.collectionDate) : ''"
					@update:modelValue="changeDate" />
				<NcSelect
					v-model="painVersion"
					class="sepa__version"
					:inputLabel="t('faktura', 'File format')"
					:options="versionOptions"
					:reduce="(o) => o.value"
					:clearable="false" />
				<NcSelect
					v-if="accountsWithIban.length > 1"
					v-model="bankAccountId"
					class="sepa__version"
					:inputLabel="t('faktura', 'Collect to')"
					:options="accountsWithIban.map((a) => ({ value: a.id, label: a.name }))"
					:reduce="(o) => o.value"
					:clearable="false" />
			</div>
			<NcEmptyContent
				v-if="candidates.length === 0"
				:name="t('faktura', 'No open invoices of customers with a mandate')"
				:description="t('faktura', 'Record the SEPA mandates of your customers under Mandates first.')" />
			<template v-else>
				<div class="sepa__scroll">
					<table v-stack-table class="sepa__table">
						<thead>
							<tr>
								<th />
								<th>{{ t('faktura', 'Invoice') }}</th>
								<th>{{ t('faktura', 'Customer') }}</th>
								<th>{{ t('faktura', 'Due') }}</th>
								<th>{{ t('faktura', 'Collection') }}</th>
								<th class="num">
									{{ t('faktura', 'Open') }}
								</th>
								<th>{{ t('faktura', 'Mandate') }}</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="item in candidates" :key="item.documentId" :class="{ sepa__blocked: item.blockedReason }">
								<td>
									<input
										v-model="selected"
										type="checkbox"
										:value="item.documentId"
										:disabled="viewer || !!item.blockedReason"
										:aria-label="t('faktura', 'Collect {number}', { number: item.number })">
								</td>
								<td>
									<a href="#" @click.prevent="$emit('openDocument', item.documentId)">{{ item.number }}</a>
								</td>
								<td>{{ item.customerName }}</td>
								<td>{{ formatDate(item.dueDate) }}</td>
								<td>
									<template v-if="!item.blockedReason">
										{{ formatDate(collectionDay(item, candidates, selected)) }}
										<div v-if="collectionDay(item, candidates, selected) !== collectionDate" class="sepa__muted">
											{{ collectionDay(item, candidates, selected) === item.collectionDate ? t('faktura', 'announced or due on this day') : t('faktura', 'together with the other invoices of this mandate') }}
										</div>
									</template>
								</td>
								<td class="num">
									{{ formatMoney(item.openAmount, item.currency) }}
								</td>
								<td>
									<template v-if="item.mandate && !item.blockedReason">
										{{ item.mandate.reference }}
										<div class="sepa__muted">
											{{ sequenceTypeLabel(item.mandate.sequenceType) }}<template v-if="item.mandate.scheme === 'B2B'">
												· B2B
											</template>
										</div>
									</template>
									<span v-else class="sepa__muted">{{ blockedReasonLabel(item.blockedReason) }}</span>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
				<div v-if="!viewer" class="sepa__actions">
					<NcButton
						variant="primary"
						:disabled="busy || selected.length === 0 || creditorMissing.length > 0"
						@click="createRun">
						{{ n('faktura', 'Create direct debit file (%n invoice, {total})', 'Create direct debit file (%n invoices, {total})', selected.length, { total: formatMoney(total, 'EUR') }) }}
					</NcButton>
				</div>
			</template>
		</template>

		<!-- Generated files -->
		<template v-else-if="tab === 'runs'">
			<NcEmptyContent v-if="runs.length === 0" :name="t('faktura', 'No direct debit files yet')" />
			<div v-else class="sepa__scroll">
				<table v-stack-table class="sepa__table">
					<thead>
						<tr>
							<th>{{ t('faktura', 'Created') }}</th>
							<th>{{ t('faktura', 'Collection date') }}</th>
							<th>{{ t('faktura', 'Invoices') }}</th>
							<th class="num">
								{{ t('faktura', 'Total') }}
							</th>
							<th>{{ t('faktura', 'Status') }}</th>
							<th />
						</tr>
					</thead>
					<tbody>
						<tr v-for="run in runs" :key="run.id">
							<td>
								{{ formatTimestamp(run.createdAt) }}
								<div class="sepa__muted">
									{{ run.painVersion }}<template v-if="accounts.length > 1 && accountName(run.bankAccountId)">
										· {{ accountName(run.bankAccountId) }}
									</template>
								</div>
							</td>
							<td>{{ collectionText(run) }}</td>
							<td class="sepa__text">
								<div v-for="item in run.items" :key="item.id">
									<a href="#" @click.prevent="$emit('openDocument', item.documentId)">{{ item.documentNumber }}</a><span v-if="item.returnedOn" class="sepa__returned" :title="returnReasonLabel(item.returnReason)"> ({{ item.returnReason ? t('faktura', 'returned: {reason}', { reason: item.returnReason }) : t('faktura', 'returned') }})</span><span v-else-if="item.bookedOn && run.status === 'created'" class="sepa__muted"> ({{ t('faktura', 'booked') }})</span>
								</div>
							</td>
							<td class="num">
								{{ formatMoney(run.total, run.currency) }}
							</td>
							<td>{{ runStatusLabel(run.status) }}</td>
							<td>
								<div class="sepa__row-actions">
									<NcButton variant="secondary" :href="api.sepa.xmlUrl(companyId, run.id)" download>
										{{ t('faktura', 'Download') }}
									</NcButton>
									<NcActions v-if="!viewer && run.status === 'created'">
										<NcActionButton closeAfterClick :disabled="nextBooking(run).from > localToday()" @click="markPaid(run)">
											{{ nextBooking(run).from > localToday() ? t('faktura', 'Book as paid (from {date})', { date: formatDate(nextBooking(run).from) }) : t('faktura', 'Book as paid') }}
										</NcActionButton>
										<NcActionButton closeAfterClick @click="cancelRun(run)">
											{{ t('faktura', 'Cancel (not sent to the bank)') }}
										</NcActionButton>
									</NcActions>
								</div>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<p class="sepa__muted">
				{{ t('faktura', 'Payments are booked when you import the bank statement. Use "Book as paid" only if your bank shows the whole file as a single amount.') }}
			</p>
		</template>

		<!-- Mandates -->
		<template v-else>
			<NcEmptyContent
				v-if="mandates.length === 0"
				:name="t('faktura', 'No mandates yet')"
				:description="t('faktura', 'Record a signed SEPA direct debit mandate of a customer to collect their invoices.')" />
			<div v-else class="sepa__scroll">
				<table v-stack-table class="sepa__table">
					<thead>
						<tr>
							<th>{{ t('faktura', 'Mandate reference') }}</th>
							<th>{{ t('faktura', 'Customer') }}</th>
							<th>IBAN</th>
							<th>{{ t('faktura', 'Signed on') }}</th>
							<th>{{ t('faktura', 'Status') }}</th>
							<th />
						</tr>
					</thead>
					<tbody>
						<tr v-for="m in mandates" :key="m.id" :class="{ sepa__blocked: !m.usable }">
							<td>
								{{ m.mandateReference }}
								<div class="sepa__muted">
									{{ m.mandateType === 'one_off' ? t('faktura', 'One-off') : t('faktura', 'Recurring mandate') }} · {{ m.scheme }}
								</div>
							</td>
							<td>
								{{ m.customerName }}
								<div v-if="m.debtorName !== m.customerName" class="sepa__muted">
									{{ m.debtorName }}
								</div>
							</td>
							<td class="sepa__nowrap">
								{{ formatIban(m.debtorIban) }}
							</td>
							<td>{{ formatDate(m.signedOn) }}</td>
							<td>
								{{ m.usable ? t('faktura', 'Active') : blockedReasonLabel(m.unusableReason) }}
								<div class="sepa__muted">
									<template v-if="m.lastUsedOn">
										{{ t('faktura', 'Last used {date}', { date: formatDate(m.lastUsedOn) }) }}<br>
									</template>
									<template v-if="m.status === 'active'">
										{{ t('faktura', 'Valid until {date}', { date: formatDate(m.expiresOn) }) }}
									</template>
								</div>
							</td>
							<td>
								<NcActions v-if="!viewer && m.status !== 'revoked'">
									<NcActionButton @click="editing = { mandate: m }">
										{{ t('faktura', 'Edit') }}
									</NcActionButton>
									<NcActionButton closeAfterClick @click="revoke(m)">
										{{ t('faktura', 'Revoke') }}
									</NcActionButton>
									<NcActionButton v-if="!m.used" closeAfterClick @click="remove(m)">
										{{ t('faktura', 'Delete') }}
									</NcActionButton>
								</NcActions>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</template>

		<MandateDialog
			v-if="editing"
			:companyId="companyId"
			:mandate="editing.mandate"
			@close="editing = null"
			@saved="onSaved" />
	</div>
</template>

<script setup>
import { mdiCancel, mdiCheck, mdiTrashCanOutline } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import MandateDialog from './MandateDialog.vue'
import { api, errorText } from '../api.js'
import { confirmAction } from '../confirm.js'
import { formatDate, localToday } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { blockedReasonLabel, collectionDay, collectionDays, defaultSelection, formatIban, nextBooking, returnReasonLabel, runStatusLabel, selectedTotal, sequenceTypeLabel } from '../sepa.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** read-only member */
	viewer: { type: Boolean, default: false },
})
defineEmits(['openDocument', 'openSettings'])

const tabs = [
	{ value: 'collect', label: t('faktura', 'Collect') },
	{ value: 'runs', label: t('faktura', 'Direct debit files') },
	{ value: 'mandates', label: t('faktura', 'Mandates') },
]
const versionOptions = [
	{ value: 'pain.008.001.08', label: t('faktura', 'pain.008.001.08 (current standard)') },
	{ value: 'pain.008.001.02', label: t('faktura', 'pain.008.001.02 (older banking software)') },
]

const tab = ref('collect')
const loading = ref(true)
const error = ref('')
const busy = ref(false)
const fieldErrors = ref({})
/** empty until the server suggests the next possible date */
const collectionDate = ref('')
const painVersion = ref('pain.008.001.08')
const candidates = ref([])
const creditorMissing = ref([])
const accounts = ref([])
const accountsWithIban = computed(() => accounts.value.filter((a) => !a.archived && a.iban))
/** own account the file collects to; null: the server's default */
const bankAccountId = ref(null)
const selected = ref([])
const runs = ref([])
const mandates = ref([])
const editing = ref(null)

const total = computed(() => selectedTotal(candidates.value, selected.value))

/** @param {number|null} id bank account id */
function accountName(id) {
	return accounts.value.find((a) => a.id === id)?.name ?? ''
}

/**
 * @param {number} ts unix timestamp
 */
function formatTimestamp(ts) {
	return new Date(ts * 1000).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

/** @param {object} run direct debit file */
function collectionText(run) {
	const { first, last } = collectionDays(run)
	return first === last ? formatDate(first) : formatDate(first) + ' – ' + formatDate(last)
}

let candidatesId = 0

async function loadCandidates() {
	// Also while a date is being typed: a late answer must not overwrite it
	const id = ++candidatesId
	if (collectionDate.value && !/^\d{4}-\d{2}-\d{2}$/.test(collectionDate.value)) {
		return
	}
	let data
	try {
		data = await api.sepa.candidates(props.companyId, collectionDate.value || undefined)
	} catch (e) {
		if (id === candidatesId) {
			// Not the invoices of another date
			candidates.value = []
			selected.value = []
			throw e
		}
	}
	if (id !== candidatesId) {
		return
	}
	collectionDate.value = data.collectionDate
	candidates.value = data.items
	creditorMissing.value = data.creditorMissing
	if (bankAccountId.value === null) {
		bankAccountId.value = data.bankAccountId ?? null
	}
	selected.value = defaultSelection(data.items, collectionDate.value)
}

/** Another collection date: other invoices can be collected */
async function changeDate() {
	error.value = ''
	try {
		await loadCandidates()
	} catch (e) {
		error.value = errorText(e)
	}
}

let requestId = 0

async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	try {
		if (tab.value === 'collect') {
			accounts.value = await api.bank.accounts(props.companyId).catch(() => [])
			await loadCandidates()
		} else if (tab.value === 'runs') {
			if (accounts.value.length === 0) {
				accounts.value = await api.bank.accounts(props.companyId).catch(() => [])
			}
			const data = await api.sepa.runs(props.companyId)
			if (id === requestId) {
				runs.value = data
			}
		} else {
			const data = await api.sepa.mandates(props.companyId)
			if (id === requestId) {
				mandates.value = data
			}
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
watch(tab, load)
onMounted(load)

/**
 * Error text of a failed request, with translated field messages.
 *
 * @param e
 */
function message(e) {
	return Object.values(e.fields ?? {}).map((m) => t('faktura', m)).join(' ') || errorText(e)
}

async function createRun() {
	busy.value = true
	fieldErrors.value = {}
	try {
		const run = await api.sepa.createRun(props.companyId, {
			documentIds: selected.value,
			collectionDate: collectionDate.value,
			painVersion: painVersion.value,
			bankAccountId: bankAccountId.value,
		})
		showSuccess(t('faktura', 'Direct debit file created. Download it and upload it to your online banking.'))
		window.location.href = api.sepa.xmlUrl(props.companyId, run.id)
		tab.value = 'runs'
	} catch (e) {
		fieldErrors.value = e.fields ?? {}
		if (!fieldErrors.value.collectionDate) {
			showError(message(e))
		}
	} finally {
		busy.value = false
	}
}

async function markPaid(run) {
	const { items, later } = nextBooking(run, localToday())
	if (!await confirmAction({
		title: t('faktura', 'Book the file as paid?'),
		subject: {
			name: n('faktura', '%n invoice', '%n invoices', items.length),
			details: t('faktura', 'Collection on {date}', { date: collectionText({ ...run, items }) }),
			amount: formatMoney(items.reduce((sum, i) => sum + i.amount, 0), run.currency),
		},
		lines: [
			t('faktura', 'Each of these invoices is booked as paid on its collection date. Returned direct debits are left out.'),
			...(later ? [t('faktura', 'Some invoices are collected later, until {date}. They stay open for now: please book the file again then.', { date: formatDate(collectionDays(run).last) })] : []),
		],
		action: t('faktura', 'Book as paid'),
		icon: mdiCheck,
	})) {
		return
	}
	try {
		await api.sepa.markRunPaid(props.companyId, run.id)
		showSuccess(t('faktura', 'Payments booked'))
		await load()
	} catch (e) {
		showError(message(e))
	}
}

async function cancelRun(run) {
	if (!await confirmAction({
		title: t('faktura', 'Cancel the direct debit file?'),
		subject: {
			name: n('faktura', '%n invoice', '%n invoices', run.items.length),
			details: t('faktura', 'Collection on {date}', { date: collectionText(run) }),
			amount: formatMoney(run.total, run.currency),
		},
		lines: [
			t('faktura', 'Only do this if the file was not uploaded to the bank.'),
			t('faktura', 'The invoices can then be collected again.'),
		],
		action: t('faktura', 'Cancel file'),
		icon: mdiCancel,
		destructive: true,
	})) {
		return
	}
	try {
		await api.sepa.cancelRun(props.companyId, run.id)
		await load()
	} catch (e) {
		showError(message(e))
	}
}

async function revoke(m) {
	if (!await confirmAction({
		title: t('faktura', 'Revoke mandate?'),
		subject: {
			name: m.mandateReference,
			details: [m.customerName, formatIban(m.debtorIban)].join(' · '),
		},
		lines: [t('faktura', 'It can no longer be used for direct debits.')],
		action: t('faktura', 'Revoke mandate'),
		icon: mdiCancel,
		destructive: true,
	})) {
		return
	}
	try {
		await api.sepa.revokeMandate(props.companyId, m.id)
		await load()
	} catch (e) {
		showError(message(e))
	}
}

async function remove(m) {
	if (!await confirmAction({
		title: t('faktura', 'Delete mandate?'),
		subject: {
			name: m.mandateReference,
			details: [m.customerName, formatIban(m.debtorIban)].join(' · '),
		},
		lines: [t('faktura', 'It has not been used for a direct debit yet.')],
		action: t('faktura', 'Delete mandate'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return
	}
	try {
		await api.sepa.removeMandate(props.companyId, m.id)
		await load()
	} catch (e) {
		showError(message(e))
	}
}

function onSaved() {
	editing.value = null
	showSuccess(t('faktura', 'Mandate saved'))
	load()
}
</script>

<style scoped>
.sepa {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
}

.sepa__head {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 16px;
	min-height: 44px;
}

.sepa__head h2 {
	margin: 0;
}

.sepa__muted {
	color: var(--color-text-maxcontrast);
}

.sepa__tabs {
	display: flex;
	gap: 4px;
	margin: 16px 0 8px;
}

.sepa__form {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-start;
	gap: 16px;
	margin: 8px 0 16px;
	max-width: 640px;
}

.sepa__form > * {
	flex: 1 1 260px;
}

.sepa__scroll {
	overflow-x: auto;
}

.sepa__table {
	width: 100%;
	border-collapse: collapse;
}

.sepa__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.sepa__table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
}

/* Nextcloud keeps table cells on one line */
.sepa__table td:not(.num, .sepa__nowrap) {
	white-space: normal;
}

.sepa__table a {
	text-decoration: underline;
}

.sepa__blocked td {
	color: var(--color-text-maxcontrast);
}

.sepa__text {
	max-width: 320px;
	overflow-wrap: anywhere;
}

.sepa__returned {
	color: var(--color-error-text, var(--color-error));
}

.sepa__nowrap {
	white-space: nowrap;
}

.sepa__row-actions {
	display: flex;
	align-items: center;
	gap: 4px;
}

.sepa__actions {
	margin-top: 16px;
}

.num {
	text-align: end;
	white-space: nowrap;
}
</style>
