<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Create or edit an asset; can take the data over from a booked receipt line. -->
<template>
	<AppDialog
		:name="asset ? t('faktura', 'Edit asset') : t('faktura', 'New asset')"
		:input="form"
		:busy="saving"
		size="normal"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<NcNoteCard
			v-if="message"
			v-reveal="message"
			type="error"
			:text="message" />
		<div v-if="!asset && candidates.length" class="asset-dialog__panel fk-dialog__panel">
			<NcSelect
				v-model="candidate"
				:inputLabel="t('faktura', 'Take over from a booked receipt')"
				:options="candidates"
				:placeholder="t('faktura', 'Optional')"
				label="text"
				@update:modelValue="takeOver" />
		</div>
		<div class="asset-dialog__grid">
			<NcTextField
				v-model="form.name"
				class="asset-dialog__wide"
				:label="t('faktura', 'Name')"
				:error="!!errors.name"
				:helperText="errors.name ? t('faktura', errors.name) : ''" />
			<NcTextField
				v-model="form.acquiredOn"
				type="date"
				:label="t('faktura', 'Acquired on')"
				:error="!!errors.acquiredOn" />
			<NcTextField
				v-model="form.inServiceOn"
				type="date"
				:label="t('faktura', 'Put into service on')"
				:error="!!errors.inServiceOn"
				:helperText="errors.inServiceOn ? t('faktura', errors.inServiceOn) : t('faktura', 'Empty: acquisition date')" />
			<AmountField
				v-model="form.cost"
				currency="EUR"
				:label="t('faktura', 'Acquisition cost')"
				:error="errors.cost ?? ''"
				:hint="smallBusiness ? t('faktura', 'Gross: without input tax deduction the VAT is part of the cost') : t('faktura', 'Net; with input tax not deductible the VAT is part of the cost')" />
			<AmountField
				v-if="!form.expenseLineId"
				v-model="form.inputTax"
				currency="EUR"
				:label="t('faktura', 'VAT on the purchase invoice')"
				:error="errors.inputTax ?? ''"
				:hint="t('faktura', 'Optional. Needed if you change between small business and VAT within the following years; 0 if none was shown or it could not be deducted')" />
			<NcSelect
				v-model="form.method"
				:inputLabel="t('faktura', 'Depreciation')"
				:options="methods"
				:reduce="(o) => o.id"
				:clearable="false" />
			<NcTextField
				v-if="form.method !== 'immediate' && form.method !== 'electric'"
				v-model="form.usefulLifeYears"
				type="number"
				min="1"
				max="100"
				:label="t('faktura', 'Useful life (years)')"
				:error="!!errors.usefulLifeYears"
				:helperText="isCar ? n('faktura', 'At least %n year for this car', 'At least %n years for this car', minLife) : ''" />
			<NcTextField
				v-if="form.method === 'declining'"
				v-model="form.decliningRate"
				inputmode="decimal"
				:label="t('faktura', 'Rate (%)')"
				:error="!!errors.decliningRate"
				:helperText="maxRate !== null ? t('faktura', 'At most {rate} %', { rate: maxRate }) : t('faktura', 'Not allowed for this acquisition date')" />
			<NcSelect
				v-if="rules.cars"
				v-model="form.assetType"
				:inputLabel="t('faktura', 'Kind of asset')"
				:options="types"
				:reduce="(o) => o.id"
				:clearable="false"
				@update:modelValue="raiseLife" />
			<NcCheckboxRadioSwitch
				v-if="rules.cars && (isCar || form.method === 'declining')"
				v-model="form.used"
				class="asset-dialog__switch">
				{{ t('faktura', 'Bought used') }}
			</NcCheckboxRadioSwitch>
			<NcTextField
				v-if="isCar && form.used"
				v-model="form.firstRegisteredOn"
				type="date"
				:label="t('faktura', 'First registration')"
				:error="!!errors.firstRegisteredOn"
				:helperText="errors.firstRegisteredOn ? t('faktura', errors.firstRegisteredOn) : ''" />
			<AmountField
				v-if="isCar && form.used && needsNewPrice(form.acquiredOn, form.firstRegisteredOn)"
				v-model="form.newPrice"
				currency="EUR"
				:label="t('faktura', 'New price at the first registration, incl. VAT')"
				:error="errors.newPrice ?? ''"
				:hint="t('faktura', 'Needed for used cars of up to five years')" />
			<NcTextField
				v-model="form.privatePercent"
				inputmode="decimal"
				:label="t('faktura', 'Private %')"
				:error="!!errors.privatePercent"
				:helperText="form.privateByYear.length ? t('faktura', 'From the purchase on') : ''" />
			<div v-if="form.method !== 'immediate'" class="asset-dialog__wide">
				<div v-for="(share, i) in form.privateByYear" :key="i" class="asset-dialog__share">
					<NcTextField
						v-model="share.year"
						inputmode="numeric"
						:label="t('faktura', 'From year')"
						:error="!!errors[`privateByYear.${i}.year`]"
						:helperText="errors[`privateByYear.${i}.year`] ? t('faktura', errors[`privateByYear.${i}.year`]) : ''" />
					<NcTextField
						v-model="share.percent"
						inputmode="decimal"
						:label="t('faktura', 'Private %')"
						:error="!!errors[`privateByYear.${i}.percent`]"
						:helperText="errors[`privateByYear.${i}.percent`] ? t('faktura', errors[`privateByYear.${i}.percent`]) : ''" />
					<NcButton
						variant="tertiary"
						:aria-label="t('faktura', 'Remove')"
						:title="t('faktura', 'Remove')"
						@click="form.privateByYear.splice(i, 1)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiClose" />
						</template>
					</NcButton>
				</div>
				<NcButton variant="tertiary" @click="form.privateByYear.push(nextPrivateShare(form, new Date().getFullYear()))">
					{{ t('faktura', 'Other private share later') }}
				</NcButton>
				<p v-if="errors.privateByYear" class="asset-dialog__error">
					{{ t('faktura', errors.privateByYear) }}
				</p>
			</div>
			<NcSelect
				v-if="allowance"
				v-model="form.allowance"
				:inputLabel="t('faktura', 'Investment allowance')"
				:options="allowances"
				:reduce="(o) => o.id"
				:placeholder="t('faktura', 'Not decided yet')" />
			<NcTextField
				v-model="form.disposedOn"
				type="date"
				:label="t('faktura', 'Left the business on')"
				:error="!!errors.disposedOn"
				:helperText="errors.disposedOn ? t('faktura', errors.disposedOn) : t('faktura', 'The remaining book value is written off in that year')" />
			<template v-if="form.disposedOn">
				<NcSelect
					v-model="form.disposalKind"
					:inputLabel="t('faktura', 'What happened to it')"
					:options="disposals"
					:reduce="(o) => o.id"
					:clearable="false" />
				<AmountField
					v-if="form.disposalKind === 'sold' || form.disposalKind === 'withdrawn'"
					v-model="form.proceeds"
					currency="EUR"
					:label="priceLabel"
					:error="errors.proceeds ?? ''" />
				<NcTextField
					v-if="form.disposalKind === 'sold'"
					v-model="form.proceedsOn"
					type="date"
					:label="t('faktura', 'Paid on')"
					:error="!!errors.proceedsOn"
					:helperText="t('faktura', 'Empty: on the day of the sale')" />
			</template>
			<NcTextField v-model="form.note" class="asset-dialog__wide" :label="t('faktura', 'Note')" />
		</div>
		<p v-if="becomesPrivate" class="asset-dialog__hint">
			{{ t('faktura', 'When at least half of the use is private, the asset becomes private property in Austria as a rule. Then please enter it as taken for private use, with the day and the current value.') }}
		</p>
		<p class="asset-dialog__hint">
			{{ hint }}
		</p>
		<p v-if="isCar" class="asset-dialog__hint">
			{{ t('faktura', 'Cars: a useful life of at least 8 years and at most {limit} of the cost including VAT count ({law}). Above that, interest and comprehensive insurance count only in the same proportion; please enter them reduced. Faktura reduces the sale price itself.', { limit: formatMoney(rules.cars.maxCost, 'EUR'), law: rules.cars.lifeLaw + ', ' + rules.cars.costLaw }) }}
		</p>
		<p v-else-if="rules.cars && form.method === 'declining'" class="asset-dialog__hint">
			{{ t('faktura', 'Declining balance is also not allowed for buildings, most intangible assets and equipment that runs on fossil energy ({law}).', { law: '§ 7 Abs. 1a EStG' }) }}
		</p>
		<p v-if="form.method === 'electric' && rules.electric" class="asset-dialog__hint">
			{{ t('faktura', 'Only for purely electric vehicles, new or used, bought from {from} to {to} ({law}); not for hybrids, not for vehicles taken over from private property, and not together with a special depreciation. 75 % of the cost count in the year of the purchase whatever the month, then 10, 5, 5, 3 and 2 %.', { from: formatDate(rules.electric.from), to: formatDate(rules.electric.to), law: rules.electric.law }) }}
		</p>
		<p v-if="form.disposedOn && form.disposalKind === 'sold'" class="asset-dialog__hint">
			{{ t('faktura', 'Please also write an invoice for the sale or enter it in the cash book. The price given here does not count a second time: it is only moved to the right line of the tax form.') }}
		</p>
		<p v-else-if="form.disposedOn && form.disposalKind === 'withdrawn'" class="asset-dialog__hint">
			{{ t('faktura', 'The current value counts as income. If input tax was deducted for the purchase, VAT may be due as well; Faktura does not calculate it.') }}
		</p>
		<p v-if="allowance" class="asset-dialog__hint">
			{{ t('faktura', 'The investment allowance ({law}) lowers the profit of the year of the purchase by {rate} % of the cost, for ecological investments by {eco} %, in addition to the depreciation. For new assets with a useful life of at least 4 years; not for buildings, equipment that runs on fossil energy, most intangible assets, and assets used for the investment-based part of the profit allowance. If the asset leaves within 4 years, the allowance is added back.', { law: '§ 11 EStG', rate: allowance.standard, eco: allowance.eco }) }}
			<template v-if="parseAmount(form.privatePercent) > 0">
				{{ t('faktura', 'Faktura calculates it only for the business share.') }}
			</template>
		</p>
		<p v-if="errors.allowance" class="asset-dialog__error">
			{{ t('faktura', errors.allowance) }}
		</p>
		<p v-if="errors.method" class="asset-dialog__error">
			{{ t('faktura', errors.method) }}
		</p>
	</AppDialog>
