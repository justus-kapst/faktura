<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="inbox">
		<h3>{{ t('faktura', 'Receipt inbox') }}</h3>
		<p class="inbox__hint">
			{{ t('faktura', 'Invoices that arrive by e-mail or land in a folder of your files become expense drafts automatically. Nothing is booked: check the drafts under Expenses.') }}
			{{ t('faktura', 'The check runs as a Nextcloud background job; with "AJAX" background jobs it only runs while someone has Nextcloud open, so "Cron" is recommended (Administration settings > Basic settings).') }}
		</p>
		<div v-if="canEdit" class="inbox__add">
			<NcButton @click="edit({ type: 'imap' })">
				<template #icon>
					<NcIconSvgWrapper :path="mdiEmailPlusOutline" />
				</template>
				{{ t('faktura', 'Add mailbox') }}
			</NcButton>
			<NcButton @click="edit({ type: 'folder' })">
				<template #icon>
					<NcIconSvgWrapper :path="mdiFolderPlusOutline" />
				</template>
				{{ t('faktura', 'Add folder') }}
			</NcButton>
		</div>
		<NcLoadingIcon v-if="!sources" :size="32" />
		<NcEmptyContent
			v-else-if="!sources.length"
			:name="t('faktura', 'No mailbox or folder yet')"
			:description="t('faktura', 'Add the mailbox your suppliers send their invoices to, or a folder your scanner saves to.')">
			<template #icon>
				<NcIconSvgWrapper :path="mdiInboxArrowDown" />
			</template>
		</NcEmptyContent>
		<ul v-else class="inbox__list">
			<li
				v-for="s in sources"
				:key="s.id"
				class="inbox__source"
				:class="{ 'inbox__source--paused': !s.enabled }">
				<NcIconSvgWrapper class="inbox__icon" :path="s.type === 'imap' ? mdiEmailOutline : mdiFolderOutline" />
				<div class="inbox__body">
					<div class="inbox__title">
						<strong>{{ s.name }}</strong>
						<span v-if="!s.enabled" class="inbox__badge">{{ t('faktura', 'paused') }}</span>
						<span v-else-if="s.running || busy[s.id]" class="inbox__badge">{{ t('faktura', 'checking …') }}</span>
					</div>
					<div class="inbox__muted">
						{{ where(s) }} · {{ n('faktura', 'every %n minute', 'every %n minutes', s.intervalMinutes) }}
						<template v-if="!s.canEdit">
							· {{ t('faktura', 'set up by {user}, receipts are stored in their files', { user: s.userDisplayName }) }}
						</template>
					</div>
					<div v-if="s.lastError" class="inbox__error">
						{{ errorHint(s.lastResult?.errorKind) }}
						<span class="inbox__muted">({{ s.lastError }})</span>
					</div>
					<div v-else-if="s.lastRunAt" class="inbox__muted">
						{{ t('faktura', 'Last check {time}: {result}', { time: formatTime(s.lastRunAt), result: resultSummary(s.lastResult) }) }}
					</div>
					<div v-else class="inbox__muted">
						{{ t('faktura', 'Not checked yet') }}
					</div>
					<table v-if="history[s.id]" v-stack-table class="inbox__history">
						<tbody>
							<tr v-if="!history[s.id].length">
								<td class="inbox__muted">
									{{ t('faktura', 'Nothing taken yet') }}
								</td>
							</tr>
							<tr v-for="item in history[s.id]" :key="item.id">
								<td class="inbox__nowrap">
									{{ formatTime(item.createdAt) }}
								</td>
								<td>
									{{ item.fileName }}
									<div v-if="item.subject || item.sender" class="inbox__muted">
										{{ [item.sender, item.subject].filter(Boolean).join(' · ') }}
									</div>
								</td>
								<td :class="{ inbox__error: item.status === 'failed' }">
									<a v-if="item.expenseId" :href="'#/expenses/' + item.expenseId">{{ itemStatus(item) }}</a>
									<span v-else>{{ itemStatus(item) }}</span>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
				<div class="inbox__actions">
					<NcButton v-if="canEdit" :disabled="busy[s.id] || s.running" @click="run(s)">
						{{ t('faktura', 'Check now') }}
					</NcButton>
					<NcActions forceMenu>
						<NcActionButton v-if="canEdit && s.canEdit" @click="edit(s)">
							{{ t('faktura', 'Edit') }}
						</NcActionButton>
						<NcActionButton v-if="canEdit" @click="toggle(s)">
							{{ s.enabled ? t('faktura', 'Pause') : t('faktura', 'Resume') }}
						</NcActionButton>
						<NcActionButton @click="showHistory(s)">
							{{ history[s.id] ? t('faktura', 'Hide history') : t('faktura', 'Show history') }}
						</NcActionButton>
						<NcActionButton v-if="canEdit" @click="run(s, true)">
							{{ s.type === 'imap' ? t('faktura', 'Check all mails again') : t('faktura', 'Retry failed files') }}
						</NcActionButton>
						<NcActionButton v-if="canEdit" closeAfterClick @click="remove(s)">
							{{ t('faktura', 'Delete') }}
						</NcActionButton>
					</NcActions>
				</div>
			</li>
		</ul>
		<InboxSourceDialog
			v-if="editing"
			:companyId="companyId"
			:source="editing"
			@saved="saved"
			@close="editing = null" />
	</section>
