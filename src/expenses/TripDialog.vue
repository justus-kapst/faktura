<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="t('faktura', 'Add business trip')"
		:input="form"
		:busy="busy"
		size="normal"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<form class="trip" @submit.prevent="calculate">
			<NcNoteCard
				v-if="error"
				v-reveal="error"
				type="error"
				:text="error" />
			<div class="trip__row">
				<NcTextField
					v-model="form.start"
					type="datetime-local"
					:label="t('faktura', 'Departure')"
					:error="!!errors.start" />
				<NcTextField
					v-model="form.end"
					type="datetime-local"
					:label="t('faktura', 'Return')"
					:error="!!errors.end" />
			</div>
			<NcTextField v-model="form.route" :label="t('faktura', 'Route')" :helperText="t('faktura', 'e.g. Vienna – Linz – Vienna')" />
			<NcTextField v-model="form.purpose" :label="t('faktura', 'Purpose')" />
			<NcTextField
				v-model="form.km"
				inputmode="numeric"
				:label="t('faktura', 'Kilometres by private car')"
				:error="!!errors.km"
				:helperText="errors.km ? t('faktura', errors.km) : t('faktura', 'Leave at 0 if the vehicle belongs to the business; its costs are booked as vehicle expenses.')" />
			<NcNoteCard type="warning">
				{{ t('faktura', 'Flat rates as known to Faktura for the trip date; please check that they apply to you.') }}
			</NcNoteCard>
		</form>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText } from '../api.js'
import { localToday } from '../documents.js'
import { parseDecimal } from '../money.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	companyId: { type: Number, required: true },
})
const emit = defineEmits(['close', 'add'])

const today = localToday()
const form = ref({ start: today + 'T08:00', end: today + 'T17:00', route: '', purpose: '', km: '0' })
const errors = ref({})
const error = ref('')
const busy = ref(false)

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{ label: t('faktura', 'Add to expense'), variant: 'primary', disabled: busy.value, callback: () => {
		calculate()
		return false
	} },
])

async function calculate() {
	errors.value = {}
	error.value = ''
	const km = parseDecimal(String(form.value.km).trim() || '0')
	if (!/^\d+$/.test(km ?? '')) {
		errors.value = { km: 'Please enter whole kilometres, for example 120.' }
		return
	}
	busy.value = true
	try {
		const result = await api.expenses.travelAllowance(props.companyId, { ...form.value, km: Number(km) })
		if (result.lines.length === 0) {
			error.value = t('faktura', 'No allowance for this trip (too short and no kilometres).')
			return
		}
		emit('add', { lines: result.lines, date: form.value.end.slice(0, 10), note: result.note })
	} catch (e) {
		errors.value = e.fields ?? {}
		error.value = errorText(e)
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.trip {
	/* room for the floating label of a first input; the dialog content clips at its top edge */
	padding-top: 8px;
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 12px;
}

.trip__row {
	display: flex;
	gap: 12px;
	flex-wrap: wrap;
}

.trip__row > * {
	flex: 1 1 200px;
}
</style>
