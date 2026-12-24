<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Renders a form from a field list, so the master data forms share layout,
  error display and input handling.
  Field: { key, label, type: 'text'|'email'|'textarea'|'select'|'switch'|'number'|'bankAccounts'|'section', options, required, wide, span (1-6 in steps of 0.5, sectioned layout), helper, description (always shown below a switch),
    hint (text fields: function of the value, returns a warning that does not block saving, or '') }
-->
<template>
	<div class="entity-form" :class="{ 'entity-form--sectioned': sectioned }">
		<nav v-if="sectioned && groups.length > 1" class="entity-form__nav" :aria-label="t('faktura', 'Sections')">
			<button
				v-for="(group, i) in groups"
				:key="group.key"
				type="button"
				class="entity-form__nav-item"
				:class="{ 'entity-form__nav-item--active': i === active }"
				:aria-current="i === active ? 'true' : undefined"
				@click="jump(i)">
				<span class="entity-form__nav-label">{{ group.label }}</span>
				<span
					v-if="groupHasError(group)"
					class="entity-form__nav-error"
					:title="t('faktura', 'has errors')"
					:aria-label="t('faktura', 'has errors')" />
				<span v-else-if="groupFilled(group)" class="entity-form__nav-count">{{ groupFilled(group) }}</span>
			</button>
		</nav>
		<div
			ref="scroller"
			class="entity-form__body"
			@scroll.passive="onScroll"
			@focusin="onFocus"
			@focusout="focused = null">
			<component
				:is="sectioned ? 'section' : 'div'"
				v-for="group in renderGroups"
				:key="group.key"
				:ref="(el) => { if (el) sectionEls[group.key] = el }"
				:class="sectioned ? 'entity-form__card' : 'entity-form__flat'"
				:aria-label="sectioned ? group.label : undefined">
				<h3 v-if="sectioned && groups.length > 1" class="entity-form__card-title">
					{{ group.label }}
				</h3>
				<div class="entity-form__grid">
					<template v-for="field in group.fields" :key="field.key">
						<h3 v-if="field.type === 'section'" class="entity-form__section">
							{{ field.label }}
						</h3>
						<NcSelect
							v-else-if="field.type === 'select'"
							class="entity-form__field"
							:class="spanClass(field)"
							:data-key="field.key"
							:inputLabel="label(field)"
							:options="field.options"
							:modelValue="field.options.find((o) => o.value === modelValue[field.key]) ?? null"
							:clearable="!field.required"
							label="label"
							@update:modelValue="set(field.key, $event?.value ?? null)" />
						<div v-else-if="field.type === 'switch'" class="entity-form__field entity-form__field--wide">
							<NcCheckboxRadioSwitch
								class="entity-form__switch"
								type="switch"
								:modelValue="!!modelValue[field.key]"
								@update:modelValue="set(field.key, $event)">
								{{ field.label }}
							</NcCheckboxRadioSwitch>
							<p v-if="field.description" class="entity-form__description">
								{{ field.description }}
							</p>
						</div>
						<BankAccountsField
							v-else-if="field.type === 'bankAccounts'"
							class="entity-form__field entity-form__field--wide"
							:data-key="field.key"
							:modelValue="modelValue[field.key] ?? []"
							:errors="errors"
							:holder="modelValue.name ?? ''"
							@update:modelValue="set(field.key, $event)" />
						<NcTextArea
							v-else-if="field.type === 'textarea'"
							class="entity-form__field entity-form__field--wide"
							:data-key="field.key"
							:label="label(field)"
							:modelValue="modelValue[field.key] ?? ''"
							:error="!!errors[field.key]"
							:helperText="errorText(field)"
							resize="vertical"
							@update:modelValue="set(field.key, $event)" />
						<NcTextField
							v-else
							class="entity-form__field"
							:class="[spanClass(field), { 'entity-form__field--hint': !errors[field.key] && hintText(field) }]"
							:data-key="field.key"
							:type="field.type ?? 'text'"
							:label="label(field)"
							:modelValue="modelValue[field.key] ?? ''"
							:error="!!errors[field.key]"
							:helperText="errorText(field)"
							:inputmode="field.inputmode"
							@update:modelValue="set(field.key, $event)" />
					</template>
				</div>
			</component>
		</div>
	</div>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, nextTick, ref, watch } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import BankAccountsField from './BankAccountsField.vue'

