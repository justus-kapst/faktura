<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Licence plate a cost belongs to, chosen from the vehicles of the company.
  A plate that is not in the list yet can be typed and is added to it.
-->
<template>
	<div class="vehicle-select">
		<NcSelect
			:modelValue="selected"
			:inputLabel="t('faktura', 'Vehicle (licence plate)')"
			:options="options"
			label="label"
			:placeholder="t('faktura', 'Choose or type a new one')"
			:disabled="disabled"
			:loading="adding"
			taggable
			:createOption="(text) => ({ plate: text, label: text, isNew: true })"
			:filterBy="matches"
			@update:modelValue="choose">
			<template #option="option">
				{{ option.isNew ? t('faktura', 'Add vehicle "{plate}"', { plate: option.plate }, undefined, { escape: false }) : option.label }}
			</template>
			<template #no-options>
				{{ onlyArchived ? t('faktura', 'There are only archived vehicles. Type a licence plate to add another one.') : t('faktura', 'No vehicles yet. Type a licence plate to add one.') }}
			</template>
		</NcSelect>
		<p v-if="problem || error" class="vehicle-select__error">
			{{ t('faktura', problem || error) }}
		</p>
		<p v-else-if="wanted && !modelValue && !disabled" class="vehicle-select__hint">
			{{ t('faktura', 'Without a vehicle, the costs cannot be told apart later, e.g. for a driver\'s logbook.') }}
		</p>
	</div>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { api, errorText, hasFieldErrors } from '../api.js'
import { plateKey, samePlate, vehicleLabel } from '../vehicles.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** licence plate or null */
	modelValue: { type: String, default: null },
	/** whether the cost should have a vehicle: shows a hint while there is none */
	wanted: { type: Boolean, default: false },
	disabled: { type: Boolean, default: false },
	/** message of the server for this field */
	error: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue', 'busy'])

const vehicles = ref([])
const onlyArchived = ref(false)
const adding = ref(false)
const problem = ref('')

const options = computed(() => vehicles.value.map((v) => ({ plate: v.plate, label: vehicleLabel(v) })))
/** A plate that is not offered any more (archived) is still shown */
const selected = computed(() => props.modelValue
	? options.value.find((o) => o.plate === props.modelValue) ?? { plate: props.modelValue, label: props.modelValue }
	: null)

/**
 * @param {object} option vehicle offered
 * @param {string} label its text
 * @param {string} search typed text; "bab123" finds "B-AB 123"
 */
function matches(option, label, search) {
	return (label ?? '').toLowerCase().includes(search.toLowerCase()) || plateKey(option.plate ?? '').includes(plateKey(search) || ' ')
}

/** @param {object|null} option chosen vehicle, or a typed plate */
async function choose(option) {
	problem.value = ''
	const known = option?.isNew ? vehicles.value.find((v) => samePlate(v.plate, option.plate)) : option
	if (known || !option) {
		emit('update:modelValue', known?.plate ?? null)
		return
	}
	adding.value = true
	emit('busy', true)
	try {
		const vehicle = await api.vehicles.create(props.companyId, { plate: option.plate })
		vehicles.value.push(vehicle)
		emit('update:modelValue', vehicle.plate)
	} catch (e) {
		problem.value = hasFieldErrors(e) ? Object.values(e.fields)[0] : errorText(e)
	} finally {
		adding.value = false
		emit('busy', false)
	}
}

// Afterwards nothing is emitted any more, and the form would stay locked
onBeforeUnmount(() => {
	if (adding.value) {
		emit('busy', false)
	}
})

onMounted(async () => {
	try {
		const all = await api.vehicles.list(props.companyId, undefined, true)
		vehicles.value = all.filter((v) => !v.archived)
		onlyArchived.value = all.length > 0 && vehicles.value.length === 0
	} catch (e) {
		problem.value = errorText(e)
	}
})
</script>

<style scoped>
.vehicle-select :deep(.v-select) {
	width: 100%;
	min-width: 0;
	margin: 0;
}

.vehicle-select__hint {
	color: var(--color-text-maxcontrast);
}

.vehicle-select__error {
	color: var(--color-text-error, var(--color-error));
}
</style>
