<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Cash book (Kassenbuch): entries of a month with running balance, cash counts, closing. -->
<template>
	<div class="cash-book">
		<div class="cash-book__header">
			<h2>{{ t('faktura', 'Cash book') }}</h2>
			<template v-if="data?.book">
				<NcSelect
					v-model="month"
					class="cash-book__month"
					:class="{ 'cash-book__month--closed': data.closing }"
					:inputLabel="t('faktura', 'Month')"
					:options="monthOptions"
					:reduce="(o) => o.value"
					:clearable="false"
					@update:modelValue="changeMonth" />
				<NcActions :menuName="t('faktura', 'Export')" variant="secondary" forceMenu>
					<template #icon>
						<NcIconSvgWrapper :path="mdiTrayArrowDown" />
					</template>
					<NcActionLink :href="api.cashBook.pdfUrl(companyId, data.month)" target="_blank">
						<template #icon>
							<NcIconSvgWrapper :path="mdiFilePdfBox" />
						</template>
						{{ t('faktura', '{month} as PDF', { month: monthLabel(data.month) }) }}
					</NcActionLink>
					<NcActionLink :href="csvUrl(data.month + '-01', monthEnd(data.month))">
						<template #icon>
							<NcIconSvgWrapper :path="mdiFileTableOutline" />
						</template>
						{{ t('faktura', '{month} as CSV', { month: monthLabel(data.month) }) }}
					</NcActionLink>
					<NcActionLink :href="csvUrl(year + '-01-01', year + '-12-31')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiFileTableOutline" />
						</template>
						{{ t('faktura', 'Whole year {year} as CSV', { year }) }}
					</NcActionLink>
				</NcActions>
				<div v-if="!viewer && !data.closing" class="cash-book__buttons">
					<NcButton :disabled="opening" @click="openDialog('count')">
						{{ t('faktura', 'Cash count') }}
					</NcButton>
					<NcButton :disabled="opening" @click="openDialog('out')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiMinus" />
						</template>
						{{ t('faktura', 'Money out') }}
					</NcButton>
					<NcButton variant="primary" :disabled="opening" @click="openDialog('in')">
						<template #icon>
							<NcIconSvgWrapper :path="mdiPlus" />
						</template>
						{{ t('faktura', 'Money in') }}
					</NcButton>
				</div>
			</template>
		</div>
		<!-- Not a toast: it would cover the buttons for the next entry -->
		<p role="status" :class="done ? 'cash-book__done' : 'muted'">
			<NcIconSvgWrapper
				v-if="done"
				:path="mdiCheckCircle"
				:size="20"
				inline />
			{{ done || t('faktura', 'Cash payments of invoices and expenses paid in cash are entered by themselves. Entries are never changed or deleted, only reversed.') }}
		</p>
		<NcNoteCard v-if="error" type="error">
			<div class="cash-book__error">
				<span>{{ error }}<template v-if="data"> {{ t('faktura', 'What is shown may be out of date.') }}</template></span>
				<NcButton :disabled="loading" @click="load">
					{{ t('faktura', 'Try again') }}
				</NcButton>
			</div>
		</NcNoteCard>
		<NcLoadingIcon v-if="loading && !data" :size="32" />
		<CashBookStart
			v-else-if="data && !data.book"
			:companyId="companyId"
			:countryCode="countryCode"
			:owner="owner"
			:today="data.today"
			:currency="data.currency"
			@started="started" />
		<div v-else-if="data" :class="{ 'cash-book--loading': loading }" :aria-busy="loading">
			<NcNoteCard v-if="data.smallBusiness && data.smallBusiness.level !== 'ok'" :type="SMALL_BUSINESS_CARD[data.smallBusiness.level]" :text="smallBusinessText(data.smallBusiness)" />
			<NcNoteCard v-if="!data.intact" type="error" :text="t('faktura', 'The entries of this month no longer match what was recorded: the data was changed outside of Faktura. Compare it with the archived PDF or a backup.')" />
			<NcNoteCard v-if="!data.complete" type="error" :text="t('faktura', 'Numbers are missing: entries were removed from the database outside of Faktura. Restore a backup.')" />
			<NcNoteCard v-if="data.nextToClose && !viewer" type="warning" class="cash-book__close">
				<span>{{ t('faktura', '{month} is over but not closed yet.', { month: monthLabel(data.nextToClose) }) }}</span>
				<NcButton :disabled="opening" @click="askClose">
					{{ t('faktura', 'Close month') }}
				</NcButton>
			</NcNoteCard>
			<p v-if="data.closing" class="cash-book__closed">
				<NcIconSvgWrapper :path="mdiLockOutline" :size="20" inline />
				{{ t('faktura', 'Closed on {date}', { date: closedOn }) }}
				<NcButton variant="tertiary" :disabled="loading" @click="toCurrentMonth">
					{{ t('faktura', 'Go to the current month') }}
				</NcButton>
			</p>
			<NcNoteCard v-if="data.closing && !data.closing.archived" type="warning" :text="t('faktura', 'The PDF of this month could not be stored in the files yet. It is stored as soon as it is downloaded under Export.')" />
			<dl class="cash-book__sums">
				<div>
					<dt>{{ t('faktura', 'Opening balance') }}</dt>
					<dd>{{ money(data.opening) }}</dd>
				</div>
				<div>
					<dt>{{ t('faktura', 'Income') }}</dt>
					<dd>{{ money(data.income) }}</dd>
				</div>
				<div>
					<dt>{{ t('faktura', 'Expenses') }}</dt>
					<dd>{{ money(data.expenses) }}</dd>
				</div>
				<div class="cash-book__balance">
					<dt>{{ isCurrent ? t('faktura', 'Balance today') : t('faktura', 'Closing balance') }}</dt>
					<dd>{{ money(data.closingBalance) }}</dd>
				</div>
			</dl>
			<div v-if="data.entries.length === 0" class="fk-dialog__empty cash-book__empty">
				{{ t('faktura', 'No cash movements in this month.') }}
			</div>
			<NcTextField
				v-if="data.entries.length > 8 || search"
				v-model="search"
				class="cash-book__search"
				type="search"
				:label="t('faktura', 'Search in this month')" />
			<p v-if="data.entries.length > 0 && shown.length === 0" class="muted">
				{{ t('faktura', 'Nothing found.') }}
			</p>
			<div v-if="shown.length > 0" class="cash-book__scroll">
				<table v-stack-table class="cash-book__table">
					<thead>
						<tr>
							<th>{{ t('faktura', 'Date') }}</th>
							<th>{{ t('faktura', 'No.') }}</th>
							<th>{{ t('faktura', 'Text') }}</th>
							<th class="num">
								{{ t('faktura', 'Cash in') }}
							</th>
							<th class="num">
								{{ t('faktura', 'Cash out') }}
							</th>
							<th class="num">
								{{ t('faktura', 'Balance') }}
							</th>
							<th><span class="hidden-visually">{{ t('faktura', 'Actions') }}</span></th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="e in shown"
							:key="e.id"
							:ref="(el) => { if (el && e.id === latest) latestRow = el }"
							:class="{ 'cash-book__row--reversed': e.reversed || e.reversesId, 'cash-book__row--new': e.id === latest }">
							<td class="nowrap">
								{{ formatDate(e.date) }}
							</td>
							<td class="nowrap">
								{{ e.number }}
							</td>
							<td>
								<div class="cash-book__text">
									{{ e.text }}
									<NcIconSvgWrapper
										v-if="e.hasReceipt"
										:path="mdiPaperclip"
										:size="16"
										inline
										:name="t('faktura', 'With receipt')" />
								</div>
								<div v-if="details(e)" class="muted">
									{{ details(e) }}
								</div>
							</td>
							<td class="num">
								{{ e.direction === 'in' ? money(e.amount) : '' }}
							</td>
							<td class="num">
								{{ e.direction === 'out' ? money(-e.amount) : '' }}
							</td>
							<td class="num">
								{{ money(e.balance) }}
							</td>
							<td class="cash-book__actions">
								<NcActions forceMenu>
									<NcActionButton v-if="e.documentId" @click="$emit('openDocument', e.documentId, data.month)">
										{{ t('faktura', 'Open invoice') }}
									</NcActionButton>
									<NcActionButton v-if="e.expenseId" @click="$emit('openExpense', e.expenseId, data.month)">
										{{ t('faktura', 'Open expense') }}
									</NcActionButton>
									<NcActionLink v-if="e.hasFile" :href="api.cashBook.fileUrl(companyId, e.id)" target="_blank">
										{{ t('faktura', 'Open receipt') }}
									</NcActionLink>
									<NcActionLink v-if="!e.documentId && !e.expenseId" :href="api.cashBook.voucherUrl(companyId, e.id)" target="_blank">
										{{ t('faktura', 'Own receipt (PDF)') }}
									</NcActionLink>
									<NcActionButton v-if="canReverse(e) && CORRECTABLE.includes(e.type)" closeAfterClick @click="correcting = { ...e, date: data.closing ? data.today : e.date, originalDate: e.date, closed: !!data.closing }">
										{{ t('faktura', 'Correct') }}
									</NcActionButton>
									<NcActionButton v-if="canReverse(e)" closeAfterClick @click="askReverse(e)">
										{{ t('faktura', 'Reverse') }}
									</NcActionButton>
								</NcActions>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<template v-if="data.categories.length > 0 && !search">
				<h3>{{ t('faktura', 'Totals per category') }}</h3>
				<div class="cash-book__scroll">
					<table v-stack-table class="cash-book__table cash-book__categories">
						<thead>
							<tr>
								<th>{{ t('faktura', 'Category') }}</th>
								<th class="num">
									{{ t('faktura', 'Entries') }}
								</th>
								<th class="num">
									{{ t('faktura', 'Cash in') }}
								</th>
								<th class="num">
									{{ t('faktura', 'Cash out') }}
								</th>
							</tr>
						</thead>
						<tbody>
							<tr v-for="c in data.categories" :key="c.category">
								<td>{{ categoryLabel(c) }}</td>
								<td class="num">
									{{ c.count }}
								</td>
								<td class="num">
									{{ c.in ? money(c.in) : '' }}
								</td>
								<td class="num">
									{{ c.out ? money(c.out) : '' }}
								</td>
							</tr>
						</tbody>
					</table>
				</div>
			</template>
			<template v-if="data.counts.length">
				<h3>{{ t('faktura', 'Cash counts') }}</h3>
				<ul class="cash-book__counts">
					<li v-for="c in data.counts" :key="c.id">
						{{ formatDate(c.date) }}: {{ t('faktura', '{amount} counted', { amount: money(c.counted) }) }},
						<span v-if="c.difference === 0">{{ t('faktura', 'matches the cash book') }}</span>
						<span v-else-if="isTakings(c)">{{ t('faktura', '{amount} booked as takings', { amount: money(c.difference) }) }}</span>
						<strong v-else>{{ c.booked ? t('faktura', 'difference {amount}, booked', { amount: money(c.difference) }) : t('faktura', 'difference {amount}, not booked', { amount: money(c.difference) }) }}</strong>
						<strong v-if="countResult(c).changed"> · {{ t('faktura', 'changed since, the cash book now shows {amount} for this day', { amount: money(c.balance) }) }}</strong>
						<span v-if="c.note" class="muted"> · {{ c.note }}</span>
						<span v-if="c.reversed"> · {{ t('faktura', 'booking reversed') }}</span>
						· <a class="cash-book__link" :href="api.cashBook.dayPdfUrl(companyId, c.date)" target="_blank">{{ t('faktura', 'Cash report (PDF)') }}</a>
					</li>
				</ul>
			</template>
		</div>

		<CashEntryDialog
			v-if="dialog === 'in' || dialog === 'out' || correcting"
			:companyId="companyId"
			:currency="data.currency"
			:direction="correcting ? correcting.direction : dialog"
			:date="proposedDate(data.month, data.today)"
			:today="data.today"
			:vatRates="data.vatRates"
			:correct="correcting"
			@close="closeEntry"
			@recorded="(entry) => { recorded = entry }"
			@saved="changed" />
		<CashCountDialog
			v-if="dialog === 'count'"
			:companyId="companyId"
			:currency="data.currency"
			:date="proposedDate(data.month, data.today)"
			:vatRates="data.vatRates"
			:expected="data.closingBalance"
			@close="dialog = null"
			@saved="changed" />
		<ConfirmDialog
			v-if="dialog === 'close' && data.nextToClose"
			:name="t('faktura', 'Close {month}?', { month: monthLabel(data.nextToClose) })"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { dialog = null } },
				{ label: t('faktura', 'Close month'), variant: 'primary', disabled: busy, callback: closeMonth },
			]"
			@update:open="(open) => { if (!open) dialog = null }">
			<ul class="fk-dialog__facts">
				<li><strong>{{ t('faktura', 'Closing balance {balance}, {count} entries', { balance: money(data.closingBalance), count: data.entries.length }) }}</strong></li>
				<li v-if="data.counts.length === 0">
					{{ t('faktura', 'The cash was not counted in this month. Compare the balance with the cash box first.') }}
				</li>
				<li v-else-if="openDifference">
					{{ t('faktura', 'The last cash count shows a difference of {amount} that is not booked.', { amount: money(openDifference) }) }}
				</li>
				<li v-if="lastCount && lastCount.counted !== lastCount.balance && countResult(lastCount).changed">
					{{ t('faktura', 'The cash book was changed after the last count: {counted} were counted on {date}, now it shows {balance} for this day. That is right if the money moved after the count. Otherwise please check the entries.', { counted: money(lastCount.counted), date: formatDate(lastCount.date), balance: money(lastCount.balance) }) }}
				</li>
				<li>{{ t('faktura', 'No more entries can be made in this month. This cannot be undone.') }}</li>
				<li>{{ t('faktura', 'Is something missing or wrong? Afterwards it can only be corrected in a later month, which also counts for the VAT return.') }}</li>
				<li>{{ t('faktura', 'The closing balance is carried over to the next month.') }}</li>
				<li>{{ t('faktura', 'The cash book of the month is stored as PDF in your files.') }}</li>
			</ul>
		</ConfirmDialog>
		<ConfirmDialog
			v-if="reversing"
			:name="t('faktura', 'Reverse {number}?', { number: reversing.entry.number })"
			:input="[reversing.reason, reversing.date]"
			:busy="busy"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { reversing = null } },
				{ label: t('faktura', 'Reverse'), variant: 'primary', disabled: busy, callback: reverse },
			]"
			@update:open="(open) => { if (!open) reversing = null }">
			<ul class="fk-dialog__facts">
				<li>{{ t('faktura', 'A second entry with the opposite amount is made. Both stay in the cash book.') }}</li>
				<li v-if="reversing.entry.documentId">
					{{ t('faktura', 'The payment of the invoice is taken back, so the invoice is open again.') }}
				</li>
				<li v-if="reversing.entry.expenseId">
					{{ t('faktura', 'The expense is reversed as well.') }}
				</li>
				<li v-if="!CORRECTABLE.includes(reversing.entry.type)">
					{{ t('faktura', 'Only a detail was wrong? Record it again with the right data afterwards.') }}
				</li>
			</ul>
			<NcTextField
				v-model="reversing.reason"
				maxlength="255"
				:label="t('faktura', 'Reason')"
				:error="!!reversing.errors.reason"
				:helperText="reversing.errors.reason ? t('faktura', reversing.errors.reason) : ''"
				@keydown.enter.prevent="reverse" />
			<NcTextField
				v-model="reversing.date"
				type="date"
				:min="reversing.entry.reversibleFrom"
				:max="data.today"
				:label="t('faktura', 'Date of the reversal')"
				:error="!!reversing.errors.date"
				:helperText="reversing.errors.date ? t('faktura', reversing.errors.date) : ''" />
			<NcNoteCard v-if="periodWarning(reversing.entry, reversing.date)" type="warning" :text="periodWarning(reversing.entry, reversing.date)" />
			<NcNoteCard
				v-if="reversing.message"
				v-reveal="reversing.message"
				type="error"
				:text="reversing.message" />
		</ConfirmDialog>
	</div>
