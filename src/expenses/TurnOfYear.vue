<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Recurring payments around the turn of the year: the user says in which year they count. -->
<template>
	<section v-if="turn?.expenses.length" class="turn-of-year">
		<h3>{{ t('faktura', 'Payments around the turn of the year') }}</h3>
		<NcNoteCard type="info">
			{{ turnOfYearText(turn) }}
		</NcNoteCard>
		<div v-for="e in turn.expenses" :key="e.id" class="turn-of-year__row">
			<span>
				<a :href="'#/expenses/' + e.id" class="turn-of-year__link">{{ [e.number, e.supplierName].filter(Boolean).join(' · ') }}</a><br>
				<span class="turn-of-year__muted">{{ e.due
					? t('faktura', '{amount}, due {due}, paid {paid}', { amount: formatMoney(e.gross, currency), due: formatDate(e.due), paid: formatDate(e.paidOn) })
					: t('faktura', '{amount}, paid {paid}', { amount: formatMoney(e.gross, currency), paid: formatDate(e.paidOn) }) }}</span>
			</span>
			<YearChoice
				:companyId="companyId"
				:expenseId="e.id"
				:choice="e"
				:disabled="!canEdit"
				@saved="$emit('changed')" />
		</div>
		<p class="turn-of-year__muted">
			{{ t('faktura', 'Faktura lists fixed costs, rent, insurance, wages, interest and other payments that come back regularly with about the same amount. For anything else the year can be chosen in the booked expense.') }}
		</p>
	</section>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import YearChoice from './YearChoice.vue'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { turnOfYearText } from '../expenses.js'

defineProps({
	companyId: { type: Number, required: true },
	/** turnOfYear of the cash-basis report */
	turn: { type: Object, default: null },
	currency: { type: String, default: 'EUR' },
	canEdit: { type: Boolean, default: false },
})
defineEmits(['changed'])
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
