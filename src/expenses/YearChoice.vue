<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Year in which a payment around the turn of the year counts, saved at once. -->
<template>
	<NcSelect
		class="year-choice"
		:modelValue="choice.countYear"
		:inputLabel="t('faktura', 'Counts in the year')"
		:options="options"
		:reduce="(o) => o.value"
		:placeholder="t('faktura', 'Not chosen, {year} so far', { year: choice.paidYear })"
		:disabled="saving || disabled"
		@update:modelValue="save" />
</template>

<script setup>
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { api, errorText } from '../api.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	expenseId: { type: Number, required: true },
	/** {paidYear, otherYear, countYear, suggestedYear} from the server */
	choice: { type: Object, required: true },
	disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['saved'])

const saving = ref(false)
const options = computed(() => [props.choice.paidYear, props.choice.otherYear].sort().map((year) => ({
	value: year,
	label: year === props.choice.suggestedYear ? t('faktura', '{year} (due in this year)', { year }) : String(year),
})))

/** @param {number|null} year null goes back to the year of the payment, not chosen */
async function save(year) {
	saving.value = true
	try {
		emit('saved', await api.expenses.setYear(props.companyId, props.expenseId, year ?? null))
	} catch (e) {
		showError(errorText(e))
	} finally {
		saving.value = false
	}
}
</script>

<style scoped>
.year-choice {
	min-width: min(280px, 100%);
}
</style>
