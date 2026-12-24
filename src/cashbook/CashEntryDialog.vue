<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Entry by hand: money into or out of the cash box. Also corrects such an
  entry (prop "correct"): the wrong one is reversed, the right one recorded.
-->
<template>
	<AppDialog
		:name="title"
		:input="filled"
		:busy="saving"
		size="normal"
		:buttons="buttons"
		:open="true"
		@update:open="(open) => { if (!open) close() }">
		<form @submit.prevent="save(false)">
			<div ref="top" />
			<NcNoteCard v-if="message" type="error" :text="message" />
			<NcNoteCard v-else-if="saved" type="success" :text="saved" />
			<div class="cash-entry__grid">
				<NcSelect
					v-model="form.type"
					class="cash-entry__wide"
					:inputLabel="t('faktura', 'Kind of entry')"
					:options="types"
					:reduce="(o) => o.value"
					:clearable="false" />
				<p v-if="errors.type" class="cash-entry__wide cash-entry__error">
					{{ t('faktura', errors.type) }}
				</p>
				<p v-if="hint" class="cash-entry__wide cash-entry__hint">
					{{ hint }}
				</p>
				<template v-if="isExpense">
					<NcTextField v-model="form.supplierName" :label="form.type === 'refund' ? t('faktura', 'Money back from (shop or employee)') : t('faktura', 'Shop or supplier')" v-bind="field('supplierName')" />
					<div>
						<CategorySelect v-model="form.category" :options="categories" />
						<p v-if="errors.category || errors['lines.0.category']" class="cash-entry__error">
							{{ t('faktura', errors.category || errors['lines.0.category']) }}
						</p>
					</div>
					<VehicleSelect
						v-if="offersVehicle(form)"
						v-model="form.vehicle"
						class="cash-entry__wide"
						:companyId="companyId"
						:wanted="wantsVehicle(form.category)"
						:error="errors.vehicle || errors['lines.0.vehicle'] || ''"
						@busy="(value) => { uploading = value }"
						@update:modelValue="() => { delete errors.vehicle; delete errors['lines.0.vehicle'] }" />
					<div v-if="noInputTax" class="cash-entry__wide">
						<NcCheckboxRadioSwitch v-model="form.deductible">
							{{ t('faktura', 'Input tax deductible') }}
						</NcCheckboxRadioSwitch>
						<p class="cash-entry__hint">
							{{ noInputTaxText(noInputTax) }}
						</p>
					</div>
				</template>
				<NcTextField
					v-else-if="form.type === 'income'"
					v-model="form.text"
					class="cash-entry__wide"
					:label="t('faktura', 'What was sold, to whom')"
					maxlength="255"
					:placeholder="t('faktura', 'e.g. Repair of a chair, Ms Huber')"
					v-bind="field('text')" />
				<NcTextField
					v-model="form.date"
					type="date"
					:max="today"
					:label="t('faktura', 'Date')"
					v-bind="dateField" />
				<NcTextField
					v-model="form.receiptNumber"
					maxlength="64"
					:label="t('faktura', 'Receipt number')"
					v-bind="field('receiptNumber')" />
				<template v-for="(line, i) in lines" :key="i">
					<AmountField
						v-model="line.amount"
						:currency="currency"
						:label="withVat && vatRates.length > 1 ? t('faktura', 'Amount incl. VAT') : t('faktura', 'Amount')"
						:error="errors[split ? `lines.${i}.amount` : 'amount'] ?? ''"
						@update:modelValue="delete errors[split ? `lines.${i}.amount` : 'amount']" />
					<div v-if="withVat && vatRates.length > 1" class="cash-entry__vat">
						<NcSelect
							v-model="line.vatRate"
							:inputLabel="t('faktura', 'VAT rate')"
							:options="rateOptions"
							:reduce="(o) => o.value"
							:clearable="false"
							:searchable="false" />
						<p v-if="errors[split ? `lines.${i}.vatRate` : 'vatRate']" class="cash-entry__error">
							{{ t('faktura', errors[split ? `lines.${i}.vatRate` : 'vatRate']) }}
						</p>
						<NcButton
							v-if="split"
							variant="tertiary"
							:aria-label="t('faktura', 'Remove amount')"
							@click="form.lines.splice(i, 1)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiClose" />
							</template>
						</NcButton>
					</div>
					<span v-else aria-hidden="true" />
				</template>
				<div v-if="withVat && vatRates.length > 1" class="cash-entry__wide cash-entry__split">
					<NcButton v-if="lines.length < rates.length" variant="tertiary" @click="addLine">
						<template #icon>
							<NcIconSvgWrapper :path="mdiPlus" />
						</template>
						{{ t('faktura', 'Another VAT rate') }}
					</NcButton>
					<span v-if="totals" class="cash-entry__hint">{{ totals }}</span>
				</div>
				<NcTextField
					v-if="form.type !== 'income'"
					v-model="form.text"
					class="cash-entry__wide"
					maxlength="255"
					:label="{ expense: t('faktura', 'What was bought (optional)'), refund: t('faktura', 'What for (optional)') }[form.type] ?? t('faktura', 'Note (optional)')"
					v-bind="field('text')" />
				<NcNoteCard
					v-if="correct && periodWarning(original, reversalDate)"
					class="cash-entry__wide"
					type="warning"
					:text="periodWarning(original, reversalDate)" />
				<NcTextField
					v-if="correct"
					v-model="form.reason"
					class="cash-entry__wide"
					maxlength="255"
					:label="t('faktura', 'Reason of the correction')"
					v-bind="field('reason')" />
				<div class="cash-entry__wide cash-entry__file">
					<NcButton :disabled="uploading" @click="$refs.file.click()">
						<template #icon>
							<NcLoadingIcon v-if="uploading" />
							<NcIconSvgWrapper v-else :path="mdiCameraOutline" />
						</template>
						{{ t('faktura', 'Photo or file') }}
					</NcButton>
					<input
						ref="file"
						type="file"
						class="hidden-visually"
						tabindex="-1"
						:aria-label="t('faktura', 'Photo or file')"
						accept="image/jpeg,image/png,image/webp,application/pdf"
						@change="upload">
					<NcButton variant="tertiary" @click="chooseFile">
						{{ t('faktura', 'Choose from Files') }}
					</NcButton>
					<span v-if="form.filePath" class="cash-entry__name">{{ form.filePath.split('/').pop() }}</span>
					<span v-else-if="keepsFile" class="cash-entry__hint">{{ t('faktura', 'The receipt is taken over.') }}</span>
					<NcButton v-if="form.filePath || keepsFile" variant="tertiary" @click="removeFile">
						{{ t('faktura', 'Remove') }}
					</NcButton>
					<span v-if="errors.filePath" class="cash-entry__error">{{ t('faktura', errors.filePath) }}</span>
				</div>
			</div>
			<button
				type="submit"
				class="hidden-visually"
				tabindex="-1"
				aria-hidden="true" />
		</form>
	</AppDialog>