</template>

<script setup>
import { mdiCheckCircle, mdiFilePdfBox, mdiFileTableOutline, mdiLockOutline, mdiMinus, mdiPaperclip, mdiPlus, mdiTrayArrowDown } from '@mdi/js'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, nextTick, onMounted, onUnmounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import CashBookStart from './CashBookStart.vue'
import CashCountDialog from './CashCountDialog.vue'
import CashEntryDialog from './CashEntryDialog.vue'
import { answerLost, api, errorText, hasFieldErrors } from '../api.js'
import { formatDate } from '../documents.js'
import { formatMoney } from '../dunning.js'
import { vReveal } from '../reveal.js'
import { SMALL_BUSINESS_CARD, smallBusinessText } from '../smallBusiness.js'
import { CORRECTABLE, countResult, filterEntries, monthEnd, monthLabel, periodWarning, proposedDate, typeLabel } from './cashBook.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	viewer: { type: Boolean, default: false },
	owner: { type: Boolean, default: false },
	/** country of the company */
	countryCode: { type: String, default: '' },
	/** month to show first "YYYY-MM", e.g. when coming back from an entry */
	initialMonth: { type: String, default: null },
})

defineEmits(['openDocument', 'openExpense'])

const data = ref(null)
const month = ref(props.initialMonth)
const loading = ref(true)
const error = ref('')
const busy = ref(false)
/** open dialog: 'in', 'out', 'count' or 'close' */
const dialog = ref(null)
/** entry being corrected */
const correcting = ref(null)
/** last entry recorded while the dialog stayed open */
const recorded = ref(null)
const search = ref('')
/** what was done last */
const done = ref('')
/** id of the entry made last, to show where it is */
const latest = ref(null)
const latestRow = ref(null)
/** a dialog waits for fresh figures */
const opening = ref(false)
let loadedAt = 0
let timer = null
/** Figures older than this are fetched again, ms */
const REFRESH_AFTER = 30000
let request = 0
/** open reversal: { entry, date, reason, errors } */
const reversing = ref(null)