const props = defineProps({
	fields: { type: Array, required: true },
	modelValue: { type: Object, required: true },
	errors: { type: Object, default: () => ({}) },
	/** one card per section with a section navigation on the side, for dialogs */
	sectioned: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue'])

/** Field key that has the focus: its helper text is shown only then */
const focused = ref(null)
/** Section that is scrolled into view */
const active = ref(0)
const scroller = ref(null)
const sectionEls = {}

/** Fields split at their section headings */
const groups = computed(() => {
	const result = []
	for (const field of props.fields) {
		if (field.type === 'section' || result.length === 0) {
			result.push({ key: field.key, label: field.type === 'section' ? field.label : t('faktura', 'General'), fields: [] })
			if (field.type === 'section') {
				continue
			}
		}
		result.at(-1).fields.push(field)
	}
	return result
})

const renderGroups = computed(() => (props.sectioned ? groups.value : [{ key: 'all', label: '', fields: props.fields }]))

/** @param {{fields: object[]}} group section */
function groupHasError(group) {
	return group.fields.some((f) => props.errors[f.key] || Object.keys(props.errors).some((k) => k.startsWith(f.key + '.')))
}

/**
 * Number of filled fields of a section, shown in the navigation
 *
 * @param {{fields: object[]}} group section
 */
function groupFilled(group) {
	return group.fields.reduce((sum, f) => {
		const value = props.modelValue[f.key]
		if (Array.isArray(value)) {
			return sum + value.length
		}
		return sum + (f.type !== 'switch' && value !== undefined && value !== null && String(value).trim() !== '' ? 1 : 0)
	}, 0)
}

/**
 * Column span: wide fields take the whole row, in the sectioned layout
 * the others 1 to 6 sixths of the row (half steps allowed)
 *
 * @param {object} field field definition
 */
function spanClass(field) {
	if (field.wide) {
		return 'entity-form__field--wide'
	}
	return props.sectioned ? 'entity-form__field--span-' + Math.round((field.span ?? 3) * 2) : undefined
}

/** @param {number} i section index */
function jump(i) {
	active.value = i
	const el = sectionEls[groups.value[i].key]
	el?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
	el?.querySelector('input, textarea')?.focus({ preventScroll: true })
}

/** Highlights the section at the top of the scrolled area */
function onScroll() {
	const box = scroller.value
	if (!box) {
		return
	}
	if (box.scrollTop + box.clientHeight >= box.scrollHeight - 4) {
		active.value = groups.value.length - 1
		return
	}
	const top = box.getBoundingClientRect().top + 48
	let current = 0
	groups.value.forEach((g, i) => {
		if ((sectionEls[g.key]?.getBoundingClientRect().top ?? Infinity) <= top) {
			current = i
		}
	})
	active.value = current
}

// After a failed save, show the first section or field with an error
watch(() => props.errors, async () => {
	if (!props.sectioned && Object.keys(props.errors).length > 0) {
		await nextTick()
		const first = props.fields.find((f) => groupHasError({ fields: [f] }))
		const el = scroller.value?.querySelector(`[data-key="${first?.key}"]`)
		el?.scrollIntoView?.({ behavior: 'smooth', block: 'center' })
		;(el?.matches('input, textarea') ? el : el?.querySelector('input, textarea'))?.focus({ preventScroll: true })
		return
	}
	const i = groups.value.findIndex(groupHasError)
	if (props.sectioned && i >= 0) {
		await nextTick()
		active.value = i
		sectionEls[groups.value[i].key]?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
	}
})

/** @param {FocusEvent} event focus inside the form */
function onFocus(event) {
	focused.value = event.target.closest('[data-key]')?.dataset.key ?? null
}

/** Two fields can change before the parent hands the first change back, e.g. when the browser fills in an address */
let latest = props.modelValue
watch(() => props.modelValue, (value) => {
	latest = value
}, { flush: 'sync' })

/**
 *
 * @param {string} key field key
 * @param {*} value new value
 */
function set(key, value) {
	latest = { ...latest, [key]: value }
	emit('update:modelValue', latest)
}

/**
 *
 * @param {object} field field definition
 */
function label(field) {
	return field.required ? field.label + ' *' : field.label
}

/**
 *
 * @param {object} field field definition
 */
function errorText(field) {
	// Server messages are English source strings, translated here
	if (props.errors[field.key]) {
		return t('faktura', props.errors[field.key])
	}
	return hintText(field) || (focused.value === field.key ? (field.helper ?? '') : '')
}

/**
 *
 * @param {object} field field definition
 */
function hintText(field) {
	return field.hint?.(props.modelValue[field.key]) ?? ''
}
</script>

<style scoped>
.entity-form__switch {
	margin: 0 !important;
}

.entity-form__field--hint :deep(.input-field__helper-text-message) {
	color: var(--color-text-warning, var(--color-main-text));
}

.entity-form__description {
	color: var(--color-text-maxcontrast);
	max-width: 80ch;
}

.entity-form {
	/* room for the floating label of a first input; the dialog content clips at its top edge */
	padding-top: 8px;
}

.entity-form__grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(min(240px, 100%), 1fr));
	gap: 12px 16px;
	align-items: start;
}

