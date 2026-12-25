<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Germany: payments without VAT after the small business limit of the year was exceeded -->
<template>
	<NcNoteCard v-if="payments?.length" type="warning">
		<p>
			{{ t('faktura', 'These amounts were received without VAT, but the small business limit of the year was exceeded by then. From the payment that exceeds the limit on, everything received is taxed, also for supplies made before (UStAE 19.7 Abs. 1). Faktura does not include this VAT:') }}
		</p>
		<ul>
			<li v-for="(p, i) in payments" :key="i">
				{{ formatDate(p.date) }} · {{ p.number }} · {{ formatMoney(p.amount, currency) }}
			</li>
		</ul>
		<p>
			{{ t('faktura', 'The VAT is part of what the customer paid, unless the customer pays it in addition. It belongs in the return for the period of the payment. If an earlier down payment for the same supply was received without VAT, that is taxed as well. What to do: turn off "Small business" in the company settings, with the day of the payment that exceeded the limit. Then take the invoices back with a credit note and issue them again with VAT.') }}
		</p>
		<p>
			{{ t('faktura', 'The note disappears once the amount is entered as paid back on the credit note; enter it as paid on the new invoice too, both on the day of the original payment. Not named here: invoices from this year without VAT that are only paid next year. By the wording of the decree they are taxed when they are paid as well, but its example only covers payments within the year.') }}
		</p>
	</NcNoteCard>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { formatMoney } from '../dunning.js'
import { formatDate } from '../format.js'

defineProps({
	/** untaxed of the VAT return or of the small business status */
	payments: { type: Array, default: () => [] },
	currency: { type: String, default: 'EUR' },
})
</script>
