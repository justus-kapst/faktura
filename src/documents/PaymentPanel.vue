<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="payments">
		<div class="payments__header">
			<h3>{{ t('faktura', 'Payments') }}</h3>
			<span v-if="writtenOff > 0 && state.openAmount === 0" class="badge">{{ t('faktura', 'Written off') }}</span>
			<span v-else class="badge" :class="'badge--' + state.paymentStatus">{{ paymentStatusLabel(state.paymentStatus) }}</span>
			<span class="payments__open">
				{{ t('faktura', 'Open: {amount}', { amount: formatMoney(state.openAmount, document.currency) }) }}
			</span>
			<span v-if="writtenOff > 0" class="payments__open">
				{{ t('faktura', 'Written off: {amount}', { amount: formatMoney(writtenOff, document.currency) }) }}
			</span>
			<span v-if="excess > 0" :class="kept ? 'payments__open' : 'payments__excess'">
				{{ t('faktura', 'Paid too much: {amount}', { amount: formatMoney(excess, document.currency) }) }}
			</span>
			<span v-if="charges > 0" class="payments__open">
				{{ t('faktura', 'Reminder fees and interest: {amount}', { amount: formatMoney(charges, document.currency) }) }}
			</span>
		</div>

		<table v-if="state.payments.length" class="payments__table">
			<tbody>
				<tr v-for="p in state.payments" :key="p.id">
					<td>{{ formatDate(p.paidOn) }}</td>
					<td>
						{{ (isRefund(p) ? t('faktura', 'Paid back') + ' · ' : '') + (p.method === 'write_off' && p.amount < 0 ? t('faktura', 'Written off, but paid after all') : paymentMethodLabel(p.method)) }}
						<span v-if="accounts.length > 1 && accountName(p.bankAccountId)" class="payments__account">· {{ accountName(p.bankAccountId) }}</span>
					</td>
					<td>{{ referenceText(p) }}<span v-if="isReversed(p)" class="payments__account"> {{ t('faktura', 'Reversed') }}</span></td>
					<td class="num">
						{{ formatMoney(p.amount, document.currency) }}
					</td>
					<td class="payments__remove">
						<NcButton
							v-if="!isViewer && inCashBook(p) && !p.reversesId && !isReversed(p)"
							variant="tertiary"
							:disabled="busy"
							@click="reversing = { payment: p, reason: '', error: '' }">
							{{ t('faktura', 'Reverse') }}
						</NcButton>
						<NcButton
							v-else-if="!isViewer && !inCashBook(p) && p.method !== 'discount' && !(p.method === 'write_off' && p.discountOf)"
							variant="tertiary"
							:aria-label="p.method === 'write_off' ? t('faktura', 'Undo write-off') : t('faktura', 'Delete payment')"
							:disabled="busy"
							@click="remove(p)">
							×
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>
		<p v-if="credited > 0" class="payments__hint">
			{{ document.type === 'credit_note'
				? t('faktura', '{amount} are not paid back: the customer had not paid them, or had deducted them as cash discount.', { amount: formatMoney(credited, document.currency) })
				: t('faktura', 'Corrections (credit notes) settle {amount} of this invoice.', { amount: formatMoney(credited, document.currency) }) }}
		</p>

		<p v-if="!isViewer && document.type === 'credit_note' && state.openAmount > 0" class="payments__hint">
			{{ t('faktura', 'Only if money was paid back to the customer: record it here. In cash, it also gets into the cash book.') }}
		</p>
		<p v-if="discountOffered" class="payments__hint">
			{{ t('faktura', 'Cash discount agreed: {amount} is enough if paid by {date}.', { amount: formatMoney(discounted, document.currency), date: formatDate(state.discountUntil) }) }}
		</p>
		<template v-if="excess + charges > 0">
			<p v-if="excess > 0" class="payments__hint">
				{{ t('faktura', 'What was paid too much counts as turnover, with VAT if the invoice has any, until you pay it back. When you have paid it back, record it here, or assign the transfer in the bank view.') }}
			</p>
			<p v-if="charges > 0" class="payments__hint">
				{{ t('faktura', 'Reminder fees and default interest are income without VAT.') }}
			</p>
			<p v-if="kept" class="payments__hint">
				{{ t('faktura', 'You keep this amount: the invoice is not marked as overpaid.') }}
			</p>
			<div v-if="!isViewer" class="payments__actions">
				<NcButton v-if="!refunding" :disabled="busy" @click="startRefund">
					{{ t('faktura', 'Record refund') }}
				</NcButton>
				<NcButton v-if="offsetTargets.length && !refunding" :disabled="busy" @click="startOffset">
					{{ t('faktura', 'Set off against another invoice') }}
				</NcButton>
				<NcButton
					v-if="excess > 0 && !refunding"
					variant="tertiary"
					:disabled="busy"
					@click="keep(!kept)">
					{{ kept ? t('faktura', 'Mark as overpaid again') : t('faktura', 'Keep and no longer show') }}
				</NcButton>
				<NcButton variant="tertiary" :disabled="busy" @click="editCharges">
					{{ charges > 0 ? t('faktura', 'Change fees and interest') : t('faktura', 'These are reminder fees or interest') }}
				</NcButton>
			</div>
		</template>
		<template v-if="writtenOff > 0">
			<p class="payments__hint">
				{{ t('faktura', 'If the customer pays after all, record the payment here, or assign it in the bank view.') }}
				{{ vatFollowsInvoice ? t('faktura', 'Turnover and VAT then come back in the month of the payment.') : '' }}
			</p>
			<div v-if="!isViewer && state.openAmount === 0 && !paying && !refunding" class="payments__actions">
				<NcButton :disabled="busy" @click="startPaying">
					{{ t('faktura', 'Customer has paid after all') }}
				</NcButton>
			</div>
		</template>
		<form v-if="!isViewer && (state.openAmount > 0 || refunding || paying)" class="payments__form" @submit.prevent="add">
			<AmountField
				v-model="form.amount"
				:currency="document.currency"
				:label="t('faktura', 'Amount')"
				:error="fieldErrors.amount ?? ''"
				@update:modelValue="delete fieldErrors.amount" />
			<NcTextField
				v-model="form.paidOn"
				type="date"
				:label="refunding ? t('faktura', 'Paid back on') : t('faktura', 'Paid on')"
				:error="!!fieldErrors.paidOn"
				:helperText="fieldErrors.paidOn ? t('faktura', fieldErrors.paidOn) : ''" />
			<NcSelect
				v-model="form.method"
				class="payments__method"
				:inputLabel="t('faktura', 'Method')"
				:options="paymentMethodOptions()"
				:reduce="(o) => o.value"
				:clearable="false" />
			<NcSelect
				v-if="activeAccounts.length > 1 && form.method !== 'cash'"
				v-model="form.bankAccountId"
				class="payments__method"
				:inputLabel="refunding ? t('faktura', 'Paid from account') : t('faktura', 'Paid to account')"
				:placeholder="t('faktura', 'No bank account')"
				:options="activeAccounts.map((a) => ({ value: a.id, label: a.name }))"
				:reduce="(o) => o.value" />
			<NcTextField v-model="form.reference" :label="t('faktura', 'Reference')" />
			<NcCheckboxRadioSwitch
				v-if="discountOffered"
				:modelValue="form.withDiscount"
				class="payments__discount"
				@update:modelValue="setDiscount">
				{{ t('faktura', 'With cash discount: the rest counts as paid') }}
			</NcCheckboxRadioSwitch>
			<p v-if="fieldErrors.withDiscount" class="payments__error">
				{{ t('faktura', fieldErrors.withDiscount) }}
			</p>
			<NcButton type="submit" :disabled="busy">
				{{ document.type === 'credit_note' || refunding ? t('faktura', 'Record refund') : t('faktura', 'Record payment') }}
			</NcButton>
			<NcButton
				v-if="refunding || paying"
				variant="tertiary"
				:disabled="busy"
				@click="refunding = paying = false">
				{{ t('faktura', 'Cancel') }}
			</NcButton>
		</form>

		<template v-if="document.type === 'invoice'">
			<h3 class="payments__subtitle">
				{{ t('faktura', 'Payment reminders') }}
			</h3>
			<ul v-if="reminders.length" class="payments__reminders">
				<li v-for="r in reminders" :key="r.id">
					<a :href="api.dunning.pdfUrl(companyId, r.id)" target="_blank">
						{{ t('faktura', 'Level {level} of {date}', { level: r.level, date: formatDate(r.issueDate) }) }}
					</a>
					· {{ t('faktura', 'pay by {date}', { date: formatDate(r.deadline) }) }}
					· {{ formatMoney(r.total, document.currency) }}
					<span v-if="r.sentAt"> · {{ t('faktura', 'sent') }}</span>
					<NcButton v-else-if="!isViewer" variant="tertiary" @click="mailing = r.id">
						{{ t('faktura', 'Send by e-mail') }}
					</NcButton>
				</li>
			</ul>
			<p v-else class="payments__hint">
				{{ t('faktura', 'No reminders yet.') }}
			</p>
			<NcButton v-if="!isViewer && overdue && state.openAmount > 0" :disabled="busy" @click="remind">
				{{ reminders.length ? t('faktura', 'Create next reminder') : t('faktura', 'Create payment reminder') }}
			</NcButton>
			<NcButton
				v-if="!isViewer && state.openAmount > 0 && !document.prepayment"
				class="payments__write-off"
				variant="tertiary"
				:disabled="busy"
				@click="startWriteOff">
				{{ t('faktura', 'Write off as uncollectible') }}
			</NcButton>
		</template>

		<ConfirmDialog
			v-if="reversing"
			:name="t('faktura', 'Reverse cash payment?')"
			:input="reversing.reason"
			:busy="busy"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { reversing = null } },
				{ label: t('faktura', 'Reverse'), variant: 'primary', disabled: busy, callback: () => { reverse(); return false } },
			]"
			@update:open="(open) => { if (!open) reversing = null }">
			<p>{{ t('faktura', 'Payment and reversal stay in the cash book.') }}</p>
			<NcTextField
				v-model="reversing.reason"
				maxlength="255"
				:label="t('faktura', 'Reason')"
				:error="!!reversing.error"
				:helperText="reversing.error ? t('faktura', reversing.error) : ''" />
		</ConfirmDialog>
		<ConfirmDialog
			v-if="writingOff"
			:name="t('faktura', 'Write off as uncollectible?')"
			:input="[writingOff.amount, writingOff.reason]"
			:busy="busy"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { writingOff = null } },
				{ label: t('faktura', 'Write off'), variant: 'primary', disabled: busy, callback: () => { writeOff(); return false } },
			]"
			@update:open="(open) => { if (!open) writingOff = null }">
			<p class="payments__explain">
				{{ t('faktura', 'Only if you can no longer expect the money: insolvency proceedings were opened, enforcement failed, or the customer cannot pay for the foreseeable future. A late payment or an instalment agreement is not enough. Keep the proof, the tax office may ask for it.') }}
			</p>
			<AmountField
				v-model="writingOff.amount"
				:currency="document.currency"
				:label="t('faktura', 'Amount')"
				:error="writingOff.errors.amount ?? ''" />
			<NcTextField
				v-model="writingOff.writtenOffOn"
				type="date"
				:label="t('faktura', 'Uncollectible since')"
				:error="!!writingOff.errors.writtenOffOn"
				:helperText="writingOff.errors.writtenOffOn ? t('faktura', writingOff.errors.writtenOffOn) : ''" />
			<NcTextField
				v-model="writingOff.reason"
				maxlength="255"
				:label="t('faktura', 'Reason')"
				:placeholder="t('faktura', 'e.g. insolvency opened, file number')"
				:error="!!writingOff.errors.reason"
				:helperText="writingOff.errors.reason ? t('faktura', writingOff.errors.reason) : ''" />
			<p class="payments__hint payments__effect">
				{{ writeOffEffect }}
			</p>
		</ConfirmDialog>
		<ConfirmDialog
			v-if="offsetting"
			:name="t('faktura', 'Set off against another invoice')"
			:input="offsetting.target?.value"
			:busy="busy"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { offsetting = null } },
				{ label: t('faktura', 'Set off'), variant: 'primary', disabled: busy || !offsetting.target, callback: () => { setOff(); return false } },
			]"
			@update:open="(open) => { if (!open) offsetting = null }">
			<NcSelect
				v-model="offsetting.target"
				class="payments__target"
				:inputLabel="t('faktura', 'Open invoice of this customer')"
				:options="offsetTargets"
				:clearable="false" />
			<NcTextField
				v-model="offsetting.paidOn"
				type="date"
				:label="t('faktura', 'Set off on')"
				:error="!!offsetting.errors.paidOn"
				:helperText="offsetting.errors.paidOn ? t('faktura', offsetting.errors.paidOn) : ''" />
			<p v-if="offsetting.target">
				{{ offsetText }}
			</p>
			<p class="payments__hint">
				{{ t('faktura', 'Tell the customer about it, for example by e-mail. The day you tell them is the day of the set-off.') }}
			</p>
		</ConfirmDialog>
		<ConfirmDialog
			v-if="charging"
			:name="t('faktura', 'Reminder fees and interest')"
			:input="charging.amount"
			:busy="busy"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { charging = null } },
				{ label: t('faktura', 'Save'), variant: 'primary', disabled: busy, callback: () => { saveCharges(); return false } },
			]"
			@update:open="(open) => { if (!open) charging = null }">
			<p>{{ t('faktura', 'How much of the {amount} paid beyond the invoice are reminder fees and default interest? They have no VAT. The rest was paid too much.', { amount: formatMoney(excess + charges, document.currency) }) }}</p>
			<AmountField
				v-model="charging.amount"
				:currency="document.currency"
				:label="t('faktura', 'Reminder fees and interest')"
				:error="charging.error" />
		</ConfirmDialog>
		<SendMailDialog
			v-if="mailing"
			:companyId="companyId"
			:dunningId="mailing"
			@close="mailing = null"
			@sent="onSent" />
	</section>
