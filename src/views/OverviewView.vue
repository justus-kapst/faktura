<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Start page: what is open, what needs attention, how the year is going.
  Built from the existing list and report endpoints, no extra API.
-->
<template>
	<div class="overview">
		<h2>{{ t('faktura', 'Overview') }}</h2>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />
		<template v-else>
			<NcNoteCard v-if="failed.length" type="warning" :text="t('faktura', 'Not everything could be loaded, so these figures are incomplete: {list}. Please reload the page.', { list: failed.map((key) => PARTS[key]).join(', ') })" />
			<NcNoteCard v-if="smallBusiness && smallBusiness.level !== 'ok'" :type="SMALL_BUSINESS_CARD[smallBusiness.level]" :text="smallBusinessText(smallBusiness)" />
			<UntaxedPayments :payments="untaxed" currency="EUR" />
			<div class="overview__kpis">
				<a class="kpi" href="#/invoices" @click.prevent="$emit('go', 'invoices')">
					<span>{{ t('faktura', 'Open') }}</span>
					<strong>{{ money(stats.open) }}</strong>
					<small>{{ n('faktura', '%n invoice', '%n invoices', stats.openCount) }}</small>
				</a>
				<a
					class="kpi"
					:class="{ 'kpi--alert': stats.overdue > 0 }"
					href="#/dunning"
					@click.prevent="$emit('go', 'dunning')">
					<span>{{ t('faktura', 'Past due') }}</span>
					<strong>{{ failed.includes('overdue') ? '–' : money(stats.overdue) }}</strong>
					<small v-if="!failed.includes('overdue')">{{ n('faktura', '%n invoice', '%n invoices', overdue.length) }}</small>
				</a>
				<div class="kpi">
					<span>{{ hasCashIncome ? t('faktura', 'Turnover in {month} (net)', { month: monthName }) : t('faktura', 'Invoiced in {month} (net)', { month: monthName }) }}</span>
					<strong>{{ money(stats.month) }}</strong>
					<small>{{ t('faktura', '{amount} this year', { amount: money(stats.year) }) }}</small>
					<small v-if="hasCashIncome">{{ t('faktura', 'incl. {amount} cash sales without an invoice', { amount: money(stats.cashYear) }) }}</small>
				</div>
				<a
					v-if="report"
					class="kpi"
					href="#/expenses"
					@click.prevent="$emit('go', 'expenses')">
					<span>{{ t('faktura', 'Expenses in {month}', { month: monthName }) }}</span>
					<strong>{{ money(paidOut(today.slice(0, 7))) }}</strong>
					<small>{{ t('faktura', '{amount} this year', { amount: money(report.expenseTotal) }) }}</small>
				</a>
				<a
					v-if="report"
					class="kpi"
					href="#/cash-basis"
					@click.prevent="$emit('go', 'cash-basis')">
					<span>{{ t('faktura', 'Profit {year} so far', { year: today.slice(0, 4) }) }}</span>
					<strong>{{ money(report.profit) }}</strong>
					<small>{{ t('faktura', 'Money received less expenses paid, before income tax') }}</small>
				</a>
				<a
					class="kpi"
					:class="{ 'kpi--todo': bankOpen > 0 }"
					href="#/bank"
					@click.prevent="$emit('go', 'bank')">
					<span>{{ t('faktura', 'Bank transactions to assign') }}</span>
					<strong>{{ failed.includes('bank') ? '–' : bankOpen }}</strong>
					<small v-if="!failed.includes('bank')">{{ bankOpen ? t('faktura', 'Assign now') : t('faktura', 'All assigned') }}</small>
				</a>
			</div>

			<section class="overview__chart" :aria-label="chartTitle">
				<h3>{{ chartTitle }}</h3>
				<p v-if="report" class="legend">
					<span><i class="legend__dot" />{{ hasCashIncome ? t('faktura', 'Turnover') : t('faktura', 'Invoiced') }}</span>
					<span><i class="legend__dot legend__dot--out" />{{ t('faktura', 'Expenses paid') }}</span>
				</p>
				<div class="bars">
					<div v-for="m in months" :key="m.key" class="bars__col">
						<div class="bars__track">
							<div class="bars__item">
								<span class="bars__value">{{ m.cents ? short(m.cents) : '' }}</span>
								<div class="bars__bar" :class="{ 'bars__bar--current': m.current }" :style="{ height: m.share + '%' }" />
							</div>
							<div v-if="report" class="bars__item">
								<span class="bars__value">{{ m.out ? short(m.out) : '' }}</span>
								<div class="bars__bar bars__bar--out" :style="{ height: m.outShare + '%' }" />
							</div>
						</div>
						<span class="bars__label">{{ m.label }}</span>
					</div>
				</div>
			</section>

			<div class="overview__lists">
				<section v-if="overpaid.length">
					<h3>{{ t('faktura', 'Overpaid') }}</h3>
					<ul class="list">
						<li v-for="o in overpaid.slice(0, 5)" :key="o.id">
							<a :href="'#/invoices/' + o.id" @click.prevent="$emit('go', 'invoices', o.id)">{{ o.number }}</a>
							<span>{{ o.customerName }}</span>
							<span class="list__amount">{{ money(o.overpaid, o.currency) }}</span>
						</li>
					</ul>
					<p v-if="overpaid.length > 5" class="muted">
						{{ n('faktura', '%n more in the list of invoices', '%n more in the list of invoices', overpaid.length - 5) }}
					</p>
				</section>
				<section>
					<h3>{{ t('faktura', 'Past due') }}</h3>
					<ul v-if="overdue.length" class="list">
						<li v-for="o in overdue.slice(0, 5)" :key="o.documentId">
							<a :href="'#/invoices/' + o.documentId" @click.prevent="$emit('go', 'invoices', o.documentId)">{{ o.number }}</a>
							<span>{{ o.customerName }}</span>
							<span class="list__amount">{{ money(o.openAmount, o.currency) }}</span>
							<span class="list__meta list__meta--alert">{{ n('faktura', '%n day overdue', '%n days overdue', o.daysOverdue) }}</span>
						</li>
					</ul>
					<p v-else class="muted">
						{{ failed.includes('overdue') ? t('faktura', 'Could not be loaded.') : t('faktura', 'Nothing overdue.') }}
					</p>
				</section>
				<section v-if="unpaid.length || failed.includes('unpaid')">
					<h3>{{ t('faktura', 'Still to pay') }}</h3>
					<template v-if="unpaid.length">
						<ul class="list">
							<li v-for="e in unpaid.slice(0, 5)" :key="e.id">
								<a :href="'#/expenses/' + e.id" @click.prevent="$emit('go', 'expenses', e.id)">{{ e.supplierName }}</a>
								<span>{{ e.receiptNumber || e.number }}</span>
								<span class="list__amount">{{ money(e.open ?? e.grossTotal, e.currency) }}</span>
								<span v-if="e.dueOn" class="list__meta" :class="{ 'list__meta--alert': e.dueOn < today }">{{ t('faktura', 'due on {date}', { date: formatDate(e.dueOn) }) }}</span>
							</li>
						</ul>
						<p class="muted">
							{{ n('faktura', '%n supplier invoice, {amount}', '%n supplier invoices, together {amount}', unpaid.length, { amount: money(unpaid.reduce((s, e) => s + (e.open ?? e.grossTotal), 0)) }) }}
						</p>
					</template>
					<p v-else class="muted">
						{{ t('faktura', 'Could not be loaded.') }}
					</p>
				</section>
				<section>
					<h3>{{ t('faktura', 'Drafts') }}</h3>
					<ul v-if="drafts.length" class="list">
						<li v-for="d in drafts.slice(0, 5)" :key="d.id">
							<a :href="'#/' + viewOf(d.type) + '/' + d.id" @click.prevent="$emit('go', viewOf(d.type), d.id)">{{ typeLabel(d.type) }}</a>
							<span>{{ d.customerName ?? '–' }}</span>
							<span class="list__amount">{{ money(d.grossTotal, d.currency) }}</span>
						</li>
					</ul>
					<p v-else class="muted">
						{{ failed.includes('quotes') ? t('faktura', 'Could not be loaded.') : t('faktura', 'No drafts.') }}
					</p>
				</section>
				<section>
					<h3>{{ t('faktura', 'Quotes awaiting an answer') }}</h3>
					<ul v-if="pendingQuotes.length" class="list">
						<li v-for="q in pendingQuotes.slice(0, 5)" :key="q.id">
							<a :href="'#/quotes/' + q.id" @click.prevent="$emit('go', 'quotes', q.id)">{{ q.number }}</a>
							<span>{{ q.customerName }}</span>
							<span class="list__amount">{{ money(q.grossTotal, q.currency) }}</span>
							<span class="list__meta">{{ formatDate(q.issueDate) }}</span>
						</li>
					</ul>
					<p v-else class="muted">
						{{ failed.includes('quotes') ? t('faktura', 'Could not be loaded.') : t('faktura', 'No open quotes.') }}
					</p>
				</section>
				<section>
					<h3>{{ t('faktura', 'Recently issued') }}</h3>
					<ul v-if="recent.length" class="list">
						<li v-for="r in recent" :key="r.id">
							<a :href="'#/invoices/' + r.id" @click.prevent="$emit('go', 'invoices', r.id)">{{ r.number }}</a>
							<span>{{ r.customerName }}</span>
							<span class="list__amount">{{ money(r.grossTotal, r.currency) }}</span>
							<span class="list__meta">{{ listStatus(r, today).label }}</span>
						</li>
					</ul>
					<p v-else class="muted">
						{{ t('faktura', 'No invoices yet') }}
					</p>
				</section>
			</div>
		</template>
	</div>
