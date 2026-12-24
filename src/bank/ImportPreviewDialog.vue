<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="t('faktura', 'Check import')"
		:input="included"
		size="large"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<div class="preview">
			<p>
				<strong>{{ filename }}</strong>:
				{{ t('faktura', '{new} new, {duplicates} already imported, {possible} possibly imported in another format.', counts) }}
			</p>
			<p v-if="preset" class="preview__muted">
				{{ t('faktura', 'Recognised as an export of {bank}.', { bank: preset }) }}
			</p>
			<NcNoteCard v-if="counts.possible > 0" type="warning">
				{{ t('faktura', 'Some transactions have the same day, amount and counterparty as a transaction imported before, for example from a CSV and a CAMT file of the same period. They are left out unless you tick them.') }}
			</NcNoteCard>
			<ul v-if="warnings.length" class="preview__warnings">
				<li v-for="(w, i) in warnings.slice(0, 10)" :key="i">
					{{ w }}
				</li>
			</ul>
			<label class="preview__toggle">
				<input v-model="showAll" type="checkbox">
				{{ t('faktura', 'Show already imported transactions') }}
			</label>
			<div class="preview__scroll">
				<table v-stack-table class="preview__table">
					<thead>
						<tr>
							<th />
							<th>{{ t('faktura', 'Date') }}</th>
							<th>{{ t('faktura', 'Payer / payee') }}</th>
							<th>{{ t('faktura', 'Payment reference') }}</th>
							<th class="num">
								{{ t('faktura', 'Amount') }}
							</th>
							<th>{{ t('faktura', 'Status') }}</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="row in visibleRows" :key="row.index" :class="'preview__row--' + row.status">
							<td>
								<input
									v-if="row.status === 'possible_duplicate'"
									v-model="included"
									type="checkbox"
									:value="row.index"
									:aria-label="t('faktura', 'Import anyway')">
							</td>
							<td>{{ formatDate(row.bookingDate) }}</td>
							<td>{{ row.counterpartyName }}</td>
							<td class="preview__text">
								{{ row.remittance }}
							</td>
							<td class="num">
								{{ formatMoney(row.amount, row.currency) }}
							</td>
							<td>{{ statusLabel(row) }}</td>
						</tr>
					</tbody>
				</table>
			</div>
		</div>
	</AppDialog>
</template>

<script setup>
import { n, t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import AppDialog from '../components/AppDialog.vue'
import { previewCounts, skippedIndexes } from '../bank.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'

const props = defineProps({
	filename: { type: String, required: true },
	rows: { type: Array, required: true },
	warnings: { type: Array, default: () => [] },
	preset: { type: String, default: null },
	busy: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'import'])

/** possible duplicates the user wants imported */
const included = ref([])
const showAll = ref(false)

const counts = computed(() => previewCounts(props.rows))
const visibleRows = computed(() => (showAll.value ? props.rows : props.rows.filter((r) => r.status !== 'duplicate')))

/** @param {object} row preview row */
function statusLabel(row) {
	if (row.status === 'duplicate') {
		return t('faktura', 'Already imported')
	}
	if (row.status === 'possible_duplicate') {
		return included.value.includes(row.index) ? t('faktura', 'Possibly imported, will be imported') : t('faktura', 'Possibly imported, left out')
	}
	return row.booked ? t('faktura', 'New, booked automatically') : t('faktura', 'New')
}

const toImport = computed(() => props.rows.length - skippedIndexes(props.rows, included.value).length - counts.value.duplicates)

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: n('faktura', 'Import %n transaction', 'Import %n transactions', toImport.value),
		variant: 'primary',
		disabled: props.busy || toImport.value === 0,
		callback: () => {
			emit('import', skippedIndexes(props.rows, included.value))
			return false
		},
	},
])
</script>

<style scoped>
.preview__muted {
	color: var(--color-text-maxcontrast);
}

.preview__toggle {
	display: flex;
	gap: 8px;
	align-items: center;
	margin: 8px 0;
}

.preview__scroll {
	max-height: 50vh;
	overflow: auto;
}

.preview__table {
	width: 100%;
	border-collapse: collapse;
}

.preview__table th,
.preview__table td {
	padding: 4px 8px;
	border-bottom: 1px solid var(--color-border);
	text-align: start;
	vertical-align: top;
}

.preview__table .num {
	text-align: end;
	white-space: nowrap;
}

.preview__text {
	max-width: 30em;
	overflow-wrap: anywhere;
}

.preview__row--duplicate {
	color: var(--color-text-maxcontrast);
}

.preview__row--possible_duplicate {
	background: var(--color-warning-hover, rgba(255, 200, 0, 0.12));
}
</style>