</template>

<script setup>
import { mdiCheck, mdiEmailOutline, mdiTrashCanOutline } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import SendMailDialog from './SendMailDialog.vue'
import { answerLost, api, errorText, hasFieldErrors } from '../api.js'
import { confirmAction } from '../confirm.js'
import { formatDate, localToday, paymentDateNotes } from '../documents.js'
import { formatMoney, paymentMethodLabel, paymentMethodOptions, paymentStatusLabel } from '../dunning.js'
import { inputDecimal } from '../format.js'
import { amountCents, centsToDecimal, parseAmount } from '../money.js'
import { currentCompany, isViewer } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	document: { type: Object, required: true },
})

/** "changed": payments were added or removed */
const emit = defineEmits(['changed'])

const today = localToday
const state = ref({
	payments: [],
	paidTotal: props.document.paidTotal ?? 0,
	paymentStatus: props.document.paymentStatus ?? 'open',
	openAmount: Math.max(0, props.document.grossTotal - (props.document.paidTotal ?? 0)),
})
const reminders = ref([])
const form = ref({ amount: '', paidOn: today(), method: 'transfer', reference: '', bankAccountId: null, withDiscount: false })
const accounts = ref([])
const activeAccounts = computed(() => accounts.value.filter((a) => !a.archived))

