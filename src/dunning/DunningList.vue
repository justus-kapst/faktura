<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="dunning-list">
		<h2>{{ t('faktura', 'Overdue invoices') }}</h2>
		<p class="dunning-list__hint">
			{{ t('faktura', 'Levels, fees and interest are set in the company settings. Record payments in the invoice.') }}
		</p>
		<div v-if="mode === 'approve' && pending.length && !isViewer" class="dunning-list__approve">
			<span>{{ n('faktura', '%n reminder is waiting for your approval.', '%n reminders are waiting for your approval.', pending.length) }}</span>
			<NcButton variant="primary" :disabled="approving" @click="confirm = pending">
				{{ t('faktura', 'Approve and send all') }}
			</NcButton>
		</div>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />
		<NcEmptyContent v-else-if="rows.length === 0" :name="t('faktura', 'No overdue invoices')" />
		<div v-else class="dunning-list__scroll">
			<table v-stack-table class="dunning-list__table">
				<thead>
					<tr>
						<th>{{ t('faktura', 'No.') }}</th>
						<th>{{ t('faktura', 'Customer') }}</th>
						<th>{{ t('faktura', 'Due') }}</th>
						<th class="num">
							{{ t('faktura', 'Open') }}
						</th>
						<th>{{ t('faktura', 'Last reminder') }}</th>
						<th>{{ t('faktura', 'Next step') }}</th>
						<th />
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in rows" :key="row.documentId">
						<td>
							<a href="#" @click.prevent="$emit('open', row.documentId)">{{ row.number }}</a>
						</td>
						<td class="dunning-list__customer">
							{{ row.customerName }}
						</td>
						<td>
							{{ formatDate(row.dueDate) }}
							<div class="dunning-list__muted">
								{{ n('faktura', '%n day overdue', '%n days overdue', row.daysOverdue) }}
							</div>
						</td>
						<td class="num">
							{{ formatMoney(row.openAmount, row.currency) }}
						</td>
						<td>
							<template v-if="row.lastReminder">
								<a :href="api.dunning.pdfUrl(companyId, row.lastReminder.id)" target="_blank">
									{{ t('faktura', 'Level {level} of {date}', { level: row.lastReminder.level, date: formatDate(row.lastReminder.issueDate) }) }}
								</a>
								<div class="dunning-list__muted">
									{{ row.lastReminder.sentAt ? t('faktura', 'sent') : t('faktura', 'not sent yet') }}
								</div>
							</template>
							<template v-else>
								–
							</template>
						</td>
						<td>
							<span class="badge" :class="{ 'badge--due': row.reminderDue }">{{ row.nextLevelName }}</span>
							<div v-if="!row.smallRest" class="dunning-list__muted">
								{{ row.reminderDue ? t('faktura', 'due now') : t('faktura', 'from {date}', { date: formatDate(row.nextDueOn) }) }}
							</div>
							<div v-if="autoText(row)" class="dunning-list__auto" :class="{ 'dunning-list__auto--ready': row.autoReason === null }">
								{{ autoText(row) }}
								<a v-if="row.waitingPayment && mode !== 'off'" :href="'#/bank/' + row.waitingPayment.id">
									{{ [formatDate(row.waitingPayment.bookingDate), formatMoney(row.waitingPayment.amount, row.waitingPayment.currency), row.waitingPayment.counterpartyName].filter(Boolean).join(' · ') }}
								</a>
							</div>
						</td>
						<td>
							<div class="dunning-list__actions">
								<NcButton
									v-if="!isViewer && mode === 'approve' && row.autoReason === null"
									variant="primary"
									:disabled="approving"
									@click="confirm = [row]">
									{{ t('faktura', 'Approve and send') }}
								</NcButton>
								<NcButton
									v-else-if="!isViewer"
									:variant="row.reminderDue ? 'primary' : 'secondary'"
									:disabled="busy === row.documentId"
									@click="remind(row)">
									{{ t('faktura', 'Create reminder') }}
								</NcButton>
								<NcActions forceMenu>
									<NcActionButton v-if="!isViewer && mode === 'approve' && row.autoReason === null" closeAfterClick @click="remind(row)">
										{{ t('faktura', 'Create reminder without sending') }}
									</NcActionButton>
									<NcActionButton v-if="!isViewer && (mode !== 'off' || row.blocked)" @click="toggleBlock(row)">
										{{ row.blocked ? t('faktura', 'Remind automatically again') : t('faktura', 'Do not remind automatically') }}
									</NcActionButton>
									<NcActionButton v-if="!isViewer && row.lastReminder && !row.lastReminder.sentAt" @click="mailing = row.lastReminder.id">
										{{ t('faktura', 'Send last reminder by e-mail') }}
									</NcActionButton>
									<NcActionButton @click="$emit('open', row.documentId)">
										{{ t('faktura', 'Open invoice / record payment') }}
									</NcActionButton>
								</NcActions>
							</div>
						</td>
					</tr>
				</tbody>
			</table>
		</div>

		<ConfirmDialog
			v-if="confirm"
			:name="n('faktura', 'Send %n reminder?', 'Send %n reminders?', confirm.length)"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { confirm = null } },
				{ label: t('faktura', 'Approve and send'), variant: 'primary', callback: approve },
			]"
			@update:open="(open) => { if (!open) confirm = null }">
			<ul class="fk-dialog__facts">
				<li v-for="row in confirm" :key="row.documentId">
					{{ t('faktura', '{level} for invoice {number} to {email}', { level: row.nextLevelName, number: row.number, email: row.customerEmail }) }}
				</li>
				<li>{{ t('faktura', 'Each letter is stored as PDF in your files and sent with the invoice attached.') }}</li>
			</ul>
		</ConfirmDialog>

		<SendMailDialog
			v-if="mailing"
			:companyId="companyId"
			:dunningId="mailing"
			@close="mailing = null"
			@sent="onSent" />
	</div>