const year = computed(() => data.value.month.slice(0, 4))
const shown = computed(() => filterEntries(data.value.entries, search.value, (e) => [e.number, formatDate(e.date), e.text, details(e), money(Math.abs(e.amount))]))
const isCurrent = computed(() => data.value.month === data.value.today.slice(0, 7))
const monthOptions = computed(() => [...data.value.months].reverse().map((m) => ({
	value: m.month,
	label: m.closed ? t('faktura', '{month} (closed)', { month: monthLabel(m.month) }) : monthLabel(m.month),
})))
const closedOn = computed(() => new Date(data.value.closing.closedAt * 1000).toLocaleString())

const lastCount = computed(() => data.value.counts.at(-1))
/** Difference of the last cash count that is not in the book */
const openDifference = computed(() => lastCount.value ? countResult(lastCount.value).open : 0)

/** @param {number} cents amount */
function money(cents) {
	return formatMoney(cents, data.value.currency)
}

/** @param {object} e entry */
function details(e) {
	const type = e.type === 'payment' || e.type === 'expense' ? '' : typeLabel(e.type)
	return [
		type === e.text ? '' : type,
		e.documentId ? '' : e.receiptNumber,
		e.reason ? t('faktura', 'Reason: {reason}', { reason: e.reason }, undefined, { escape: false }) : '',
		e.reversed ? t('faktura', 'Reversed') : '',
	].filter(Boolean).join(' · ')
}