/** @param {number|null} id bank account id */
function accountName(id) {
	return accounts.value.find((a) => a.id === id)?.name ?? ''
}
const fieldErrors = ref({})
const busy = ref(false)
/** open reversal of a cash payment: { payment, reason, error } */
const reversing = ref(null)
const mailing = ref(null)

const credited = computed(() => state.value.paidTotal - state.value.payments.reduce((sum, p) => sum + p.amount, 0))
/** Money received beyond the total by mistake, owed to the customer */
const excess = computed(() => state.value.overpaid?.surplus ?? 0)
/** Reminder fees and interest received with the invoice */
const charges = computed(() => state.value.overpaid?.charges ?? 0)
/** The surplus is kept, so the lists do not show it */
const kept = computed(() => excess.value > 0 && (state.value.overpaidKept ?? 0) >= excess.value)
/** The form records money paid back on an invoice */
const refunding = ref(false)
/** The form records money for an invoice that was written off */
const paying = ref(false)
const writtenOff = computed(() => state.value.writtenOff ?? 0)
/** VAT was due with the invoice, so writing it off gives it back */
const vatFollowsInvoice = computed(() => !currentCompany.value?.vatCashBasis && !currentCompany.value?.smallBusiness)
/** open dialog for writing off: { amount, writtenOffOn, reason, errors } */
const writingOff = ref(null)
const writeOffEffect = computed(() => [
	t('faktura', 'The invoice is then closed and no longer reminded.'),
	vatFollowsInvoice.value
		? t('faktura', 'Turnover and VAT go down in the month of this date.')
		: t('faktura', 'Nothing changes for your taxes, because only paid invoices count.'),
].join(' '))
/** open dialog for the set-off: { target, paidOn, errors } */
const offsetting = ref(null)
const offsetTargets = computed(() => (state.value.offsetTargets ?? []).map((o) => ({
	...o,
	value: o.id,
	label: o.number + ' · ' + formatMoney(o.openAmount, props.document.currency),
})))
/** What the set-off does to both invoices */
const offsetText = computed(() => {
	const { number, openAmount } = offsetting.value.target
	const amount = Math.min(excess.value, openAmount)
	const values = { amount: formatMoney(amount, props.document.currency), number, rest: formatMoney(Math.abs(openAmount - excess.value), props.document.currency) }
	if (openAmount > excess.value) {
		return t('faktura', '{amount} are set off. {rest} are then still open on {number}.', values, undefined, { escape: false })
	}
	return openAmount < excess.value
		? t('faktura', '{amount} are set off. {number} is then paid, and {rest} are still paid too much here.', values, undefined, { escape: false })
		: t('faktura', '{amount} are set off. {number} is then paid.', values, undefined, { escape: false })
})
/** open dialog for the fees and interest: { amount, error } */
const charging = ref(null)
const overdue = computed(() => !!props.document.dueDate && props.document.dueDate.slice(0, 10) < today())

