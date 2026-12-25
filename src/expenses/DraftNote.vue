<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Expense drafts of the period that a report does not contain yet. -->
<template>
	<NcNoteCard v-if="drafts?.count" type="warning">
		{{ n('faktura', 'An expense draft of this period is not booked yet and does not count ({amount}).', '%n expense drafts of this period are not booked yet and do not count (together {amount}).', drafts.count, { amount: formatMoney(drafts.gross, currency) }) }}
		<a href="#/expenses" class="draft-note__link">{{ t('faktura', 'Show expenses') }}</a>
	</NcNoteCard>
</template>

<script setup>
import { n, t } from '@nextcloud/l10n'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { formatMoney } from '../dunning.js'

defineProps({
	/** {count, gross} of the report */
	drafts: { type: Object, default: null },
	currency: { type: String, default: 'EUR' },
})
</script>

<style scoped>
.draft-note__link {
	text-decoration: underline;
}
</style>
