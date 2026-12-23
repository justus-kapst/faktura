<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Cash count (Kassensturz): total or notes and coins, compared with the cash book. -->
<template>
	<AppDialog
		:name="t('faktura', 'Cash count')"
		size="normal"
		:buttons="buttons"
		:open="true"
		@update:open="(open) => { if (!open) close() }">
		<form @submit.prevent="save">
			<DiscardDialog v-if="discarding" @discard="$emit('close')" @keep="discarding = false" />
			<NcNoteCard v-if="message" type="error" :text="message" />
			<div class="cash-count__grid">
				<NcTextField
					v-model="date"
					type="date"
					:label="t('faktura', 'Counted at the end of')"
					:error="!!errors.date"
					:helperText="errors.date ? t('faktura', errors.date) : ''"
					@update:modelValue="loadExpected" />
				<AmountField
					v-if="!detailed"
					v-model="counted"
					:currency="currency"
					:label="t('faktura', 'Counted amount')"
					:error="errors.counted ?? ''"
					@update:modelValue="delete errors.counted" />
			</div>
			<NcCheckboxRadioSwitch v-model="detailed">
				{{ t('faktura', 'Enter notes and coins') }}
			</NcCheckboxRadioSwitch>
			<div v-if="detailed" class="cash-count__pieces fk-dialog__panel">
				<NcTextField
					v-for="value in DENOMINATIONS"
					:key="value"
					v-model="pieces[value]"
					inputmode="numeric"
					:error="countedTotal({ [value]: pieces[value] }) === null"
					:label="pieceLabel(value)" />
			</div>
			<p v-if="errors.denominations" class="cash-count__error">
				{{ t('faktura', errors.denominations) }}
			</p>
			<dl class="cash-count__result fk-dialog__panel">
				<div>
					<dt>{{ t('faktura', 'Counted') }}</dt>
					<dd>{{ total === null ? '–' : formatMoney(total, currency) }}</dd>
				</div>
				<div>
					<dt>{{ t('faktura', 'According to the cash book') }}</dt>
					<dd>{{ expectedNow === null ? '–' : formatMoney(expectedNow, currency) }}</dd>
				</div>
				<div>
					<dt>{{ t('faktura', 'Difference') }}</dt>
					<dd :class="{ 'cash-count__difference': !!difference }">
						{{ difference === null ? '–' : formatMoney(difference, currency) }}
					</dd>
				</div>
			</dl>
			<template v-if="difference">
				<fieldset class="cash-count__book">
					<legend>{{ t('faktura', 'What to do with the difference?') }}</legend>
					<NcCheckboxRadioSwitch
						v-if="difference > 0"
						v-model="bookAs"
						type="radio"
						value="income"
						name="bookAs">
						{{ t('faktura', 'Book it as takings of the day') }}
					</NcCheckboxRadioSwitch>
					<div v-if="difference > 0 && bookAs === 'income'" class="cash-count__income">
						<NcSelect
							v-if="vatRates.length > 1"
							v-model="vatRate"
							:inputLabel="t('faktura', 'VAT rate')"
							:options="rateOptions"
							:reduce="(o) => o.value"
							:clearable="false"
							:searchable="false" />
						<p v-if="errors.vatRate" class="cash-count__error">
							{{ t('faktura', errors.vatRate) }}
						</p>
						<p v-if="vatRates.length > 1">
							{{ t('faktura', 'Takings with several VAT rates: record them with "Money in" instead, one amount per rate, and count afterwards.') }}
						</p>
						<p>{{ t('faktura', 'Only for sales to many unknown customers who all pay cash. Otherwise every sale has to be recorded on its own.') }}</p>
					</div>
					<NcCheckboxRadioSwitch
						v-model="bookAs"
						type="radio"
						value="none"
						name="bookAs">
						{{ t('faktura', 'Only record it and look for the missing entry') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="bookAs"
						type="radio"
						value="difference"
						name="bookAs">
						{{ t('faktura', 'Book it as cash difference (cause unknown)') }}
					</NcCheckboxRadioSwitch>
				</fieldset>
			</template>
			<NcTextField v-model="note" maxlength="255" :label="t('faktura', 'Note')" />
			<button
				type="submit"
				class="hidden-visually"
				tabindex="-1"
				aria-hidden="true" />
		</form>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import AppDialog from '../components/AppDialog.vue'
import DiscardDialog from '../components/DiscardDialog.vue'
import { answerLost, api, errorText, hasFieldErrors } from '../api.js'
import { formatMoney } from '../dunning.js'
import { formatDecimal } from '../format.js'
import { amountCents, centsToDecimal, parseAmount } from '../money.js'
import { countedTotal, DENOMINATIONS, requestIds } from './cashBook.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	currency: { type: String, required: true },
	/** proposed day "YYYY-MM-DD" */
	date: { type: String, required: true },
	/** VAT rates of the company, the usual one first */
	vatRates: { type: Array, required: true },
	/** balance of the cash book at the end of that day, in cents */
	expected: { type: Number, required: true },
})

const emit = defineEmits(['close', 'saved'])

