<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcNoteCard v-if="late?.records.length" type="warning">
		<p>
			{{ n('faktura', '%n entry that affects this period was booked or deleted after the last accounting export of {date}. That file does not contain this change. Please talk to your tax advisor about how to report it.', '%n entries that affect this period were booked or deleted after the last accounting export of {date}. That file does not contain these changes. Please talk to your tax advisor about how to report them.', late.records.length, { date: formatDate(localDay(late.since)) }) }}
		</p>
		<ul>
			<li v-for="(r, i) in late.records" :key="i">
				{{ formatDate(r.date) }} · {{ label(r.kind) }} {{ r.number }} · {{ formatMoney(r.amount, currency) }}
			</li>
		</ul>
	</NcNoteCard>
</template>

<script setup>
import { n, t } from '@nextcloud/l10n'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { formatDate, localDay } from '../documents.js'
import { formatMoney } from '../dunning.js'

defineProps({
	/** { since: seconds, records: [{ kind, number, date, amount }] } or null */
	late: { type: Object, default: null },
	currency: { type: String, default: 'EUR' },
})

/** @param {string} kind kind of record */
function label(kind) {
	return {
		document: t('faktura', 'Invoice or credit note'),
		expense: t('faktura', 'Expense'),
		expense_payment: t('faktura', 'Payment of an expense'),
		expense_payment_deleted: t('faktura', 'Payment of an expense taken back'),
		reversal: t('faktura', 'Reversal'),
		payment: t('faktura', 'Payment'),
		payment_deleted: t('faktura', 'Deleted payment'),
		cash: t('faktura', 'Cash book'),
	}[kind] ?? kind
}
</script>
