<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="vat-return">
		<div class="vat-return__header">
			<h2>{{ report ? t('faktura', 'Advance VAT return ({form})', { form: report.form }) : t('faktura', 'Advance VAT return') }}</h2>
			<NcSelect
				v-model="year"
				class="vat-return__select"
				:inputLabel="t('faktura', 'Year')"
				:options="years"
				:clearable="false"
				@update:modelValue="load" />
			<NcSelect
				v-model="period"
				class="vat-return__select"
				:inputLabel="t('faktura', 'Period')"
				:options="periods"
				:reduce="(o) => o.value"
				:clearable="false"
				@update:modelValue="load" />
		</div>
		<NcNoteCard type="warning">
			{{ t('faktura', 'Figures to transfer to FinanzOnline or ELSTER by hand. Faktura does not file the return. Please check them, ideally with a tax advisor.') }}
		</NcNoteCard>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />
		<template v-else-if="report">
			<NcNoteCard v-if="report.smallBusiness" type="info">
				{{ t('faktura', 'The company is a small business: usually no advance VAT return is required. It is needed when you owe VAT anyway, e.g. for services from other EU countries (reverse charge) or intra-Community acquisitions above the threshold. Faktura does not include such purchases yet: add them to the return yourself.') }}
			</NcNoteCard>
			<NcNoteCard v-else type="info">
				{{ t('faktura', 'VAT that you owe yourself as the customer is not included: services from abroad and other reverse charge purchases, and goods bought in other EU countries. Please add them to the return yourself.') }}
			</NcNoteCard>
			<LateRecords :late="report.late" :currency="report.currency" />
			<p class="muted">
				{{ report.cashBasis
					? t('faktura', 'VAT on payments received (cash basis) and cash sales from {from} to {to}; input tax by receipt date.', { from: formatDate(report.from), to: formatDate(report.to) })
					: t('faktura', 'VAT on invoices issued and cash sales from {from} to {to}; input tax by receipt date.', { from: formatDate(report.from), to: formatDate(report.to) }) }}
			</p>
			<div class="vat-return__scroll">
				<table v-stack-table class="vat-return__table">
					<thead>
						<tr>
							<th>{{ t('faktura', 'Form field') }}</th>
							<th class="num">
								{{ t('faktura', 'Assessment basis') }}
							</th>
							<th class="num">
								{{ t('faktura', 'Tax') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="f in report.fields" :key="f.key" :class="{ 'vat-return__total': f.key === report.fields[report.fields.length - 1].key }">
							<td>{{ f.label }}</td>
							<td class="num">
								{{ f.base ? money(f.base) : '' }}
							</td>
							<td class="num">
								{{ f.tax || f.key === report.fields[report.fields.length - 1].key ? money(f.tax) : '' }}
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<template v-if="report.unreported.length">
				<h3>{{ t('faktura', 'Not in this return') }}</h3>
				<p class="muted">
					{{ t('faktura', 'For example services to businesses in other EU countries (reported in the EC sales list only) or rates the form has no field for.') }}
				</p>
				<ul>
					<li v-for="(u, i) in report.unreported" :key="i">
						{{ formatDate(u.date) }} · {{ u.document }} · {{ u.category }} · {{ money(u.base) }}
					</li>
				</ul>
			</template>
		</template>
	</div>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import LateRecords from './LateRecords.vue'
import { api, errorText } from '../api.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'

const props = defineProps({
	companyId: { type: Number, required: true },
})

const now = new Date()
const years = Array.from({ length: 6 }, (_, i) => now.getFullYear() - i)
const monthNames = Array.from({ length: 12 }, (_, i) => new Date(2000, i, 1).toLocaleDateString(undefined, { month: 'long' }))
const periods = [
	...monthNames.map((name, i) => ({ value: String(i + 1).padStart(2, '0'), label: name })),
	...[1, 2, 3, 4].map((q) => ({ value: 'Q' + q, label: t('faktura', 'Quarter {q}', { q }) })),
]
// Default: the previous month, which is usually due now
const previous = new Date(now.getFullYear(), now.getMonth() - 1, 1)
const year = ref(previous.getFullYear())
const period = ref(String(previous.getMonth() + 1).padStart(2, '0'))
const report = ref(null)
const loading = ref(true)
const error = ref('')

/** @param {number} cents amount */
function money(cents) {
	return formatMoney(cents, report.value?.currency ?? 'EUR')
}

let requestId = 0

async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	try {
		const data = await api.vatReturn(props.companyId, year.value, period.value)
		if (id === requestId) {
			report.value = data
		}
	} catch (e) {
		if (id === requestId) {
			report.value = null
			error.value = errorText(e)
		}
	} finally {
		if (id === requestId) {
			loading.value = false
		}
	}
}

onMounted(load)
</script>

<style scoped>
.vat-return {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
	max-width: 1100px;
}

.vat-return__header {
	display: flex;
	align-items: flex-end;
	gap: 16px;
	flex-wrap: wrap;
	margin-bottom: 8px;
}

.vat-return__header h2 {
	margin: 0 auto 8px 0;
}

.vat-return__select {
	min-width: 150px;
}

.vat-return__scroll {
	overflow-x: auto;
}

.vat-return__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 12px;
}

.vat-return__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.vat-return__table td {
	padding: 8px;
	white-space: normal;
	border-bottom: 1px solid var(--color-border);
}

.vat-return__total td {
	font-weight: bold;
	border-top: 2px solid var(--color-border-dark);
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
