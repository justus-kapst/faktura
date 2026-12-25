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
	/** An expense, or a payment received for a document */
	expenseId: { type: Number, default: null },
	paymentId: { type: Number, default: null },
	documentId: { type: Number, default: null },
	/** {paidYear, otherYear, countYear, suggestedYear} from the server; payments also byDueDate */
	choice: { type: Object, required: true },
	disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['saved'])

const saving = ref(false)
const options = computed(() => [props.choice.paidYear, props.choice.otherYear].sort().map((year) => ({
	value: year,
	label: year === props.choice.suggestedYear ? suggested(year) : String(year),
})))

/** @param {number} year that the facts Faktura knows speak for */
function suggested(year) {
	return props.choice.byDueDate === false ? t('faktura', '{year} (service in this year)', { year }) : t('faktura', '{year} (due in this year)', { year })
}

/** @param {number|null} year null goes back to the year of the payment, not chosen */
async function save(year) {
	saving.value = true
	try {
		emit('saved', props.paymentId === null
			? await api.expenses.setYear(props.companyId, props.expenseId, year ?? null)
			: await api.payments.setYear(props.companyId, props.documentId, props.paymentId, year ?? null))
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
