<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="fixedCost?.id ? t('faktura', 'Edit fixed cost') : t('faktura', 'New fixed cost')"
		:input="form"
		:busy="saving"
		size="large"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<form class="fc-dialog" @submit.prevent="save">
			<NcNoteCard
				v-if="error"
				v-reveal="error"
				type="error"
				:text="error" />

			<section>
				<h3>{{ t('faktura', 'Supplier') }}</h3>
				<div class="fc-dialog__grid">
					<NcTextField
						v-model="form.supplierName"
						:label="t('faktura', 'Supplier') + ' *'"
						:error="!!fields.supplierName"
						:helperText="fields.supplierName ? t('faktura', fields.supplierName) : ''" />
					<NcTextField
						v-model="form.name"
						:label="t('faktura', 'Name of the contract')"
						:helperText="t('faktura', 'For example “Mobile phone”; empty = supplier')" />
					<NcTextField v-model="form.supplierVatId" :label="t('faktura', 'VAT ID')" />
					<NcTextField
						v-model="form.counterpartyIban"
						:label="t('faktura', 'IBAN of the supplier')"
						:helperText="t('faktura', 'Recognises the debit in the bank sync')" />
				</div>
				<NcTextArea
					v-model="form.matchText"
					:label="t('faktura', 'Recognise receipts, mails and debits by')"
					:error="!!fields.matchText"
					:helperText="fields.matchText ? t('faktura', fields.matchText) : t('faktura', 'One text per line, e.g. the sender address or the name on the invoice. Upper and lower case do not matter; /…/ is a regular expression. Empty: the supplier name.')"
					resize="vertical" />
			</section>

			<section>
				<h3>{{ t('faktura', 'Amount') }}</h3>
				<div class="fc-dialog__switches">
					<NcCheckboxRadioSwitch v-model="form.amountsAreGross" type="switch">
						{{ t('faktura', 'Amounts include VAT (gross)') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-model="form.variableAmount" type="switch" :disabled="form.lines.length > 1">
						{{ t('faktura', 'The amount varies (take it from the invoice)') }}
					</NcCheckboxRadioSwitch>
				</div>
				<NcNoteCard v-if="fields.variableAmount" type="error" :text="t('faktura', fields.variableAmount)" />
				<div v-for="(line, i) in form.lines" :key="i" class="fc-line">
					<CategorySelect
						:modelValue="line.category"
						class="fc-line__category"
						:options="categories"
						@update:modelValue="(key) => setCategory(line, key, categories)" />
					<NcTextField
						v-model="line.description"
						class="fc-line__description"
						:label="t('faktura', 'Description')"
						:helperText="i === 0 ? t('faktura', '{month}, {quarter}, {year} and {period} are filled in', {}, undefined, { escape: false }) : ''" />
					<AmountField
						v-model="line.amount"
						class="fc-line__small"
						:label="(form.amountsAreGross ? t('faktura', 'Gross') : t('faktura', 'Net')) + ' *'"
						currency="EUR"
						:error="fields['lines.' + i + '.amount'] ?? ''"
						@update:modelValue="delete fields['lines.' + i + '.amount']" />
					<NcTextField
						v-model="line.vatRate"
						class="fc-line__small"
						:label="t('faktura', 'VAT %')"
						inputmode="decimal" />
					<NcTextField
						v-model="line.privatePercent"
						class="fc-line__small"
						:label="t('faktura', 'Private %')"
						inputmode="decimal" />
					<NcCheckboxRadioSwitch v-model="line.deductible" :disabled="smallBusiness">
						{{ t('faktura', 'Input tax deductible') }}
					</NcCheckboxRadioSwitch>
					<NcButton
						v-if="form.lines.length > 1"
						variant="tertiary"
						:aria-label="t('faktura', 'Remove line')"
						@click="form.lines.splice(i, 1)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiClose" />
						</template>
					</NcButton>
					<VehicleSelect
						v-if="offersVehicle(line)"
						v-model="line.vehicle"
						class="fc-line__vehicle"
						:companyId="companyId"
						:wanted="wantsVehicle(line.category)"
						:error="fields['lines.' + i + '.vehicle'] ?? ''"
						@busy="(value) => { busy = value }" />
					<p v-if="i === 0" class="fc-line__note">
						{{ t('faktura', 'Private %: e.g. 20 for a phone also used privately') }}
					</p>
					<p v-if="!smallBusiness && noInputTaxLaw(categories, line)" class="fc-line__note">
						{{ noInputTaxText(noInputTaxLaw(categories, line)) }}
					</p>
					<p v-if="(line.deductible || smallBusiness) && isForeignRate(line.vatRate, options)" class="fc-line__note">
						{{ t('faktura', '{rate} % is not a usual VAT rate in the country of your company. Please check it. It can be right on a receipt from another country, but foreign VAT is not deductible as input tax here.', { rate: line.vatRate }) }}
					</p>
				</div>
				<div class="fc-dialog__total">
					<NcButton variant="secondary" :disabled="form.variableAmount" @click="form.lines.push(emptyExpenseLine(vatRate))">
						{{ t('faktura', 'Add line') }}
					</NcButton>
					<span>{{ t('faktura', 'Gross per period') }}: <strong>{{ formatMoney(gross, currency) }}</strong></span>
				</div>
			</section>

			<section>
				<h3>{{ t('faktura', 'Schedule and payment') }}</h3>
				<div class="fc-dialog__grid">
					<NcSelect
						v-model="frequency"
						:inputLabel="t('faktura', 'Frequency')"
						:options="frequencies"
						label="label"
						:clearable="false" />
					<NcTextField
						v-model="form.startDate"
						type="date"
						:label="t('faktura', 'First due date') + ' *'"
						:error="!!fields.startDate"
						:helperText="fields.startDate ? t('faktura', fields.startDate) : t('faktura', 'The day the amount is debited; the first draft is created for it')" />
					<NcTextField
						v-model="form.endDate"
						type="date"
						:label="t('faktura', 'Last due date')"
						:error="!!fields.endDate"
						:helperText="fields.endDate ? t('faktura', fields.endDate) : t('faktura', 'Leave empty to continue until stopped')" />
					<NcSelect
						v-model="paymentMethod"
						:inputLabel="t('faktura', 'Payment method')"
						:options="paymentMethods"
						label="label" />
				</div>
			</section>

			<section>
				<h3>{{ t('faktura', 'Receipt') }}</h3>
				<NcCheckboxRadioSwitch
					v-for="option in receiptOptions"
					:key="option.value"
					v-model="form.receiptVia"
					type="radio"
					name="receiptVia"
					:value="option.value">
					{{ option.label }}
				</NcCheckboxRadioSwitch>
				<NcTextField
					v-if="form.receiptVia === 'portal'"
					v-model="form.portalUrl"
					:label="t('faktura', 'Address of the portal')"
					:error="!!fields.portalUrl"
					:helperText="t('faktura', 'An info mail of the supplier in the receipt inbox becomes a reminder with this link')" />
				<div v-if="form.receiptVia === 'contract'" class="fc-dialog__contract">
					<p>{{ t('faktura', 'Each period is booked on its due date with this document as receipt, without asking. The input tax can only be deducted if the document contains everything an invoice needs: name and address of both sides, what is supplied, the net amount, VAT rate and VAT amount per period, the VAT ID or tax number of the supplier and a number, for which the contract number is enough. The proof of payment belongs to it as well, for example the bank statement.') }}</p>
					<p>
						{{ country === 'DE'
							? t('faktura', 'If the amount or the VAT changes, a new document is needed. If the supplier has to issue e-invoices, it has to be one e-invoice for the first period; standing invoices from before 2027 stay valid until something changes.')
							: t('faktura', 'If the amount or the VAT changes, a new document is needed.') }}
					</p>
					<div class="fc-dialog__file">
						<NcButton @click="chooseContract">
							{{ form.contractPath || fixedCost?.contractFileName ? t('faktura', 'Choose another document') : t('faktura', 'Choose document') }}
						</NcButton>
						<span v-if="form.contractPath || fixedCost?.contractFileName">{{ form.contractPath ?? fixedCost.contractFileName }}</span>
					</div>
					<p v-if="fields.contractPath" class="fc-dialog__error">
						{{ t('faktura', fields.contractPath) }}
					</p>
					<NcNoteCard
						v-if="amountChanged && !form.contractPath"
						type="warning"
						:text="t('faktura', 'The amount has changed. Please also choose the new document that shows it, otherwise the input tax of the next periods has no valid invoice.')" />
					<NcTextField
						v-model="form.contractNumber"
						:label="t('faktura', 'Number of the contract or invoice')"
						maxlength="50"
						:helperText="t('faktura', 'The receipt number of each period consists of it and the month, e.g. “M-17 01/2027”')" />
				</div>
			</section>

			<section>
				<h3>{{ t('faktura', 'Contract') }}</h3>
				<div class="fc-dialog__grid">
					<NcTextField
						v-model="form.contractEnd"
						type="date"
						:label="t('faktura', 'End of the current term')"
						:error="!!fields.contractEnd" />
					<div class="fc-dialog__notice">
						<NcTextField
							v-model="form.noticeValue"
							:label="t('faktura', 'Notice period')"
							inputmode="numeric"
							:error="!!fields.noticeValue"
							:helperText="fields.noticeValue ? t('faktura', fields.noticeValue) : ''" />
						<NcSelect
							v-model="noticeUnit"
							:inputLabel="t('faktura', 'Unit')"
							:options="noticeUnits"
							label="label"
							:clearable="false" />
					</div>
					<NcTextField
						v-model="form.renewalMonths"
						:label="t('faktura', 'Extends automatically by (months)')"
						inputmode="numeric"
						:error="!!fields.renewalMonths"
						:helperText="fields.renewalMonths ? t('faktura', fields.renewalMonths) : t('faktura', 'e.g. 12; empty = no automatic renewal')" />
				</div>
				<p v-if="cancelBy" class="fc-dialog__hint">
					{{ t('faktura', 'Cancel by {date} at the latest. Faktura reminds you 30 and 7 days before.', { date: formatDate(cancelBy) }) }}
				</p>
				<NcTextArea v-model="form.note" :label="t('faktura', 'Notes')" resize="vertical" />
			</section>

			<NcCheckboxRadioSwitch v-if="fixedCost?.id" v-model="form.active" type="switch">
				{{ t('faktura', 'Active') }}
			</NcCheckboxRadioSwitch>
		</form>
	</AppDialog>
</template>

<script setup>
import { mdiClose } from '@mdi/js'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, nextTick, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import AppDialog from '../components/AppDialog.vue'
import CategorySelect from '../components/CategorySelect.vue'
import VehicleSelect from '../components/VehicleSelect.vue'
import { api, errorText } from '../api.js'
import { formatDate } from '../documents.js'
import { formatMoney, paymentMethodOptions } from '../dunning.js'
import { amountErrors, emptyExpenseLine, isForeignRate, noInputTaxLaw, noInputTaxText, setCategory, splitLine } from '../expenses.js'
import { cancelByDate, fixedCostInput, noticeUnitOptions, receiptViaOptions } from '../fixedCosts.js'
import { parseAmount, parseE6, sendDecimal, typedE6 } from '../money.js'
import { frequencyOptions, warnSkipped } from '../recurring.js'
import { vReveal } from '../reveal.js'
import { currentCompany } from '../store.js'
import { offersVehicle, wantsVehicle } from '../vehicles.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** existing fixed cost, or a prefilled one without id */
	fixedCost: { type: Object, default: null },
	smallBusiness: { type: Boolean, default: false },
	currency: { type: String, default: 'EUR' },
	/** usual rate for new lines */
	vatRate: { type: String, default: '' },
	/** company options with the VAT rates of the country */
	options: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['close', 'saved'])

const frequencies = frequencyOptions().filter((f) => f.value !== 'weekly')
const noticeUnits = noticeUnitOptions()
const receiptOptions = receiptViaOptions()
const paymentMethods = paymentMethodOptions()

const form = ref(fixedCostInput(props.fixedCost, props.vatRate))
const categories = ref([])
const busy = ref(false)
const saving = ref(false)
const error = ref('')
const fields = ref({})

/**
 * Two-way binding of an NcSelect showing an option object to a plain value.
 *
 * @param {string} key form field
 * @param {Array<{value: string}>} options choices
 */
function optionModel(key, options) {
	return computed({
		get: () => options.find((o) => o.value === form.value[key]) ?? null,
		set: (option) => { form.value[key] = option?.value ?? null },
	})
}
const frequency = optionModel('frequency', frequencies)
const noticeUnit = optionModel('noticeUnit', noticeUnits)
const paymentMethod = optionModel('paymentMethod', paymentMethods)

const gross = computed(() => form.value.lines.reduce((sum, line) => {
	const split = splitLine(parseE6(parseAmount(line.amount)), typedE6(line.vatRate || '0'), form.value.amountsAreGross)
	return sum + (split ? Number(split.gross) : 0)
}, 0))
/** With the document of the old amount the next periods would have no valid invoice */
const amountChanged = computed(() => props.fixedCost?.id && props.fixedCost.receiptVia === 'contract' && props.fixedCost.grossTotal !== gross.value)
const country = computed(() => currentCompany.value?.countryCode)

/** Lets the user pick the contract or standing invoice from Files. */
async function chooseContract() {
	try {
		form.value.contractPath = await getFilePickerBuilder(t('faktura', 'Choose document'))
			.setMultiSelect(false)
			.setMimeTypeFilter(['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'application/xml', 'text/xml'])
			.addButton({ label: t('faktura', 'Use as receipt'), variant: 'primary', callback: () => {} })
			.build()
			.pick()
		delete fields.value.contractPath
	} catch {
		// closed without choosing
	}
}

const cancelBy = computed(() => cancelByDate(form.value.contractEnd, form.value.noticeValue, form.value.noticeUnit))

onMounted(async () => {
	try {
		categories.value = await api.expenses.categories(props.companyId)
	} catch (e) {
		error.value = errorText(e)
	}
})

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: t('faktura', 'Save'),
		variant: 'primary',
		disabled: busy.value,
		callback: () => {
			save()
			// keep the dialog open until the server has answered
			return false
		},
	},
])

