<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Number ranges, default terms and default texts of invoices and quotes -->
<template>
	<section class="document-settings">
		<h3>{{ t('faktura', 'Numbers and texts') }}</h3>
		<NcNoteCard v-if="!canEdit" type="info" :text="t('faktura', 'Only owners can change the company settings.')" />
		<NcNoteCard v-if="message && !form" :type="message.type" :text="message.text" />
		<NcLoadingIcon v-if="!form && !message" :size="32" />
		<form v-if="form" @submit.prevent="save">
			<fieldset class="document-settings__form" :disabled="!canEdit || busy">
				<h4>{{ t('faktura', 'Number ranges') }}</h4>
				<p class="document-settings__hint">
					{{ t('faktura', 'If you switch from another program, enter the next number here before you issue the first document. Afterwards the numbers of invoices, corrections and expenses go on without gaps and can no longer be set.') }}
				</p>
				<div v-for="range in form.numberRanges" :key="range.type" class="document-settings__range">
					<span class="document-settings__type">{{ rangeLabel(range.type) }}</span>
					<NcTextField
						v-model="range.pattern"
						:label="t('faktura', 'Pattern')"
						:aria-label="t('faktura', 'Pattern') + ' ' + rangeLabel(range.type)"
						:error="!!rangeError(range, 'pattern')"
						:helperText="rangeError(range, 'pattern')" />
					<NcTextField
						v-model="range.next"
						type="number"
						min="1"
						:label="t('faktura', 'Next number')"
						:aria-label="t('faktura', 'Next number') + ' ' + rangeLabel(range.type)"
						:disabled="!canSetNext(range)"
						:error="!!rangeError(range, 'next')"
						:helperText="rangeError(range, 'next')" />
					<span class="document-settings__preview">{{ t('faktura', 'Next: {number}', { number: numberPreview(range.pattern, range.next, today) || '–' }) }}</span>
				</div>
				<p class="document-settings__hint">
					{{ t('faktura', 'Placeholders: {YYYY} or {YY} year, {MM} month, {NNNN} running number with as many digits as there are N. With a year, the count starts again at 1 every January.', {}, undefined, { escape: false }) }}
				</p>

				<h4>{{ t('faktura', 'Periods') }}</h4>
				<div class="document-settings__pair">
					<NcTextField
						v-model="form.paymentTermsDays"
						type="number"
						min="0"
						max="365"
						:label="t('faktura', 'Payment terms (days)')"
						:error="!!errors.paymentTermsDays"
						:helperText="errText('paymentTermsDays') || t('faktura', 'For customers without their own payment terms. Empty: 14 days')" />
					<NcTextField
						v-model="form.quoteValidDays"
						type="number"
						min="0"
						max="365"
						:label="t('faktura', 'Quotes are valid for (days)')"
						:error="!!errors.quoteValidDays"
						:helperText="errText('quoteValidDays') || t('faktura', 'Empty: quotes show no date unless you enter one')" />
					<NcTextField
						v-model="form.discountPercent"
						inputmode="decimal"
						:label="t('faktura', 'Cash discount in %')"
						:error="!!errors.discountPercent"
						:helperText="errText('discountPercent') || t('faktura', 'Offered on new invoices; can be changed in each one. Empty: none')" />
					<NcTextField
						v-model="form.discountDays"
						type="number"
						min="0"
						max="365"
						:label="t('faktura', 'Cash discount if paid within (days)')"
						:error="!!errors.discountDays"
						:helperText="errText('discountDays')" />
				</div>

				<template v-for="group in textGroups" :key="group.type">
					<h4>{{ group.label }}</h4>
					<div class="document-settings__pair">
						<NcTextArea
							v-model="form.texts[group.type + 'Intro']"
							:label="t('faktura', 'Text before the items')"
							:aria-label="group.label + ': ' + t('faktura', 'Text before the items')"
							:error="!!errors[`texts.${group.type}Intro`]"
							rows="4"
							resize="vertical" />
						<NcTextArea
							v-model="form.texts[group.type + 'Outro']"
							:label="t('faktura', 'Text after the items')"
							:aria-label="group.label + ': ' + t('faktura', 'Text after the items')"
							:error="!!errors[`texts.${group.type}Outro`]"
							rows="4"
							resize="vertical" />
					</div>
					<NcTextArea
						v-model="form.texts[group.type + 'Mail']"
						:label="t('faktura', 'E-mail text (empty: standard text)')"
						:aria-label="group.label + ': ' + t('faktura', 'E-mail text (empty: standard text)')"
						:error="!!errors[`texts.${group.type}Mail`]"
						rows="8"
						resize="vertical" />
					<NcButton v-if="canEdit && !form.texts[group.type + 'Mail']" variant="tertiary" @click="form.texts[group.type + 'Mail'] = examples[group.type + 'Mail']">
						{{ t('faktura', 'Insert standard text') }}
					</NcButton>
				</template>
				<p class="document-settings__hint">
					{{ t('faktura', 'New invoices and quotes start with these texts; you can change them in every document. Documents in English keep the standard e-mail text.') }}
					{{ t('faktura', 'Placeholders in the e-mail: {number}, {date}, {amount}, {due}, {valid}, {customer}, {company}.', {}, undefined, { escape: false }) }}
				</p>

				<!-- Next to the button: the top of this long form is out of sight then -->
				<NcNoteCard v-if="message" :type="message.type" :text="message.text" />
				<div v-if="canEdit">
					<NcButton type="submit" variant="primary" :disabled="busy">
						{{ t('faktura', 'Save') }}
					</NcButton>
				</div>
			</fieldset>
		</form>
	</section>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api, errorText, hasFieldErrors } from '../api.js'
