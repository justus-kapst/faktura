<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="backup">
		<h3>{{ t('faktura', 'Backup') }}</h3>
		<p class="backup__hint">
			{{ t('faktura', 'A backup is a ZIP file with all data of this company in readable formats (JSON and CSV) and all invoices, e-invoices, reminders and receipts. It can be opened without Faktura, e.g. for a tax audit or to move to another program.') }}
		</p>
		<p class="backup__hint">
			{{ t('faktura', 'The ZIP is stored in this Nextcloud. It complements the backup of your Nextcloud server; to have a copy elsewhere, sync the folder with the desktop client or download a backup.') }}
		</p>
		<NcNoteCard v-if="!canEdit" type="info" :text="t('faktura', 'Only owners can see and change the backup settings.')" />
		<NcNoteCard v-else-if="!data && message" :type="message.type" :text="message.text" />
		<NcLoadingIcon v-else-if="!data" :size="32" />
		<template v-else>
			<fieldset class="backup__form" :disabled="busy">
				<EntityForm v-model="form" :fields="fields" :errors="errors" />
				<p v-if="form.enabled" class="backup__hint">
					{{ t('faktura', 'The backup runs as a Nextcloud background job; with "AJAX" background jobs it only runs while someone has Nextcloud open, so "Cron" is recommended (Administration settings > Basic settings).') }}
				</p>
				<div class="backup__actions">
					<NcButton variant="primary" @click="save">
						{{ t('faktura', 'Save backup settings') }}
					</NcButton>
				</div>
			</fieldset>

			<NcNoteCard v-if="message" :type="message.type">
				<p>{{ message.text }}</p>
				<p v-if="message.detail" class="backup__muted">
					{{ message.detail }}
				</p>
			</NcNoteCard>

			<div class="backup__status">
				<h4>{{ t('faktura', 'Status') }}</h4>
				<p v-if="data.state.lastError" class="backup__error">
					{{ t('faktura', 'The last backup on {time} failed: {error}', { time: formatTime(data.state.lastRunAt), error: t('faktura', withValues(data.state.lastError)) }) }}
				</p>
				<p v-if="data.state.lastSuccessAt">
					{{ t('faktura', 'Last backup: {time}, {size}', { time: formatTime(data.state.lastSuccessAt), size: formatSize(data.state.lastSize) }) }}
					<span v-if="data.state.lastMissingFiles" class="backup__warning">
						· {{ n('faktura', '%n file was missing in Nextcloud', '%n files were missing in Nextcloud', data.state.lastMissingFiles) }}
					</span>
				</p>
				<p v-else-if="!data.state.lastError" class="backup__muted">
					{{ t('faktura', 'No backup yet') }}
				</p>
				<p v-if="data.settings.enabled && data.nextRunAt" class="backup__muted">
					{{ t('faktura', 'Next automatic backup: from {time}', { time: formatTime(data.nextRunAt) }) }}
				</p>
				<p v-else-if="!data.settings.enabled" class="backup__muted">
					{{ t('faktura', 'Automatic backup is off.') }}
				</p>
				<div class="backup__actions">
					<NcButton :disabled="busy" @click="runNow">
						<template #icon>
							<NcLoadingIcon v-if="running" :size="20" />
							<NcIconSvgWrapper v-else :path="mdiFolderArrowDownOutline" />
						</template>
						{{ running ? t('faktura', 'Backing up') : t('faktura', 'Back up now to {folder}', { folder: data.targetFolder }) }}
					</NcButton>
					<NcButton :href="busy ? undefined : downloadUrl" :disabled="busy">
						<template #icon>
							<NcIconSvgWrapper :path="mdiDownload" />
						</template>
						{{ t('faktura', 'Download a backup') }}
					</NcButton>
				</div>
			</div>

			<div class="backup__stored">
				<h4>{{ t('faktura', 'Backups in {folder}', { folder: data.targetFolder }) }}</h4>
				<p v-if="!data.backups.length" class="backup__muted">
					{{ t('faktura', 'No backups in this folder yet.') }}
				</p>
				<table v-else v-stack-table class="backup__table">
					<tbody>
						<tr v-for="b in data.backups" :key="b.fileId">
							<td>
								<a :href="fileUrl(b.fileId)" target="_blank" rel="noopener">{{ b.name }}</a>
								<div v-if="checks[b.fileId]" :class="checks[b.fileId].ok ? 'backup__ok' : 'backup__error'">
									{{ verifySummary(checks[b.fileId]) }}
									<ul v-if="checks[b.fileId].errors.length || checks[b.fileId].warnings.length" class="backup__issues">
										<li v-for="(issue, i) in [...checks[b.fileId].errors, ...checks[b.fileId].warnings]" :key="i">
											{{ t('faktura', withValues(issue)) }}
										</li>
									</ul>
								</div>
							</td>
							<td class="backup__nowrap backup__muted">
								{{ formatTime(b.mtime) }}
							</td>
							<td class="backup__nowrap backup__muted">
								{{ formatSize(b.size) }}
							</td>
							<td class="backup__nowrap">
								<NcButton variant="tertiary" :disabled="!!verifying[b.fileId]" @click="verify(b)">
									{{ verifying[b.fileId] ? t('faktura', 'Checking') : t('faktura', 'Check') }}
								</NcButton>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</template>
		<RestoreBackup />
	</section>