</template>

<script setup>
import { getCanonicalLocale, n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import UntaxedPayments from '../expenses/UntaxedPayments.vue'
import { api, errorText } from '../api.js'
import { formatDate, isOverpaid, listStatus, localToday, openCents, typeLabel, viewOf } from '../documents.js'
import { formatDecimal } from '../format.js'
import { centsToDecimal } from '../money.js'
import { SMALL_BUSINESS_CARD, smallBusinessText } from '../smallBusiness.js'
import { currentCompany } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
})

defineEmits(['go'])

const loading = ref(true)
const error = ref('')
const invoices = ref([])
const quotes = ref([])
const overdue = ref([])
const bankOpen = ref(0)
/** booked supplier invoices that are not paid yet, the first due first */
const unpaid = ref([])
/** turnover against the small business limits, null for other companies */
const smallBusiness = ref(null)
const untaxed = ref([])
/** parts that could not be loaded, keys of PARTS */
const failed = ref([])
const PARTS = {
	quotes: t('faktura', 'Quotes'),
	overdue: t('faktura', 'Past due'),
	unpaid: t('faktura', 'Still to pay'),
	bank: t('faktura', 'Bank transactions to assign'),
	cash: t('faktura', 'Cash sales'),
	limit: t('faktura', 'Small business limit'),
}
const today = localToday()

