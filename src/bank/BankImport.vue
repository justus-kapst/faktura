<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="bank">
		<div class="bank__head">
			<h2>{{ t('faktura', 'Bank transactions') }}</h2>
			<input
				ref="fileInput"
				type="file"
				accept=".xml,.zip,.csv,.txt,text/csv,application/xml,text/xml,application/zip"
				hidden
				@change="onFile">
			<NcSelect
				v-if="!viewer && activeAccounts.length > 1"
				v-model="accountId"
				class="bank__account"
				:inputLabel="t('faktura', 'Own account')"
				:options="accountOptions"
				:reduce="(o) => o.value"
				:clearable="false" />
			<NcButton variant="tertiary" @click="showAccounts = true">
				{{ t('faktura', 'Bank accounts') }}
			</NcButton>
			<NcButton
				v-if="!viewer && syncable.length"
				:disabled="syncing"
				@click="fetchNow">
				{{ syncing ? t('faktura', 'Fetching from the bank') : t('faktura', 'Fetch now') }}
			</NcButton>
			<NcButton
				v-if="!viewer"
				variant="primary"
				:disabled="uploading"
				@click="fileInput.click()">
				{{ uploading ? t('faktura', 'Importing …') : t('faktura', 'Import statement') }}
			</NcButton>
		</div>
		<p class="bank__muted">
			{{ t('faktura', 'Bank statements as CAMT.053 (XML, also several in a ZIP archive) or CSV, and PayPal activity exports (CSV). Payments that clearly belong to an invoice are booked automatically; everything else waits here for you.') }}
		</p>

		<NcNoteCard v-for="c in attention" :key="'sync-' + c.id" :type="c.status === 'active' ? 'warning' : 'error'">
			<p>
				{{ c.status === 'active'
					? t('faktura', 'The bank access to {bank} expires soon.', { bank: c.institution })
					: t('faktura', 'The bank access to {bank} has expired; no new transactions arrive.', { bank: c.institution }) }}
				<a href="#/settings/banksync">{{ t('faktura', 'Connect again') }}</a>
			</p>
		</NcNoteCard>
		<p v-if="bankSync && bankSync.settings.enabled && syncable.length" class="bank__muted">
			{{ t('faktura', 'Transactions of the connected banks arrive automatically once a day; payments that clearly belong to an invoice are booked and marked "automatically" (undo with "Undo booking").') }}
		</p>

		<NcNoteCard v-if="summary" :type="summary.warnings.length ? 'warning' : 'success'">
			<p>{{ summaryText }}</p>
			<p v-if="summary.preset">
				{{ t('faktura', 'Recognised as an export of {bank}.', { bank: summary.preset }) }}
			</p>
			<ul v-if="summary.warnings.length">
				<li v-for="(w, i) in summary.warnings.slice(0, 10)" :key="i">
					{{ w }}
				</li>
			</ul>
		</NcNoteCard>

		<div class="bank__tabs fk-tabs" role="tablist">
			<NcButton
				v-for="tab in tabs"
				:key="tab.value"
				role="tab"
				:aria-selected="status === tab.value"
				:variant="status === tab.value ? 'primary' : 'tertiary'"
				@click="status = tab.value">
				{{ tab.label }}
			</NcButton>
		</div>

		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />
		<NcEmptyContent v-else-if="entries.length === 0" :name="emptyText" />
		<div v-else class="bank__scroll">
			<table v-stack-table class="bank__table">
				<thead>
					<tr>
						<th>{{ t('faktura', 'Date') }}</th>
						<th>{{ t('faktura', 'Payer / payee') }}</th>
						<th>{{ t('faktura', 'Payment reference') }}</th>
						<th class="num">
							{{ t('faktura', 'Amount') }}
						</th>
						<th>{{ status === 'booked' ? t('faktura', 'Booked on') : status === 'open' ? t('faktura', 'Suggestion') : '' }}</th>
						<th />
					</tr>
				</thead>
				<tbody>
					<tr v-for="entry in shown" :key="entry.id" :class="{ bank__wanted: entry.id === entryId }">
						<td>{{ formatDate(entry.bookingDate) }}</td>
						<td>
							{{ entry.counterpartyName || '–' }}
							<div v-if="entry.counterpartyIban" class="bank__muted">
								{{ entry.counterpartyIban }}
							</div>
						</td>
						<td class="bank__text">
							{{ entry.remittance }}
						</td>
						<td class="num" :class="entry.amount > 0 ? 'bank__in' : 'bank__out'">
							{{ formatMoney(entry.amount, entry.currency) }}
							<div v-if="entry.fee" class="bank__muted">
								{{ t('faktura', 'Fee {amount}', { amount: formatMoney(entry.fee, entry.currency) }) }}
							</div>
						</td>
						<td>
							<div v-if="entry.returnOf" class="bank__proposal">
								{{ t('faktura', 'Return debit') }}
								<a
									v-for="d in entry.returnOf.documents"
									:key="d.documentId"
									href="#"
									@click.prevent="$emit('openDocument', d.documentId)">{{ d.number }}</a>
								<div>
									<NcButton
										v-if="!viewer"
										variant="secondary"
										:disabled="busy === entry.id"
										@click="bookReturnDebit(entry)">
										{{ t('faktura', 'Book as return debit') }}
									</NcButton>
								</div>
							</div>
							<div v-if="entry.returnedOn" class="bank__muted">
								{{ t('faktura', 'The direct debit of this invoice was returned on {date}. If this is the credit of that direct debit, ignore the transaction.', { date: formatDate(entry.returnedOn) }) }}
							</div>
							<div v-if="entry.settled?.length" class="bank__settled">
								<a
									v-for="d in entry.settled"
									:key="d.documentId"
									href="#"
									@click.prevent="$emit('openDocument', d.documentId)">{{ d.number }}</a>
								{{ t('faktura', 'has nothing left to pay. If this payment is recorded already (by hand or with a direct debit file), ignore it. Otherwise the customer may have paid twice: please check before you book it on another document.') }}
							</div>
							<template v-if="status === 'open' && entry.proposals.length">
								<div v-for="(p, i) in entry.proposals.slice(0, expanded === entry.id ? 5 : 1)" :key="i" class="bank__proposal">
									<span class="badge" :class="'badge--' + level(p.score)" :title="t('faktura', 'Confidence')">{{ p.score }} %</span>
									<span v-for="a in p.allocations" :key="a.documentId">
										<a href="#" @click.prevent="$emit('openDocument', a.documentId)">{{ a.number }}</a>
										<span class="bank__muted"> {{ a.customerName }}, {{ formatMoney(a.amount, entry.currency) }}<template v-if="a.discount > 0"> + {{ t('faktura', '{amount} cash discount', { amount: formatMoney(a.discount, entry.currency) }) }}</template></span>
									</span>
									<div class="bank__muted">
										{{ p.reasons.map(reasonLabel).join(' · ') }}
									</div>
									<NcButton
										v-if="!viewer"
										variant="secondary"
										:disabled="busy === entry.id"
										@click="confirm(entry, p)">
										{{ t('faktura', 'Book payment') }}
									</NcButton>
								</div>
								<a v-if="entry.proposals.length > 1 && expanded !== entry.id" href="#" @click.prevent="expanded = entry.id">
									{{ n('faktura', '%n more suggestion', '%n more suggestions', entry.proposals.length - 1) }}
								</a>
							</template>
							<template v-else-if="status === 'open' && !entry.returnOf">
								<NcButton v-if="!viewer && entry.amount < 0" variant="secondary" @click="spending = entry">
									{{ t('faktura', 'Record as expense') }}
								</NcButton>
								<span v-else class="bank__muted">{{ t('faktura', 'No matching document') }}</span>
							</template>
							<template v-else-if="status === 'booked'">
								<div v-if="entry.sepaReturn" class="bank__return">
									{{ t('faktura', 'Return debit') }}<template v-if="entry.sepaReturn.reason">
										· {{ returnReasonLabel(entry.sepaReturn.reason) }}
									</template>
									<div v-if="entry.feeExpenseId && entry.sepaReturn.fee > 0" class="bank__muted">
										{{ t('faktura', 'Return fee {amount} saved as draft expense', { amount: formatMoney(entry.sepaReturn.fee, entry.currency) }) }}
									</div>
									<div v-for="m in entry.sepaReturn.revokeMandates ?? []" :key="m.id">
										<NcButton v-if="!viewer" variant="tertiary" @click="revokeMandate(m)">
											{{ t('faktura', 'Revoke mandate {reference}', { reference: m.reference }) }}
										</NcButton>
									</div>
								</div>
								<div v-if="entry.expense">
									{{ t('faktura', 'Expense') }}
									<a href="#" @click.prevent="$emit('openExpense', entry.expense.id)">{{ entry.expense.number ?? entry.expense.supplierName }}</a>
									<span v-if="entry.expense.status === 'draft'" class="bank__muted"> · {{ t('faktura', 'Draft') }}</span>
								</div>
								<div v-for="p in entry.payments" :key="p.id">
									<a href="#" @click.prevent="$emit('openDocument', p.documentId)">{{ p.documentNumber }}</a>
									<span class="bank__muted"> {{ formatMoney(p.amount, entry.currency) }}</span>
								</div>
								<div v-if="entry.unassigned > 0">
									{{ t('faktura', 'Not assigned: {amount}', { amount: formatMoney(entry.unassigned, entry.currency) }) }}
								</div>
								<div class="bank__muted">
									{{ entry.resolvedBy ? t('faktura', 'by {user}', { user: entry.resolvedBy }) : t('faktura', 'automatically') }}
								</div>
							</template>
						</td>
						<td>
							<NcActions v-if="!viewer" forceMenu>
								<template v-if="status === 'open'">
									<NcActionButton @click="assigning = { entry, initial: [] }">
										{{ t('faktura', 'Assign manually') }}
									</NcActionButton>
									<NcActionButton v-if="entry.proposals.length" @click="assigning = { entry, initial: entry.proposals[0].allocations }">
										{{ t('faktura', 'Adjust suggestion') }}
									</NcActionButton>
									<NcActionButton v-if="entry.amount < 0" @click="spending = entry">
										{{ t('faktura', 'Record as expense') }}
									</NcActionButton>
									<NcActionButton @click="ignore(entry)">
										{{ t('faktura', 'Ignore (not an invoice payment)') }}
									</NcActionButton>
								</template>
								<NcActionButton v-else-if="status === 'booked'" closeAfterClick @click="reopen(entry, true)">
									{{ t('faktura', 'Undo booking') }}
								</NcActionButton>
								<NcActionButton v-else closeAfterClick @click="reopen(entry, false)">
									{{ t('faktura', 'Back to open') }}
								</NcActionButton>
							</NcActions>
						</td>
					</tr>
				</tbody>
			</table>
			<NcButton v-if="shown.length < entries.length" class="bank__more" @click="limit += PAGE">
				{{ t('faktura', 'Show more ({count})', { count: entries.length - shown.length }) }}
			</NcButton>
		</div>

		<CsvMappingDialog
			v-if="mappingRequest"
			:preview="mappingRequest.preview"
			:delimiter="mappingRequest.delimiter"
			:mapping="mappingRequest.mapping"
			:presets="mappingRequest.presets"
			@close="mappingRequest = null"
			@apply="applyMapping" />
		<ImportPreviewDialog
			v-if="previewing"
			:filename="previewing.file.name"
			:rows="previewing.rows"
			:warnings="previewing.warnings"
			:preset="previewing.preset"
			:busy="uploading"
			@close="previewing = null"
			@import="(skip) => importFile(previewing.file, previewing.mapping, previewing.save, skip)" />
		<BankAccountsDialog
			v-if="showAccounts"
			:companyId="companyId"
			:accounts="accounts"
			:owner="owner"
			@changed="loadAccounts"
			@close="showAccounts = false" />
		<AssignDialog
			v-if="assigning"
			:companyId="companyId"
			:entry="assigning.entry"
			:initial="assigning.initial"
			@close="assigning = null"
			@booked="onBooked" />
		<ExpenseDialog
			v-if="spending"
			:companyId="companyId"
			:entry="spending"
			@close="spending = null"
			@assigned="onExpense" />
	</div>
