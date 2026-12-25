<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<NcNoteCard v-if="changed?.documents.length" type="warning">
		<p>
			{{ t('faktura', 'The Faktura update of {date} changed figures of this period, because credit notes, refunds and overpayments are calculated more precisely since then. Please compare the figures with what you filed or passed on. If they differ, a correction may be needed. These invoices are affected:', { date: formatDate(localDay(changed.since)) }) }}
		</p>
		<ul>
			<li v-for="d in changed.documents" :key="d.invoice">
				{{ [d.invoice, ...d.creditNotes].join(' · ') }}
			</li>
		</ul>
	</NcNoteCard>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { formatDate, localDay } from '../documents.js'

defineProps({
	/** { since: seconds, documents: [{ invoice, creditNotes }] } or null */
	changed: { type: Object, default: null },
})
</script>