</template>

<script setup>
import { mdiEmailOutline } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import SendMailDialog from '../documents/SendMailDialog.vue'
import { api, errorText, withValues } from '../api.js'
import { confirmAction } from '../confirm.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { isViewer } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
})
defineEmits(['open'])

const rows = ref([])
const loading = ref(true)
const error = ref('')
const busy = ref(null)
const mailing = ref(null)
const mode = ref('off')
const confirm = ref(null)
const approving = ref(false)

const pending = computed(() => rows.value.filter((r) => r.autoReason === null))

/** @param {object} row overdue invoice */
function autoText(row) {
	if (row.blocked) {
		return t('faktura', 'Not reminded automatically')
	}
	if (row.smallRest) {
		return t('faktura', 'Only a small rest is open: not reminded automatically')
	}
	if (mode.value === 'off') {
		return ''
	}
	switch (row.autoReason) {
		case null:
			return mode.value === 'approve' ? t('faktura', 'Waiting for approval') : t('faktura', 'Sent automatically at the next run')
		case 'direct_debit':
			return t('faktura', 'Direct debit: not reminded automatically')
		case 'no_email':
			return t('faktura', 'No e-mail address: please send by hand')
		case 'payment_to_assign':
			return t('faktura', 'A bank payment that may belong to this invoice is not assigned yet')
		case 'last_unsent':
			return t('faktura', 'Last reminder not sent yet')
		case 'deadline_open':
			return t('faktura', 'Payment deadline of the last reminder still running')
		case 'max_level':
			return t('faktura', 'Highest automatic level reached')
		default:
			return ''
	}
}

let requestId = 0