</template>

<script setup>
import { mdiClose, mdiTrashCanOutline } from '@mdi/js'
import { n, t } from '@nextcloud/l10n'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText } from '../api.js'
import { confirmAction } from '../confirm.js'
import { formatMoney } from '../dunning.js'
import { formatDate } from '../format.js'
import { parseAmount, sendDecimal } from '../money.js'
import { vReveal } from '../reveal.js'
import { allowanceRates, applyCandidate, assetToForm, disposalOptions, emptyAsset, maxDecliningRate, methodOptions, minCarLife, needsNewPrice, nextPrivateShare, typeOptions } from './assets.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** null for a new asset */
	asset: { type: Object, default: null },
	rules: { type: Object, required: true },
	smallBusiness: { type: Boolean, default: false },
	/** booked receipt line the new asset is taken from */
	receiptLine: { type: Number, default: null },
})

const emit = defineEmits(['close', 'saved'])

const form = ref(props.asset ? assetToForm(props.asset) : emptyAsset())
const errors = ref({})
const message = ref('')
const saving = ref(false)
const candidates = ref([])
const candidate = ref(null)
const methods = methodOptions(props.rules)
const types = typeOptions()
const disposals = disposalOptions()

/** Rates of the investment allowance, null where nothing can be claimed */
const allowance = computed(() => {
	const f = form.value
	const possible = f.allowance || (f.method !== 'immediate' && Number(f.usefulLifeYears) >= 4 && !f.used && f.assetType !== 'car' && !(Number(parseAmount(f.privatePercent)) > 50))
	return possible ? allowanceRates(props.rules, f.acquiredOn) : null
})
const allowances = computed(() => allowance.value
	? [
			{ id: 'standard', label: t('faktura', 'Claim {rate} %', { rate: allowance.value.standard }) },
			{ id: 'eco', label: t('faktura', 'Claim {rate} % (ecological)', { rate: allowance.value.eco }) },
			{ id: 'none', label: t('faktura', 'Do not claim') },
		]
	: [])