const monthName = new Intl.DateTimeFormat(getCanonicalLocale(), { month: 'long' }).format(new Date())

/**
 * Net amount a final document adds to the turnover (credit notes subtract)
 *
 * @param d
 */
const netOf = (d) => (d.type === 'credit_note' ? -1 : 1) * (d.netTotal ?? 0)

const issued = computed(() => invoices.value.filter((d) => d.status === 'final'))

/** Cash income without an invoice: "YYYY-MM" => { net, gross } */
const cashIncome = ref({})
const hasCashIncome = computed(() => Object.keys(cashIncome.value).length > 0)
/** Cash-basis summary of this year; null if it could not be loaded */
const report = ref(null)
const chartTitle = computed(() => report.value
	? t('faktura', 'Turnover and expenses per month (net)')
	: hasCashIncome.value ? t('faktura', 'Turnover per month (net)') : t('faktura', 'Invoiced per month (net)'))

/** Expenses paid, of this year and the last one if the chart reaches back into it: "YYYY-MM" => cents */
const expensesPaid = ref({})

/** @param {string} month "YYYY-MM" */
const paidOut = (month) => expensesPaid.value[month] ?? 0

/** @param {Array} reports cash-basis summaries */
function byMonth(reports) {
	const sums = {}
	for (const e of reports.flatMap((r) => r.entries)) {
		// The depreciation of a year is no payment; as a lump sum in December it would look like one
		if (e.kind === 'expense' && !e.depreciation) {
			sums[e.date.slice(0, 7)] = (sums[e.date.slice(0, 7)] ?? 0) + e.net
		}
	}
	return sums
}

/**
 * @param {string} period "YYYY" or "YYYY-MM"
 * @return {number} net cash income in cents
 */
const cashIn = (period) => Object.entries(cashIncome.value).filter(([month]) => month.startsWith(period)).reduce((s, [, sums]) => s + sums.net, 0)