/** Only for the first payment: a partial one has given up the discount */
const discountOffered = computed(() => (state.value.discountAmount ?? 0) > 0 && state.value.openAmount > 0 && state.value.payments.length === 0)
const discounted = computed(() => state.value.openAmount - (state.value.discountAmount ?? 0))

/** @param {boolean} on whether the payment is less the cash discount */
function setDiscount(on) {
	form.value.withDiscount = on
	form.value.amount = inputDecimal(centsToDecimal(on ? discounted.value : state.value.openAmount))
	delete fieldErrors.value.withDiscount
}

/**
 * @param {object} result payment state from the server
 * @param {boolean} keepInput keep what was typed
 */
function apply(result, keepInput = false) {
	const changed = state.value.paymentStatus !== undefined && JSON.stringify(state.value.payments) !== JSON.stringify(result.payments)
	state.value = result
	if (changed) {
		emit('changed')
	}
	if (!keepInput) {
		refunding.value = paying.value = false
		form.value.withDiscount = false
		form.value.amount = result.openAmount > 0 ? inputDecimal(centsToDecimal(result.openAmount)) : ''
	}
}

async function loadAccounts() {
	try {
		accounts.value = await api.bank.accounts(props.companyId)
	} catch {
		accounts.value = []
	}
	// One account: payments go there without asking
	if (activeAccounts.value.length === 1) {
		form.value.bankAccountId = activeAccounts.value[0].id
	}
}