/** Austria: used mostly in the business first, later no longer */
const becomesPrivate = computed(() => {
	const limit = props.rules.privatePropertyFrom
	const share = (value) => Number(parseAmount(value)) || 0
	return !!limit && share(form.value.privatePercent) < limit && !form.value.disposedOn
		&& form.value.privateByYear.some((p) => share(p.percent) >= limit)
})

const priceLabel = computed(() => {
	if (form.value.disposalKind === 'withdrawn') {
		return t('faktura', 'Current value')
	}
	return props.smallBusiness ? t('faktura', 'Sale price') : t('faktura', 'Sale price without VAT')
})

const isCar = computed(() => !!props.rules.cars && form.value.assetType !== 'other')
const minLife = computed(() => minCarLife(props.rules.cars?.minLife ?? 1, form.value.acquiredOn, form.value.used ? form.value.firstRegisteredOn : ''))

/** A car chosen: the useful life is raised to the shortest one allowed */
function raiseLife() {
	if (isCar.value && Number(form.value.usefulLifeYears) < minLife.value) {
		form.value.usefulLifeYears = minLife.value
	}
}

const maxRate = computed(() => maxDecliningRate(props.rules, form.value.acquiredOn, Number(form.value.usefulLifeYears)))

const hint = computed(() => {
	const limit = formatMoney(props.rules.lowValueLimit, 'EUR')
	const first = props.rules.firstYear === 'half_year'
		? t('faktura', 'Put into service in the second half of the year: half a year\'s depreciation in the first year ({law}).', { law: '§ 7 Abs. 2 EStG' })
		: t('faktura', 'The first year counts by months, the month of acquisition included ({law}).', { law: '§ 7 Abs. 1 Satz 4 EStG' })
	const text = props.rules.lowValueNet
		? t('faktura', 'Low-value assets up to {limit} without VAT can be written off at once ({law}). This also applies if you cannot deduct the VAT: then take over the receipt, so that the VAT in the price is known.', { limit, law: props.rules.lowValueLaw })
		: t('faktura', 'Low-value assets up to {limit} can be written off at once ({law}).', { limit, law: props.rules.lowValueLaw })
	return text + ' ' + first
})

