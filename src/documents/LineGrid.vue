<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Item lines of a document as a grid: headers sit exactly over their inputs,
  amounts are right-aligned. Keyboard: Enter goes to the next line (and adds
  one after the last), Alt+↑/↓ moves a line. Lines can also be dragged by
  their handle. Narrow containers get one card per line.
-->
<template>
	<div ref="root" class="linegrid" :style="{ '--linegrid-cols': columns }">
		<div class="linegrid__row linegrid__head" aria-hidden="true">
			<span />
			<span>{{ t('faktura', 'Description') }}</span>
			<span class="num">{{ t('faktura', 'Quantity') }}</span>
			<span>{{ t('faktura', 'Unit') }}</span>
			<span class="num">{{ t('faktura', 'Unit price') }}</span>
			<span v-if="discountShown" class="num">{{ t('faktura', 'Discount') }}</span>
			<span v-if="!smallBusiness">{{ t('faktura', 'VAT') }}</span>
			<span class="num">{{ t('faktura', 'Amount') }}</span>
			<span />
		</div>
		<div
			v-for="(line, i) in lines"
			:key="line.key"
			class="linegrid__row linegrid__line"
			:class="{ 'linegrid__line--drop': dropIndex === i && dragIndex !== i, 'linegrid__line--open': openLine === line.key }"
			:data-index="i"
			@focusin="setFocused(line.key)"
			@focusout="setFocused(null)"
			@keydown="onKeydown($event, i)"
			@dragover.prevent="dropIndex = i"
			@drop.prevent="drop(i)">
			<span
				class="linegrid__handle"
				:draggable="editable ? 'true' : 'false'"
				:title="editable ? t('faktura', 'Drag to reorder (or Alt+↑/↓)') : ''"
				@dragstart="dragStart($event, i)"
				@dragend="dragIndex = dropIndex = null">
				<span class="linegrid__pos">{{ i + 1 }}</span>
				<span v-if="editable" class="linegrid__grip" aria-hidden="true">⋮⋮</span>
			</span>
			<div class="linegrid__name">
				<input
					v-model="line.name"
					data-field="name"
					:disabled="!editable"
					:class="{ invalid: errors[`lines.${i}.name`] }"
					:placeholder="t('faktura', 'Description')"
					:aria-label="t('faktura', 'Description of line {n}', { n: i + 1 })">
				<textarea
					v-if="editable || line.description"
					v-model="line.description"
					class="linegrid__details"
					:class="{ invalid: errors[`lines.${i}.description`] }"
					:disabled="!editable"
					rows="1"
					:placeholder="t('faktura', 'Details (optional)')"
					:aria-label="t('faktura', 'Details')" />
				<input
					v-if="(editable && showOrderPosition) || line.orderPosition"
					v-model="line.orderPosition"
					:disabled="!editable"
					class="linegrid__order"
					maxlength="32"
					:class="{ invalid: errors[`lines.${i}.orderPosition`] }"
					:placeholder="t('faktura', 'Order position (optional)')"
					:title="t('faktura', 'Position number in the customer\'s order, e.g. for e-rechnung.gv.at')"
					:aria-label="t('faktura', 'Order position')">
			</div>
			<label class="linegrid__cell">
				<span class="linegrid__label">{{ t('faktura', 'Quantity') }}</span>
				<input
					v-model="line.quantity"
					data-field="quantity"
					class="num"
					inputmode="decimal"
					:disabled="!editable"
					:aria-label="t('faktura', 'Quantity of line {n}', { n: i + 1 })"
					:class="{ invalid: errors[`lines.${i}.quantity`] || (line.quantity !== '' && typedE6(line.quantity) === null) }">
			</label>
			<label class="linegrid__cell">
				<span class="linegrid__label">{{ t('faktura', 'Unit') }}</span>
				<select v-model="line.unitCode" :disabled="!editable" :aria-label="t('faktura', 'Unit of line {n}', { n: i + 1 })">
					<option v-for="(label, code) in units" :key="code" :value="code">
						{{ label }}
					</option>
				</select>
			</label>
			<label class="linegrid__cell linegrid__suffix">
				<span class="linegrid__label">{{ t('faktura', 'Unit price') }}</span>
				<input
					v-model="line.unitPrice"
					class="num"
					inputmode="decimal"
					:disabled="!editable"
					:aria-label="t('faktura', 'Unit price of line {n}', { n: i + 1 })"
					:class="{ invalid: errors[`lines.${i}.unitPrice`] || (line.unitPrice !== '' && typedE6(line.unitPrice) === null) }">
				<span class="linegrid__unit" aria-hidden="true">{{ currencySymbol }}</span>
			</label>
			<label v-if="discountShown" class="linegrid__cell linegrid__suffix">
				<span class="linegrid__label">{{ t('faktura', 'Discount') }}</span>
				<input
					v-model="line.discountPercent"
					class="num"
					inputmode="decimal"
					:disabled="!editable"
					:aria-label="t('faktura', 'Discount of line {n}', { n: i + 1 })"
					:class="{ invalid: errors[`lines.${i}.discountPercent`] || (line.discountPercent && typedE6(line.discountPercent) === null) }">
				<span class="linegrid__unit" aria-hidden="true">%</span>
			</label>
			<label v-if="!smallBusiness" class="linegrid__cell">
				<span class="linegrid__label">{{ t('faktura', 'VAT') }}</span>
				<select
					v-model="line.vatRateKey"
					:disabled="!editable"
					:aria-label="t('faktura', 'VAT rate of line {n}', { n: i + 1 })"
					:class="{ invalid: errors[`lines.${i}.vatRateKey`] }">
					<option v-for="rate in vatRates" :key="rate.key" :value="rate.key">
						{{ rate.category === 'S' ? formatDecimal(rate.rate, 0) + ' %' : rate.label }}
					</option>
				</select>
			</label>
			<span class="linegrid__amount num">
				{{ lineAmount(line) }}
			</span>
			<NcButton
				v-if="editable"
				class="linegrid__remove"
				variant="tertiary"
				size="small"
				:aria-label="t('faktura', 'Remove line')"
				@click="remove(i)">
				<template #icon>
					<NcIconSvgWrapper :path="mdiClose" :size="18" />
				</template>
			</NcButton>
			<p v-if="lineErrors(i)" class="linegrid__error" role="status">
				{{ lineErrors(i) }}
			</p>
		</div>

		<div v-if="editable" class="linegrid__add">
			<NcButton @click="add()">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
				{{ t('faktura', 'Line') }}
			</NcButton>
			<NcSelect
				v-if="articles.length"
				class="linegrid__article"
				:inputLabel="t('faktura', 'Add article')"
				:labelOutside="true"
				:placeholder="t('faktura', 'Search article …')"
				:aria-label-combobox="t('faktura', 'Add article')"
				:options="articles"
				:modelValue="null"
				:filterBy="(option, label, search) => (option.name + ' ' + (option.articleNumber ?? '')).toLowerCase().includes(search.toLowerCase())"
				label="name"
				@update:modelValue="addArticle" />
			<NcButton v-if="!discountShown" variant="tertiary" @click="discountOn = true">
				{{ t('faktura', '+ Discount column') }}
			</NcButton>
		</div>
	</div>