</template>

<script setup>
import { mdiCancel, mdiCheck, mdiUndo } from '@mdi/js'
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
import AssignDialog from './AssignDialog.vue'
import BankAccountsDialog from './BankAccountsDialog.vue'
import CsvMappingDialog from './CsvMappingDialog.vue'
import ExpenseDialog from './ExpenseDialog.vue'
import ImportPreviewDialog from './ImportPreviewDialog.vue'
import { api, errorText } from '../api.js'
import { reasonLabel } from '../bank.js'
import { confirmAction } from '../confirm.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { returnReasonLabel } from '../sepa.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** open transaction to look at first, e.g. from the overdue invoices */
	entryId: { type: Number, default: null },
	/** read-only member: no import, no booking */
	viewer: { type: Boolean, default: false },
	/** owners manage the bank accounts */
	owner: { type: Boolean, default: false },
})
const emit = defineEmits(['openDocument', 'openExpense'])

const tabs = [
	{ value: 'open', label: t('faktura', 'To assign') },
	{ value: 'booked', label: t('faktura', 'Booked') },
	{ value: 'ignored', label: t('faktura', 'Ignored') },
]
const status = ref('open')
const entries = ref([])
/** Rows drawn at once: thousands would freeze the browser */
const PAGE = 200
const limit = ref(PAGE)
const shown = computed(() => {
	const wanted = entries.value.filter((e) => e.id === props.entryId)
	return [...wanted, ...entries.value.filter((e) => e.id !== props.entryId)].slice(0, limit.value)
})
const loading = ref(true)
const error = ref('')
const busy = ref(null)
const expanded = ref(null)
const uploading = ref(false)
const fileInput = ref(null)
const summary = ref(null)
const mappingRequest = ref(null)
/** dry-run result waiting for the user's confirmation */
const previewing = ref(null)
const assigning = ref(null)
/** debit whose expense is chosen */
const spending = ref(null)
const accounts = ref([])
const accountId = ref(0)
const showAccounts = ref(false)
const activeAccounts = computed(() => accounts.value.filter((a) => !a.archived))
const accountOptions = computed(() => [
	{ value: 0, label: t('faktura', 'By IBAN in the file') },
	...activeAccounts.value.map((a) => ({ value: a.id, label: a.iban ? `${a.name} (${a.iban})` : a.name })),
])

