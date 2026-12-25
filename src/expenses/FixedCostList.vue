<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="fixed-costs">
		<div class="fixed-costs__header">
			<h2>{{ t('faktura', 'Fixed costs') }}</h2>
			<NcButton v-if="!viewer" variant="primary" @click="editing = {}">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
				{{ t('faktura', 'New fixed cost') }}
			</NcButton>
		</div>
		<p class="fixed-costs__hint">
			{{ t('faktura', 'Contracts that cost the same every month, quarter or year. Faktura creates the expense on each due date. When the invoice arrives through the receipt inbox or an upload, it is attached and booked; a debit from the bank sync is assigned to it.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />
		<template v-else>
			<section v-if="missing.length" class="fixed-costs__card">
				<h3>{{ n('faktura', '%n receipt missing', '%n receipts missing', missing.length) }}</h3>
				<ul class="fixed-costs__missing">
					<li v-for="m in missing" :key="m.id">
						<a href="#" @click.prevent="$emit('openExpense', m.id)">{{ m.fixedCost?.name ?? m.supplierName }}</a>
						<span class="fixed-costs__muted">
							{{ t('faktura', 'due {date}', { date: formatDate(m.fixedCostDue) }) }} · {{ formatMoney(m.grossTotal, m.currency) }}
						</span>
						<a
							v-if="m.fixedCost?.portalUrl"
							:href="m.fixedCost.portalUrl"
							target="_blank"
							rel="noopener noreferrer"
							class="fixed-costs__portal">{{ t('faktura', 'Open portal') }} ↗</a>
					</li>
				</ul>
				<p class="fixed-costs__muted">
					{{ t('faktura', 'Drop the invoice on the expenses or into the receipt inbox folder; it is attached to the waiting draft.') }}
				</p>
			</section>

			<NcEmptyContent v-if="rows.length === 0" :name="t('faktura', 'No fixed costs yet')" :description="t('faktura', 'Add your phone contract, rent or software subscriptions, or take one of the suggestions below.')" />
			<table v-else v-stack-table class="fixed-costs__table">
				<thead>
					<tr>
						<th>{{ t('faktura', 'Contract') }}</th>
						<th class="num">
							{{ t('faktura', 'Amount') }}
						</th>
						<th class="num">
							{{ t('faktura', 'Per year') }}
						</th>
						<th>{{ t('faktura', 'Next due date') }}</th>
						<th>{{ t('faktura', 'Cancel by') }}</th>
						<th>{{ t('faktura', 'Status') }}</th>
						<th />
					</tr>
				</thead>
				<tbody>
					<tr v-for="row in rows" :key="row.id" :class="{ 'fixed-costs__inactive': !row.active }">
						<td>
							<strong>{{ row.name }}</strong>
							<div v-if="row.name !== row.supplierName" class="fixed-costs__muted">
								{{ row.supplierName }}
							</div>
						</td>
						<td class="num">
							{{ formatMoney(row.grossTotal, currency) }}
							<div class="fixed-costs__muted">
								{{ frequencyLabel(row.frequency) }}<template v-if="row.variableAmount">
									, {{ t('faktura', 'varies') }}
								</template>
							</div>
						</td>
						<td class="num">
							{{ formatMoney(row.annualGross, currency) }}
						</td>
						<td>{{ row.nextDate ? formatDate(row.nextDate) : '–' }}</td>
						<td>
							<template v-if="row.cancelBy">
								<span :class="{ 'fixed-costs__soon': soon(row.cancelBy) }">{{ formatDate(row.cancelBy) }}</span>
								<div class="fixed-costs__muted">
									{{ t('faktura', 'term until {date}', { date: formatDate(row.contractEnd) }) }}
								</div>
							</template>
							<template v-else>
								–
							</template>
						</td>
						<td>
							<span v-if="!row.active" class="badge">{{ t('faktura', 'Paused') }}</span>
							<span v-else-if="!row.nextDate" class="badge">{{ t('faktura', 'Ended') }}</span>
							<span v-else class="badge badge--final">{{ t('faktura', 'Active') }}</span>
							<span v-if="row.missingReceipts" class="badge badge--warning">{{ n('faktura', '%n receipt missing', '%n receipts missing', row.missingReceipts) }}</span>
							<span v-if="row.toReview" class="badge badge--warning">{{ n('faktura', '%n to check', '%n to check', row.toReview) }}</span>
							<div class="fixed-costs__muted">
								{{ receiptViaLabel(row.receiptVia) }}
							</div>
							<div v-if="row.lastError" class="fixed-costs__error">
								{{ t('faktura', withValues(row.lastError)) }}
							</div>
						</td>
						<td class="fixed-costs__actions">
							<NcActions forceMenu>
								<NcActionButton v-if="!viewer" @click="editing = row">
									{{ t('faktura', 'Edit') }}
								</NcActionButton>
								<NcActionButton v-if="row.lastExpense" @click="$emit('openExpense', row.lastExpense.id)">
									{{ t('faktura', 'Open last expense') }}
								</NcActionButton>
								<NcActionLink v-if="row.portalUrl" :href="row.portalUrl" target="_blank">
									{{ t('faktura', 'Open portal') }}
								</NcActionLink>
								<NcActionButton v-if="!viewer" @click="toggle(row)">
									{{ row.active ? t('faktura', 'Pause') : t('faktura', 'Resume') }}
								</NcActionButton>
								<NcActionButton v-if="!viewer" closeAfterClick @click="remove(row)">
									{{ t('faktura', 'Delete') }}
								</NcActionButton>
							</NcActions>
						</td>
					</tr>
				</tbody>
				<tfoot>
					<tr>
						<td colspan="2">
							{{ t('faktura', 'Active contracts') }}
						</td>
						<td class="num">
							{{ formatMoney(totalPerYear, currency) }}
						</td>
						<td colspan="4" class="fixed-costs__muted">
							{{ t('faktura', 'about {amount} per month', { amount: formatMoney(Math.round(totalPerYear / 12), currency) }) }}
						</td>
					</tr>
				</tfoot>
			</table>

			<section v-if="suggestions.length && !viewer" class="fixed-costs__card">
				<h3>{{ t('faktura', 'Suggestions') }}</h3>
				<p class="fixed-costs__muted">
					{{ t('faktura', 'These payments came back regularly with a similar amount. Set them up as fixed costs?') }}
				</p>
				<ul class="fixed-costs__suggestions">
					<li v-for="s in suggestions" :key="s.key">
						<div>
							<strong>{{ s.name }}</strong>
							<span class="fixed-costs__muted">
								· {{ frequencyLabel(s.frequency) }} · {{ formatMoney(s.amount, currency) }}
								· {{ n('faktura', '%n payment, last on {date}', '%n payments, last on {date}', s.count, { date: formatDate(s.last) }) }}
								· {{ s.source === 'bank' ? t('faktura', 'from the bank') : t('faktura', 'from the expenses') }}
							</span>
						</div>
						<div class="fixed-costs__buttons">
							<NcButton variant="secondary" @click="editing = fixedCostFromSuggestion(s, vatRate)">
								{{ t('faktura', 'Set up') }}
							</NcButton>
							<NcButton variant="tertiary" @click="dismiss(s)">
								{{ t('faktura', 'Hide') }}
							</NcButton>
						</div>
					</li>
				</ul>
			</section>
		</template>

		<FixedCostDialog
			v-if="editing"
			:companyId="companyId"
			:fixedCost="editing"
			:smallBusiness="smallBusiness"
			:currency="currency"
			:vatRate="vatRate"
			:options="options"
			@close="editing = null"
			@saved="onSaved" />
	</div>
</template>

<script setup>
import { mdiPlus, mdiTrashCanOutline } from '@mdi/js'
import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import FixedCostDialog from './FixedCostDialog.vue'
import { api, errorText, withValues } from '../api.js'
import { confirmAction } from '../confirm.js'
import { formatDate, localToday } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { fixedCostFromSuggestion, receiptViaOptions, takePrefill } from '../fixedCosts.js'
import { frequencyLabel, warnSkipped } from '../recurring.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	viewer: { type: Boolean, default: false },
	smallBusiness: { type: Boolean, default: false },
	currency: { type: String, default: 'EUR' },
	vatRate: { type: String, default: '' },
	/** company options with the VAT rates of the country */
	options: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['openExpense', 'changed'])

const rows = ref([])
const missing = ref([])
const suggestions = ref([])
const loading = ref(true)
const error = ref('')
const editing = ref(null)

const totalPerYear = computed(() => rows.value.filter((r) => r.active && r.nextDate).reduce((sum, r) => sum + r.annualGross, 0))

/** @param {string} value receipt_via key */
function receiptViaLabel(value) {
	return receiptViaOptions().find((o) => o.value === value)?.label ?? ''
}

/**
 * Last day to cancel within the next 30 days
 *
 * @param {string} date "Y-m-d"
 */
function soon(date) {
	const days = (Date.parse(date) - Date.parse(localToday())) / 86400000
	return days >= 0 && days <= 30
}

let requestId = 0

async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	try {
		const [list, missingList, suggestionList] = await Promise.all([
			api.fixedCosts.list(props.companyId),
			api.fixedCosts.missing(props.companyId),
			props.viewer ? Promise.resolve([]) : api.fixedCosts.suggestions(props.companyId),
		])
		if (id === requestId) {
			rows.value = list
			missing.value = missingList
			suggestions.value = suggestionList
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

/** @param {object} saved fixed cost */
function onSaved(saved) {
	editing.value = null
	load()
	emit('changed', saved)
}

/** @param {object} row fixed cost */
async function toggle(row) {
	try {
		warnSkipped(await api.fixedCosts.update(props.companyId, row.id, { ...row, active: !row.active }))
		load()
	} catch (e) {
		showError(errorText(e))
	}
}

/** @param {object} row fixed cost */
async function remove(row) {
	if (!await confirmAction({
		title: t('faktura', 'Delete fixed cost?'),
		subject: {
			name: row.name,
			details: [row.name === row.supplierName ? '' : row.supplierName, frequencyLabel(row.frequency)].filter(Boolean).join(' · '),
			amount: formatMoney(row.grossTotal, props.currency),
		},
		lines: [t('faktura', 'No more expenses are created from it. Expenses already created are kept.')],
		action: t('faktura', 'Delete'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return
	}
	try {
		await api.fixedCosts.remove(props.companyId, row.id)
		load()
		emit('changed')
	} catch (e) {
		showError(errorText(e))
	}
}

/** @param {object} s suggestion */
async function dismiss(s) {
	try {
		await api.fixedCosts.dismiss(props.companyId, s.key)
		suggestions.value = suggestions.value.filter((x) => x.key !== s.key)
	} catch (e) {
		showError(errorText(e))
	}
}

onMounted(() => {
	// "Set up as fixed cost" in the expense editor hands its data over
	const prefill = takePrefill()
	if (prefill && !props.viewer) {
		editing.value = prefill
	}
	load()
})
</script>

<style scoped>
.fixed-costs {
	/* leave room for the navigation toggle button in the top left corner */
	padding: 16px 24px 48px 56px;
}

.fixed-costs__header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px;
}

.fixed-costs__header h2 {
	margin: 0;
}

.fixed-costs__hint,
.fixed-costs__muted {
	color: var(--color-text-maxcontrast);
}

.fixed-costs__card {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 12px 16px;
	margin: 16px 0;
}

.fixed-costs__card h3 {
	margin: 0 0 8px;
}

.fixed-costs__missing,
.fixed-costs__suggestions {
	list-style: none;
	margin: 0 0 8px;
	padding: 0;
}

.fixed-costs__missing li,
.fixed-costs__suggestions li {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 4px 12px;
	padding: 6px 0;
	border-bottom: 1px solid var(--color-border);
}

.fixed-costs__missing li {
	justify-content: flex-start;
}

.fixed-costs__portal {
	margin-inline-start: auto;
	text-decoration: underline;
}

.fixed-costs__buttons {
	display: flex;
	gap: 4px;
}

.fixed-costs__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 12px;
}

.fixed-costs__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.fixed-costs__table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
}

.fixed-costs__table th,
.fixed-costs__table td:not(.num) {
	white-space: normal;
}

.fixed-costs__inactive {
	opacity: 0.6;
}

.fixed-costs__soon {
	color: var(--color-warning-text, var(--color-warning));
	font-weight: bold;
}

.fixed-costs__error {
	color: var(--color-error-text);
	max-width: 320px;
}

.fixed-costs__actions {
	width: 44px;
}

.num {
	text-align: end !important;
	font-variant-numeric: tabular-nums;
}

.badge {
	display: inline-block;
	border-radius: var(--border-radius-pill);
	padding: 2px 10px;
	margin: 0 4px 2px 0;
	background-color: var(--color-background-dark);
	white-space: nowrap;
}

.badge--final {
	background-color: var(--color-success);
	color: var(--color-success-text, white);
}

.badge--warning {
	background-color: var(--color-warning);
	color: var(--color-warning-text, black);
}
</style>