const stats = computed(() => {
	const open = issued.value.filter((d) => openCents(d) > 0)
	return {
		open: open.reduce((s, d) => s + openCents(d), 0),
		openCount: open.length,
		overdue: overdue.value.reduce((s, o) => s + o.openAmount, 0),
		month: issued.value.filter((d) => (d.issueDate ?? '').slice(0, 7) === today.slice(0, 7)).reduce((s, d) => s + netOf(d), 0) + cashIn(today.slice(0, 7)),
		year: issued.value.filter((d) => (d.issueDate ?? '').slice(0, 4) === today.slice(0, 4)).reduce((s, d) => s + netOf(d), 0) + cashIn(today.slice(0, 4)),
		cashYear: cashIn(today.slice(0, 4)),
	}
})

/** The last six months with their net turnover, scaled to the largest */
const months = computed(() => {
	const [y, m] = today.split('-').map(Number)
	const list = []
	for (let i = 5; i >= 0; i--) {
		const date = new Date(Date.UTC(y, m - 1 - i, 1))
		const key = date.toISOString().slice(0, 7)
		const cents = issued.value.filter((d) => (d.issueDate ?? '').slice(0, 7) === key).reduce((s, d) => s + netOf(d), 0) + cashIn(key)
		list.push({
			key,
			cents: Math.max(0, cents),
			out: Math.max(0, paidOut(key)),
			current: i === 0,
			label: new Intl.DateTimeFormat(getCanonicalLocale(), { month: 'short', timeZone: 'UTC' }).format(date),
		})
	}
	const max = Math.max(1, ...list.map((x) => Math.max(x.cents, x.out)))
	return list.map((x) => ({ ...x, share: Math.round((x.cents / max) * 100), outShare: Math.round((x.out / max) * 100) }))
})

const drafts = computed(() => [...invoices.value, ...quotes.value].filter((d) => d.status === 'draft'))
const pendingQuotes = computed(() => quotes.value.filter((q) => q.type === 'quote' && q.status === 'sent'))
/** Invoices with more money received than they ask for */
const overpaid = computed(() => issued.value.filter(isOverpaid))
const recent = computed(() => issued.value
	.filter((d) => d.type === 'invoice')
	.sort((a, b) => (b.finalizedAt ?? 0) - (a.finalizedAt ?? 0))
	.slice(0, 5))

/**
 * @param {number} cents amount in minor units
 * @param {string} [currency] ISO code
 */
function money(cents, currency) {
	return formatDecimal(centsToDecimal(cents)) + ' ' + (currency ?? currentCompany.value?.currency ?? 'EUR')
}

/** @param {number} cents amount for a bar label, e.g. "12k" */
function short(cents) {
	const euros = cents / 100
	return euros >= 1000 ? formatDecimal(String(Math.round(euros / 100) / 10), 0) + 'k' : formatDecimal(String(Math.round(euros)), 0)
}

/** Expenses and profit; the page works without them */
async function loadReport() {
	const [year, month] = today.split('-').map(Number)
	try {
		const reports = await Promise.all((month < 6 ? [year, year - 1] : [year]).map((y) => api.cashBasis.year(props.companyId, y)))
		expensesPaid.value = byMonth(reports)
		report.value = reports[0]
	} catch {
		report.value = null
	}
}

onMounted(async () => {
	loadReport()
	try {
		const [inv, quo, due, bank, cash, limit, pay] = await Promise.allSettled([
			api.documents.list(props.companyId, 'invoice,credit_note'),
			api.documents.list(props.companyId, 'quote,order_confirmation,delivery_note'),
			api.dunning.overdue(props.companyId),
			api.bank.entries(props.companyId, 'open'),
			// The chart may reach back into last year
			api.cashBook.income(props.companyId, (Number(today.slice(0, 4)) - 1) + '-01-01'),
			api.companies.smallBusiness(props.companyId),
			api.expenses.unpaid(props.companyId),
		])
		if (inv.status === 'rejected') {
			throw inv.reason
		}
		invoices.value = inv.value
		failed.value = Object.entries({ quotes: quo, overdue: due, bank, cash, limit, unpaid: pay }).filter(([, result]) => result.status === 'rejected').map(([key]) => key)
		quotes.value = quo.status === 'fulfilled' ? quo.value : []
		cashIncome.value = cash.status === 'fulfilled' ? cash.value : {}
		overdue.value = due.status === 'fulfilled' ? due.value : []
		smallBusiness.value = limit.status === 'fulfilled' ? limit.value.status : null
		untaxed.value = limit.status === 'fulfilled' ? limit.value.untaxed ?? [] : []
		unpaid.value = pay.status === 'fulfilled' ? pay.value : []
		bankOpen.value = bank.status === 'fulfilled' ? bank.value.length : 0
	} catch (e) {
		error.value = errorText(e)
	} finally {
		loading.value = false
	}
})
</script>

