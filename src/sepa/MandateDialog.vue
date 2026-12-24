<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="mandate ? t('faktura', 'Edit mandate') : t('faktura', 'New SEPA mandate')"
		:input="[form, customer?.id]"
		:busy="busy"
		size="normal"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<form class="mandate" @submit.prevent="save">
			<NcNoteCard
				v-if="error"
				v-reveal="error"
				type="error"
				:text="error" />
			<NcNoteCard v-if="locked" type="info">
				{{ t('faktura', 'This mandate was already used for a direct debit. The signature date can no longer be changed. A new IBAN or mandate reference is reported to the banks with the next collection (mandate amendment).') }}
			</NcNoteCard>
			<NcNoteCard v-if="mandate?.amendedFromReference" type="warning">
				{{ t('faktura', 'Changed mandate reference, reported with the next collection. Previous reference: {reference}', { reference: mandate.amendedFromReference }) }}
			</NcNoteCard>
			<NcNoteCard v-if="mandate?.amendedFromCreditorId" type="warning">
				{{ t('faktura', 'Changed creditor ID, reported with the next collection. Previous creditor ID: {id}', { id: mandate.amendedFromCreditorId }) }}
			</NcNoteCard>
			<NcNoteCard v-if="mandate?.amendedFromIban" type="warning">
				{{ t('faktura', 'Changed account, reported with the next collection. Previous IBAN: {iban}', { iban: formatIban(mandate.amendedFromIban) }) }}
			</NcNoteCard>
			<NcSelect
				v-model="customer"
				:inputLabel="t('faktura', 'Customer')"
				:options="customers"
				:disabled="!!mandate"
				:loading="searching"
				:filterable="false"
				label="name"
				@search="search"
				@update:modelValue="onCustomer" />
			<p v-if="fields.customerId" class="mandate__error">
				{{ t('faktura', fields.customerId) }}
			</p>
			<NcSelect
				v-if="customerAccounts.length"
				v-model="selectedAccount"
				:inputLabel="t('faktura', 'Account of the customer')"
				:options="accountOptions"
				:clearable="false"
				label="label" />
			<NcTextField
				v-model="form.debtorName"
				:label="t('faktura', 'Account holder')"
				:error="!!fields.debtorName"
				:helperText="fields.debtorName ? t('faktura', fields.debtorName) : ''" />
			<NcTextField
				v-model="form.debtorIban"
				label="IBAN"
				:error="!!fields.debtorIban"
				:helperText="fields.debtorIban ? t('faktura', fields.debtorIban) : ''" />
			<NcTextField
				v-model="form.debtorBic"
				:label="t('faktura', 'BIC (optional)')"
				:error="!!fields.debtorBic"
				:helperText="fields.debtorBic ? t('faktura', fields.debtorBic) : t('faktura', 'Only needed for accounts outside the EEA')" />
			<NcCheckboxRadioSwitch v-if="customer && newAccount" v-model="saveAccount">
				{{ t('faktura', 'Save this account at the customer') }}
			</NcCheckboxRadioSwitch>
			<NcTextField
				v-model="form.mandateReference"
				:label="t('faktura', 'Mandate reference')"
				:error="!!fields.mandateReference"
				:helperText="fields.mandateReference ? t('faktura', fields.mandateReference) : t('faktura', 'Leave empty to use the customer number')" />
			<NcTextField
				v-model="form.signedOn"
				type="date"
				:label="t('faktura', 'Signed on')"
				:disabled="locked"
				:error="!!fields.signedOn"
				:helperText="fields.signedOn ? t('faktura', fields.signedOn) : ''" />
			<NcSelect
				v-model="form.mandateType"
				:inputLabel="t('faktura', 'Mandate type')"
				:options="typeOptions"
				:reduce="(o) => o.value"
				:disabled="locked"
				:clearable="false" />
			<NcSelect
				v-model="form.scheme"
				:inputLabel="t('faktura', 'Scheme')"
				:options="schemeOptions"
				:reduce="(o) => o.value"
				:disabled="locked"
				:clearable="false" />
			<p v-if="fields.scheme" class="mandate__error">
				{{ t('faktura', fields.scheme) }}
			</p>
		</form>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, onMounted, reactive, ref } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText } from '../api.js'
import { localToday } from '../documents.js'
import { vReveal } from '../reveal.js'
import { formatIban } from '../sepa.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** mandate to edit, null for a new one */
	mandate: { type: Object, default: null },
})
const emit = defineEmits(['close', 'saved'])

