<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Restore a backup ZIP from the user's files as a new company: choose the
  file, show what will happen, restore, switch to the new company.
-->
<template>
	<div class="restore-backup">
		<h3>{{ t('faktura', 'Restore from a backup') }}</h3>
		<p class="restore-backup__intro">
			{{ t('faktura', 'Already have a Faktura backup (ZIP)? Restore it as a new company with all customers, invoices, payments, expenses and files. Finalized invoices keep their number and content.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcButton :disabled="busy" @click="choose">
			{{ busy ? t('faktura', 'Checking the backup') : t('faktura', 'Choose backup file') }}
		</NcButton>

		<ConfirmDialog
			v-if="check"
			:name="t('faktura', 'Restore company?')"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { check = null } },
				{ label: t('faktura', 'Restore company'), variant: 'primary', disabled: restoring, callback: restore },
			]"
			@update:open="(open) => { if (!open) check = null }">
			<p class="fk-dialog__intro">
				{{ t('faktura', 'Backup of {company} from {date}', { company: check.company?.name ?? '', date: formatDateTime(check.createdAt) }) }}
			</p>
			<ul class="fk-dialog__facts">
				<li>{{ t('faktura', 'A new company is created; you become its owner. Existing companies stay as they are.') }}</li>
				<li>{{ n('faktura', '%n record is restored', '%n records are restored', check.rows) }}</li>
				<li>{{ n('faktura', '%n file goes to the folder "{folder}" in your files', '%n files go to the folder "{folder}" in your files', check.files, { folder: check.folder }) }}</li>
				<li v-if="check.recurring > 0">
					{{ n('faktura', '%n recurring invoice or fixed cost is paused until you turn it on again', '%n recurring invoices and fixed costs are paused until you turn them on again', check.recurring) }}
				</li>
				<li v-if="check.inboxSources > 0">
					{{ n('faktura', '%n receipt inbox source is switched off; enter its password again', '%n receipt inbox sources are switched off; enter their passwords again', check.inboxSources) }}
				</li>
				<li>{{ t('faktura', 'Passwords of the sender account are not in the backup and have to be entered again.') }}</li>
				<li v-if="check.missingUsers.length">
					{{ t('faktura', 'Members who do not exist in this Nextcloud are left out: {users}', { users: check.missingUsers.join(', ') }) }}
				</li>
			</ul>
			<NcNoteCard
				v-for="warning in check.warnings"
				:key="warning"
				type="warning"
				:text="t('faktura', withValues(warning))" />
		</ConfirmDialog>
	</div>
</template>

<script setup>
import { getFilePickerBuilder, showSuccess, showWarning } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import { api, errorText, withValues } from '../api.js'
import { loadCompanies, selectCompany } from '../store.js'

const emit = defineEmits(['restored'])

const busy = ref(false)
const restoring = ref(false)
const error = ref(null)
const check = ref(null)
const path = ref(null)

/**
 * @param {string|null} value ISO time of the backup
 */
function formatDateTime(value) {
	return value ? new Date(value).toLocaleString() : ''
}

/** Lets the user pick the ZIP and checks it */
async function choose() {
	let picked
	try {
		picked = await getFilePickerBuilder(t('faktura', 'Choose backup file'))
			.setMultiSelect(false)
			.setMimeTypeFilter(['application/zip', 'application/x-zip-compressed'])
			.addButton({ label: t('faktura', 'Check backup'), variant: 'primary', callback: () => {} })
			.build()
			.pick()
	} catch {
		// closed without choosing
		return
	}
	error.value = null
	busy.value = true
	try {
		const result = await api.restore.check(picked)
		if (!result.ok) {
			error.value = t('faktura', 'This file is no intact Faktura backup: {errors}', { errors: result.errors.join('; ') })
			return
		}
		path.value = picked
		check.value = result
	} catch (e) {
		error.value = e.fields?.file ? t('faktura', e.fields.file) : errorText(e)
	} finally {
		busy.value = false
	}
}

/** Restores the checked backup and switches to the new company */
async function restore() {
	restoring.value = true
	try {
		const result = await api.restore.run(path.value)
		check.value = null
		await loadCompanies()
		await selectCompany(result.companyId)
		showSuccess(t('faktura', 'Company "{name}" restored', { name: result.name }))
		for (const warning of result.warnings) {
			showWarning(t('faktura', withValues(warning)))
		}
		emit('restored', result)
	} catch (e) {
		check.value = null
		error.value = e.fields?.file ? t('faktura', e.fields.file) : errorText(e)
	} finally {
		restoring.value = false
	}
}
</script>

<style scoped>
.restore-backup {
	margin-top: 40px;
	padding-top: 24px;
	border-top: 1px solid var(--color-border);
	max-width: 720px;
}

.restore-backup__intro {
	color: var(--color-text-maxcontrast);
	margin: 4px 0 12px;
}
</style>