</template>

<script setup>
import { mdiClose, mdiPlus } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { formatDecimal, inputDecimal } from '../format.js'
import { centsToDecimal, typedE6, typedLineNet } from '../money.js'

const lines = defineModel('lines', { type: Array, required: true })

const props = defineProps({
	editable: { type: Boolean, default: false },
	/** unit code => label */
	units: { type: Object, default: () => ({}) },
	vatRates: { type: Array, default: () => [] },
	articles: { type: Array, default: () => [] },
	smallBusiness: { type: Boolean, default: false },
	/** field errors from the API, keyed like "lines.0.name" */
	errors: { type: Object, default: () => ({}) },
	/** order positions matter once a buyer reference is set */
	showOrderPosition: { type: Boolean, default: false },
	currency: { type: String, default: 'EUR' },
})

const root = ref(null)
const discountOn = ref(false)
const dragIndex = ref(null)
const dropIndex = ref(null)

const discountShown = computed(() => discountOn.value
	|| lines.value.some((l) => l.discountPercent && typedE6(l.discountPercent) !== 0n))

const currencySymbol = computed(() => (props.currency === 'EUR' ? '€' : props.currency))

const columns = computed(() => [
	'32px',
	'minmax(0, 1fr)',
	'64px',
	'92px',
	'108px',
	discountShown.value ? '72px' : null,
	props.smallBusiness ? null : '80px',
	'minmax(88px, max-content)',
	'32px',
].filter(Boolean).join(' '))

let keySeq = 1e6

/** Line that shows its empty details, the one with the focus */
const openLine = ref(null)
let focusedLine = null
let mouseDown = false

/**
 * The details open and close only once the mouse button is up and the click is
 * through. Else what is below moves away under the pointer and the click is lost.
 *
 * @param {number|null} key line that got the focus, null if a line lost it
 */
function setFocused(key) {
	focusedLine = key
	if (!mouseDown) {
		openLine.value = key
	}
}

/** */
function onMouseDown() {
	mouseDown = true
}

/** The click follows directly after "mouseup" */
function onMouseUp() {
	setTimeout(() => {
		mouseDown = false
		openLine.value = focusedLine
	})
}