</template>

<script setup>
import { mdiCameraOutline, mdiClose, mdiPlus } from '@mdi/js'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import AppDialog from '../components/AppDialog.vue'
import CategorySelect from '../components/CategorySelect.vue'
import VehicleSelect from '../components/VehicleSelect.vue'
import { answerLost, api, errorText, hasFieldErrors } from '../api.js'
import { formatMoney } from '../dunning.js'
import { e6ToDecimal, splitLine } from '../expenses.js'
import { inputDecimal } from '../format.js'
import { amountCents, centsToDecimal, parseAmount, parseE6 } from '../money.js'
import { canLeave } from '../store.js'
import { offersVehicle, wantsVehicle } from '../vehicles.js'
import { entryTypes, monthLabel, periodWarning, requestIds, typeLabel, vatRateOptions } from './cashBook.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	currency: { type: String, required: true },
	/** 'in' or 'out' */
	direction: { type: String, required: true },
	/** proposed day "YYYY-MM-DD" */
	date: { type: String, required: true },
	today: { type: String, required: true },
	/** VAT rates of the company, the usual one first */
	vatRates: { type: Array, required: true },
	/** entry to correct */
	correct: { type: Object, default: null },
})

const emit = defineEmits(['close', 'saved', 'recorded'])

// A purchase is an expense with its own number: reverse the entry and record it anew
const types = computed(() => entryTypes(props.direction).filter((o) => !props.correct || !['expense', 'refund'].includes(o.value)))
const form = ref(props.correct ? corrected(props.correct) : empty(props.date))
const categories = ref([])
const errors = ref({})
const message = ref('')
const saved = ref('')
const saving = ref(false)
const uploading = ref(false)
/** correction: the receipt of the wrong entry is not taken over */
const dropFile = ref(false)
const top = ref(null)
let requestId = requestIds()
const untouched = ref(JSON.stringify(form.value))

