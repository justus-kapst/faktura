<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Recurring payments around the turn of the year: the user says in which year they count. -->
<template>
	<section v-if="turn?.expenses.length || income.length" class="turn-of-year">
		<h3>{{ t('faktura', 'Payments around the turn of the year') }}</h3>
		<NcNoteCard type="info">
			{{ turnOfYearText(turn) }}
		</NcNoteCard>
		<h4 v-if="income.length">
			{{ t('faktura', 'Income') }}
		</h4>
		<p v-if="income.length" class="turn-of-year__muted">
			{{ t('faktura', 'The same rule applies to regular income such as maintenance contracts, hosting or rent. Faktura asks about customers who pay about the same amount regularly.') }}
		</p>
		<div v-for="p in shownIncome" :key="'p' + p.id" class="turn-of-year__row">
			<span>
				<a :href="'#/invoices/' + p.documentId" class="turn-of-year__link">{{ [p.number, p.customerName].filter(Boolean).join(' · ') }}</a><br>
				<span class="turn-of-year__muted">{{ paidText(p) }}<template v-if="p.serviceFrom">
					· {{ t('faktura', 'Service: {period}', { period: [...new Set([p.serviceFrom, p.serviceTo])].map(formatDate).join(' – ') }) }}
				</template></span>
			</span>
			<YearChoice
				:companyId="companyId"
				:paymentId="p.id"
				:documentId="p.documentId"
				:choice="p"
				:disabled="!canEdit"
				@saved="$emit('changed')" />
		</div>
		<NcButton v-if="shownIncome.length < income.length" variant="tertiary" @click="showAll = true">
			{{ n('faktura', 'Show %n other payment received', 'Show %n other payments received', income.length - shownIncome.length) }}
		</NcButton>
		<h4 v-if="income.length && turn.expenses.length">
			{{ t('faktura', 'Expenses') }}
		</h4>
		<div v-for="e in turn.expenses" :key="e.id" class="turn-of-year__row">
			<span>
				<a :href="'#/expenses/' + e.id" class="turn-of-year__link">{{ [e.number, e.supplierName].filter(Boolean).join(' · ') }}</a><br>
				<span class="turn-of-year__muted">{{ paidText(e) }}</span>
			</span>
			<YearChoice
				:companyId="companyId"
				:expenseId="e.id"
				:choice="e"
				:disabled="!canEdit"
				@saved="$emit('changed')" />
		</div>
		<p v-if="turn.expenses.length" class="turn-of-year__muted">
			{{ t('faktura', 'Faktura lists fixed costs, rent, insurance, wages, interest and other payments that come back regularly with about the same amount. For anything else the year can be chosen in the booked expense.') }}
		</p>
	</section>
</template>

<script setup>
import { n, t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import YearChoice from './YearChoice.vue'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { turnOfYearText } from '../expenses.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** turnOfYear of the cash-basis report */
	turn: { type: Object, default: null },
	currency: { type: String, default: 'EUR' },
	canEdit: { type: Boolean, default: false },
})
defineEmits(['changed'])

const showAll = ref(false)
const income = computed(() => props.turn?.income ?? [])
/** Regular payments; one-off payments on request, Faktura may not know that they are regular */
const shownIncome = computed(() => showAll.value ? income.value : income.value.filter((p) => p.asked))

/** @param {{gross: number, due: string|null, paidOn: string}} p an expense or a payment received */
function paidText(p) {
	const amount = formatMoney(p.gross, props.currency)
	const paid = formatDate(p.paidOn)
	return p.due
		? t('faktura', '{amount}, due {due}, paid {paid}', { amount, due: formatDate(p.due), paid })
		: t('faktura', '{amount}, paid {paid}', { amount, paid })
}
</script>

<style scoped>
.turn-of-year__row {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px 16px;
	padding: 8px 0;
	border-bottom: 1px solid var(--color-border);
}

.turn-of-year__link {
	text-decoration: underline;
}

.turn-of-year__muted {
	color: var(--color-text-maxcontrast);
}
</style>
