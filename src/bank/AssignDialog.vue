<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="t('faktura', 'Assign transaction')"
		:input="loading ? null : rows"
		:busy="busy"
		size="normal"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<div class="assign">
			<p>
				<strong>{{ formatMoney(Math.abs(entry.amount), entry.currency) }}</strong>
				{{ entry.amount > 0 ? t('faktura', 'from {name}', { name: entry.counterpartyName || '?' }) : t('faktura', 'to {name}', { name: entry.counterpartyName || '?' }) }}
				<br>
				<span class="assign__muted">{{ entry.remittance }}</span>
			</p>
			<NcNoteCard
				v-if="error"
				v-reveal="error"
				type="error"
				:text="error" />
			<NcLoadingIcon v-if="loading" :size="32" />
			<template v-else>
				<div v-for="(row, i) in rows" :key="i" class="assign__row">
					<NcSelect
						v-model="row.document"
						:inputLabel="t('faktura', 'Document')"
						:options="candidates"
						:getOptionLabel="(d) => d.number + ' · ' + d.customerName + ' · ' + (d.refund ? t('faktura', 'Paid too much: {amount}', { amount: formatMoney(d.openAmount, d.currency) }) : formatMoney(d.openAmount, d.currency)) + (d.writtenOff > 0 ? ' · ' + t('faktura', 'Written off') : '')"
						@update:modelValue="(d) => onDocument(row, d)" />
					<AmountField v-model="row.amount" :currency="entry.currency" :label="t('faktura', 'Amount')" />
					<NcButton
						v-if="rows.length > 1"
						variant="tertiary"
						:aria-label="t('faktura', 'Remove')"
						@click="rows.splice(i, 1)">
						×
					</NcButton>
					<NcCheckboxRadioSwitch v-if="row.document?.discountAmount > 0" v-model="row.withDiscount" class="assign__discount">
						{{ t('faktura', 'With cash discount: the rest of up to {amount} counts as paid (agreed until {date})', { amount: formatMoney(row.document.discountAmount, entry.currency), date: formatDate(row.document.discountUntil) }) }}
					</NcCheckboxRadioSwitch>
				</div>
				<NcButton variant="secondary" @click="rows.push({ document: null, amount: '', withDiscount: false })">
					{{ t('faktura', 'Add another document') }}
				</NcButton>
				<p class="assign__muted">
					{{ t('faktura', 'Not assigned: {amount}', { amount: formatMoney(remaining, entry.currency) }) }}
				</p>
			</template>
		</div>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import AmountField from '../components/AmountField.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText } from '../api.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { inputDecimal } from '../format.js'
import { amountCents, centsToDecimal, parseAmount } from '../money.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	entry: { type: Object, required: true },
	/** allocations to start with (from a proposal) */
	initial: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'booked'])

const documents = ref([])
const loading = ref(true)
const busy = ref(false)
const error = ref('')
const rows = ref([{ document: null, amount: '', withDiscount: false }])

const candidates = computed(() => documents.value.filter((d) => (props.entry.amount > 0 ? d.type === 'invoice' && !d.refund : d.type === 'credit_note' || d.refund) && d.currency === props.entry.currency))

/** Cents still unassigned, from the amounts typed so far. */
const remaining = computed(() => {
	return rows.value.reduce((left, row) => left - (amountCents(row.amount) ?? 0), Math.abs(props.entry.amount))
})

/**
 * Proposes the amount, and the cash discount if exactly that is missing
 *
 * @param {object} row row of the form
 * @param {object|null} document chosen document
 */
function onDocument(row, document) {
	if (document && !row.amount) {
		row.amount = inputDecimal(centsToDecimal(Math.min(document.openAmount || remaining.value, remaining.value)))
	}
	row.withDiscount = !!document && document.discountAmount > 0 && amountCents(row.amount) === document.openAmount - document.discountAmount
}

onMounted(async () => {
	try {
		documents.value = await api.bank.openDocuments(props.companyId)
		if (props.initial.length) {
			rows.value = props.initial.map((a) => ({
				document: documents.value.find((d) => d.id === a.documentId) ?? null,
				amount: inputDecimal(centsToDecimal(a.amount)),
				withDiscount: a.discount > 0,
			}))
		}
	} catch (e) {
		error.value = errorText(e)
	} finally {
		loading.value = false
	}
})

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: t('faktura', 'Book payment'),
		variant: 'primary',
		disabled: busy.value || loading.value || remaining.value < 0 || rows.value.some((r) => !r.document || amountCents(r.amount) === null),
		callback: () => {
			book()
			return false
		},
	},
])

async function book() {
	busy.value = true
	error.value = ''
	try {
		const allocations = rows.value.map((r) => ({ documentId: r.document.id, amount: parseAmount(r.amount), withDiscount: r.withDiscount && r.document.discountAmount > 0 }))
		await api.bank.confirm(props.companyId, props.entry.id, allocations)
		emit('booked')
	} catch (e) {
		error.value = Object.values(e.fields ?? {}).map((m) => t('faktura', m)).join(' ') || errorText(e)
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.assign {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}

.assign__row {
	display: grid;
	grid-template-columns: 1fr 140px auto;
	gap: 8px;
	align-items: end;
}

.assign__discount {
	grid-column: 1 / -1;
}

.assign__muted {
	color: var(--color-text-maxcontrast);
}
</style>