const keepsFile = computed(() => !form.value.filePath && !!props.correct?.hasFile && !dropFile.value)
/** Entry being corrected with the day it is dated; "correct.date" is the day proposed for the new one */
const original = computed(() => ({ ...props.correct, date: props.correct.originalDate ?? props.correct.date }))
/** Day the wrong entry is taken back, as the server does it */
const reversalDate = computed(() => props.correct.closed ? props.today : original.value.date)
const dateField = computed(() => {
	const day = form.value.date
	return errors.value.date || !/^\d{4}-\d{2}/.test(day) || day.slice(0, 7) === props.today.slice(0, 7)
		? field('date')
		: { ...field('date'), helperText: t('faktura', 'Is entered in {month}', { month: monthLabel(day.slice(0, 7)) }) }
})
/** Purchase or its refund: both are booked as an expense */
const isExpense = computed(() => ['expense', 'refund'].includes(form.value.type))
/** Law that usually excludes the input tax of this purchase; without VAT rates (small business) nobody is asked */
const noInputTax = computed(() => (isExpense.value && props.vatRates.length > 1 ? noInputTaxLaw(categories.value, form.value) : ''))
const withVat = computed(() => form.value.type === 'income' || isExpense.value)
const lines = computed(() => withVat.value ? form.value.lines : form.value.lines.slice(0, 1))
const split = computed(() => lines.value.length > 1)
/** The zero rate matters for income only: a purchase has no input tax either way */
const rates = computed(() => isExpense.value ? props.vatRates.filter((rate) => rate !== 'zero') : props.vatRates)
const rateOptions = computed(() => vatRateOptions(rates.value))
const title = computed(() => {
	if (props.correct) {
		return t('faktura', 'Correct {number}', { number: props.correct.number })
	}
	return props.direction === 'in' ? t('faktura', 'Money in') : t('faktura', 'Money out')
})
const hint = computed(() => ({
	income: t('faktura', 'Is there an invoice in Faktura? Then record the payment there, it gets into the cash book by itself.'),
	in: t('faktura', 'The wrong entry is reversed and the right one is made. Both stay visible.'),
	out: t('faktura', 'The wrong entry is reversed and the right one is made. Both stay visible.') + ' ' + t('faktura', 'Was it a purchase? Then reverse this entry and record the purchase.'),
	refund: t('faktura', 'It makes the expenses smaller and is no income. Choose category and VAT rate as for the purchase.'),
	expense: t('faktura', 'It is recorded as a booked expense, with number and archived receipt.'),
})[props.correct ? props.direction : form.value.type] ?? '')
const totals = computed(() => {
	let gross = 0n
	let tax = 0n
	for (const line of lines.value) {
		const cents = amountCents(line.amount)
		if (cents === null) {
			return ''
		}
		const parts = splitLine(BigInt(cents) * 10000n, parseE6(line.vatRate) ?? 0n, true)
		gross += BigInt(parts.gross)
		tax += BigInt(parts.tax)
	}
	return t('faktura', 'Total {gross}, of which VAT {tax}', { gross: formatMoney(Number(gross), props.currency), tax: formatMoney(Number(tax), props.currency) })
})