// Touching the screen gives the same events. Dragging a line ends without "mouseup"
onMounted(() => {
	window.addEventListener('mousedown', onMouseDown, true)
	window.addEventListener('mouseup', onMouseUp, true)
	window.addEventListener('dragend', onMouseUp, true)
})
onBeforeUnmount(() => {
	window.removeEventListener('mousedown', onMouseDown, true)
	window.removeEventListener('mouseup', onMouseUp, true)
	window.removeEventListener('dragend', onMouseUp, true)
})

/** @param {number} i line index */
function lineErrors(i) {
	const texts = Object.entries(props.errors).filter(([field]) => field.startsWith(`lines.${i}.`)).map(([, text]) => t('faktura', text))
	return [...new Set(texts)].join(' ')
}

/** @param {object} line editor line */
function lineAmount(line) {
	const cents = typedLineNet(line.quantity, line.unitPrice, line.discountPercent)
	return cents === null || line.unitPrice === '' ? '' : formatDecimal(centsToDecimal(cents))
}

/**
 * Appends a line and focuses its description
 *
 * @param {object} data prefilled fields
 */
async function add(data = {}) {
	lines.value.push({
		key: ++keySeq,
		articleId: null,
		name: '',
		description: '',
		quantity: '1',
		unitCode: 'C62',
		unitPrice: '',
		discountPercent: '',
		vatRateKey: 'standard',
		orderPosition: '',
		...data,
	})
	await focus(lines.value.length - 1, data.name ? 'quantity' : 'name')
}

/** @param {object|null} article chosen in the search */
function addArticle(article) {
	if (!article) {
		return
	}
	const data = {
		articleId: article.id,
		name: article.name,
		description: article.description ?? '',
		unitCode: article.unitCode,
		unitPrice: inputDecimal(article.unitPrice),
		vatRateKey: article.vatRateKey,
	}
	// Fill the empty line a new document starts with instead of adding another
	const last = lines.value[lines.value.length - 1]
	if (last && !last.name && !last.unitPrice && !last.articleId) {
		Object.assign(last, data)
		focus(lines.value.length - 1, 'quantity')
	} else {
		add(data)
	}
}

/** @param {number} i index */
function remove(i) {
	lines.value.splice(i, 1)
}

/**
 * @param {number} from index
 * @param {number} to index
 */
function move(from, to) {
	if (to < 0 || to >= lines.value.length || from === to) {
		return
	}
	const [line] = lines.value.splice(from, 1)
	lines.value.splice(to, 0, line)
}

/**
 * @param {number} i line index
 * @param {string} field "name" or "quantity"
 */
async function focus(i, field = 'name') {
	await nextTick()
	const row = root.value?.querySelectorAll('.linegrid__line')[i]
	const el = row?.querySelector(`[data-field="${field}"]`)
	el?.focus()
	el?.select?.()
}

/**
 * @param {KeyboardEvent} event key in a line
 * @param {number} i line index
 */
function onKeydown(event, i) {
	if (!props.editable) {
		return
	}
	if (event.altKey && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
		event.preventDefault()
		const to = i + (event.key === 'ArrowUp' ? -1 : 1)
		move(i, to)
		focus(Math.max(0, Math.min(lines.value.length - 1, to)))
		return
	}
	if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && event.target.tagName !== 'TEXTAREA' && event.target.tagName !== 'BUTTON') {
		event.preventDefault()
		if (i === lines.value.length - 1) {
			add()
		} else {
			focus(i + 1)
		}
	}
}

/**
 * @param {DragEvent} event drag start on the handle
 * @param {number} i line index
 */
function dragStart(event, i) {
	dragIndex.value = i
	event.dataTransfer.effectAllowed = 'move'
	event.dataTransfer.setData('text/plain', String(i))
}

/** @param {number} i line dropped on */
function drop(i) {
	if (dragIndex.value !== null) {
		move(dragIndex.value, i)
	}
	dragIndex.value = dropIndex.value = null
}

defineExpose({ add })
</script>

<style scoped>
.linegrid {
	container-type: inline-size;
	font-variant-numeric: tabular-nums;
}

.linegrid__row {
	display: grid;
	grid-template-columns: var(--linegrid-cols);
	gap: 6px;
	align-items: start;
}

.linegrid__head {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
	padding: 4px 0;
	border-bottom: 1px solid var(--color-border-dark);
}

