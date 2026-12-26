<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="vat-return">
		<div class="vat-return__header">
			<h2>{{ title }}</h2>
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
			<NcNoteCard v-if="report.annual && report.to >= localToday()" type="warning">
				{{ t('faktura', 'The year is not over yet: these are the figures so far.') }}
			</NcNoteCard>
			<NcNoteCard v-if="report.smallBusiness && report.annual" type="info">
				{{ report.annual.country === 'DE'
					? t('faktura', 'Small businesses usually do not have to file an annual VAT return, unless they owe VAT anyway or the tax office asks for it. VAT that you owe as the customer (reverse charge) is not included: please add it yourself.')
					: t('faktura', 'Small businesses only have to file an annual VAT return if their turnover is above EUR 55,000 or they owe VAT. VAT that you owe as the customer (reverse charge) is not included: please add it yourself.') }}
			</NcNoteCard>
			<NcNoteCard v-else-if="report.smallBusiness" type="info">
				{{ t('faktura', 'The company is a small business: usually no advance VAT return is required. It is needed when you owe VAT anyway, e.g. for services from other EU countries (reverse charge) or intra-Community acquisitions above the threshold. Faktura does not include such purchases yet: add them to the return yourself.') }}
			</NcNoteCard>
			<NcNoteCard v-else type="info">
				{{ t('faktura', 'VAT that you owe yourself as the customer is not included: services from abroad and other reverse charge purchases, and goods bought in other EU countries. Please add them to the return yourself.') }}
			</NcNoteCard>
			<DraftNote :drafts="report.drafts" :currency="report.currency" />
			<NcNoteCard v-if="report.turnoverByReceipt" type="warning">
				{{ t('faktura', 'The turnover of last year was above EUR 2,000,000. Then input tax counts by receipt date, also before the invoice is paid (§ 12 Abs. 1 Z 1 lit. a UStG). Sales of assets do not count towards the limit. If this applies, please enter {year} in the company settings under “Years with input tax by receipt date”.', { year: report.from.slice(0, 4) }) }}
			</NcNoteCard>
			<NcNoteCard v-if="report.unpaidExpenses?.length" type="info">
				<p>
					{{ t('faktura', 'The input tax of these expenses is not included, because they were not paid by the end of the period. With taxation on payments received (Ist-Besteuerung) it only counts once the invoice is paid (§ 12 Abs. 1 Z 1 lit. a UStG).') }}
				</p>
				<ul>
					<li v-for="(e, i) in report.unpaidExpenses" :key="i">
						<a :href="'#/expenses/' + e.id" class="vat-return__link">{{ e.number }}</a> · {{ e.supplierName }} · {{ t('faktura', '{amount} input tax', { amount: money(e.tax) }) }} · {{ e.paidOn ? t('faktura', 'paid on {date}', { date: formatDate(e.paidOn) }) : t('faktura', 'Unpaid') }}
					</li>
				</ul>
			</NcNoteCard>
			<NcNoteCard v-if="report.pendingRefunds?.length" type="info">
				<p>
					{{ t('faktura', 'These credit notes are not included yet, or only in part, because the customer had already paid the invoice. In Germany they lower turnover and VAT in the month in which the money is paid back. Please record the refund as a payment on the credit note, also if it is set off against another invoice:') }}
				</p>
				<ul>
					<li v-for="r in report.pendingRefunds" :key="r.number">
						{{ formatDate(r.date) }} · {{ r.number }} · {{ t('faktura', '{amount} not paid back by the end of the period', { amount: money(r.amount) }) }}
					</li>
				</ul>
			</NcNoteCard>
			<NcNoteCard v-if="report.overpaid?.length" type="info">
				<p>
					{{ t('faktura', 'Paid too much: these amounts are included as turnover, and are lowered again when you pay them back and record the refund on the invoice.') }}
				</p>
				<ul>
					<li v-for="o in report.overpaid" :key="o.number">
						{{ o.number }} · {{ t('faktura', '{amount}, including {vat} VAT', { amount: money(o.amount), vat: money(o.tax) }) }}
					</li>
				</ul>
			</NcNoteCard>
			<NcNoteCard v-if="report.openInvoices?.length" type="info">
				<p>
					{{ t('faktura', 'Since the change to VAT on invoices issued, these invoices from before count here with what was still unpaid (§ 17 Abs. 4 UStG). Their later payments do not count again.') }}
				</p>
				<ul>
					<li v-for="(o, i) in report.openInvoices" :key="i">
						{{ o.number }} · {{ t('faktura', '{amount} plus {vat} VAT', { amount: money(o.base), vat: money(o.tax) }) }}
					</li>
				</ul>
			</NcNoteCard>
			<NcNoteCard v-if="report.openExpenses?.length" type="info">
				<p>
					{{ t('faktura', 'Since the change to VAT on invoices issued, the input tax of these expenses counts here, although they were not paid yet (UStR 2000 Rz 2481). Their later payments do not count again.') }}
				</p>
				<ul>
					<li v-for="(e, i) in report.openExpenses" :key="i">
						<a :href="'#/expenses/' + e.id" class="vat-return__link">{{ e.number }}</a> · {{ e.supplierName }} · {{ t('faktura', '{amount} input tax', { amount: money(e.tax) }) }}
					</li>
				</ul>
			</NcNoteCard>
			<NcNoteCard v-if="cutFields.length" type="info">
				<p>
					{{ t('faktura', 'In these fields, credit notes and discounts are higher than the turnover of the period. The form takes no negative amounts there, so enter 0. VAT that is lowered by this is in KZ 090; turnover without VAT needs no further entry:') }}
				</p>
				<ul>
					<li v-for="f in cutFields" :key="f.key">
						{{ f.label }}: {{ money(f.cut) }}
					</li>
				</ul>
			</NcNoteCard>
			<UntaxedPayments :payments="report.untaxed" :currency="report.currency" />
			<ChangedFigures :changed="report.changed" />
			<LateRecords :late="report.late" :currency="report.currency" />
			<p class="muted">
				{{ report.inputTaxWhenPaid
					? t('faktura', 'VAT on payments received (cash basis) and cash sales from {from} to {to}; input tax of paid expenses, by receipt or payment date, whichever is later.', { from: formatDate(report.from), to: formatDate(report.to) })
					: report.cashBasis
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
						<tr v-for="f in report.fields" :key="f.key" :class="{ 'vat-return__total': f.key === report.payableField }">
							<td>{{ f.label }}</td>
							<td class="num">
								{{ f.base || f.cut !== undefined ? money(f.base) : '' }}
							</td>
							<td class="num">
								{{ f.tax || (!f.base && f.cut === undefined) ? money(f.tax) : '' }}
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<InputTaxCorrections :corrections="report.inputTaxCorrections" :currency="report.currency" />
			<template v-if="report.earlierYears?.length">
				<h3>{{ t('faktura', 'Reductions for earlier years') }}</h3>
				<p class="muted">
					{{ t('faktura', 'Credit notes, cash discounts and refunds that lower what was taxed in an earlier year. The guide to the U 1 asks for their VAT in KZ 090; they do not lower the turnover of this year.') }}
				</p>
				<ul>
					<li v-for="(e, i) in report.earlierYears" :key="i">
						{{ formatDate(e.date) }} · {{ e.document }} · {{ t('faktura', 'net {net}, VAT {vat}', { net: money(e.base), vat: money(e.tax) }) }}
					</li>
				</ul>
			</template>
			<section v-if="report.annual" class="vat-return__settlement">
				<h3>{{ t('faktura', 'Already paid for {year}', { year: report.year }) }}</h3>
				<p v-if="!report.annual.recorded" class="muted">
					{{ t('faktura', 'No payments to the tax office are recorded for this year. Record them below, then Faktura shows what is left.') }}
				</p>
				<table v-else v-stack-table class="vat-return__table">
					<thead>
						<tr>
							<th />
							<th class="num">
								{{ t('faktura', 'Amount') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr>
							<td>{{ t('faktura', 'VAT of the year') }}</td>
							<td class="num">
								{{ money(report.payable) }}
							</td>
						</tr>
						<tr>
							<td>{{ t('faktura', 'Advance payments recorded, less refunds') }}</td>
							<td class="num">
								{{ money(-report.annual.advance) }}
							</td>
						</tr>
						<tr v-if="report.annual.final">
							<td>{{ t('faktura', 'Payments and refunds for the annual return') }}</td>
							<td class="num">
								{{ money(-report.annual.final) }}
							</td>
						</tr>
						<tr class="vat-return__total">
							<td>{{ report.annual.open < 0 ? t('faktura', 'Refund to expect') : t('faktura', 'Still to pay') }}</td>
							<td class="num">
								{{ money(Math.abs(report.annual.open)) }}
							</td>
						</tr>
					</tbody>
				</table>
				<p class="muted">
					{{ report.annual.country === 'DE'
						? t('faktura', 'The USt 2 A asks for the advance payments as declared (line "Vorauszahlungssoll"), including the special prepayment, not for what was paid. Please compare them with your advance returns. Enter tax bases in whole euros. The return is due by 31 July of the following year, later with a tax advisor.')
						: t('faktura', 'Please compare the advance payments with your tax account in FinanzOnline. The return is due by the end of April of the following year, by the end of June when filed online, later with a tax advisor.') }}
				</p>
			</section>
			<section v-if="report.downPayments?.choices.length" class="vat-return__choices">
				<h3>{{ t('faktura', 'Down payments: month of the VAT return') }}</h3>
				<NcNoteCard v-for="field in choiceFields" :key="field" type="info">
					{{ choiceHints[field] }} {{ t('faktura', 'Faktura therefore uses the month of the payment, unless you choose another one. If in doubt, please ask the tax office.') }}
				</NcNoteCard>
				<div v-for="d in report.downPayments.choices" :key="d.id" class="vat-return__choice">
					<span>{{ d.number }} · {{ money(d.base) }}</span>
					<span v-if="!d.paid" class="muted">{{ t('faktura', 'Not paid in full yet: each payment counts in its month. Another month can be chosen afterwards.') }}</span>
					<NcSelect
						v-else
						class="vat-return__month"
						:modelValue="d.month"
						:inputLabel="t('faktura', 'Month of the VAT return')"
						:options="monthOptions(d)"
						:reduce="(o) => o.value"
						:disabled="saving || !canEdit"
						@update:modelValue="choose(d, $event)" />
				</div>
			</section>
			<template v-if="report.downPayments?.waiting.length">
				<h3>{{ t('faktura', 'Down payments reported later') }}</h3>
				<p class="muted">
					{{ t('faktura', 'These down payments are reported in full with the final invoice that deducts them. Please issue it in the month of the supply or service if possible.') }}
				</p>
				<ul>
					<li v-for="d in report.downPayments.waiting" :key="d.id">
						{{ formatDate(d.issuedOn) }} · {{ d.number }} · {{ money(d.base) }}
					</li>
				</ul>
			</template>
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
		<VatPayments :companyId="companyId" :year="year" @changed="period === 'year' && load()" />
	</div>
</template>

<script setup>
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import ChangedFigures from './ChangedFigures.vue'
import DraftNote from './DraftNote.vue'
import InputTaxCorrections from './InputTaxCorrections.vue'
import LateRecords from './LateRecords.vue'
import UntaxedPayments from './UntaxedPayments.vue'
import VatPayments from './VatPayments.vue'
import { api, errorText } from '../api.js'
import { formatDate, localToday } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { currentCompany } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
})

const now = new Date()
const years = Array.from({ length: 6 }, (_, i) => now.getFullYear() - i)
const monthNames = Array.from({ length: 12 }, (_, i) => new Date(2000, i, 1).toLocaleDateString(undefined, { month: 'long' }))
const periods = [
	...monthNames.map((name, i) => ({ value: String(i + 1).padStart(2, '0'), label: name })),
	...[1, 2, 3, 4].map((q) => ({ value: 'Q' + q, label: t('faktura', 'Quarter {q}', { q }) })),
	{ value: 'year', label: t('faktura', 'Whole year') },
]
// Default: the previous month, which is usually due now
const previous = new Date(now.getFullYear(), now.getMonth() - 1, 1)
const year = ref(previous.getFullYear())
const period = ref(String(previous.getMonth() + 1).padStart(2, '0'))
const report = ref(null)
/** fields where 0 has to be entered instead of a negative amount */
const cutFields = computed(() => (report.value?.fields ?? []).filter((f) => f.cut))
const loading = ref(true)
const error = ref('')

const title = computed(() => {
	if (!report.value) {
		return t('faktura', 'VAT return')
	}
	return report.value.annual
		? t('faktura', 'Annual VAT return ({form})', { form: report.value.form })
		: t('faktura', 'Advance VAT return ({form})', { form: report.value.form })
})

/** @param {number} cents amount */
function money(cents) {
	return formatMoney(cents, report.value?.currency ?? 'EUR')
}

const saving = ref(false)
const canEdit = computed(() => currentCompany.value?.role !== 'viewer')

const choiceFields = computed(() => [...new Set(report.value.downPayments.choices.map((d) => d.field))])
const choiceHints = {
	'011': t('faktura', 'For down payments on exports (KZ 011) there is no clear official rule. The guide to the form includes received down payments in KZ 000, together with exempt turnover, which speaks for the month of the payment, but it does not mention exports.'),
}

/**
 * From the invoice or its payment to today or the final invoice
 *
 * @param {object} d down payment
 */
function monthOptions(d) {
	const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`
	const known = [d.issuedOn, d.paidOn, d.finalOn, d.month].filter(Boolean).map((day) => day.slice(0, 7))
	const first = known.reduce((a, b) => (a < b ? a : b))
	const last = [...known, today].reduce((a, b) => (a > b ? a : b))
	const options = []
	for (let [y, m] = first.split('-').map(Number); ; m === 12 ? (y++, m = 1) : m++) {
		const value = `${y}-${String(m).padStart(2, '0')}`
		const hints = [
			d.paidOn?.startsWith(value) && t('faktura', 'payment'),
			d.finalOn?.startsWith(value) && t('faktura', 'final invoice'),
		].filter(Boolean)
		options.push({ value, label: `${monthNames[m - 1]} ${y}` + (hints.length ? ` (${hints.join(', ')})` : '') })
		if (value >= last) {
			return options
		}
	}
}

/**
 * @param {object} d down payment
 * @param {string|null} month Y-m, null goes back to the month of the payment
 */
async function choose(d, month) {
	saving.value = true
	try {
		await api.chooseVatMonth(props.companyId, d.id, month ?? null)
		await load()
	} catch (e) {
		showError(errorText(e))
	} finally {
		saving.value = false
	}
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
.vat-return__link {
	text-decoration: underline;
}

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

.vat-return__settlement .vat-return__table {
	margin-bottom: 12px;
}

.vat-return__choice {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px 24px;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.vat-return__month {
	min-width: min(280px, 100%);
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