<style scoped>
.overview {
	/* leave room for the navigation toggle button in the top left corner */
	padding: 16px 24px 48px 56px;
	max-width: 1200px;
}

.overview h2 {
	margin: 0 0 16px;
}

.overview h3 {
	font-size: 1.05em;
	margin: 0 0 8px;
}

.overview__kpis {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr));
	gap: 12px;
	margin-bottom: 24px;
}

.kpi {
	display: flex;
	flex-direction: column;
	gap: 2px;
	background-color: var(--color-background-hover);
	border-radius: var(--border-radius-large);
	padding: 12px 16px;
	color: var(--color-main-text);
}

a.kpi:hover {
	background-color: var(--color-background-dark);
}

.kpi span,
.kpi small {
	color: var(--color-text-maxcontrast);
}

.kpi strong {
	font-size: 1.6em;
	font-variant-numeric: tabular-nums;
	white-space: nowrap;
}

.kpi--alert strong {
	color: var(--color-error-text, var(--color-error));
}

.kpi--todo strong {
	color: var(--color-primary-element);
}

.overview__chart {
	margin-bottom: 24px;
}

.bars {
	display: grid;
	grid-template-columns: repeat(6, minmax(0, 1fr));
	gap: 12px;
	height: 180px;
}

.bars__col {
	display: flex;
	flex-direction: column;
	align-items: stretch;
	gap: 4px;
	min-width: 0;
}

.bars__track {
	flex: 1;
	display: flex;
	gap: 3px;
	min-height: 0;
	border-bottom: 1px solid var(--color-border-dark);
}

/* The value sits on its bar; the rest of the height is what is missing to the largest */
.bars__item {
	flex: 1;
	min-width: 0;
	display: flex;
	flex-direction: column;
	justify-content: flex-end;
	padding-top: 1.6em;
}

.bars__item > * {
	flex-shrink: 0;
}

.legend {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 16px;
	margin: 0 0 8px;
	color: var(--color-text-maxcontrast);
}

.legend__dot {
	display: inline-block;
	width: 10px;
	height: 10px;
	margin-inline-end: 6px;
	border-radius: 2px;
	background-color: var(--color-primary-element);
}

.legend__dot--out {
	background-color: var(--color-text-maxcontrast);
}

.bars__bar {
	width: 100%;
	min-height: 2px;
	border-radius: var(--border-radius) var(--border-radius) 0 0;
	background-color: color-mix(in srgb, var(--color-primary-element) 55%, var(--color-main-background));
}

.bars__bar--out {
	background-color: var(--color-text-maxcontrast);
}

.bars__bar--current {
	background-color: var(--color-primary-element);
}

.bars__value,
.bars__label {
	text-align: center;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
	font-variant-numeric: tabular-nums;
}

.overview__lists {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(320px, 100%), 1fr));
	gap: 24px 32px;
}

.list {
	margin: 0;
	padding: 0;
	list-style: none;
}

.list li {
	display: grid;
	grid-template-columns: auto minmax(0, 1fr) auto;
	gap: 0 12px;
	padding: 6px 0;
	border-bottom: 1px solid var(--color-border);
}

.list li > span:nth-child(2) {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.list a {
	text-decoration: underline;
	white-space: nowrap;
}

.list__amount {
	text-align: end;
	font-variant-numeric: tabular-nums;
	white-space: nowrap;
}

.list__meta {
	grid-column: 2 / -1;
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.list__meta--alert {
	color: var(--color-error-text, var(--color-error));
}

.muted {
	color: var(--color-text-maxcontrast);
}

/* Phones: number and amount on top, the customer below in full */
@media (max-width: 700px) {
	.list li {
		grid-template-columns: minmax(0, 1fr) auto;
	}

	.list li > span:nth-child(2) {
		grid-row: 2;
		grid-column: 1 / -1;
		white-space: normal;
	}

	.list__meta {
		grid-column: 1 / -1;
	}
}
</style>