const typeOptions = [
	{ value: 'recurring', label: t('faktura', 'Recurring mandate') },
	{ value: 'one_off', label: t('faktura', 'One-off') },
]
const schemeOptions = [
	{ value: 'CORE', label: t('faktura', 'SEPA Core (consumers and businesses)') },
	{ value: 'B2B', label: t('faktura', 'SEPA B2B (businesses only)') },
]

const locked = computed(() => !!props.mandate?.used)
const customers = ref([])
const customer = ref(null)
const searching = ref(false)
const busy = ref(false)
const error = ref('')
const fields = ref({})
const form = reactive({
	debtorName: props.mandate?.debtorName ?? '',
	debtorIban: formatIban(props.mandate?.debtorIban ?? ''),
	debtorBic: props.mandate?.debtorBic ?? '',
	mandateReference: props.mandate?.mandateReference ?? '',
	signedOn: props.mandate?.signedOn ?? localToday(),
	mandateType: props.mandate?.mandateType ?? 'recurring',
	scheme: props.mandate?.scheme ?? 'CORE',
})

let requestId = 0
async function search(query) {
	const id = ++requestId
	searching.value = true
	const found = await api.customers.list(props.companyId, query || undefined).catch(() => [])
	if (id === requestId) {
		customers.value = found
		searching.value = false
	}
}

onMounted(async () => {
	if (props.mandate) {
		customer.value = { id: props.mandate.customerId, name: props.mandate.customerName ?? '' }
		// the full customer, for its saved accounts
		try {
			const all = await api.customers.list(props.companyId, undefined, true)
			customer.value = all.find((c) => c.id === props.mandate.customerId) ?? customer.value
		} catch {
			// accounts are only a shortcut
		}
	} else {
		await search('')
	}
})

/** Accounts saved at the customer */
const customerAccounts = computed(() => customer.value?.bankAccounts ?? [])
const normalizedIban = computed(() => form.debtorIban.replace(/\s+/g, '').toUpperCase())
const OTHER = { value: '', label: t('faktura', 'Other account') }
const accountOptions = computed(() => [
	...customerAccounts.value.map((a) => ({ value: a.iban, label: [formatIban(a.iban), a.holder].filter(Boolean).join(' · '), account: a })),
	OTHER,
])
const selectedAccount = computed({
	get: () => accountOptions.value.find((o) => o.value && o.value === normalizedIban.value) ?? OTHER,
	set: (option) => useAccount(option?.account ?? null),
})
/** The IBAN typed is not one of the customer's accounts yet */
const newAccount = computed(() => normalizedIban.value.length >= 15 && !customerAccounts.value.some((a) => a.iban === normalizedIban.value))
const saveAccount = ref(true)

/** @param {object|null} account saved account, null for another one */
function useAccount(account) {
	form.debtorName = account?.holder || customer.value?.name || form.debtorName
	form.debtorIban = account ? formatIban(account.iban) : ''
	form.debtorBic = account?.bic ?? ''
}

let chosen = null
function onCustomer(c) {
	if (c && chosen && c.id !== chosen.id) {
		// Name and account of the first customer must not end up in the mandate of the second
		useAccount(c.bankAccounts?.[0] ?? null)
	}
	if (c && !form.debtorName) {
		form.debtorName = c.name
	}
	if (c?.bankAccounts?.length && !form.debtorIban) {
		useAccount(c.bankAccounts[0])
	}
	chosen = c ?? chosen
	if (c?.kind === 'consumer') {
		form.scheme = 'CORE'
	}
}

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: t('faktura', 'Save'),
		variant: 'primary',
		disabled: busy.value || !customer.value,
		callback: () => {
			save()
			return false
		},
	},
])

async function save() {
	busy.value = true
	error.value = ''
	fields.value = {}
	const data = { ...form, customerId: customer.value?.id, saveAccount: newAccount.value && saveAccount.value }
	try {
		const saved = props.mandate
			? await api.sepa.updateMandate(props.companyId, props.mandate.id, data)
			: await api.sepa.createMandate(props.companyId, data)
		emit('saved', saved)
	} catch (e) {
		fields.value = e.fields ?? {}
		error.value = Object.keys(fields.value).length ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.mandate {
	/* room for the floating label of a first input; the dialog content clips at its top edge */
	padding-top: 8px;
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding-bottom: 8px;
}

.mandate__error {
	color: var(--color-error-text, var(--color-error));
	margin: 0;
}
</style>