/** @param {object} c totals of a category, or of a kind of entry */
function categoryLabel(c) {
	if (c.category === 'payment') {
		return t('faktura', 'Invoices and credit notes')
	}
	return c.category === c.type ? typeLabel(c.type) : c.label
}

/** @param {object} e entry */
function canReverse(e) {
	return !props.viewer && !e.reversed && !e.reversesId
}

/** @param {object} count cash count */
function isTakings(count) {
	return data.value.entries.some((e) => e.id === count.entryId && e.type === 'income')
}

/**
 * @param {string} from first day
 * @param {string} until last day
 */
function csvUrl(from, until) {
	return api.cashBook.csvUrl(props.companyId, from, until)
}

/** Loads the chosen month */
async function load() {
	// Only the answer to the last request counts when the month is changed quickly
	const current = ++request
	loading.value = true
	error.value = ''
	try {
		const result = await api.cashBook.month(props.companyId, month.value)
		if (current === request) {
			data.value = result
			month.value = result.month ?? null
			loadedAt = Date.now()
		}
		return true
	} catch (e) {
		if (current === request) {
			error.value = errorText(e)
			month.value = data.value?.month ?? month.value
		}
		return false
	} finally {
		if (current === request) {
			loading.value = false
		}
	}
}

/** Shows another month, without the search of the one before */
function changeMonth() {
	search.value = ''
	latest.value = null
	done.value = ''
	return load()
}

