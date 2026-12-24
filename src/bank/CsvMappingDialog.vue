<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="t('faktura', 'Assign CSV columns')"
		:input="[form, preset?.id]"
		size="large"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<div class="csv-mapping">
			<p class="fk-dialog__intro">
				{{ t('faktura', 'Tell Faktura once which column contains what. The assignment is saved for the next import of this bank account.') }}
			</p>
			<NcNoteCard
				v-if="error"
				v-reveal="error"
				type="error"
				:text="error" />
			<div v-if="presets.length" class="csv-mapping__grid">
				<NcSelect
					v-model="preset"
					:inputLabel="t('faktura', 'Bank preset')"
					:options="presets"
					label="name"
					:placeholder="t('faktura', 'No preset')"
					@update:modelValue="applyPreset" />
			</div>
			<NcNoteCard
				v-if="headerless"
				type="info"
				:text="t('faktura', 'This bank exports without column titles; the columns are fixed by the preset.')" />
			<div class="csv-mapping__grid">
				<NcTextField
					v-if="!headerless"
					v-model="skipLinesText"
					type="number"
					min="0"
					:label="t('faktura', 'Lines before the column titles')" />
				<NcSelect
					v-model="form.dateFormat"
					:inputLabel="t('faktura', 'Date format')"
					:options="DATE_FORMATS"
					:clearable="false" />
				<NcSelect
					v-model="decimal"
					:inputLabel="t('faktura', 'Decimal separator')"
					:options="decimalOptions"
					label="label"
					:clearable="false" />
				<NcSelect
					v-model="form.encoding"
					:inputLabel="t('faktura', 'Character encoding')"
					:options="encodings"
					:clearable="false" />
			</div>
			<div v-if="!headerless" class="csv-mapping__grid">
				<NcSelect
					v-for="field in fields"
					:key="field.key"
					v-model="form.columns[field.key]"
					:inputLabel="field.label + (field.required ? ' *' : '')"
					:options="header"
					:multiple="!!field.multiple"
					:placeholder="t('faktura', 'not in file')" />
			</div>
			<p v-if="!headerless" class="csv-mapping__hint">
				{{ t('faktura', 'Map either one signed amount column, or the credit and debit columns.') }}
			</p>
			<div class="csv-mapping__scroll">
				<table class="csv-mapping__preview">
					<thead v-if="!headerless">
						<tr>
							<th v-for="(name, i) in header" :key="i">
								{{ name }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="(row, r) in sampleRows" :key="r">
							<td v-for="(cell, c) in row" :key="c">
								{{ cell }}
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<NcCheckboxRadioSwitch v-model="save">
				{{ t('faktura', 'Save this assignment') }}
			</NcCheckboxRadioSwitch>
		</div>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AppDialog from '../components/AppDialog.vue'
import { DATE_FORMATS, guessColumns, guessFormats, mappingFields, mappingFits, presetColumns, presetForm } from '../bank.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	/** first rows of the file, split with `delimiter` */
	preview: { type: Array, required: true },
	delimiter: { type: String, required: true },
	/** stored mapping, if any */
	mapping: { type: Object, default: null },
	/** bank presets from the server: { id, name, mapping } */
	presets: { type: Array, default: () => [] },
	error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'apply'])

const fields = mappingFields()
const decimalOptions = [
	{ value: ',', label: t('faktura', 'Comma (1.234,56)') },
	{ value: '.', label: t('faktura', 'Point (1,234.56)') },
]

const form = ref({
	columns: {},
	skipLines: props.mapping?.skipLines ?? headerRowGuess(),
	dateFormat: props.mapping?.dateFormat ?? 'd.m.Y',
	decimalSeparator: props.mapping?.decimalSeparator ?? ',',
	thousandsSeparator: props.mapping?.thousandsSeparator ?? '.',
	encoding: props.mapping?.encoding ?? 'UTF-8',
})
const save = ref(true)
const preset = ref(null)
const headerless = computed(() => preset.value?.mapping.hasHeader === false)
const encodings = computed(() => [...new Set(['UTF-8', 'Windows-1252', 'ISO-8859-15', form.value.encoding])])