const buttons = computed(() => [
	...(props.asset ? [{ label: t('faktura', 'Delete'), variant: 'error', callback: remove }] : []),
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{ label: t('faktura', 'Save'), variant: 'primary', disabled: saving.value, callback: save },
])

/** @param {object|null} c chosen receipt line */
function takeOver(c) {
	if (c) {
		form.value = applyCandidate(form.value, c, props.rules.lowValueLimit, props.rules.lowValueNet)
	} else {
		form.value.expenseLineId = null
	}
}

/** Saves; keeps the dialog open on errors */
async function save() {
	errors.value = {}
	message.value = ''
	// The same message once more counts as a new one and is scrolled to
	await nextTick()
	const cost = parseAmount(form.value.cost)
	if (cost === null) {
		errors.value = { cost: String(form.value.cost).trim() === '' ? 'Required' : 'Invalid number' }
		message.value = t('faktura', 'Please check the highlighted fields.')
		return false
	}
	const optional = Object.fromEntries(['newPrice', 'proceeds', 'inputTax'].map((key) => [key, parseAmount(form.value[key])]))
	const invalid = Object.keys(optional).filter((key) => optional[key] === null && String(form.value[key]).trim() !== '')
	if (invalid.length) {
		errors.value = Object.fromEntries(invalid.map((key) => [key, 'Invalid number']))
		message.value = t('faktura', 'Please check the highlighted fields.')
		return false
	}
	saving.value = true
	try {
		const data = { ...form.value, ...optional, cost, decliningRate: sendDecimal(form.value.decliningRate), privatePercent: sendDecimal(form.value.privatePercent), privateByYear: form.value.privateByYear.map((p) => ({ year: p.year, percent: sendDecimal(p.percent) })), usefulLifeYears: Number(form.value.usefulLifeYears) || 0 }
		const saved = props.asset
			? await updateAsset(data)
			: await api.assets.create(props.companyId, data)
		if (saved) {
			emit('saved', saved)
		}
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = Object.keys(errors.value).length ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
	} finally {
		saving.value = false
	}
	return false
}