import { localToday, numberPreview } from '../documents.js'
import { inputDecimal } from '../format.js'
import { sendDecimal } from '../money.js'
import { upsertCompany } from '../store.js'
import { guardInput } from '../unsaved.js'

const props = defineProps({
	company: { type: Object, required: true },
	canEdit: { type: Boolean, default: false },
})

const form = ref(null)
const examples = ref({})
const errors = ref({})
const message = ref(null)
const busy = ref(false)
const savedJson = ref('')
const today = localToday()
/** stored ranges by type: what can be changed depends on them */
let stored = {}

const textGroups = [
	{ type: 'invoice', label: t('faktura', 'Texts for invoices') },
	{ type: 'quote', label: t('faktura', 'Texts for quotes') },
]

/** @param {string} type of number range */
function rangeLabel(type) {
	return {
		invoice: t('faktura', 'Invoices'),
		credit_note: t('faktura', 'Corrections'),
		quote: t('faktura', 'Quotes'),
		order_confirmation: t('faktura', 'Order confirmations'),
		delivery_note: t('faktura', 'Delivery notes'),
		expense: t('faktura', 'Expenses'),
		customer: t('faktura', 'Customers'),
	}[type] ?? type
}

/**
 * A counter in use only goes on. Another pattern may start another counter,
 * which the server knows.
 *
 * @param {object} range row of the form
 */
function canSetNext(range) {
	return !range.started || range.maySkip || range.pattern !== stored[range.type]?.pattern
}

/** @param {object} settings from the server */
function apply(settings) {
	stored = Object.fromEntries(settings.numberRanges.map((r) => [r.type, r]))
	examples.value = settings.mailExamples
	const loaded = {
		numberRanges: settings.numberRanges.map((r) => ({ ...r, next: String(r.next) })),
		paymentTermsDays: String(settings.paymentTermsDays ?? ''),
		quoteValidDays: String(settings.quoteValidDays ?? ''),
		discountPercent: inputDecimal(settings.discountPercent ?? ''),
		discountDays: String(settings.discountDays ?? ''),
		texts: { ...settings.texts },
	}
	savedJson.value = JSON.stringify(loaded)
	form.value = loaded
}

guardInput(() => form.value && JSON.stringify(form.value) !== savedJson.value)

/** @param {string} key field */
function errText(key) {
	return errors.value[key] ? t('faktura', errors.value[key]) : ''
}

/**
 * @param {object} range row
 * @param {string} field "pattern" or "next"
 */
function rangeError(range, field) {
	return errText(`numberRanges.${range.type}.${field}`)
}

/** What is wrong and where, as the field may be far above */
function errorSummary() {
	const texts = Object.entries(errors.value).map(([key, text]) => {
		const type = key.match(/^numberRanges\.(\w+)\./)?.[1]
		return (type ? rangeLabel(type) + ': ' : '') + t('faktura', text)
	})
	return t('faktura', 'Please check the input: {list}', { list: texts.join('; ') }, undefined, { escape: false })
}

/** Sends a next number only if it was changed: somebody may be issuing a document right now */
async function save() {
	busy.value = true
	errors.value = {}
	message.value = null
	try {
		const saved = await api.companies.updateDocumentSettings(props.company.id, {
			...form.value,
			discountPercent: sendDecimal(form.value.discountPercent),
			numberRanges: form.value.numberRanges.map(({ type, pattern, next }) => ({
				type,
				pattern,
				next: String(next) === String(stored[type].next) ? null : next,
			})),
		})
		apply(saved)
		upsertCompany({ id: props.company.id, paymentTermsDays: saved.paymentTermsDays, quoteValidDays: saved.quoteValidDays })
		message.value = { type: 'success', text: t('faktura', 'Saved') }
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = { type: 'error', text: hasFieldErrors(e) ? errorSummary() : errorText(e) }
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	try {
		apply(await api.companies.documentSettings(props.company.id))
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
	}
})
</script>

<style scoped>
.document-settings__form {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 900px;
	border: none;
	padding: 0;
}

.document-settings h4 {
	margin: 12px 0 0;
	font-weight: bold;
}

.document-settings__hint {
	color: var(--color-text-maxcontrast);
}

.document-settings__range {
	display: grid;
	grid-template-columns: 150px minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1.4fr);
	gap: 8px 12px;
	align-items: start;
}

.document-settings__type,
.document-settings__preview {
	padding-top: 14px;
	overflow-wrap: anywhere;
}

.document-settings__type {
	font-weight: bold;
}

.document-settings__preview {
	color: var(--color-text-maxcontrast);
}

.document-settings__pair {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(320px, 100%), 1fr));
	gap: 12px;
	align-items: start;
}

@media (max-width: 700px) {
	.document-settings__range {
		grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
	}

	.document-settings__type,
	.document-settings__preview {
		grid-column: 1 / -1;
		padding-top: 0;
	}
}
</style>
