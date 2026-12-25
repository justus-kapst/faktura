<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Adds the payment to an expense that was booked before it was paid. -->
<template>
	<AppDialog
		:name="t('faktura', 'Record payment')"
		:input="form"
		:busy="saving"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<NcNoteCard
			v-if="message"
			v-reveal="message"
			type="error"
			:text="message" />
		<p>
			{{ t('faktura', '{supplier}, {amount}', { supplier: expense.supplierName, amount: formatMoney(expense.grossTotal, currency) }, undefined, { escape: false }) }}
			<template v-if="expense.dueOn">
				· {{ t('faktura', 'due on {date}', { date: formatDate(expense.dueOn) }) }}
			</template>
		</p>
		<p class="pay__hint">
			{{ t('faktura', 'If the bank statement is imported, the payment can also be recorded there: assign the debit to this expense.') }}
		</p>
		<div class="pay__grid">
			<NcTextField
				v-model="form.paidOn"
				type="date"
				:max="localToday()"
				:label="t('faktura', 'Paid on')"
				:error="!!errors.paidOn"
				:helperText="errors.paidOn ? t('faktura', errors.paidOn) : ''" />
			<NcSelect
				v-model="form.paymentMethod"
				:inputLabel="t('faktura', 'Payment method')"
				:options="paymentMethodOptions()"
				:reduce="(o) => o.value"
				:clearable="false" />
			<AmountField
				v-model="form.amount"
				:currency="currency"
				:label="t('faktura', 'Amount paid')"
				:error="errors.amount ?? ''" />
		</div>
		<NcCheckboxRadioSwitch v-if="rest > 0" v-model="form.discount">
			{{ t('faktura', 'The supplier granted {amount} cash discount', { amount: formatMoney(rest, currency) }) }}
		</NcCheckboxRadioSwitch>
		<p v-if="rest > 0" class="pay__hint">
			{{ t('faktura', 'The cash discount is booked as an expense of its own with a negative amount; it lowers the expense and the input tax. Part payments cannot be recorded: enter the payment when everything is paid.') }}
		</p>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, nextTick, ref } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText, hasFieldErrors } from '../api.js'
import { formatDate, localToday } from '../documents.js'
import { formatMoney, paymentMethodOptions } from '../dunning.js'
import { inputDecimal } from '../format.js'
import { amountCents, centsToDecimal, parseAmount } from '../money.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	expense: { type: Object, required: true },
	currency: { type: String, default: 'EUR' },
})
/** "saved": the expense as the server returns it */
const emit = defineEmits(['close', 'saved'])

const form = ref({ paidOn: localToday(), paymentMethod: 'transfer', amount: inputDecimal(centsToDecimal(props.expense.grossTotal)), discount: false })
const errors = ref({})
const message = ref('')
const saving = ref(false)

/** Less than the invoice, in cents */
const rest = computed(() => {
	const cents = amountCents(form.value.amount)
	return cents !== null && cents > 0 ? props.expense.grossTotal - cents : 0
})

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{ label: t('faktura', 'Record payment'), variant: 'primary', disabled: saving.value, callback: save },
])

/** Saves; keeps the dialog open on errors */
async function save() {
	if (saving.value) {
		return false
	}
	errors.value = {}
	message.value = ''
	await nextTick()
	const amount = parseAmount(form.value.amount)
	if (amount === null) {
		errors.value = { amount: String(form.value.amount).trim() === '' ? 'Required' : 'Invalid number' }
		return false
	}
	saving.value = true
	try {
		emit('saved', await api.expenses.pay(props.companyId, props.expense.id, { ...form.value, amount }))
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
	} finally {
		saving.value = false
	}
	return false
}
</script>

<style scoped>
.pay__grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(270px, 100%), 1fr));
	gap: 12px;
	align-items: start;
	margin: 12px 0;
}

.pay__hint {
	color: var(--color-text-maxcontrast);
}
</style>