async function load() {
	loadAccounts()
	try {
		apply(await api.payments.list(props.companyId, props.document.id))
		if (props.document.type === 'invoice') {
			reminders.value = await api.dunning.history(props.companyId, props.document.id)
		}
	} catch (e) {
		showError(errorText(e))
	}
}

async function add() {
	fieldErrors.value = {}
	const amount = parseAmount(form.value.amount)
	if (amount === null) {
		fieldErrors.value = { amount: String(form.value.amount).trim() === '' ? 'Required' : 'Invalid number' }
		return
	}
	busy.value = true
	try {
		// Somebody else may have recorded it in the meantime
		apply(await api.payments.list(props.companyId, props.document.id), true)
	} catch {
		// The server says so when the payment is saved
	} finally {
		busy.value = false
	}
	const cents = amountCents(amount)
	const lines = paymentDateNotes(form.value, props.document.issueDate, state.value.cashBookStart)
	const title = lines.length > 0 ? t('faktura', 'Is this payment right?') : t('faktura', 'More than the open amount?')
	if (refunding.value && cents > excess.value + charges.value) {
		fieldErrors.value = { amount: 'More than was paid too much' }
		return
	}
	if (!refunding.value && cents > state.value.openAmount + writtenOff.value) {
		lines.unshift(t('faktura', 'This is {amount} too much. Record it only if that much money was really paid.', {
			amount: formatMoney(cents - state.value.openAmount - writtenOff.value, props.document.currency),
		}, undefined, { escape: false }))
	}
	if (lines.length > 0 && !await confirmAction({
		title,
		subject: {
			name: props.document.number,
			details: refunding.value
				? t('faktura', 'Paid back')
				: t('faktura', 'Open: {amount}', { amount: formatMoney(state.value.openAmount, props.document.currency) }, undefined, { escape: false }),
			amount: formatMoney(cents, props.document.currency),
		},
		lines,
		action: t('faktura', 'Record anyway'),
		icon: mdiCheck,
	})) {
		return
	}
	busy.value = true
	const before = state.value.payments.map((p) => p.id)
	try {
		const data = { ...form.value, amount, refund: refunding.value }
		if (data.method === 'cash') {
			data.bankAccountId = null
		}
		apply(await api.payments.create(props.companyId, props.document.id, data))
		const refunded = data.refund || props.document.type === 'credit_note'
		form.value.reference = ''
		const entered = data.method === 'cash' && state.value.payments.some((p) => inCashBook(p) && !before.includes(p.id))
		if (refunded) {
			showSuccess(entered ? t('faktura', 'Refund recorded and entered in the cash book') : t('faktura', 'Refund recorded'))
		} else {
			showSuccess(entered ? t('faktura', 'Payment recorded and entered in the cash book') : t('faktura', 'Payment recorded'))
		}
	} catch (e) {
		fieldErrors.value = e.fields ?? {}
		if (answerLost(e)) {
			showError(t('faktura', 'The connection was interrupted, the payment may have been recorded already. Please check the list before trying again.'))
			load()
		} else if (!hasFieldErrors(e)) {
			showError(errorText(e))
		}
	} finally {
		busy.value = false
	}
}

