<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- First step: opening balance and start date of the cash book. -->
<template>
	<div class="fk-dialog__empty cash-start">
		<template v-if="owner">
			<NcNoteCard type="warning" :heading="t('faktura', 'This is a cash book, not a cash register')">
				<p>{{ t('faktura', 'It has no checkout and does not replace a cash register.') }}</p>
				<p v-if="registerRules">
					{{ registerRules }}
				</p>
				<p>{{ t('faktura', 'If you are not sure whether this applies to you, ask your tax advisor.') }}</p>
			</NcNoteCard>
			<p>{{ t('faktura', 'Count the cash box and enter what was in it at the start of the day. Cash payments and cash expenses recorded since that day are taken over.') }}</p>
			<form class="cash-start__form" @submit.prevent="ask">
				<NcTextField
					v-model="form.startDate"
					type="date"
					:max="today"
					:label="t('faktura', 'First day of the cash book')"
					:error="!!errors.startDate"
					:helperText="errors.startDate ? t('faktura', errors.startDate) : ''" />
				<AmountField
					v-model="form.openingBalance"
					:currency="currency"
					:label="t('faktura', 'Opening balance')"
					:error="errors.openingBalance ?? ''"
					@update:modelValue="delete errors.openingBalance" />
				<NcButton type="submit" variant="primary" :disabled="busy">
					{{ t('faktura', 'Start cash book') }}
				</NcButton>
			</form>
			<NcNoteCard v-if="message" type="error" :text="message" />
			<ConfirmDialog
				v-if="confirming"
				:name="t('faktura', 'Start cash book?')"
				:buttons="[
					{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { confirming = false } },
					{ label: t('faktura', 'Start cash book'), variant: 'primary', disabled: busy, callback: () => { start(); return false } },
				]"
				@update:open="(open) => { if (!open) confirming = false }">
				<ul class="fk-dialog__facts">
					<li><strong>{{ t('faktura', 'In the cash box at the start of {date}: {amount}', { date: formatDate(form.startDate), amount: formatMoney(amountCents(form.openingBalance), currency) }) }}</strong></li>
					<li>{{ t('faktura', 'Everything paid in cash from that day on is added to it or taken from it.') }}</li>
					<li>{{ t('faktura', 'Day and amount cannot be changed later.') }}</li>
					<li>{{ t('faktura', 'The cash book does not replace a cash register.') }}</li>
				</ul>
			</ConfirmDialog>
			<p>{{ t('faktura', 'Both cannot be changed later.') }}</p>
		</template>
		<p v-else>
			{{ t('faktura', 'No cash book yet. An owner of the company can start it.') }}
		</p>
	</div>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import { api, errorText, hasFieldErrors } from '../api.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { amountCents, parseAmount } from '../money.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	owner: { type: Boolean, default: false },
	/** country of the company, decides which rules are named */
	countryCode: { type: String, default: '' },
	today: { type: String, required: true },
	currency: { type: String, required: true },
})

const emit = defineEmits(['started'])

const form = ref({ startDate: props.today, openingBalance: '' })
const errors = ref({})
const message = ref('')
const busy = ref(false)
const confirming = ref(false)

const registerRules = computed(() => ({
	AT: t('faktura', 'Austria: a cash register with a signature (RKSV) is generally required from an annual turnover of 15,000 euros if more than 7,500 euros of it is paid in cash (net, § 131b BAO). Every cash sale needs a receipt.'),
	DE: t('faktura', 'Germany: anyone who uses an electronic cash register needs a certified technical security device (TSE, § 146a AO). Faktura has none.'),
})[props.countryCode] ?? '')

/** Start and opening balance are final, so they are shown once more */
function ask() {
	message.value = ''
	errors.value = {
		...(form.value.startDate ? {} : { startDate: 'Required' }),
		...(form.value.openingBalance.trim() === '' ? { openingBalance: 'Required' } : amountCents(form.value.openingBalance) === null ? { openingBalance: 'Invalid number' } : {}),
	}
	confirming.value = !hasFieldErrors({ fields: errors.value })
}

/** Starts the cash book */
async function start() {
	busy.value = true
	errors.value = {}
	message.value = ''
	try {
		emit('started', await api.cashBook.start(props.companyId, { ...form.value, openingBalance: parseAmount(form.value.openingBalance) }))
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = hasFieldErrors(e) ? '' : errorText(e)
	} finally {
		busy.value = false
		confirming.value = false
	}
}
</script>

<style scoped>
.cash-start {
	margin-top: 24px;
}

.cash-start p {
	max-width: 60ch;
}

.cash-start :deep(.notecard) {
	text-align: start;
}

.cash-start__form {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	align-items: flex-start;
	gap: 12px 16px;
	color: var(--color-main-text);
	text-align: start;
}

.cash-start__form > .button-vue {
	margin-top: 6px;
}
</style>
