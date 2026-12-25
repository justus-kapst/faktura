<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Record or edit VAT paid to the tax office, or a refund. -->
<template>
	<AppDialog
		:name="payment ? t('faktura', 'Edit VAT payment') : t('faktura', 'Record VAT payment')"
		:input="form"
		:busy="saving"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<NcNoteCard
			v-if="message"
			v-reveal="message"
			type="error"
			:text="message" />
		<div class="vat-payment__grid">
			<NcSelect
				v-model="form.refund"
				:inputLabel="t('faktura', 'Type')"
				:options="kinds"
				:reduce="(o) => o.value"
				:clearable="false" />
			<NcTextField
				v-model="form.paidOn"
				type="date"
				:label="form.refund ? t('faktura', 'Received on') : t('faktura', 'Paid on')"
				:error="!!errors.paidOn"
				:helperText="errors.paidOn ? t('faktura', errors.paidOn) : ''" />
			<NcSelect
				v-model="form.period"
				:inputLabel="t('faktura', 'For the VAT return of')"
				:options="periods"
				:reduce="(o) => o.value"
				:clearable="false" />
			<NcSelect
				v-model="form.vatYear"
				:inputLabel="t('faktura', 'Year')"
				:options="years"
				:clearable="false" />
			<AmountField
				v-model="form.amount"
				:currency="currency"
				:label="t('faktura', 'Amount')"
				:error="errors.amount ?? ''"
				:hint="t('faktura', 'Without interest and late charges')" />
			<NcTextField
				v-model="form.note"
				:label="t('faktura', 'Note')"
				:error="!!errors.note"
				:helperText="errors.note ? t('faktura', errors.note) : ''" />
		</div>
		<p v-if="errors.period" class="vat-payment__error">
			{{ t('faktura', 'Please choose the VAT return the payment belongs to.') }}
		</p>
		<div v-if="askYear" class="fk-dialog__panel">
			<p>
				{{ t('faktura', 'In which year does this payment count in the cash-basis summary?') }}
			</p>
			<NcCheckboxRadioSwitch
				v-for="y in [form.vatYear, form.vatYear + 1]"
				:key="y"
				v-model="countYear"
				type="radio"
				name="vat-payment-year"
				:value="String(y)">
				{{ y }}
			</NcCheckboxRadioSwitch>
			<p class="vat-payment__hint">
				{{ t('faktura', 'It counts in the old year if it was both due and paid by 10 January, even if that is a Saturday or Sunday (§ 11 EStG). On 10 January the return for December or the 4th quarter is due, with a permanent extension (Dauerfristverlängerung) the one for November. If the tax office collects by direct debit, the due date counts, even if the money is taken a few days later. If in doubt, please ask the tax office or a tax advisor.') }}
			</p>
			<p v-if="errors.countYear" class="vat-payment__error">
				{{ t('faktura', 'Please choose the year.') }}
			</p>
		</div>
	</AppDialog>
</template>

<script setup>
import { mdiTrashCanOutline } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed, nextTick, ref } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText } from '../api.js'
import { confirmAction } from '../confirm.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { parseAmount } from '../money.js'
import { vReveal } from '../reveal.js'
import { emptyVatPayment, mayCountInYearBefore, periodOptions, vatPaymentToForm } from './vatPayments.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** null for a new one */
	payment: { type: Object, default: null },
	/** preselected year of the VAT return */
	year: { type: Number, required: true },
	country: { type: String, required: true },
	currency: { type: String, default: 'EUR' },
})

const emit = defineEmits(['close', 'saved'])

const form = ref(props.payment ? vatPaymentToForm(props.payment) : emptyVatPayment(props.year))
const errors = ref({})
const message = ref('')
const saving = ref(false)

const kinds = [
	{ value: false, label: t('faktura', 'Paid to the tax office') },
	{ value: true, label: t('faktura', 'Refund from the tax office') },
]
const periods = periodOptions(props.country)
const thisYear = new Date().getFullYear()
const years = [...new Set([props.year, props.payment?.vatYear ?? props.year, ...Array.from({ length: 8 }, (_, i) => thisYear - i)])].sort((a, b) => b - a)

const askYear = computed(() => props.country === 'DE' && mayCountInYearBefore(form.value))
const countYear = computed({
	get: () => String(form.value.countYear ?? ''),
	set: (y) => { form.value.countYear = Number(y) },
})

const buttons = computed(() => [
	...(props.payment ? [{ label: t('faktura', 'Delete'), variant: 'error', callback: remove }] : []),
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{ label: t('faktura', 'Save'), variant: 'primary', disabled: saving.value, callback: save },
])

/** Saves; keeps the dialog open on errors */
async function save() {
	errors.value = {}
	message.value = ''
	// The same message once more counts as a new one and is scrolled to
	await nextTick()
	const amount = parseAmount(form.value.amount)
	if (amount === null) {
		errors.value = { amount: String(form.value.amount).trim() === '' ? 'Required' : 'Invalid number' }
		message.value = t('faktura', 'Please check the highlighted fields.')
		return false
	}
	saving.value = true
	try {
		const data = { ...form.value, amount }
		if (!askYear.value) {
			// Without an effect on the profit the year of the payment is as good as any
			data.countYear = Number(form.value.paidOn.slice(0, 4)) || null
		}
		const saved = props.payment
			? await api.vatPayments.update(props.companyId, props.payment.id, data)
			: await api.vatPayments.create(props.companyId, data)
		emit('saved', saved)
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = Object.keys(errors.value).length ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
	} finally {
		saving.value = false
	}
	return false
}

/** Deletes the payment */
async function remove() {
	if (!await confirmAction({
		title: t('faktura', 'Delete VAT payment?'),
		subject: { name: `${formatDate(props.payment.paidOn)} · ${formatMoney(Math.abs(props.payment.amount), props.currency)}` },
		action: t('faktura', 'Delete'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return false
	}
	try {
		await api.vatPayments.remove(props.companyId, props.payment.id)
		emit('saved', null)
	} catch (e) {
		message.value = errorText(e)
	}
	return false
}
</script>

<style scoped>
.vat-payment__grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr));
	gap: 12px 16px;
	margin-top: 8px;
}

.vat-payment__grid > * {
	margin: 0 !important;
}

.vat-payment__hint {
	margin-top: 8px;
	color: var(--color-text-maxcontrast);
}

.vat-payment__error {
	margin-top: 8px;
	color: var(--color-text-error, var(--color-error));
}
</style>