/** Opens the form for what was paid too much */
function startRefund() {
	refunding.value = true
	fieldErrors.value = {}
	form.value.withDiscount = false
	form.value.amount = inputDecimal(centsToDecimal(excess.value || charges.value))
}

/** Opens the form for what was written off */
function startPaying() {
	paying.value = true
	fieldErrors.value = {}
	form.value.amount = inputDecimal(centsToDecimal(writtenOff.value))
}

/** Asks since when and why the money cannot be expected any more */
function startWriteOff() {
	writingOff.value = { amount: inputDecimal(centsToDecimal(state.value.openAmount)), writtenOffOn: today(), reason: '', errors: {} }
}

async function writeOff() {
	const open = writingOff.value
	const amount = parseAmount(open.amount)
	open.errors = {}
	if (amount === null) {
		open.errors = { amount: t('faktura', 'Invalid number') }
		return
	}
	busy.value = true
	try {
		apply(await api.payments.writeOff(props.companyId, props.document.id, { amount, writtenOffOn: open.writtenOffOn, reason: open.reason }))
		writingOff.value = null
		showSuccess(t('faktura', 'Written off'))
	} catch (e) {
		if (hasFieldErrors(e)) {
			open.errors = { ...e.fields, amount: e.fields.amount ? t('faktura', e.fields.amount) : '' }
			return
		}
		writingOff.value = null
		showError(errorText(e))
		// Somebody else may have recorded a payment, or the answer was lost
		load()
	} finally {
		busy.value = false
	}
}

/** Opens the dialog with the oldest open invoice */
function startOffset() {
	offsetting.value = { target: offsetTargets.value[0], paidOn: today(), errors: {} }
}