</template>

<script setup>
import { mdiEmailOutline, mdiEmailPlusOutline, mdiFolderOutline, mdiFolderPlusOutline, mdiInboxArrowDown, mdiTrashCanOutline } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import InboxSourceDialog from './InboxSourceDialog.vue'
import { api, errorText } from '../api.js'
import { confirmAction } from '../confirm.js'
import { errorHint, itemStatus, resultSummary } from './inbox.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** owners manage the sources */
	canEdit: { type: Boolean, default: false },
})

const sources = ref(null)
const editing = ref(null)
const busy = ref({})
const history = ref({})

onMounted(load)

/** Loads the sources */
async function load() {
	try {
		sources.value = await api.inbox.list(props.companyId)
	} catch (e) {
		showError(errorText(e))
		sources.value = []
	}
}

/**
 * @param {object} s source
 * @return {string} where it looks
 */
function where(s) {
	if (s.type === 'imap') {
		return `${s.settings.username} · ${s.settings.host} · ${s.settings.mailbox}`
	}
	return '/' + s.settings.path
}

/**
 * @param {number} seconds unix time
 * @return {string}
 */
function formatTime(seconds) {
	return new Date(seconds * 1000).toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' })
}

/** @param {object} source source to edit, or { type } for a new one */
function edit(source) {
	editing.value = source
}

/** @param {object} source saved source */
function saved(source) {
	const i = sources.value.findIndex((s) => s.id === source.id)
	if (i >= 0) {
		sources.value[i] = source
	} else {
		sources.value.push(source)
	}
	editing.value = null
}

/**
 * @param {object} s source
 * @param {boolean} rescan look at all mails again
 */
async function run(s, rescan = false) {
	busy.value = { ...busy.value, [s.id]: true }
	try {
		const fresh = await api.inbox.run(props.companyId, s.id, rescan)
		saved(fresh)
		if (fresh.lastError) {
			showError(errorHint(fresh.lastResult?.errorKind))
		} else {
			showSuccess(resultSummary(fresh.lastResult))
		}
		if (history.value[s.id]) {
			history.value[s.id] = await api.inbox.items(props.companyId, s.id)
		}
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = { ...busy.value, [s.id]: false }
	}
}

/** @param {object} s source */
async function toggle(s) {
	try {
		saved(await api.inbox.update(props.companyId, s.id, { enabled: !s.enabled }))
	} catch (e) {
		showError(errorText(e))
	}
}

/** @param {object} s source */
async function showHistory(s) {
	if (history.value[s.id]) {
		const rest = { ...history.value }
		delete rest[s.id]
		history.value = rest
		return
	}
	try {
		history.value = { ...history.value, [s.id]: await api.inbox.items(props.companyId, s.id) }
	} catch (e) {
		showError(errorText(e))
	}
}

/** @param {object} s source */
async function remove(s) {
	if (!await confirmAction({
		title: s.type === 'imap' ? t('faktura', 'Delete mailbox?') : t('faktura', 'Delete folder?'),
		subject: { name: s.name, details: where(s) },
		lines: [
			s.type === 'imap'
				? t('faktura', 'Faktura no longer fetches receipts from this mailbox. The mailbox itself stays as it is.')
				: t('faktura', 'Faktura no longer takes receipts from this folder. The folder itself stays as it is.'),
			t('faktura', 'Drafts and files that were already created are kept.'),
		],
		action: t('faktura', 'Delete'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return
	}
	try {
		await api.inbox.remove(props.companyId, s.id)
		sources.value = sources.value.filter((x) => x.id !== s.id)
	} catch (e) {
		showError(errorText(e))
	}
}
</script>

<style scoped>
.inbox__hint,
.inbox__muted {
	color: var(--color-text-maxcontrast);
}

.inbox__hint {
	margin-bottom: 16px;
	max-width: 900px;
}

.inbox__add {
	display: flex;
	gap: 8px;
	margin-bottom: 16px;
}

.inbox__list {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 1000px;
}

.inbox__source {
	display: flex;
	gap: 12px;
	flex-wrap: wrap;
	align-items: flex-start;
	padding: 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.inbox__source--paused {
	opacity: .7;
}

.inbox__icon {
	flex: 0 0 auto;
	margin-top: 2px;
}

.inbox__body {
	/* Below ~240px of text width the actions wrap onto their own row
	   instead of squeezing the button (phones, large font sizes). */
	flex: 1 1 240px;
	min-width: 0;
}

.inbox__title {
	display: flex;
	gap: 8px;
	align-items: center;
}

.inbox__badge {
	font-size: .85em;
	padding: 0 8px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
}

.inbox__error {
	color: var(--color-error-text);
}

.inbox__actions {
	display: flex;
	flex: 0 0 auto;
	gap: 4px;
	align-items: center;
	margin-left: auto;
	white-space: nowrap;
}

.inbox__history {
	margin-top: 8px;
	width: 100%;
	border-collapse: collapse;
}

.inbox__history td {
	padding: 4px 8px 4px 0;
	border-top: 1px solid var(--color-border);
	vertical-align: top;
}

.inbox__nowrap {
	white-space: nowrap;
}
</style>
