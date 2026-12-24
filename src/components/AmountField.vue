<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Text field for an amount of money. Shows how a larger amount was understood,
  so that "1.200" cannot turn into 1,20 without being noticed.
-->
<template>
	<NcTextField
		v-model="text"
		inputmode="decimal"
		autocomplete="off"
		:label="label"
		:error="!!error"
		:helperText="error ? t('faktura', error) : (understood || hint)" />
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { formatMoney } from '../dunning.js'
import { amountCents } from '../money.js'

const text = defineModel({ type: [String, Number], default: '' })

const props = defineProps({
	label: { type: String, required: true },
	currency: { type: String, required: true },
	/** message of the server or the form for this field */
	error: { type: String, default: '' },
	/** shown while there is nothing to say about the amount */
	hint: { type: String, default: '' },
})

const understood = computed(() => {
	if (String(text.value ?? '').trim() === '') {
		return ''
	}
	const cents = amountCents(text.value)
	if (cents === null) {
		return t('faktura', 'Please enter the amount like {example}', { example: formatMoney(123450, props.currency) })
	}
	return Math.abs(cents) >= 100000 ? '= ' + formatMoney(cents, props.currency) : ''
})
</script>