async function load() {
	const id = ++requestId
	error.value = ''
	try {
		const [overdue, settings] = await Promise.all([api.dunning.overdue(props.companyId), api.dunning.settings(props.companyId)])
		if (id === requestId) {
			rows.value = overdue
			mode.value = settings.auto?.mode ?? 'off'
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

/** @param {object} row overdue invoice */
async function remind(row) {
	if (!await confirmAction({
		title: row.reminderDue ? t('faktura', 'Create reminder?') : t('faktura', 'Create the reminder already?'),
		subject: {
			name: row.customerName,
			details: [row.number, t('faktura', 'due {date}', { date: formatDate(row.dueDate) })].join(' · '),
			amount: formatMoney(row.openAmount, row.currency),
		},
		lines: [
			...(row.smallRest ? [t('faktura', 'Most of this invoice is paid, only a small rest is open.')] : []),
			...(row.reminderDue || row.smallRest
				? []
				: [t('faktura', 'The waiting period has not passed yet: "{level}" is planned from {date}.', {
						level: row.nextLevelName,
						date: formatDate(row.nextDueOn),
					}, undefined, { escape: false })]),
			t('faktura', '"{level}" is recorded for the invoice and stored as PDF. This cannot be undone.', { level: row.nextLevelName }, undefined, { escape: false }),
			row.customerEmail
				? t('faktura', 'The e-mail to {email} opens next. It is only sent when you confirm it there.', { email: row.customerEmail }, undefined, { escape: false })
				: t('faktura', 'The customer has no e-mail address: the letter opens for printing.'),
		],
		link: { href: api.dunning.previewUrl(props.companyId, row.documentId), label: t('faktura', 'Preview the letter') },
		action: t('faktura', 'Create reminder'),
		icon: mdiEmailOutline,
	})) {
		return
	}
	busy.value = row.documentId
	try {
		const created = await api.dunning.create(props.companyId, row.documentId)
		if (row.customerEmail) {
			mailing.value = created.id
		} else {
			window.open(api.dunning.pdfUrl(props.companyId, created.id), '_blank')
		}
		await load()
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = null
	}
}

async function approve() {
	const ids = confirm.value.map((r) => r.documentId)
	confirm.value = null
	approving.value = true
	try {
		const results = await api.dunning.approve(props.companyId, ids)
		const sent = results.filter((r) => r.sent).length
		const failed = results.filter((r) => !r.sent)
		if (sent) {
			showSuccess(n('faktura', '%n reminder sent', '%n reminders sent', sent))
		}
		for (const f of failed) {
			showError((f.number ? f.number + ': ' : '') + t('faktura', withValues(f.error ?? '')))
		}
	} catch (e) {
		showError(errorText(e))
	} finally {
		approving.value = false
		await load()
	}
}

/** @param {object} row overdue invoice */
async function toggleBlock(row) {
	try {
		await api.dunning.block(props.companyId, row.documentId, !row.blocked)
		await load()
	} catch (e) {
		showError(errorText(e))
	}
}

function onSent() {
	mailing.value = null
	showSuccess(t('faktura', 'E-mail sent'))
	load()
}

onMounted(load)
</script>

<style scoped>
.dunning-list {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
}

.dunning-list h2 {
	margin: 0 0 8px;
}

.dunning-list__hint,
.dunning-list__muted {
	color: var(--color-text-maxcontrast);
}

.dunning-list__approve {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 16px;
	margin: 12px 0;
	padding: 12px 16px;
	border-radius: var(--border-radius-large);
	background-color: var(--color-primary-element-light);
}

.dunning-list__auto {
	margin-top: 4px;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

.dunning-list__auto--ready {
	color: var(--color-main-text);
	font-weight: bold;
}

.dunning-list__scroll {
	overflow-x: auto;
}

.dunning-list__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 12px;
}

.dunning-list__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	white-space: normal;
	vertical-align: bottom;
	padding: 8px 6px;
	border-bottom: 1px solid var(--color-border);
}

.dunning-list__table td {
	padding: 8px 6px;
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
	white-space: normal;
}

.dunning-list__table a {
	text-decoration: underline;
}

.dunning-list__actions {
	display: flex;
	align-items: center;
	gap: 4px;
	justify-content: flex-end;
}

.dunning-list__customer {
	min-width: 90px;
	overflow-wrap: break-word;
	hyphens: auto;
}

.dunning-list__table td:first-child,
.dunning-list__table td.num {
	white-space: nowrap;
}

.num {
	text-align: end !important;
	font-variant-numeric: tabular-nums;
}

.badge {
	white-space: nowrap;
	border-radius: var(--border-radius-pill);
	padding: 2px 10px;
	background-color: var(--color-background-dark);
}

.badge--due {
	background-color: var(--color-warning);
	color: var(--color-warning-text, black);
}
</style>