/** Shows the month of today */
function toCurrentMonth() {
	month.value = null
	return changeMonth()
}

/**
 * Opens a dialog with today's date and the current balance, also on a page
 * that has been open since yesterday
 *
 * @param {string} kind see dialog
 */
async function openDialog(kind) {
	opening.value = true
	done.value = ''
	const wasCurrent = data.value.month === data.value.today.slice(0, 7)
	const today = data.value.today
	if (Date.now() - loadedAt < REFRESH_AFTER || await load()) {
		if (wasCurrent && data.value.today.slice(0, 7) !== today.slice(0, 7)) {
			month.value = null
			await load()
		}
		dialog.value = kind
	}
	opening.value = false
}

/** Shows the month to close, then asks */
async function askClose() {
	opening.value = true
	month.value = data.value.nextToClose
	search.value = ''
	if (await load()) {
		dialog.value = 'close'
	}
	opening.value = false
}

/** Nothing is open or running that needs the figures as they are shown */
const idle = () => !loading.value && !busy.value && !opening.value && !dialog.value && !correcting.value && !reversing.value

/** Loads the month in the background: no spinner, and no message when it fails, the next try follows */
async function loadQuietly() {
	const current = ++request
	loadedAt = Date.now()
	try {
		const result = await api.cashBook.month(props.companyId, month.value)
		// Not under a dialog or an action that was started in the meantime
		if (current === request && idle()) {
			data.value = result
			error.value = ''
		}
	} catch {
		// The next action of the user shows what is wrong
	}
}