/**
 * Saves a changed asset; asks first when years that are over would change
 *
 * @param {object} data form values for the API
 * @return {Promise<object|null>} null when the user does not want that
 */
async function updateAsset(data) {
	try {
		return await api.assets.update(props.companyId, props.asset.id, data)
	} catch (e) {
		if (e.code !== 'past_years') {
			throw e
		}
		const agreed = await confirmAction({
			title: t('faktura', 'Change past years?'),
			subject: { name: props.asset.name },
			lines: [
				t('faktura', 'The depreciation of years that are over changes:'),
				...e.body.years.map((y) => t('faktura', '{year}: {before} → {after}', { year: y.year, before: formatMoney(y.before, 'EUR'), after: formatMoney(y.after, 'EUR') })),
				...(sendDecimal(form.value.privatePercent) !== sendDecimal(assetToForm(props.asset).privatePercent)
					? [t('faktura', 'If only the private share of later years is different, go back and choose "Other private share later".')]
					: []),
				t('faktura', 'If the tax return of such a year was already filed, it no longer matches. The useful life may usually not be changed afterwards.'),
			],
			action: t('faktura', 'Change past years'),
		})
		return agreed ? await api.assets.update(props.companyId, props.asset.id, { ...data, confirmPastYears: true }) : null
	}
}

/** Deletes the asset */
async function remove() {
	if (!await confirmAction({
		title: t('faktura', 'Delete fixed asset?'),
		subject: { name: props.asset.name },
		lines: Number(props.asset.inServiceOn.slice(0, 4)) < new Date().getFullYear()
			? [t('faktura', 'Its depreciation of past years disappears as well. If the asset was sold or scrapped, enter the date instead.')]
			: [],
		action: t('faktura', 'Delete'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return false
	}
	try {
		await api.assets.remove(props.companyId, props.asset.id)
		emit('saved', null)
	} catch (e) {
		message.value = errorText(e)
	}
	return false
}

watch(() => [form.value.used, form.value.firstRegisteredOn], () => {
	if (form.value.used === false) {
		raiseLife()
	}
})

onMounted(async () => {
	if (props.asset) {
		return
	}
	try {
		const list = await api.assets.candidates(props.companyId)
		candidates.value = list.map((c) => ({
			...c,
			text: [c.receiptDate, c.number, c.supplierName, c.description, formatMoney(c.cost, 'EUR')].filter(Boolean).join(' · '),
		}))
		candidate.value = candidates.value.find((c) => c.expenseLineId === props.receiptLine) ?? null
		if (candidate.value) {
			takeOver(candidate.value)
		}
	} catch {
		// taking over is optional
	}
})
</script>

<style scoped>
.asset-dialog__grid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 12px 16px;
	margin-top: 8px;
}

.asset-dialog__grid > * {
	margin: 0 !important;
}

.asset-dialog__grid :deep(.v-select.select) {
	/* its own minimum width is wider than a column on phones */
	min-width: 0;
	width: 100%;
}

@media (max-width: 600px) {
	.asset-dialog__grid {
		grid-template-columns: minmax(0, 1fr);
	}
}

.asset-dialog__share {
	display: grid;
	grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto;
	gap: 8px 16px;
	align-items: start;
	margin-bottom: 8px;
}

.asset-dialog__wide {
	grid-column: 1 / -1;
}

.asset-dialog__switch {
	align-self: center;
}

.asset-dialog__hint {
	margin-top: 16px;
	color: var(--color-text-maxcontrast);
}

.asset-dialog__error {
	color: var(--color-text-error, var(--color-error));
}
</style>