.linegrid__head > span {
	padding-inline: 9px;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.linegrid__line {
	padding: 6px 0;
	border-bottom: 1px solid var(--color-border);
}

.linegrid__line--drop {
	box-shadow: 0 -2px 0 var(--color-primary-element);
}

.linegrid input,
.linegrid select,
.linegrid textarea {
	width: 100%;
	min-width: 0;
	margin: 0;
	font: inherit;
	color: var(--color-main-text);
	background-color: transparent;
	border: 1px solid transparent;
	border-radius: var(--border-radius-large);
	min-height: 34px;
	padding: 4px 8px;
}

.linegrid select {
	padding-inline-end: 22px;
}

.linegrid__line:hover input,
.linegrid__line:hover select,
.linegrid__line:hover textarea,
.linegrid input:focus,
.linegrid select:focus,
.linegrid textarea:focus,
.linegrid input:placeholder-shown {
	border-color: var(--color-border-maxcontrast);
	background-color: var(--color-main-background);
}

.linegrid input:disabled,
.linegrid select:disabled,
.linegrid textarea:disabled {
	border-color: transparent !important;
	background-color: transparent !important;
	opacity: 1;
	cursor: default;
	appearance: none;
}

.linegrid .invalid {
	border-color: var(--color-error) !important;
}

.linegrid__handle {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 2px;
	min-height: 34px;
	color: var(--color-text-maxcontrast);
}

.linegrid__handle[draggable='true'] {
	cursor: grab;
}

.linegrid__grip {
	display: none;
	letter-spacing: -3px;
}

.linegrid__line:hover .linegrid__handle[draggable='true'] .linegrid__grip {
	display: inline;
}

.linegrid__line:hover .linegrid__handle[draggable='true'] .linegrid__pos {
	display: none;
}

.linegrid__name {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.linegrid__name [data-field='name'] {
	font-weight: 600;
}

.linegrid__details {
	resize: none;
	field-sizing: content;
	min-height: 30px !important;
	font-size: 0.92em !important;
	color: var(--color-text-maxcontrast) !important;
}

/* Empty details only take room while the line is being edited */
.linegrid__line:not(.linegrid__line--open) .linegrid__details:placeholder-shown {
	display: none;
}

.linegrid__order {
	max-width: 16em;
	font-size: 0.92em !important;
}

.linegrid__cell {
	display: block;
	position: relative;
}

.linegrid__label {
	display: none;
}

.linegrid__suffix input {
	padding-inline-end: 22px;
}

.linegrid__unit {
	position: absolute;
	inset-inline-end: 8px;
	bottom: 8px;
	color: var(--color-text-maxcontrast);
	pointer-events: none;
}

.linegrid__amount {
	padding: 7px 9px 0;
	font-weight: 600;
	white-space: nowrap;
}

.linegrid__head > .num,
.num {
	text-align: end;
}

.linegrid__error {
	grid-column: 1 / -1;
	padding-inline: 9px;
	color: var(--color-text-error, var(--color-error));
}

.linegrid__remove {
	opacity: 0.4;
}

.linegrid__line:hover .linegrid__remove,
.linegrid__remove:focus-visible {
	opacity: 1;
}

.linegrid__add {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px 12px;
	padding-top: 12px;
}

.linegrid__article {
	flex: 1 1 240px;
	max-width: 420px;
	margin: 0 !important;
}

/* Laptops: the description gets a row of its own, the numbers stay below their headings */
@container (min-width: 640.02px) and (max-width: 860px) {
	.linegrid__line::before {
		content: '';
		grid-row: 2;
		grid-column: span 2;
	}

	.linegrid__line > * {
		grid-row: 2;
	}

	.linegrid__handle {
		grid-area: 1 / 1;
	}

	.linegrid__name {
		grid-area: 1 / 2 / 2 / -2;
	}

	.linegrid__remove {
		grid-area: 1 / -2;
	}

	.linegrid__error {
		grid-row: 3;
	}
}

/* One card per line when the editor is narrow */
@container (max-width: 640px) {
	.linegrid__head {
		display: none;
	}

	.linegrid__line {
		grid-template-columns: repeat(4, minmax(0, 1fr));
		position: relative;
		border: 1px solid var(--color-border);
		border-radius: var(--border-radius-large);
		padding: 8px;
		margin-bottom: 8px;
	}

	.linegrid__handle {
		position: absolute;
		inset-inline-start: 4px;
		top: 8px;
		min-height: 0;
	}

	.linegrid__name {
		grid-column: 1 / -1;
		padding-inline: 22px 34px;
	}

	.linegrid__label {
		display: block;
		font-size: 0.85em;
		color: var(--color-text-maxcontrast);
		padding-inline-start: 2px;
	}

	.linegrid input,
	.linegrid select {
		border-color: var(--color-border-maxcontrast);
	}

	.linegrid__amount {
		grid-column: 1 / -1;
	}

	.linegrid__remove {
		position: absolute !important;
		inset-inline-end: 4px;
		top: 6px;
		opacity: 1;
	}
}

/* Phones: quantity and unit, then price and VAT, two per row */
@container (max-width: 420px) {
	.linegrid__line {
		grid-template-columns: repeat(2, minmax(0, 1fr));
	}
}
</style>