/**
 * Fresh figures while the page is open and when the user comes back to it:
 * other users and automations may record entries at the same time
 */
function refresh() {
	if (document.visibilityState === 'visible' && data.value?.book && idle() && Date.now() - loadedAt > REFRESH_AFTER) {
		loadQuietly()
	}
}

/** @param {object} result state after starting the book */
function started(result) {
	data.value = result
	month.value = result.month
}

/** Closes the entry dialog and shows what was recorded in it */
function closeEntry() {
	dialog.value = null
	correcting.value = null
	if (recorded.value) {
		changed(recorded.value)
	}
}

/** @param {object} saved entry or count that was recorded, shown in its month */
async function changed(saved) {
	dialog.value = null
	correcting.value = null
	recorded.value = null
	search.value = ''
	month.value = saved.date.slice(0, 7)
	latest.value = saved.number ? saved.id : null
	latestRow.value = null
	const fresh = await load()
	if (!saved.number) {
		done.value = t('faktura', 'Cash count recorded')
	} else if (fresh) {
		// The balance of today, also when the entry is dated earlier
		done.value = t('faktura', '{number} recorded. Balance today: {balance}', { number: saved.number, balance: money(data.value.balance) })
	} else {
		done.value = t('faktura', '{number} recorded', { number: saved.number })
	}
	await nextTick()
	latestRow.value?.scrollIntoView({ block: 'nearest' })
}

/** @param {object} entry entry to reverse */
function askReverse(entry) {
	reversing.value = { entry, date: data.value.closing ? data.value.today : entry.reversibleFrom, reason: '', errors: {}, message: '' }
}

/** Reverses the entry of the open dialog */
async function reverse() {
	if (busy.value) {
		return false
	}
	busy.value = true
	const open = reversing.value
	const { entry, date, reason } = open
	Object.assign(open, { errors: {}, message: '' })
	try {
		const reversal = await api.cashBook.reverse(props.companyId, entry.id, date, reason)
		reversing.value = null
		await changed(reversal)
	} catch (e) {
		if (hasFieldErrors(e)) {
			open.errors = e.fields
		} else {
			open.message = answerLost(e)
				? t('faktura', 'The connection was interrupted, it may have been reversed already. Please close this and check the list.')
				: errorText(e)
			if (answerLost(e)) {
				load()
			}
		}
	} finally {
		busy.value = false
	}
	return false
}