const buttons = computed(() => [
	{ label: saved.value ? t('faktura', 'Done') : t('faktura', 'Cancel'), variant: 'tertiary', callback: cancel },
	...(props.correct ? [] : [{ label: t('faktura', 'Record and next'), variant: 'secondary', disabled: saving.value || uploading.value, callback: () => save(true) }]),
	{ label: props.correct ? t('faktura', 'Correct') : t('faktura', 'Record entry'), variant: 'primary', disabled: saving.value || uploading.value, callback: () => save(false) },
])

const filled = computed(() => JSON.stringify(form.value) !== untouched.value)

/** Closes the dialog; asks before input is thrown away, with the same question as the back button */
async function close() {
	if (await canLeave()) {
		emit('close')
	}
}

/** The button does not close the dialog, close() does so after the answer */
function cancel() {
	close()
	return false
}

/** Takes the receipt off again */
function removeFile() {
	form.value.filePath = null
	dropFile.value = true
}

/** Shows the message above the form, which may be scrolled away on a phone */
async function showMessage() {
	await nextTick()
	top.value?.scrollIntoView({ block: 'nearest' })
}

/** @param {string} date day of the entry */
function empty(date) {
	return {
		type: entryTypes(props.direction)[0].value,
		date,
		text: '',
		receiptNumber: '',
		supplierName: '',
		category: null,
		vehicle: null,
		// Only asked, and sent, where the input tax is usually excluded
		deductible: false,
		reason: '',
		filePath: null,
		lines: [{ amount: '', vatRate: props.vatRates[0] }],
	}
}

/** @param {object} entry entry to correct */
function corrected(entry) {
	return {
		...empty(entry.date),
		type: entry.type,
		text: entry.text,
		receiptNumber: entry.receiptNumber ?? '',
		lines: entry.taxes.length > 0
			? entry.taxes.map((x) => ({ amount: inputDecimal(centsToDecimal(x.net + x.tax)), vatRate: x.category === 'Z' ? 'zero' : e6ToDecimal(x.rateE6) }))
			: [{ amount: inputDecimal(centsToDecimal(Math.abs(entry.amount))), vatRate: props.vatRates[0] }],
	}
}

/** @param {string} name field of the server's answer */
function field(name) {
	return {
		error: !!errors.value[name],
		helperText: errors.value[name] ? t('faktura', errors.value[name]) : '',
		// The message is outdated as soon as something is typed
		'onUpdate:modelValue': () => {
			delete errors.value[name]
		},
	}
}

/** One more amount, with the next VAT rate that is not used yet */
function addLine() {
	const used = form.value.lines.map((l) => l.vatRate)
	form.value.lines.push({ amount: '', vatRate: rates.value.find((r) => !used.includes(r)) ?? rates.value[0] })
}

/** @param {Event} event chosen file or photo */
async function upload(event) {
	const file = event.target.files[0]
	event.target.value = ''
	if (!file) {
		return
	}
	uploading.value = true
	errors.value = {}
	message.value = ''
	try {
		form.value.filePath = (await api.cashBook.uploadReceipt(props.companyId, file)).path
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = hasFieldErrors(e) ? '' : errorText(e)
	} finally {
		uploading.value = false
	}
}

/** Lets the user pick a receipt from the files */
async function chooseFile() {
	try {
		form.value.filePath = await getFilePickerBuilder(t('faktura', 'Choose receipt'))
			.setMultiSelect(false)
			.setMimeTypeFilter(['application/pdf', 'image/png', 'image/jpeg', 'image/webp'])
			.addButton({ label: t('faktura', 'Use as receipt'), variant: 'primary', callback: () => {} })
			.build()
			.pick()
	} catch {
		// closed without choosing
	}
}