/** Creates or updates the fixed cost. */
async function save() {
	const f = form.value
	error.value = ''
	// The same message once more counts as a new one and is scrolled to
	await nextTick()
	fields.value = amountErrors(f.lines, true)
	for (const key of ['noticeValue', 'renewalMonths']) {
		// "3 months" would arrive at the server as no notice period at all
		if (!/^\d*$/.test(String(f[key] ?? '').trim())) {
			fields.value[key] = 'Please enter a whole number.'
		}
	}
	if (Object.keys(fields.value).length > 0) {
		error.value = t('faktura', 'Please check the highlighted fields.')
		return
	}
	busy.value = true
	saving.value = true
	const data = {
		...f,
		variableAmount: f.variableAmount && f.lines.length === 1,
		noticeValue: String(f.noticeValue ?? '').trim() === '' ? null : Number(f.noticeValue),
		renewalMonths: String(f.renewalMonths ?? '').trim() === '' ? null : Number(f.renewalMonths),
		lines: f.lines.map((l) => ({
			...l,
			amount: parseAmount(l.amount),
			vatRate: sendDecimal(l.vatRate || '0'),
			privatePercent: sendDecimal(l.privatePercent || '0'),
		})),
	}
	for (const key of ['name', 'supplierVatId', 'counterpartyIban', 'matchText', 'portalUrl', 'contractNumber', 'endDate', 'contractEnd', 'note']) {
		if (data[key] === '') {
			data[key] = null
		}
	}
	try {
		const saved = props.fixedCost?.id
			? await api.fixedCosts.update(props.companyId, props.fixedCost.id, data)
			: await api.fixedCosts.create(props.companyId, data)
		emit('saved', warnSkipped(saved))
	} catch (e) {
		fields.value = e.fields ?? {}
		error.value = Object.keys(fields.value).length ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
	} finally {
		busy.value = false
		saving.value = false
	}
}
</script>

