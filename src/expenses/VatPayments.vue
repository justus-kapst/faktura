<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- VAT paid to the tax office and refunds of a year, below the VAT return. -->
<template>
	<section class="vat-payments">
		<div class="vat-payments__header">
			<h3>{{ t('faktura', 'Payments to the tax office {year}', { year }) }}</h3>
			<NcButton v-if="canEdit" variant="secondary" @click="editing = { payment: null }">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
				{{ t('faktura', 'Record payment or refund') }}
			</NcButton>
		</div>
		<p class="muted">
			{{ counts
				? t('faktura', 'VAT paid to the tax office counts as an expense in the cash-basis summary, a refund as income. Please do not enter these payments as expenses as well.')
				: t('faktura', 'VAT paid to the tax office and refunds do not change the profit (net method). Recording them shows what you have already paid for the year. Please do not enter these payments as expenses.') }}
			<template v-if="currentCompany?.smallBusiness">
				{{ t('faktura', 'VAT that you owe for buying a fixed asset is part of its cost: please add it there instead.') }}
			</template>
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<table v-else-if="payments.length" v-stack-table class="vat-payments__table">
			<thead>
				<tr>
					<th>{{ t('faktura', 'VAT return') }}</th>
					<th>{{ t('faktura', 'Date') }}</th>
					<th>{{ t('faktura', 'Note') }}</th>
					<th class="num">
						{{ t('faktura', 'Paid') }}
					</th>
					<th class="num">
						{{ t('faktura', 'Refund') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr
					v-for="p in payments"
					:key="p.id"
					:class="{ 'vat-payments__row': canEdit }"
					:tabindex="canEdit ? 0 : undefined"
					@click="canEdit && (editing = { payment: p })"
					@keydown.enter="canEdit && (editing = { payment: p })">
					<td>{{ periodLabel(p) }}</td>
					<td>
						{{ formatDate(p.paidOn) }}
						<span v-if="counts && p.countYear !== Number(p.paidOn.slice(0, 4))" class="muted">{{ t('faktura', 'counts in {year}', { year: p.countYear }) }}</span>
					</td>
					<td>{{ p.note }}</td>
					<td class="num">
						{{ p.amount > 0 ? formatMoney(p.amount, currency) : '' }}
					</td>
					<td class="num">
						{{ p.amount < 0 ? formatMoney(-p.amount, currency) : '' }}
					</td>
				</tr>
			</tbody>
		</table>
		<p v-else-if="!loading">
			{{ t('faktura', 'Nothing recorded for this year yet.') }}
		</p>
		<VatPaymentDialog
			v-if="editing"
			:companyId="companyId"
			:payment="editing.payment"
			:year="year"
			:country="country"
			:currency="currency"
			@close="editing = null"
			@saved="saved" />
	</section>
</template>

<script setup>
import { mdiPlus } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import VatPaymentDialog from './VatPaymentDialog.vue'
import { api, errorText } from '../api.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { currentCompany, isViewer } from '../store.js'
import { periodOptions } from './vatPayments.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	year: { type: Number, required: true },
})

const emit = defineEmits(['changed'])

const payments = ref([])
const loading = ref(true)
const error = ref('')
const editing = ref(null)
const canEdit = computed(() => !isViewer.value)
const country = computed(() => currentCompany.value?.countryCode ?? 'AT')
const currency = computed(() => currentCompany.value?.currency || 'EUR')
const counts = computed(() => country.value === 'DE' || !!currentCompany.value?.smallBusiness)
const labels = computed(() => Object.fromEntries(periodOptions(country.value).map((o) => [o.value, o.label])))

/** @param {object} p payment */
function periodLabel(p) {
	return `${labels.value[p.period] ?? p.period} ${p.vatYear}`
}

let requestId = 0

/** Loads the payments of the year; a late answer for another year is ignored */
async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	payments.value = []
	try {
		const data = await api.vatPayments.list(props.companyId, props.year)
		if (id === requestId) {
			payments.value = data
		}
	} catch (e) {
		if (id === requestId) {
			error.value = errorText(e)
		}
	} finally {
		if (id === requestId) {
			loading.value = false
		}
	}
}

/** After saving or deleting */
async function saved() {
	editing.value = null
	await load()
	emit('changed')
}

watch(() => [props.companyId, props.year], load, { immediate: true })
</script>

<style scoped>
.vat-payments {
	margin-top: 32px;
}

.vat-payments__header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	flex-wrap: wrap;
	gap: 8px 16px;
}

.vat-payments__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 12px;
}

.vat-payments__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.vat-payments__table td {
	padding: 8px;
	white-space: normal;
	border-bottom: 1px solid var(--color-border);
}

.vat-payments__row,
.vat-payments__row td {
	cursor: pointer;
}

.muted {
	color: var(--color-text-maxcontrast);
}

.num {
	text-align: end !important;
	font-variant-numeric: tabular-nums;
	white-space: nowrap !important;
}
</style>
