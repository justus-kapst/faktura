<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Input tax of assets corrected because the company changed between small business and VAT -->
<template>
	<section v-if="corrections && (corrections.assets.length || corrections.stock)" class="input-tax-corrections">
		<h3>{{ t('faktura', 'Correction of the input tax after the change of taxation') }}</h3>
		<template v-if="calculated.length">
			<p class="muted">
				{{ germany
					? t('faktura', 'Assets bought before the change: one fifth of the input tax per year, over five years from the first use or the shorter useful life (§ 15a UStG). Up to EUR 6,000 per asset and year it only belongs in the annual return, and nothing is corrected if the purchase had up to EUR 1,000 VAT (§ 44 UStDV).')
					: t('faktura', 'Assets bought before the change: one fifth of the input tax for each of the four years after the first use (§ 12 Abs. 10 UStG), in the last return of the year; assets not in use yet in full (Abs. 11). Up to EUR 60 per asset and year nothing is corrected.') }}
			</p>
			<ul>
				<li v-for="(a, i) in calculated" :key="i">
					{{ a.asset }} · {{ a.amount > 0
						? t('faktura', '{amount} deducted in addition', { amount: money(a.amount) })
						: t('faktura', '{amount} to pay back', { amount: money(-a.amount) }) }} · {{ t('faktura', 'of {amount} VAT on the purchase', { amount: money(a.tax) }) }}{{ a.reason === 'supply' ? ' · ' + t('faktura', 'the rest at once, because it was sold or taken for private use') : '' }}
				</li>
			</ul>
			<p class="muted">
				{{ t('faktura', 'For income tax, what you get back counts as income and what you pay back as an expense; the cost and the depreciation of the asset stay as they are ({law}).', { law: germany ? '§ 9b Abs. 2 EStG' : '§ 6 Z 12 EStG' }) }}
				{{ germany ? '' : t('faktura', 'Please enter it in the E 1a yourself.') }}
			</p>
		</template>
		<NcNoteCard v-if="open.length" type="warning">
			<p>
				{{ t('faktura', 'The input tax of these assets has to be corrected as well, but Faktura cannot calculate the amount. It is not included above:') }}
			</p>
			<ul>
				<li v-for="(a, i) in open" :key="i">
					{{ a.asset }}: {{ reasons[a.reason] ?? a.reason }}
				</li>
			</ul>
		</NcNoteCard>
		<NcNoteCard v-if="corrections.stock" type="info">
			{{ stockHint }} {{ t('faktura', 'Assets are only included if they are in the asset register.') }}
		</NcNoteCard>
	</section>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { formatMoney } from '../dunning.js'

const props = defineProps({
	/** inputTaxCorrections of the VAT return */
	corrections: { type: Object, default: null },
	currency: { type: String, default: 'EUR' },
})

const germany = computed(() => props.corrections.country === 'DE')
const calculated = computed(() => props.corrections.assets.filter((a) => a.amount !== null))
const open = computed(() => props.corrections.assets.filter((a) => a.amount === null))

const reasons = {
	within_year: t('faktura', 'the taxation changed within the year. What counts is the share of the turnover with VAT in the whole year (UStR 2000 Rz 2084).'),
	first_year: t('faktura', 'the taxation changed in the year of the first use. One fifth of the VAT on the purchase, multiplied by the difference to the share deducted in that year (UStR 2000 Rz 2084).'),
	unknown_tax: t('faktura', 'the VAT on the purchase is not known. Please enter it in the asset register.'),
	property: t('faktura', 'for land and buildings the period is longer, and it depends on when and how they were bought.'),
	withdrawn: t('faktura', 'taken for private use, although no input tax was deducted for the purchase.'),
	gone: t('faktura', 'it has left the business, but was not sold. If it could no longer be used, the period ends early.'),
}

const stockHint = computed(() => {
	if (germany.value) {
		return props.corrections.stock === 'vat'
			? t('faktura', 'Goods in stock at the change: their input tax can be deducted in the period in which you sell them with VAT, if it was more than EUR 1,000 for the item (§ 15a Abs. 2 UStG, § 44 UStDV). Faktura does not know your stock: please add it yourself.')
			: t('faktura', 'Goods in stock at the change: their input tax has to be paid back in the period in which you sell them without VAT, if it was more than EUR 1,000 for the item (§ 15a Abs. 2 UStG, § 44 UStDV). Faktura does not know your stock: please add it yourself.')
	}
	return props.corrections.stock === 'vat'
		? t('faktura', 'Goods in stock and services not used yet at the change: their input tax can now be deducted in full, with an invoice that shows it (§ 12 Abs. 11 UStG, KZ 063). Faktura does not know your stock: please add it yourself.')
		: t('faktura', 'Goods in stock and services not used yet at the change: their input tax has to be paid back in full (§ 12 Abs. 11 UStG, KZ 063). Faktura does not know your stock: please add it yourself.')
})

/** @param {number} cents amount */
function money(cents) {
	return formatMoney(cents, props.currency)
}
</script>

<style scoped>
.input-tax-corrections ul {
	margin-block: 4px 8px;
}

.muted {
	color: var(--color-text-maxcontrast);
}
</style>