<style scoped>
.fc-dialog {
	padding-top: 8px;
	display: flex;
	flex-direction: column;
	gap: 16px;
	padding-bottom: 8px;
}

.fc-dialog h3 {
	margin: 0 0 8px;
	font-size: 1.05em;
}

.fc-dialog__grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr));
	gap: 12px;
	margin-bottom: 12px;
}

.fc-dialog__contract {
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding: 8px 0 0 12px;
}

.fc-dialog__file {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
	overflow-wrap: anywhere;
}

.fc-dialog__error {
	color: var(--color-error-text);
}

.fc-dialog__notice {
	display: grid;
	grid-template-columns: 1fr 1fr;
	gap: 8px;
}

.fc-dialog__switches {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 24px;
	margin-bottom: 8px;
}

.fc-line {
	display: grid;
	grid-template-columns: minmax(min(200px, 100%), 1.5fr) minmax(min(180px, 100%), 2fr) repeat(3, minmax(90px, 0.6fr)) auto auto;
	gap: 8px;
	align-items: start;
	padding: 8px 0;
	border-bottom: 1px solid var(--color-border);
}

/* The select has a minimum width that is wider than its column */
.fc-line .fc-line__category.v-select.select {
	min-width: 0;
	margin: 6px 0 0;
}

.fc-line__vehicle {
	grid-column: 1 / -1;
}

.fc-line__note {
	grid-column: 1 / -1;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

@media (max-width: 900px) {
	.fc-line {
		grid-template-columns: repeat(auto-fit, minmax(min(140px, 100%), 1fr));
	}
}

.fc-dialog__total {
	display: flex;
	justify-content: space-between;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}

.fc-dialog__hint {
	color: var(--color-text-maxcontrast);
}
</style>