async function loadAccounts() {
	try {
		accounts.value = await api.bank.accounts(props.companyId)
	} catch {
		accounts.value = []
	}
	if (accountId.value && !activeAccounts.value.some((a) => a.id === accountId.value)) {
		accountId.value = 0
	}
}
onMounted(loadAccounts)

/** Automatic bank sync: connections, for "Fetch now" and expiry warnings */
const bankSync = ref(null)
const syncing = ref(false)
const syncable = computed(() => (bankSync.value?.settings.enabled ? bankSync.value.connections.filter((c) => c.status === 'active') : []))
const attention = computed(() => (bankSync.value?.settings.enabled
	? bankSync.value.connections.filter((c) => c.status === 'expired' || (c.status === 'active' && c.expiresSoon))
	: []))

async function loadBankSync() {
	try {
		bankSync.value = await api.bankSync.get(props.companyId)
	} catch {
		bankSync.value = null
	}
}
onMounted(loadBankSync)

async function fetchNow() {
	syncing.value = true
	try {
		bankSync.value = await api.bankSync.syncAll(props.companyId)
		const results = bankSync.value.connections.filter((c) => c.status === 'active' || c.status === 'expired')
		const failed = results.filter((c) => c.lastError)
		const booked = results.reduce((sum, c) => sum + (c.lastResult?.booked ?? 0), 0)
		const imported = results.reduce((sum, c) => sum + (c.lastResult?.imported ?? 0), 0)
		if (failed.length) {
			showError(t('faktura', 'Fetching from {bank} failed: {error}', { bank: failed[0].institution, error: failed[0].lastError }))
		} else {
			showSuccess(t('faktura', '{new} new transactions, {booked} booked automatically', { new: imported, booked }))
		}
		await load()
	} catch (e) {
		showError(errorText(e))
	} finally {
		syncing.value = false
	}
}