const date = ref(props.date)
const expectedNow = ref(props.expected)
const counted = ref('')
const detailed = ref(false)
const pieces = ref({})
const bookAs = ref('none')
const vatRate = ref(props.vatRates[0])
const note = ref('')
const errors = ref({})
const message = ref('')
const saving = ref(false)

const requestId = requestIds()
const hasPieces = computed(() => Object.values(pieces.value).some((n) => String(n ?? '').trim() !== ''))

/** Counted cents, null while there is nothing valid */
const total = computed(() => {
	if (detailed.value) {
		return hasPieces.value ? countedTotal(pieces.value) : null
	}
	return amountCents(counted.value)
})
const difference = computed(() => total.value === null || expectedNow.value === null ? null : total.value - expectedNow.value)

const rateOptions = computed(() => props.vatRates.map((rate) => ({
	value: rate,
	label: rate === '0' ? t('faktura', 'without VAT') : formatDecimal(rate, 0) + ' %',
})))

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => close() },
	{ label: t('faktura', 'Record count'), variant: 'primary', disabled: saving.value, callback: save },
])

/** @param {number} value note or coin in cents */
function pieceLabel(value) {
	return value >= 100 ? value / 100 + ' ' + props.currency : value + ' Cent'
}

/** Balance of the cash book at the end of the chosen day */
async function loadExpected() {
	errors.value = {}
	const day = date.value
	expectedNow.value = null
	if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) {
		return
	}
	try {
		const month = await api.cashBook.month(props.companyId, day.slice(0, 7))
		if (day === date.value) {
			expectedNow.value = month.entries.filter((e) => e.date <= day).at(-1)?.balance ?? month.opening
		}
	} catch (e) {
		if (day === date.value) {
			errors.value = { date: e.fields?.month ?? errorText(e) }
		}
	}
}

const discarding = ref(false)

/** Closes the dialog, but does not throw away a count without asking */
function close() {
	if (counted.value.trim() !== '' || hasPieces.value) {
		discarding.value = true
		return false
	}
	emit('close')
}

/**
 * What is missing before the count can be recorded
 *
 * @return {object} messages per field
 */
function missing() {
	if (total.value === null) {
		if (detailed.value) {
			return { denominations: hasPieces.value ? 'Please enter whole numbers of pieces.' : 'Enter how many notes and coins there are.' }
		}
		return { counted: counted.value.trim() === '' ? 'Required' : 'Invalid number' }
	}
	return {}
}

/** Saves; keeps the dialog open on errors */
async function save() {
	if (saving.value) {
		return false
	}
	message.value = ''
	errors.value = missing()
	if (hasFieldErrors({ fields: errors.value })) {
		return false
	}
	saving.value = true
	try {
		if (expectedNow.value === null) {
			// The difference has to be seen before the count is recorded
			await loadExpected()
			return false
		}
		const data = { date: date.value, note: note.value, bookAs: 'none', expected: centsToDecimal(expectedNow.value) }
		if (difference.value && !(difference.value < 0 && bookAs.value === 'income')) {
			data.bookAs = bookAs.value
			data.vatRate = bookAs.value === 'income' ? vatRate.value : undefined
		}
		if (detailed.value && total.value > 0) {
			data.denominations = Object.fromEntries(Object.entries(pieces.value).filter(([, n]) => String(n ?? '').trim() !== '').map(([v, n]) => [v, Number(n)]))
		} else {
			data.counted = detailed.value ? '0' : parseAmount(counted.value)
		}
		emit('saved', await api.cashBook.count(props.companyId, { ...data, requestId: requestId(data) }))
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = answerLost(e)
			? t('faktura', 'The connection was interrupted, it may have been recorded already. Simply try again: it is not recorded twice.')
			: hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
		if (e.code === 'cash_expected') {
			await loadExpected()
		}
	} finally {
		saving.value = false
	}
	return false
}
</script>

<style scoped>
.cash-count__grid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 12px 16px;
	margin: 8px 0;
}

@media (max-width: 500px) {
	.cash-count__grid {
		grid-template-columns: minmax(0, 1fr);
	}
}

.cash-count__pieces {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(110px, 1fr));
	gap: 12px;
}

.cash-count__error,
.cash-count__income p.cash-count__error {
	color: var(--color-text-error, var(--color-error));
}

.cash-count__book {
	margin: 12px 0;
}

.cash-count__book legend {
	font-weight: bold;
	margin-bottom: 4px;
}

.cash-count__income {
	padding-inline-start: 40px;
}

.cash-count__income p {
	color: var(--color-text-maxcontrast);
}

.cash-count__result {
	display: flex;
	flex-wrap: wrap;
	gap: 8px 40px;
}

.cash-count__result dt {
	display: block;
	width: auto;
	padding: 0;
	text-align: start;
	color: var(--color-text-maxcontrast);
}

.cash-count__result dd {
	display: block;
	margin: 0;
	padding: 0;
	font-variant-numeric: tabular-nums;
}

.cash-count__difference {
	font-weight: bold;
	color: var(--color-text-error, var(--color-error));
}
</style>
