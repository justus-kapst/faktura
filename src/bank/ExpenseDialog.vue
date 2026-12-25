<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- A debit is an expense: one that is recorded already, or a new one -->
<template>
	<AppDialog
		:name="t('faktura', 'Record as expense')"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<div class="debit">
			<p>
				<strong>{{ formatMoney(-entry.amount, entry.currency) }}</strong>
				{{ t('faktura', 'to {name}', { name: entry.counterpartyName || '?' }, undefined, { escape: false }) }}
				· {{ formatDate(entry.bookingDate) }}
				<br>
				<span class="debit__muted">{{ entry.remittance }}</span>
			</p>
			<NcNoteCard v-if="error" type="error" :text="error" />
			<NcLoadingIcon v-if="loading" :size="32" />
			<template v-else>
				<template v-if="expenses.length">
					<p>{{ t('faktura', 'Expenses that fit this amount are already recorded. Is it one of them? Then it is not entered twice.') }}</p>
					<ul class="debit__list">
						<li v-for="e in expenses" :key="e.id">
							<span class="debit__expense">
								<strong>{{ e.supplierName || '–' }}</strong>
								<span class="debit__muted">{{ details(e) }}</span>
							</span>
							<NcButton :disabled="busy" @click="assign(e.id)">
								{{ t('faktura', 'Assign') }}
							</NcButton>
						</li>
					</ul>
				</template>
				<p class="debit__muted">
					{{ t('faktura', 'A new expense takes supplier, amount and payment day from the bank, category and VAT rate from the last receipt of the supplier, otherwise 0 % VAT. Then add the receipt and check the VAT.') }}
				</p>
			</template>
		</div>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import AppDialog from '../components/AppDialog.vue'
import { api, errorText } from '../api.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { expenseStatusLabel } from '../expenses.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	entry: { type: Object, required: true },
})
/** "assigned": id of a new expense to complete, or null */
const emit = defineEmits(['close', 'assigned'])

const expenses = ref([])
const loading = ref(true)
const busy = ref(false)
const error = ref('')

/** @param {object} e recorded expense */
function details(e) {
	return [
		e.number ?? expenseStatusLabel(e.status),
		e.receiptNumber,
		e.paidOn ? t('faktura', 'paid on {date}', { date: formatDate(e.paidOn) }) : formatDate(e.receiptDate),
		e.unpaid ? t('faktura', 'Unpaid') : null,
		e.leavesOpen > 0 ? t('faktura', '{total}, part payment, {amount} stays open', { total: formatMoney(e.grossTotal, e.currency), amount: formatMoney(e.leavesOpen, e.currency) }) : null,
		e.discount > 0 ? t('faktura', '{total}, paid less {amount} cash discount', { total: formatMoney(e.grossTotal, e.currency), amount: formatMoney(e.discount, e.currency) }) : null,
	].filter(Boolean).join(' · ')
}

/** @param {number|null} id recorded expense, null for a new one */
async function assign(id) {
	busy.value = true
	error.value = ''
	try {
		const entry = await api.bank.assignExpense(props.companyId, props.entry.id, id)
		emit('assigned', id === null ? entry.expenseId : null)
	} catch (e) {
		error.value = errorText(e)
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	try {
		expenses.value = await api.bank.expenses(props.companyId, props.entry.id)
	} catch (e) {
		error.value = errorText(e)
	} finally {
		loading.value = false
	}
})

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: t('faktura', 'Create new expense'),
		variant: 'primary',
		disabled: busy.value || loading.value,
		callback: () => {
			assign(null)
			return false
		},
	},
])
</script>

<style scoped>
.debit {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}

.debit__muted {
	color: var(--color-text-maxcontrast);
}

.debit__list {
	list-style: none;
	margin: 0;
	padding: 0;
}

.debit__list li {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding: 8px 0;
	border-bottom: 1px solid var(--color-border);
}

.debit__expense {
	display: flex;
	flex-direction: column;
	min-width: 0;
	overflow-wrap: anywhere;
}
</style>