.entity-form__section {
	grid-column: 1 / -1;
	margin: 12px 0 0;
	font-size: 1.1em;
}

.entity-form__field {
	margin: 0 !important;
}

.entity-form__field--wide {
	grid-column: 1 / -1;
}

/* Sectioned layout: navigation on the side, one card per section */
.entity-form--sectioned {
	display: flex;
	gap: 20px;
	height: 100%;
	min-height: 0;
	padding-top: 0;
	container-type: inline-size;
}

.entity-form__nav {
	flex: 0 0 216px;
	display: flex;
	flex-direction: column;
	gap: 2px;
	padding-top: 4px;
}

.entity-form__nav-item {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 0;
	padding: 8px 12px;
	min-height: 40px;
	border: none;
	border-radius: var(--border-radius-element, 8px);
	background: transparent;
	color: var(--color-main-text);
	font-weight: normal;
	text-align: start;
	cursor: pointer;
}

.entity-form__nav-item:hover {
	background-color: var(--color-background-hover);
}

.entity-form__nav-item:focus-visible {
	outline: 2px solid var(--color-primary-element);
	outline-offset: -2px;
}

.entity-form .entity-form__nav-item--active,
.entity-form .entity-form__nav-item--active:hover {
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-weight: 600;
}

.entity-form__nav-label {
	flex: 1;
}

.entity-form__nav-count {
	min-width: 20px;
	padding: 0 6px;
	border-radius: var(--border-radius-pill);
	background-color: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	font-size: 0.8em;
	font-weight: normal;
	text-align: center;
}

.entity-form__nav-error {
	width: 10px;
	height: 10px;
	border-radius: 50%;
	background-color: var(--color-error);
}

.entity-form--sectioned .entity-form__body {
	flex: 1;
	min-width: 0;
	overflow-y: auto;
	display: flex;
	flex-direction: column;
	gap: 16px;
	/* room for focus rings and floating labels */
	padding: 4px 6px 24px 2px;
	scroll-padding-top: 4px;
}

.entity-form__card {
	padding: 14px 18px 18px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container, 12px);
	background-color: var(--color-main-background);
}

.entity-form__card-title {
	margin: 0 0 14px;
	font-size: 1em;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	text-transform: uppercase;
	letter-spacing: 0.04em;
}

.entity-form--sectioned .entity-form__grid {
	grid-template-columns: repeat(12, minmax(0, 1fr));
	gap: 16px 14px;
}

.entity-form--sectioned .entity-form__field {
	grid-column: span 6;
	width: 100%;
	min-width: 0 !important;
	max-width: none;
}

.entity-form--sectioned .entity-form__field--span-1 { grid-column: span 1; }
.entity-form--sectioned .entity-form__field--span-2 { grid-column: span 2; }
.entity-form--sectioned .entity-form__field--span-3 { grid-column: span 3; }
.entity-form--sectioned .entity-form__field--span-4 { grid-column: span 4; }
.entity-form--sectioned .entity-form__field--span-5 { grid-column: span 5; }
.entity-form--sectioned .entity-form__field--span-7 { grid-column: span 7; }
.entity-form--sectioned .entity-form__field--span-8 { grid-column: span 8; }
.entity-form--sectioned .entity-form__field--span-9 { grid-column: span 9; }
.entity-form--sectioned .entity-form__field--span-10 { grid-column: span 10; }
.entity-form--sectioned .entity-form__field--span-11 { grid-column: span 11; }
.entity-form--sectioned .entity-form__field--span-12 { grid-column: span 12; }

.entity-form--sectioned .entity-form__field--wide {
	grid-column: 1 / -1;
}

@container (max-width: 640px) {
	.entity-form__nav {
		display: none;
	}

	.entity-form--sectioned .entity-form__field {
		grid-column: 1 / -1;
	}
}
</style>