const emptyText = computed(() => ({
	open: t('faktura', 'Nothing to assign'),
	booked: t('faktura', 'No booked transactions yet'),
	ignored: t('faktura', 'No ignored transactions'),
}[status.value]))

const summaryText = computed(() => {
	const s = summary.value
	return t('faktura', '{file}: {new} new transactions, {booked} booked automatically, {open} to assign, {duplicates} already imported.', {
		file: s.filename,
		new: s.entryCount,
		booked: s.bookedCount,
		open: s.entryCount - s.bookedCount,
		duplicates: s.duplicateCount,
	})
})

/** @param {number} score 0..100 */
function level(score) {
	return score >= 80 ? 'high' : score >= 50 ? 'medium' : 'low'
}

let requestId = 0
async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	try {
		const result = await api.bank.entries(props.companyId, status.value)
		if (id === requestId) {
			entries.value = result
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
watch(status, () => {
	limit.value = PAGE
	load()
})
onMounted(load)

/** @param {Event} event file input change */
async function onFile(event) {
	const file = event.target.files[0]
	event.target.value = ''
	if (file) {
		await upload(file, null, false)
	}
}

/**
 * First a dry run: the user sees what is new and what was imported before.
 *
 * @param {File} file statement
 * @param {object|null} mapping CSV mapping (null: stored one)
 * @param {boolean} save store the mapping
 */
async function upload(file, mapping, save) {
	uploading.value = true
	try {
		const result = await api.bank.preview(props.companyId, file, mapping, accountId.value || null)
		mappingRequest.value = null
		previewing.value = { file, mapping, save, rows: result.rows, warnings: result.import.warningTexts ?? [], preset: result.preset ?? null }
	} catch (e) {
		await uploadFailed(e, file)
	} finally {
		uploading.value = false
	}
}

/**
 * @param {File} file statement
 * @param {object|null} mapping CSV mapping
 * @param {boolean} save store the mapping
 * @param {number[]} skip possible duplicates left out
 */
async function importFile(file, mapping, save, skip) {
	uploading.value = true
	try {
		const result = await api.bank.upload(props.companyId, file, mapping, save, accountId.value || null, skip)
		previewing.value = null
		summary.value = { ...result.import, preset: result.preset ?? null }
		await loadAccounts()
		if (status.value === 'open') {
			await load()
		} else {
			status.value = 'open'
		}
	} catch (e) {
		await uploadFailed(e, file)
	} finally {
		uploading.value = false
	}
}

/**
 * @param {Error} e failed request
 * @param {File} file statement
 */
async function uploadFailed(e, file) {
	if (e.code === 'mapping_required') {
		let stored = null
		try {
			stored = (await api.bank.csvMapping(props.companyId, accountId.value || null)).mapping
		} catch {
			// no stored mapping
		}
		previewing.value = null
		mappingRequest.value = { file, preview: e.body.preview, delimiter: e.body.delimiter, mapping: stored, presets: e.body.presets ?? [] }
	} else {
		showError(Object.values(e.fields ?? {}).map((m) => t('faktura', m)).join(' ') || errorText(e))
	}
}

function applyMapping(mapping, save) {
	upload(mappingRequest.value.file, mapping, save)
}

async function confirm(entry, proposal) {
	busy.value = entry.id
	try {
		await api.bank.confirm(props.companyId, entry.id, proposal.allocations.map((a) => ({
			documentId: a.documentId,
			amount: (a.amount / 100).toFixed(2),
			withDiscount: a.discount > 0,
		})))
		showSuccess(t('faktura', 'Payment booked'))
		await load()
	} catch (e) {
		showError(Object.values(e.fields ?? {}).map((m) => t('faktura', m)).join(' ') || errorText(e))
	} finally {
		busy.value = null
	}
}

async function bookReturnDebit(entry) {
	const numbers = entry.returnOf.documents.map((d) => d.number).join(', ')
	if (!await confirmAction({
		title: t('faktura', 'Book as return debit?'),
		subject: {
			name: entry.counterpartyName || t('faktura', 'Bank transaction'),
			details: formatDate(entry.bookingDate),
			amount: formatMoney(entry.amount, entry.currency),
		},
		lines: [
			t('faktura', 'The direct debit for {numbers} counts as returned, and the invoice is open again.', { numbers }, undefined, { escape: false }),
			entry.returnOf.fee > 0 && t('faktura', 'The fee of {fee} becomes a draft expense.', { fee: formatMoney(entry.returnOf.fee, entry.currency) }, undefined, { escape: false }),
		].filter(Boolean),
		action: t('faktura', 'Book as return debit'),
		icon: mdiCheck,
	})) {
		return
	}
	busy.value = entry.id
	try {
		await api.bank.returnDebit(props.companyId, entry.id)
		showSuccess(t('faktura', 'Return debit booked'))
		await load()
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = null
	}
}

async function ignore(entry) {
	try {
		await api.bank.ignore(props.companyId, entry.id)
		await load()
	} catch (e) {
		showError(errorText(e))
	}
}

/**
 * What "Undo booking" does to the payments and expenses of a transaction
 *
 * @param {object} entry bank transaction
 * @return {string[]} one sentence each
 */
function undoLines(entry) {
	const numbers = [...new Set((entry.payments ?? []).map((p) => p.documentNumber))].join(', ')
	return [
		numbers && t('faktura', 'The payments booked from it are deleted: {numbers}.', { numbers }, undefined, { escape: false }),
		entry.expense && t('faktura', 'The expense is kept, but no longer linked to it.'),
		entry.feeExpenseId && t('faktura', 'The draft expense for the return fee is deleted.'),
		t('faktura', 'The transaction is then under "To assign" again.'),
	].filter(Boolean)
}

async function reopen(entry, booked) {
	if (booked && !await confirmAction({
		title: t('faktura', 'Undo booking?'),
		subject: {
			name: entry.counterpartyName || t('faktura', 'Bank transaction'),
			details: formatDate(entry.bookingDate),
			amount: formatMoney(entry.amount, entry.currency),
		},
		lines: undoLines(entry),
		action: t('faktura', 'Undo booking'),
		icon: mdiUndo,
		destructive: true,
	})) {
		return
	}
	try {
		await api.bank.reopen(props.companyId, entry.id)
		await load()
	} catch (e) {
		showError(errorText(e))
	}
}

async function revokeMandate(mandate) {
	if (!await confirmAction({
		title: t('faktura', 'Revoke mandate?'),
		subject: { name: mandate.reference },
		lines: [t('faktura', 'It can no longer be used for direct debits.')],
		action: t('faktura', 'Revoke mandate'),
		icon: mdiCancel,
		destructive: true,
	})) {
		return
	}
	try {
		await api.sepa.revokeMandate(props.companyId, mandate.id)
		showSuccess(t('faktura', 'Mandate revoked'))
		await load()
	} catch (e) {
		showError(errorText(e))
	}
}

/** @param {number|null} id new expense to complete, null if a recorded one was chosen */
function onExpense(id) {
	spending.value = null
	if (id) {
		showSuccess(t('faktura', 'Draft created. Please add the receipt and its date.'))
		emit('openExpense', id)
		return
	}
	showSuccess(t('faktura', 'Assigned to the expense'))
	load()
}

function onBooked() {
	assigning.value = null
	showSuccess(t('faktura', 'Payment booked'))
	load()
}
</script>

<style scoped>
.bank {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
}

.bank__head {
	display: flex;
	align-items: flex-end;
	flex-wrap: wrap;
	gap: 8px 16px;
}

.bank__head h2 {
	margin: 0 auto 8px 0;
}

.bank__account {
	min-width: 220px;
}

.bank__muted {
	color: var(--color-text-maxcontrast);
}

.bank__tabs {
	display: flex;
	gap: 4px;
	margin: 16px 0 8px;
}

.bank__scroll {
	overflow-x: auto;
}

.bank__table {
	width: 100%;
	border-collapse: collapse;
}

.bank__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.bank__table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
	white-space: normal;
}

.bank__table a {
	text-decoration: underline;
}

.bank__wanted {
	background-color: var(--color-primary-element-light);
}

.bank__more {
	margin: 12px 0;
}

.bank__table td:first-child,
.bank__table td.num {
	white-space: nowrap;
}

.bank__text {
	max-width: 320px;
	overflow-wrap: anywhere;
}

.num {
	text-align: end;
	white-space: nowrap;
}

.bank__settled {
	margin-bottom: 4px;
	padding: 4px 8px;
	border-inline-start: 3px solid var(--color-warning);
}

.bank__settled a {
	margin-inline-end: 4px;
}

.bank__in {
	color: var(--color-success-text, var(--color-success));
}

.bank__out {
	color: var(--color-error-text, var(--color-error));
}

.bank__return {
	font-weight: bold;
	color: var(--color-error-text, var(--color-error));
}

.bank__proposal {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 8px;
	margin-bottom: 8px;
}

.bank__table a + .bank__muted {
	margin-inline-start: 4px;
}

.bank__proposal .bank__muted {
	flex-basis: 100%;
	font-size: 0.9em;
}

.badge {
	border-radius: var(--border-radius-pill, 12px);
	padding: 0 8px;
	font-size: 0.85em;
	background: var(--color-background-dark);
}

.badge--high {
	background: var(--color-success);
	color: var(--color-primary-element-text, #fff);
}

.badge--medium {
	background: var(--color-warning);
	color: var(--color-main-text);
}
</style>