/** Closes the oldest open month */
async function closeMonth() {
	busy.value = true
	try {
		data.value = await api.cashBook.close(props.companyId, data.value.nextToClose)
		month.value = data.value.month
		dialog.value = null
		done.value = t('faktura', 'Month closed')
	} catch (e) {
		showError(errorText(e))
		if (answerLost(e)) {
			dialog.value = null
			load()
		}
	} finally {
		busy.value = false
	}
	return false
}

onMounted(() => {
	load()
	document.addEventListener('visibilitychange', refresh)
	timer = setInterval(refresh, 5000)
})
onUnmounted(() => {
	document.removeEventListener('visibilitychange', refresh)
	clearInterval(timer)
})
</script>

<style scoped>
.cash-book {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
	max-width: 1200px;
}

.cash-book__header {
	display: flex;
	align-items: flex-end;
	gap: 16px;
	flex-wrap: wrap;
	margin-bottom: 8px;
}

.cash-book__header h2 {
	margin: 0 auto 8px 0;
}

.cash-book__header .cash-book__month--closed.v-select.select {
	/* "November 2026 (abgeschlossen)" */
	min-width: min(330px, 100%);
}

.cash-book__buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 8px 16px;
}

.cash-book__done {
	display: flex;
	align-items: center;
	gap: 6px;
	font-weight: 600;
	color: var(--color-text-success, var(--color-success-text));
}

.cash-book--loading {
	opacity: .6;
}

.cash-book__error {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px 16px;
}

.cash-book__row--new td {
	background-color: var(--color-primary-element-light);
}

.cash-book__close :deep(.notecard__text),
.cash-book__close :deep(> div) {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 8px 16px;
}

.cash-book__closed {
	display: flex;
	align-items: center;
	gap: 6px;
	margin-top: 12px;
	color: var(--color-text-maxcontrast);
}

.cash-book__sums {
	display: flex;
	flex-wrap: wrap;
	gap: 12px 40px;
	margin: 16px 0;
	padding: 14px 16px;
	border-radius: var(--border-radius-container, 12px);
	background-color: var(--color-background-hover);
}

.cash-book__sums dt {
	display: block;
	width: auto;
	padding: 0;
	text-align: inherit;
	color: var(--color-text-maxcontrast);
}

.cash-book__sums dd {
	display: block;
	margin: 0;
	padding: 0;
	font-size: 1.15em;
	font-variant-numeric: tabular-nums;
	white-space: nowrap;
}

.cash-book__balance {
	margin-inline-start: auto;
	text-align: end;
}

.cash-book__balance dd {
	font-weight: bold;
}

.cash-book__empty {
	margin-top: 16px;
}

.cash-book__scroll {
	overflow-x: auto;
}

.cash-book__table {
	width: 100%;
	border-collapse: collapse;
}

.cash-book__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.cash-book__table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.cash-book__table tbody tr:hover {
	background-color: var(--color-background-hover);
}

.cash-book__row--reversed {
	color: var(--color-text-maxcontrast);
}

.cash-book__text,
.cash-book__text + .muted {
	white-space: normal;
	overflow-wrap: anywhere;
}

.cash-book__actions {
	width: 44px;
}

.cash-book__search {
	max-width: 320px;
	margin-bottom: 8px;
}

.cash-book__categories {
	max-width: 720px;
}

.cash-book__link {
	text-decoration: underline;
}

.cash-book__counts li {
	padding: 4px 0;
}

.cash-book .num,
.cash-book__table th.num {
	text-align: end;
	white-space: nowrap;
	font-variant-numeric: tabular-nums;
}

.nowrap {
	white-space: nowrap;
}

.muted {
	color: var(--color-text-maxcontrast);
}

@media (max-width: 700px) {
	.cash-book__balance {
		margin-inline-start: 0;
		text-align: start;
	}
}
</style>