/**
 * Saves; keeps the dialog open on errors
 *
 * @param {boolean} next stay open for the next entry of the same day
 */
async function save(next) {
	if (saving.value || uploading.value) {
		return false
	}
	saving.value = true
	errors.value = {}
	message.value = ''
	saved.value = ''
	const { lines: rows, ...data } = form.value
	const amount = (text) => parseAmount(text) ?? text
	if (keepsFile.value === false && props.correct?.hasFile) {
		data.removeFile = true
	}
	if (split.value) {
		data.lines = rows.map((row) => ({ ...row, amount: amount(row.amount) }))
	} else {
		data.amount = amount(rows[0].amount)
		data.vatRate = withVat.value ? rows[0].vatRate : undefined
	}
	if (!noInputTax.value) {
		delete data.deductible
	}
	data.requestId = requestId(data)
	try {
		const entry = props.correct
			? await api.cashBook.correct(props.companyId, props.correct.id, data)
			: await api.cashBook.add(props.companyId, data)
		if (next) {
			const { type, date, category, vehicle } = form.value
			form.value = { ...empty(date), type, category, vehicle }
			untouched.value = JSON.stringify(form.value)
			// The same data once more is another entry now, not a repeated request
			requestId = requestIds()
			saved.value = t('faktura', '{number} recorded. Balance {balance}', { number: entry.number, balance: formatMoney(entry.balance, props.currency) })
			emit('recorded', entry)
			showMessage()
		} else {
			emit('saved', entry)
		}
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = answerLost(e)
			? t('faktura', 'The connection was interrupted, it may have been recorded already. Simply try again: it is not recorded twice.')
			: hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
		showMessage()
	} finally {
		saving.value = false
	}
	return false
}

watch(() => form.value.type, (type, before) => {
	errors.value = {}
	message.value = ''
	// The name of the kind was only the default text
	if (form.value.text === typeLabel(before) || form.value.text === props.correct?.text) {
		form.value.text = props.correct?.type === type ? props.correct.text : ''
	}
	for (const line of form.value.lines) {
		if (!rates.value.includes(line.vatRate)) {
			line.vatRate = '0'
		}
	}
	// Without VAT there is one amount: the sum of what was entered
	if (!withVat.value && form.value.lines.length > 1) {
		const cents = form.value.lines.map((l) => amountCents(l.amount))
		if (!cents.includes(null)) {
			form.value.lines = [{ ...form.value.lines[0], amount: inputDecimal(centsToDecimal(cents.reduce((a, b) => a + b, 0))) }]
		}
	}
})

onMounted(async () => {
	if (!props.correct) {
		try {
			categories.value = await api.expenses.categories(props.companyId)
		} catch (e) {
			message.value = errorText(e)
		}
	}
})
</script>

<style scoped>
.cash-entry__grid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 12px 16px;
	margin-top: 8px;
}

.cash-entry__grid > * {
	margin: 0 !important;
}

/* Same height as the selects beside them, whose label sticks out at the top */
.cash-entry__grid > .input-field {
	margin-block-start: 6px !important;
}

.cash-entry__grid :deep(.v-select) {
	width: 100%;
	min-width: 0;
	margin: 0;
}

.cash-entry__wide {
	grid-column: 1 / -1;
}

.cash-entry__hint {
	color: var(--color-text-maxcontrast);
}

.cash-entry__vat,
.cash-entry__file,
.cash-entry__split {
	display: flex;
	align-items: center;
	gap: 8px 12px;
}

.cash-entry__file,
.cash-entry__split {
	flex-wrap: wrap;
}

.cash-entry__name {
	overflow-wrap: anywhere;
}

.cash-entry__error {
	color: var(--color-text-error, var(--color-error));
}

@media (max-width: 700px) {
	.cash-entry__grid {
		grid-template-columns: minmax(0, 1fr);
	}

	.cash-entry__grid > span[aria-hidden] {
		display: none;
	}
}
</style>
