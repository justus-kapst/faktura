<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog :name="t('faktura', 'Connect a bank')" :input="!!institution && !busy" @update:open="(open) => !open && $emit('close')">
		<p class="fk-dialog__intro">
			{{ t('faktura', 'You log in at your bank and confirm which accounts Faktura may read. Afterwards the bank sends you back here.') }}
		</p>
		<div class="connect">
			<NcSelect
				v-model="country"
				:inputLabel="t('faktura', 'Country of the bank')"
				:options="countryOptions"
				:reduce="(o) => o.value"
				:clearable="false" />
			<p class="connect__muted">
				{{ t('faktura', 'Choose the country by the first two letters of the IBAN (DE… → Germany), even if your bank, like N26, is also listed in another country. Use the same country as when linking the account at Enable Banking.') }}
			</p>
			<NcSelect
				v-model="institution"
				:inputLabel="t('faktura', 'Bank')"
				:options="institutions"
				label="name"
				:loading="loading"
				:placeholder="t('faktura', 'Search the bank')"
				:clearable="false" />
			<NcSelect
				v-if="institution"
				v-model="psuType"
				:inputLabel="t('faktura', 'Kind of account')"
				:options="psuOptions"
				:reduce="(o) => o.value"
				:clearable="false" />
			<p v-if="institution" class="connect__muted">
				{{ t('faktura', 'Choose "Business account" for a business account and "Personal account" for a private one: the same usage type ("business" or "personal") as when linking the account at Enable Banking.') }}
			</p>
			<p v-if="institution" class="connect__muted">
				{{ n('faktura', 'The access lasts up to %n day; Faktura reminds you before it ends.', 'The access lasts up to %n days; Faktura reminds you before it ends.', Math.min(180, institution.maxConsentDays)) }}
				<template v-if="institution.beta">
					{{ t('faktura', 'Enable Banking marks this bank as beta.') }}
				</template>
			</p>
			<NcNoteCard
				v-if="error"
				v-reveal="error"
				type="error"
				:text="error" />
		</div>
		<template #actions>
			<NcButton variant="tertiary" @click="$emit('close')">
				{{ t('faktura', 'Cancel') }}
			</NcButton>
			<NcButton variant="primary" :disabled="!institution || busy" @click="start">
				{{ busy ? t('faktura', 'Opening the bank') : t('faktura', 'Continue to the bank') }}
			</NcButton>
		</template>
	</AppDialog>
</template>

<script setup>
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText } from '../api.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** country codes the server supports */
	countries: { type: Array, default: () => ['DE', 'AT'] },
	/** company country, preselected */
	defaultCountry: { type: String, default: 'DE' },
})

defineEmits(['close'])

const names = {
	AT: t('faktura', 'Austria'),
	DE: t('faktura', 'Germany'),
}
const countryOptions = computed(() => props.countries.map((c) => ({ value: c, label: names[c] ? `${names[c]} (${c})` : c })))
const country = ref(props.countries.includes(props.defaultCountry) ? props.defaultCountry : 'DE')
const institutions = ref([])
const institution = ref(null)
const psuType = ref('business')
const loading = ref(false)
const busy = ref(false)
const error = ref('')

const psuOptions = computed(() => [
	{ value: 'business', label: t('faktura', 'Business account') },
	{ value: 'personal', label: t('faktura', 'Personal account') },
].filter((o) => !institution.value || institution.value.psuTypes.length === 0 || institution.value.psuTypes.includes(o.value)))

onMounted(load)
watch(country, load)
watch(institution, () => {
	if (!psuOptions.value.some((o) => o.value === psuType.value)) {
		psuType.value = psuOptions.value[0]?.value ?? 'business'
	}
})

/** Loads the banks of the chosen country */
async function load() {
	loading.value = true
	error.value = ''
	institution.value = null
	try {
		institutions.value = await api.bankSync.institutions(props.companyId, country.value)
	} catch (e) {
		institutions.value = []
		error.value = errorText(e)
	} finally {
		loading.value = false
	}
}

/** Starts the authorization and leaves for the bank */
async function start() {
	busy.value = true
	error.value = ''
	try {
		const { url } = await api.bankSync.connect(props.companyId, institution.value.name, institution.value.country, psuType.value)
		window.location.href = url
	} catch (e) {
		error.value = errorText(e)
		busy.value = false
	}
}
</script>

<style scoped>
.connect {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.connect__muted {
	margin: -4px 0 0;
	color: var(--color-text-maxcontrast);
}
</style>