async function setOff() {
	const open = offsetting.value
	open.errors = {}
	busy.value = true
	try {
		apply(await api.payments.setOff(props.companyId, props.document.id, { targetId: open.target.id, paidOn: open.paidOn }))
		offsetting.value = null
		showSuccess(t('faktura', 'Set off against {number}', { number: open.target.number }, undefined, { escape: false }))
	} catch (e) {
		if (e.fields?.paidOn) {
			open.errors = e.fields
			return
		}
		offsetting.value = null
		showError(hasFieldErrors(e) ? t('faktura', Object.values(e.fields)[0]) : errorText(e))
		// Somebody else may have changed one of the invoices, or the answer was lost
		load()
	} finally {
		busy.value = false
	}
}

/** @param {boolean} on whether the lists stop showing what was paid too much */
async function keep(on) {
	busy.value = true
	try {
		apply(await api.payments.keepOverpaid(props.companyId, props.document.id, on))
		showSuccess(on ? t('faktura', 'No longer marked as overpaid') : t('faktura', 'Marked as overpaid again'))
		emit('changed')
	} catch (e) {
		showError(hasFieldErrors(e) ? t('faktura', Object.values(e.fields)[0]) : errorText(e))
		load()
	} finally {
		busy.value = false
	}
}

/** Asks how much of the money are fees and interest */
function editCharges() {
	charging.value = { amount: inputDecimal(centsToDecimal(charges.value || excess.value)), error: '' }
}

async function saveCharges() {
	const open = charging.value
	const amount = parseAmount(open.amount)
	if (amount === null) {
		open.error = t('faktura', 'Invalid number')
		return
	}
	busy.value = true
	try {
		apply(await api.payments.charges(props.companyId, props.document.id, amount))
		charging.value = null
		showSuccess(t('faktura', 'Saved'))
		emit('changed')
	} catch (e) {
		if (hasFieldErrors(e)) {
			open.error = t('faktura', Object.values(e.fields)[0])
		} else {
			showError(errorText(e))
		}
	} finally {
		busy.value = false
	}
}

