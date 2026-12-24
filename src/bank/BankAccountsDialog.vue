<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="t('faktura', 'Bank accounts')"
		:input="unsaved"
		size="large"
		:buttons="[{ label: t('faktura', 'Close'), variant: 'tertiary', callback: () => $emit('close') }]"
		@update:open="(open) => { if (!open) $emit('close') }">
		<div class="accounts">
			<p class="fk-dialog__intro">
				{{ t('faktura', 'Statements are assigned to an account by the IBAN in the file (CAMT) or by your choice when importing. Each account keeps its own CSV column assignment. The G/L account is used in the accounting export instead of the default bank account.') }}
			</p>
			<NcNoteCard
				v-if="error"
				v-reveal="error"
				type="error"
				:text="error" />
			<div v-if="!rows.length" class="fk-dialog__empty">
				{{ t('faktura', 'No bank account yet. Add the accounts whose statements you import.') }}
				<NcButton v-if="owner" variant="primary" @click="add">
					<template #icon>
						<NcIconSvgWrapper :path="mdiPlus" />
					</template>
					{{ t('faktura', 'Add bank account') }}
				</NcButton>
			</div>
			<div
				v-for="row in rows"
				:key="row.key"
				class="accounts__row fk-dialog__panel"
				:class="{ 'accounts__row--archived': row.archived }">
				<NcTextField
					v-model="row.name"
					:label="t('faktura', 'Name')"
					:disabled="!owner"
					:error="!!row.errors.name"
					:helperText="row.errors.name ? t('faktura', row.errors.name) : ''" />
				<NcTextField
					v-model="row.iban"
					:label="t('faktura', 'IBAN')"
					:disabled="!owner"
					:error="!!row.errors.iban"
					:helperText="row.errors.iban ? t('faktura', row.errors.iban) : ''" />
				<NcTextField
					v-model="row.bic"
					:label="t('faktura', 'BIC')"
					:disabled="!owner"
					:error="!!row.errors.bic"
					:helperText="row.errors.bic ? t('faktura', row.errors.bic) : ''" />
				<NcTextField
					v-model="row.ledgerAccount"
					:label="t('faktura', 'G/L account')"
					inputmode="numeric"
					:disabled="!owner"
					:error="!!row.errors.ledgerAccount"
					:helperText="row.errors.ledgerAccount ? t('faktura', row.errors.ledgerAccount) : ''" />
				<NcCheckboxRadioSwitch v-if="row.id" v-model="row.archived" :disabled="!owner">
					{{ t('faktura', 'Archived') }}
				</NcCheckboxRadioSwitch>
				<span v-else />
				<NcButton
					v-if="owner"
					variant="secondary"
					:disabled="row.saving"
					@click="save(row)">
					{{ t('faktura', 'Save') }}
				</NcButton>
			</div>
			<NcButton
				v-if="owner && rows.length"
				variant="secondary"
				class="accounts__add"
				@click="add">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
				{{ t('faktura', 'Add bank account') }}
			</NcButton>
		</div>
	</AppDialog>
</template>

<script setup>
import { mdiPlus } from '@mdi/js'
import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText, hasFieldErrors } from '../api.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	accounts: { type: Array, required: true },
	/** only owners change accounts */
	owner: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'changed'])

let next = 0
/** @param {object} a account from the API */
function toRow(a) {
	const row = { key: 'k' + next++, id: a.id ?? null, name: a.name ?? '', iban: a.iban ?? '', bic: a.bic ?? '', ledgerAccount: a.ledgerAccount ?? '', archived: !!a.archived, errors: {}, saving: false }
	return { ...row, savedJson: JSON.stringify(rowData(row)) }
}

/**
 * @param {object} row edited account
 * @param row.name
 * @param row.iban
 * @param row.bic
 * @param row.ledgerAccount
 * @param row.archived
 */
function rowData({ name, iban, bic, ledgerAccount, archived }) {
	return { name, iban, bic, ledgerAccount, archived }
}
const rows = ref(props.accounts.map(toRow))
const error = ref('')
const unsaved = computed(() => rows.value.some((row) => JSON.stringify(rowData(row)) !== row.savedJson))

function add() {
	rows.value.push(toRow({}))
}

/** @param {object} row edited account */
async function save(row) {
	row.saving = true
	row.errors = {}
	error.value = ''
	const data = rowData(row)
	try {
		const saved = row.id
			? await api.bank.updateAccount(props.companyId, row.id, data)
			: await api.bank.createAccount(props.companyId, data)
		Object.assign(row, toRow(saved), { key: row.key })
		showSuccess(t('faktura', 'Bank account saved'))
		emit('changed')
	} catch (e) {
		row.errors = e.fields ?? {}
		if (!hasFieldErrors(e)) {
			error.value = errorText(e)
		}
	} finally {
		row.saving = false
	}
}
</script>

<style scoped>
.accounts {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.accounts__row.fk-dialog__panel {
	margin: 0;
}

.accounts__add {
	align-self: flex-start;
}

.accounts__row {
	display: grid;
	grid-template-columns: 1.2fr 1.6fr 1fr 0.8fr auto auto;
	gap: 8px;
	align-items: end;
}

.accounts__row--archived {
	opacity: 0.6;
}

@media (max-width: 800px) {
	.accounts__row {
		grid-template-columns: 1fr 1fr;
	}
}
</style>