</template>

<script setup>
import { mdiDownload, mdiFolderArrowDownOutline } from '@mdi/js'
import { showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import EntityForm from '../components/EntityForm.vue'
import RestoreBackup from './RestoreBackup.vue'
import { api, errorText, hasFieldErrors, withValues } from '../api.js'
import { backupFields, formatSize, verifySummary } from './backup.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	canEdit: { type: Boolean, default: false },
})

const data = ref(null)
const form = ref({})
const errors = ref({})
const message = ref(null)
const busy = ref(false)
const running = ref(false)
const checks = ref({})
const verifying = ref({})

const fields = computed(() => backupFields(data.value?.defaultFolder ?? ''))
const downloadUrl = computed(() => api.backup.downloadUrl(props.companyId))

onMounted(async () => {
	if (!props.canEdit) {
		return
	}
	try {
		show(await api.backup.get(props.companyId))
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
	}
})

/** @param {object} view settings, state and backups from the server */
function show(view) {
	data.value = view
	form.value = { ...view.settings }
}

/**
 * @param {number|null} seconds unix time
 * @return {string}
 */
function formatTime(seconds) {
	return seconds ? new Date(seconds * 1000).toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' }) : ''
}

/**
 * @param {number} fileId Nextcloud file id
 * @return {string} link that opens the file in Files
 */
function fileUrl(fileId) {
	return generateUrl('/f/{fileId}', { fileId })
}

async function save() {
	busy.value = true
	errors.value = {}
	message.value = null
	try {
		show(await api.backup.save(props.companyId, form.value))
		showSuccess(t('faktura', 'Backup settings saved'))
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = { type: 'error', text: hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e) }
	} finally {
		busy.value = false
	}
}

async function runNow() {
	busy.value = true
	running.value = true
	message.value = null
	try {
		const result = await api.backup.run(props.companyId)
		show(result)
		message.value = result.ok
			? { type: 'success', text: t('faktura', 'Backup stored: {file}', { file: result.state.lastFile }) }
			: { type: 'error', text: t('faktura', 'The backup failed.'), detail: t('faktura', withValues(result.state.lastError ?? '')) }
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
	} finally {
		busy.value = false
		running.value = false
	}
}

/** @param {object} backup stored backup */
async function verify(backup) {
	verifying.value = { ...verifying.value, [backup.fileId]: true }
	try {
		checks.value = { ...checks.value, [backup.fileId]: await api.backup.verify(props.companyId, backup.fileId) }
	} catch (e) {
		checks.value = { ...checks.value, [backup.fileId]: { ok: false, errors: [errorText(e)], warnings: [] } }
	} finally {
		verifying.value = { ...verifying.value, [backup.fileId]: false }
	}
}
</script>

<style scoped>
.backup {
	max-width: 900px;
}

.backup__hint {
	margin-bottom: 12px;
}

.backup__hint,
.backup__muted {
	color: var(--color-text-maxcontrast);
}

.backup__form {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin-top: 8px;
}

.backup__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}

.backup__status,
.backup__stored {
	margin-top: 24px;
}

.backup__status h4,
.backup__stored h4 {
	font-weight: bold;
	margin-bottom: 8px;
}

.backup__error {
	color: var(--color-error-text);
}

.backup__warning {
	color: var(--color-warning-text);
}

.backup__ok {
	color: var(--color-success-text);
}

.backup__issues {
	margin: 4px 0 0 20px;
	list-style: disc;
}

.backup__table {
	width: 100%;
	border-collapse: collapse;
}

.backup__table td {
	padding: 6px 8px 6px 0;
	border-top: 1px solid var(--color-border);
	vertical-align: top;
}

.backup__nowrap {
	white-space: nowrap;
}
</style>