/** @param {object} payment payment to delete */
async function remove(payment) {
	const undo = payment.method === 'write_off'
	// Entries without money go with their payment. What a payment brought back goes with the write-off.
	const linked = undo
		? Math.min(0, writtenOff.value - payment.amount)
		: state.value.payments.filter((p) => p.discountOf === payment.id).reduce((sum, p) => sum + p.amount, 0)
	const openAfter = Math.max(0, props.document.grossTotal - state.value.paidTotal + payment.amount + linked)
	if (!await confirmAction({
		title: undo ? t('faktura', 'Undo write-off?') : t('faktura', 'Delete payment?'),
		subject: {
			name: paymentMethodLabel(payment.method),
			details: [formatDate(payment.paidOn), payment.reference].filter(Boolean).join(' · '),
			amount: formatMoney(payment.amount, props.document.currency),
		},
		lines: [t('faktura', '{number} then has an open amount of {amount}.', {
			number: props.document.number,
			amount: formatMoney(openAfter, props.document.currency),
		}, undefined, { escape: false }), ...(payment.method === 'offset'
			? [t('faktura', 'The set-off is undone on {number} as well.', { number: payment.reference }, undefined, { escape: false })]
			: [])],
		action: undo ? t('faktura', 'Undo write-off') : t('faktura', 'Delete payment'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return
	}
	busy.value = true
	try {
		apply(await api.payments.remove(props.companyId, props.document.id, payment.id))
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

/** @param {object} payment payment of the list */
function inCashBook(payment) {
	return state.value.cashBookIds?.includes(payment.id) ?? false
}

/** @param {object} payment payment of the list */
function referenceText(payment) {
	return payment.reference?.replace(/^SEPA return /, t('faktura', 'Return debit') + ' ')
}

/** @param {object} payment payment of the list: money the customer got back, neither a returned debit nor a reversal */
function isRefund(payment) {
	return props.document.type === 'invoice' && payment.amount < 0 && !payment.reversesId && !['discount', 'offset', 'write_off'].includes(payment.method) && !payment.reference?.startsWith('SEPA return ')
}

/** @param {object} payment payment of the list */
function isReversed(payment) {
	return state.value.payments.some((p) => p.reversesId === payment.id)
}

/** Takes back the cash payment of the open dialog; it stays in the cash book */
async function reverse() {
	const open = reversing.value
	busy.value = true
	try {
		apply(await api.payments.reverse(props.companyId, props.document.id, open.payment.id, open.reason))
		reversing.value = null
		showSuccess(t('faktura', 'Payment reversed'))
	} catch (e) {
		if (hasFieldErrors(e)) {
			open.error = Object.values(e.fields)[0]
		} else {
			showError(errorText(e))
		}
	} finally {
		busy.value = false
	}
}

async function remind() {
	if (!await confirmAction({
		title: t('faktura', 'Create reminder?'),
		subject: {
			name: props.document.customerSnapshot?.name ?? '',
			details: [props.document.number, t('faktura', 'due {date}', { date: formatDate(props.document.dueDate) })].join(' · '),
			amount: formatMoney(state.value.openAmount, props.document.currency),
		},
		lines: [t('faktura', 'The next reminder is recorded for the invoice and stored as PDF. This cannot be undone.')],
		link: { href: api.dunning.previewUrl(props.companyId, props.document.id), label: t('faktura', 'Preview the letter') },
		action: t('faktura', 'Create reminder'),
		icon: mdiEmailOutline,
	})) {
		return
	}
	busy.value = true
	try {
		const created = await api.dunning.create(props.companyId, props.document.id)
		reminders.value = [...reminders.value, created]
		window.open(api.dunning.pdfUrl(props.companyId, created.id), '_blank')
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

/** @param {object} sent the reminder after sending */
function onSent(sent) {
	mailing.value = null
	reminders.value = reminders.value.map((r) => (r.id === sent.id ? sent : r))
	showSuccess(t('faktura', 'E-mail sent'))
}

onMounted(load)
</script>

<style scoped>
.payments__account {
	color: var(--color-text-maxcontrast);
}

.payments {
	container: payments / inline-size;
	margin: 16px 0;
	padding: 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.payments h3 {
	margin: 0;
	font-size: 1.1em;
}

.payments__header {
	display: flex;
	align-items: center;
	gap: 12px;
	flex-wrap: wrap;
}

.payments__open,
.payments__hint {
	color: var(--color-text-maxcontrast);
}

.payments__target {
	width: 100%;
	margin-bottom: 12px;
}

.payments__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}

.payments__explain {
	margin-bottom: 12px;
}

.payments__effect {
	margin-top: 8px;
}

.payments__write-off {
	margin-top: 8px;
}

.payments__excess {
	color: var(--color-error-text);
	font-weight: bold;
}

.payments__subtitle {
	margin-top: 16px !important;
}

.payments__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 8px;
}

.payments__table td {
	padding: 4px 8px;
	border-bottom: 1px solid var(--color-border);
}

.payments__remove {
	width: 44px;
}

/* Phones, and beside the document: a payment wraps onto two lines instead of widening the page */
@container payments (max-width: 480px) {
	.payments__table tr {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		column-gap: 8px;
		border-bottom: 1px solid var(--color-border);
	}

	.payments__table td {
		padding: 4px 2px;
		border-bottom: none;
	}

	.payments__table td:empty {
		display: none;
	}

	.payments__remove {
		margin-inline-start: auto;
	}
}

.payments__form {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: end;
	margin-top: 12px;
}

.payments__form > * {
	flex: 1 1 160px;
}

.payments__form > .payments__discount,
.payments__form > .payments__error {
	flex-basis: 100%;
}

.payments__error {
	color: var(--color-error-text, var(--color-error));
}

.payments__method {
	flex-basis: 260px;
	margin-bottom: 0;
}

.payments__reminders {
	margin: 8px 0;
	padding: 0;
	list-style: none;
}

.payments__reminders li {
	display: flex;
	align-items: center;
	gap: 4px;
	flex-wrap: wrap;
}

.payments__reminders a {
	text-decoration: underline;
}

.num {
	text-align: end;
	font-variant-numeric: tabular-nums;
}

.badge {
	border-radius: var(--border-radius-pill);
	padding: 2px 10px;
	background-color: var(--color-background-dark);
	white-space: nowrap;
}

.badge--paid {
	background-color: var(--color-success);
	color: var(--color-success-text, white);
}

.badge--partial {
	background-color: var(--color-warning);
	color: var(--color-warning-text, black);
}
</style>
