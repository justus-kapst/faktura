<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="cash-basis">
		<div class="cash-basis__header">
			<h2>{{ t('faktura', 'Cash-basis accounts') }}</h2>
			<NcSelect
				v-model="year"
				class="cash-basis__year"
				:inputLabel="t('faktura', 'Year')"
				:options="years"
				:clearable="false"
				@update:modelValue="load" />
			<NcButton variant="secondary" :href="api.cashBasis.pdfUrl(companyId, year)" target="_blank">
				{{ t('faktura', 'Year-end report (PDF)') }}
			</NcButton>
			<NcButton variant="secondary" :href="api.cashBasis.csvUrl(companyId, year)">
				{{ t('faktura', 'Download CSV') }}
			</NcButton>
		</div>
		<NcNoteCard type="warning">
			{{ t('faktura', 'This summary helps to fill in the tax form but is not a tax return. Income is taken from recorded payments and the cash book, expenses from booked receipts by payment date. Please check the figures and the form fields, ideally with a tax advisor.') }}
		</NcNoteCard>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />
		<template v-else-if="report">
			<DraftNote :drafts="report.drafts" :currency="report.currency" />
			<ChangedFigures :changed="report.changed" />
			<NcNoteCard v-if="report.unregisteredAssets?.length" type="warning">
				{{ t('faktura', 'These receipts are purchases to be written off, but not in the asset register. They count in full this year instead of over the useful life:') }}
				<ul class="cash-basis__list">
					<li v-for="a in report.unregisteredAssets" :key="a.expenseLineId">
						<a :href="'#/assets/' + a.expenseLineId">{{ [a.number, a.supplierName, a.description].filter(Boolean).join(' · ') }}</a>: {{ money(a.cost) }}
					</li>
				</ul>
			</NcNoteCard>
			<NcNoteCard v-for="w in report.assetWarnings ?? []" :key="w.asset + w.reason" type="warning">
				{{ assetWarning(w) }}
				<a href="#/assets" class="cash-basis__link">{{ t('faktura', 'Open the asset register') }}</a>
			</NcNoteCard>
			<NcNoteCard v-if="report.turnOfYear?.open" type="warning">
				{{ n('faktura', 'For %n regular payment around the turn of the year it is not chosen yet in which year it counts, see below the table.', 'For %n regular payments around the turn of the year it is not chosen yet in which year they count, see below the table.', report.turnOfYear.open) }}
			</NcNoteCard>
			<p v-if="report.vatMethod === 'gross'" class="muted">
				{{ t('faktura', 'Gross method: received VAT counts as income and paid input tax as expense, VAT paid to the tax office as expense and refunds as income.') }}
			</p>
			<p v-else class="muted">
				{{ t('faktura', 'Net method: VAT is neither income nor expense; only non-deductible input tax is part of the expenses.') }}
			</p>
			<NcNoteCard v-if="report.vatMethod === 'gross' && settlements === 0" type="warning">
				{{ t('faktura', 'No VAT payments to the tax office and no refunds are recorded for this year. If there were any, the profit is not complete: please record them in the view "VAT return".') }}
			</NcNoteCard>
			<div class="cash-basis__scroll">
				<table v-stack-table class="cash-basis__table">
					<thead>
						<tr>
							<th>{{ t('faktura', 'Position') }}</th>
							<th>{{ t('faktura', 'Form field') }}</th>
							<th class="num">
								{{ t('faktura', 'Entries') }}
							</th>
							<th class="num">
								{{ t('faktura', 'Amount') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr class="cash-basis__section">
							<td colspan="4">
								{{ t('faktura', 'Income') }}
							</td>
						</tr>
						<tr>
							<td>{{ report.income.taxFreeField ? t('faktura', 'Income subject to VAT (net)') : t('faktura', 'Income (net)') }}</td>
							<td>{{ report.income.field }}</td>
							<td class="num">
								{{ report.income.count }}
							</td>
							<td class="num">
								{{ money(report.income.net - report.income.assets - report.income.small - (report.income.taxFreeField ? report.income.taxFree : 0)) }}
							</td>
						</tr>
						<tr v-if="report.income.small !== 0">
							<td>{{ t('faktura', 'Income as a small business') }}</td>
							<td>{{ report.income.smallField }}</td>
							<td />
							<td class="num">
								{{ money(report.income.small) }}
							</td>
						</tr>
						<tr v-if="report.income.taxFreeField && report.income.taxFree !== 0">
							<td>{{ t('faktura', 'Income without VAT') }}</td>
							<td>{{ report.income.taxFreeField }}</td>
							<td />
							<td class="num">
								{{ money(report.income.taxFree) }}
							</td>
						</tr>
						<tr v-if="report.income.assets !== 0">
							<td>{{ t('faktura', 'Fixed assets sold or taken for private use') }}</td>
							<td>{{ report.income.assetsField }}</td>
							<td class="num">
								{{ report.assetProceeds.length }}
							</td>
							<td class="num">
								{{ money(report.income.assets) }}
							</td>
						</tr>
						<tr v-if="report.vatMethod === 'gross'">
							<td>{{ t('faktura', 'VAT received') }}</td>
							<td>{{ report.vat.incomeField }}</td>
							<td />
							<td class="num">
								{{ money(report.vat.received) }}
							</td>
						</tr>
						<tr v-if="report.vatPayments?.refundField && report.vatPayments.refundCount">
							<td>{{ t('faktura', 'VAT refunded by the tax office') }}</td>
							<td>{{ report.vatPayments.refundField }}</td>
							<td class="num">
								{{ report.vatPayments.refundCount }}
							</td>
							<td class="num">
								{{ money(report.vatPayments.refunded) }}
							</td>
						</tr>
						<tr class="cash-basis__section">
							<td colspan="4">
								{{ t('faktura', 'Expenses') }}
							</td>
						</tr>
						<tr v-for="c in report.expenses" :key="c.category">
							<td>{{ c.label }}</td>
							<td>{{ c.field }}</td>
							<td class="num">
								{{ c.count }}
							</td>
							<td class="num">
								{{ money(c.amount) }}
							</td>
						</tr>
						<tr v-if="report.vatMethod === 'gross'">
							<td>{{ t('faktura', 'Input tax paid') }}</td>
							<td>{{ report.vat.inputTaxField }}</td>
							<td />
							<td class="num">
								{{ money(report.vat.inputTax) }}
							</td>
						</tr>
						<tr v-if="report.vatPayments?.paidField && report.vatPayments.paidCount">
							<td>{{ t('faktura', 'VAT paid to the tax office') }}</td>
							<td>{{ report.vatPayments.paidField }}</td>
							<td class="num">
								{{ report.vatPayments.paidCount }}
							</td>
							<td class="num">
								{{ money(report.vatPayments.paid) }}
							</td>
						</tr>
						<tr v-if="report.expenses.length === 0">
							<td colspan="4" class="muted">
								{{ t('faktura', 'No booked expenses paid in this year') }}
							</td>
						</tr>
					</tbody>
					<tfoot>
						<tr>
							<td colspan="3">
								{{ report.profit >= 0 ? t('faktura', 'Profit') : t('faktura', 'Loss') }}
							</td>
							<td class="num">
								{{ money(report.profit) }}
							</td>
						</tr>
					</tfoot>
				</table>
			</div>
			<TurnOfYear
				:companyId="companyId"
				:turn="report.turnOfYear"
				:currency="report.currency"
				:canEdit="!isViewer"
				@changed="load" />
			<template v-if="allowanceRows.length || report.allowances?.open.length">
				<h3>{{ t('faktura', 'Allowances') }}</h3>
				<NcNoteCard v-for="o in report.allowances.open" :key="o.name" type="info">
					{{ t('faktura', '{name}: an investment allowance of {amount} ({percent} %) is probably possible. It can only be claimed for the year of the purchase. Please decide in the asset register.', { name: o.name, amount: money(o.amount), percent: o.percent }) }}
					<a href="#/assets" class="cash-basis__link">{{ t('faktura', 'Open the asset register') }}</a>
				</NcNoteCard>
				<div v-if="allowanceRows.length" class="cash-basis__scroll">
					<table v-stack-table class="cash-basis__table">
						<thead>
							<tr>
								<th>{{ t('faktura', 'Position') }}</th>
								<th>{{ t('faktura', 'Form field') }}</th>
								<th class="num">
									{{ t('faktura', 'Amount') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="r in allowanceRows" :key="r.label + r.field">
								<td>{{ r.label }}</td>
								<td>{{ r.field }}</td>
								<td class="num">
									{{ money(r.amount) }}
								</td>
							</tr>
						</tbody>
						<tfoot>
							<tr>
								<td colspan="2">
									{{ report.allowances.profit >= 0 ? t('faktura', 'Profit after allowances') : t('faktura', 'Loss after allowances') }}
								</td>
								<td class="num">
									{{ money(report.allowances.profit) }}
								</td>
							</tr>
						</tfoot>
					</table>
				</div>
				<p v-if="report.allowances.basic > 0" class="muted">
					{{ t('faktura', 'The basic profit allowance (15 % of the profit, {law}) is granted once per person and year, also with several businesses. The tax office takes it into account by itself.', { law: '§ 10 EStG' }) }}
					<template v-if="report.allowances.owner === 'partnership'">
						{{ t('faktura', 'In a partnership the partners divide it by their share of the profit.') }}
					</template>
				</p>
				<p v-if="report.allowances.capped" class="muted">
					{{ t('faktura', 'The investment allowance is limited to costs of EUR 1 million per year.') }}
				</p>
			</template>
			<template v-if="report.vehicles?.length">
				<h3>{{ t('faktura', 'Costs per vehicle') }}</h3>
				<div class="cash-basis__scroll">
					<table v-stack-table class="cash-basis__table">
						<thead>
							<tr>
								<th>{{ t('faktura', 'Licence plate') }}</th>
								<th>{{ t('faktura', 'Name') }}</th>
								<th class="num">
									{{ t('faktura', 'Entries') }}
								</th>
								<th class="num">
									{{ t('faktura', 'Amount') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="v in report.vehicles" :key="v.plate">
								<td>{{ v.plate || t('faktura', 'without a vehicle') }}</td>
								<td>{{ v.name }}</td>
								<td class="num">
									{{ v.count }}
								</td>
								<td class="num">
									{{ money(v.amount) }}
								</td>
							</tr>
						</tbody>
					</table>
				</div>
				<p class="muted">
					{{ t('faktura', 'Booked expenses with a licence plate and all other vehicle costs, without deductible input tax and private share. Depreciation is not included.') }}
				</p>
			</template>
			<p v-for="p in (report.assetProceeds ?? []).filter((p) => p.counted < p.amount)" :key="p.name" class="muted">
				{{ t('faktura', '{name}: only {counted} of the {amount} count, in the same proportion as its cost.', { name: p.name, counted: money(p.counted), amount: money(p.amount) }) }}
			</p>
			<p v-for="nd in report.nonDeductible ?? []" :key="nd.category" class="muted">
				{{ nd.percent === 0 ? t('faktura', '{category}: {amount} do not count as expense ({law}). They may belong into another part of the tax return.', { category: nd.label, law: nd.law, amount: money(nd.amount) }) : t('faktura', '{category}: only {percent} % of {full} count as expense ({law}); {amount} are not deductible. The input tax stays deductible.', { category: nd.label, percent: nd.percent, full: money(nd.full), law: nd.law, amount: money(nd.amount) }) }}
			</p>
			<p v-if="report.vatMethod === 'net'" class="muted">
				{{ t('faktura', 'For information: VAT received {received}, deductible input tax {inputTax}.', { received: money(report.vat.received), inputTax: money(report.vat.inputTax) }) }}
			</p>
		</template>
	</div>
</template>

<script setup>
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import ChangedFigures from './ChangedFigures.vue'
import DraftNote from './DraftNote.vue'
import TurnOfYear from './TurnOfYear.vue'
import { api, errorText } from '../api.js'
import { formatMoney } from '../dunning.js'
import { isViewer } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
})

const thisYear = new Date().getFullYear()
const years = Array.from({ length: 8 }, (_, i) => thisYear - i)
const year = ref(thisYear)
const report = ref(null)
const loading = ref(true)
const error = ref('')
/** VAT payments and refunds recorded for the year */
const settlements = computed(() => (report.value?.vatPayments?.paidCount ?? 0) + (report.value?.vatPayments?.refundCount ?? 0))

/** @param {number} cents amount */
function money(cents) {
	return formatMoney(cents, report.value?.currency ?? 'EUR')
}

/** What changes the profit below the summary (Austria) */
const allowanceRows = computed(() => {
	const a = report.value?.allowances
	if (!a) {
		return []
	}
	return [
		...a.claimed.map((c) => ({ label: t('faktura', 'Investment allowance {name}', { name: c.name }), field: c.field, amount: -c.amount })),
		...a.addedBack.map((c) => ({ label: t('faktura', 'Investment allowance added back, {name} left within 4 years', { name: c.name }), field: a.addBackField, amount: c.amount })),
		...(a.basic > 0 ? [{ label: t('faktura', 'Basic profit allowance'), field: a.basicField, amount: -a.basic }] : []),
	]
})

/** @param {{reason: string, asset: string}} w something missing for an asset that left */
function assetWarning(w) {
	return {
		kind: t('faktura', '{name}: please enter whether it was sold, taken for private use, scrapped or destroyed. The line of the tax form depends on it.', { name: w.asset }),
		proceeds: t('faktura', '{name}: the sale price or the current value is missing.', { name: w.asset }),
		private_since: t('faktura', '{name}: at least half of its use is private in this year. In Austria it then becomes private property as a rule. Please enter it as taken for private use, with the day and the current value. An investment allowance of the last four years is added back then. Business use after that counts as an expense of its own, for cars for example as kilometre allowance.', { name: w.asset }),
		private_always: t('faktura', '{name}: at least half of its use was private from the start. In Austria it then is private property as a rule, and its book value and sale price do not count for tax. Faktura includes both here, please check.', { name: w.asset }),
		income: t('faktura', '{name}: the sale price is higher than the income of the year. Probably the invoice or the cash income for the sale is missing.', { name: w.asset }),
	}[w.reason]
}

let requestId = 0

async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	try {
		const data = await api.cashBasis.year(props.companyId, year.value)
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
.cash-basis {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
	max-width: 1100px;
}

.cash-basis__header {
	display: flex;
	align-items: flex-end;
	gap: 16px;
	flex-wrap: wrap;
	margin-bottom: 8px;
}

.cash-basis__header h2 {
	margin: 0 auto 8px 0;
}

.cash-basis__year {
	min-width: 120px;
}

.cash-basis__list {
	margin-top: 4px;
	padding-inline-start: 20px;
	list-style: disc;
}

.cash-basis__link,
.cash-basis__list a {
	text-decoration: underline;
}

.cash-basis__scroll {
	overflow-x: auto;
}

.cash-basis__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 12px;
}

.cash-basis__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.cash-basis__table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
	white-space: normal;
}

.cash-basis__section td {
	font-weight: bold;
	padding-top: 16px;
}

.cash-basis__table tfoot td {
	font-weight: bold;
	border-bottom: none;
	border-top: 2px solid var(--color-border-dark);
}

.muted {
	color: var(--color-text-maxcontrast);
}

.num {
	text-align: end !important;
	white-space: nowrap !important;
	font-variant-numeric: tabular-nums;
}
</style>