/**
 * Fills the form from the chosen bank preset (or goes back to guessing).
 *
 * @param {object|null} chosen preset
 */
function applyPreset(chosen) {
	if (!chosen) {
		guess()
		return
	}
	Object.assign(form.value, presetForm(chosen, props.preview))
}

/** First row that looks like column titles (some banks put account details above them). */
function headerRowGuess() {
	const index = props.preview.slice(0, 30).findIndex((row) => guessColumns(row).bookingDate)
	return Math.max(0, index)
}

const skipLinesText = computed({
	get: () => String(form.value.skipLines),
	set: (value) => { form.value.skipLines = Math.max(0, parseInt(value, 10) || 0) },
})
const decimal = computed({
	get: () => decimalOptions.find((o) => o.value === form.value.decimalSeparator),
	set: (option) => {
		form.value.decimalSeparator = option.value
		form.value.thousandsSeparator = option.value === ',' ? '.' : ','
	},
})

const header = computed(() => (props.preview[form.value.skipLines] ?? []).filter((h) => h !== ''))
const sampleRows = computed(() => props.preview
	.slice(headerless.value ? form.value.skipLines : form.value.skipLines + 1)
	.filter((row) => row.length > 0)
	.slice(0, 5))

/** Re-guesses columns and formats whenever the header line changes. */
function guess() {
	if (preset.value) {
		if (!headerless.value) {
			form.value.columns = presetColumns(preset.value.mapping, props.preview[form.value.skipLines] ?? [])
		}
		return
	}
	if (props.mapping && form.value.skipLines === (props.mapping.skipLines ?? 0)
		&& (props.mapping.hasHeader === false || mappingFits(props.mapping, props.preview[form.value.skipLines] ?? []))) {
		form.value.columns = { ...props.mapping.columns }
		return
	}
	const columns = guessColumns(header.value)
	const index = (name) => (props.preview[form.value.skipLines] ?? []).indexOf(name)
	const sample = (name) => sampleRows.value.map((row) => row[index(name)] ?? '')
	const amounts = [...sample(columns.amount), ...sample(columns.credit), ...sample(columns.debit)]
	Object.assign(form.value, guessFormats(sample(columns.bookingDate), amounts))
	form.value.columns = columns
}
watch(() => form.value.skipLines, guess, { immediate: true })

/**
 * Whether a column is chosen (a name, a list of names, or an index, which may be 0).
 *
 * @param {string|number|string[]|undefined} value column reference(s)
 */
function chosen(value) {
	return Array.isArray(value) ? value.length > 0 : (value !== undefined && value !== null && value !== '')
}

const valid = computed(() => {
	const c = form.value.columns
	return chosen(c.bookingDate) && (chosen(c.amount) || (chosen(c.credit) && chosen(c.debit)))
})

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: t('faktura', 'Continue'),
		variant: 'primary',
		disabled: !valid.value,
		callback: () => {
			const columns = Object.fromEntries(Object.entries(form.value.columns)
				.filter(([, value]) => chosen(value)))
			const base = preset.value?.mapping ?? {}
			emit('apply', {
				...base,
				...form.value,
				columns,
				delimiter: base.delimiter ?? props.delimiter,
				hasHeader: base.hasHeader ?? true,
			}, save.value)
			return false
		},
	},
])
</script>

<style scoped>
.csv-mapping {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}

.csv-mapping__hint {
	color: var(--color-text-maxcontrast);
}

.csv-mapping__grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(min(220px, 100%), 1fr));
	gap: 8px 16px;
}

.csv-mapping__scroll {
	overflow-x: auto;
	max-height: 220px;
}

.csv-mapping__preview {
	border-collapse: collapse;
	font-size: 0.9em;
}

.csv-mapping__preview th,
.csv-mapping__preview td {
	padding: 4px 8px;
	border-bottom: 1px solid var(--color-border);
	white-space: nowrap;
	text-align: start;
}

.csv-mapping__preview th {
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}
</style>
