<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Asset register (Anlagenverzeichnis) of a year: cost, depreciation, book values. -->
<template>
	<div class="assets">
		<div class="assets__header">
			<h2>{{ t('faktura', 'Fixed assets') }}</h2>
			<NcSelect
				v-model="year"
				class="assets__year"
				:inputLabel="t('faktura', 'Year')"
				:options="years"
				:clearable="false"
				@update:modelValue="load" />
			<NcButton v-if="!viewer" variant="primary" @click="editing = { asset: null }">
				<template #icon>
					<NcIconSvgWrapper :path="mdiPlus" />
				</template>
				{{ t('faktura', 'New asset') }}
			</NcButton>
		</div>
		<p class="muted">
			{{ t('faktura', 'Equipment, vehicles and other assets used for more than a year are written off over their useful life. Their depreciation counts in the cash-basis summary instead of the receipt they were bought with.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="loading" :size="32" />
		<template v-else-if="register">
			<div v-if="register.assets.length === 0" class="fk-dialog__empty assets__empty">
				{{ t('faktura', 'No assets yet. Add one, or take it over from a booked receipt of the category "Depreciation".') }}
			</div>
			<div v-else class="assets__scroll">
				<table v-stack-table class="assets__table">
					<thead>
						<tr>
							<th>{{ t('faktura', 'Asset') }}</th>
							<th>{{ t('faktura', 'In service') }}</th>
							<th>{{ t('faktura', 'Depreciation method') }}</th>
							<th class="num">
								{{ t('faktura', 'Cost') }}
							</th>
							<th class="num">
								{{ t('faktura', 'Book value 1 Jan') }}
							</th>
							<th class="num">
								{{ t('faktura', 'Depreciation {year}', { year: register.year }) }}
							</th>
							<th class="num">
								{{ t('faktura', 'Book value 31 Dec') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr
							v-for="a in register.assets"
							:key="a.id"
							:class="{ 'assets__row--done': a.opening === 0 && a.amount === 0 }"
							tabindex="0"
							@click="!viewer && (editing = { asset: a })"
							@keydown.enter="!viewer && (editing = { asset: a })">
							<td>
								<span class="assets__name">{{ a.name }}</span>
								<span v-if="a.disposedOn" class="muted"> · {{ t('faktura', 'disposed of {date}', { date: formatDate(a.disposedOn) }) }}</span>
								<span v-if="a.recognizedCost < a.cost" class="muted"> · {{ t('faktura', 'only {amount} of the cost count', { amount: money(a.recognizedCost) }) }}</span>
								<span v-if="Number(a.privatePercent) > 0" class="muted"> · {{ t('faktura', '{percent} % private', { percent: a.privatePercent }) }}</span>
							</td>
							<td>{{ formatDate(a.inServiceOn) }}</td>
							<td>{{ methodLabel(a.method) }}<span v-if="a.method !== 'immediate'" class="muted">, {{ n('faktura', '%n year', '%n years', a.usefulLifeYears) }}</span></td>
							<td class="num">
								{{ money(a.cost) }}
							</td>
							<td class="num">
								{{ money(a.opening) }}
							</td>
							<td class="num">
								{{ money(a.amount) }}
							</td>
							<td class="num">
								{{ money(a.closing) }}
							</td>
						</tr>
					</tbody>
					<tfoot>
						<tr>
							<td colspan="3">
								{{ t('faktura', 'Total') }}
							</td>
							<td class="num">
								{{ money(register.totals.cost) }}
							</td>
							<td class="num">
								{{ money(register.totals.opening) }}
							</td>
							<td class="num">
								{{ money(register.totals.amount) }}
							</td>
							<td class="num">
								{{ money(register.totals.closing) }}
							</td>
						</tr>
					</tfoot>
				</table>
			</div>
			<p v-if="register.totals.deductible !== register.totals.amount" class="muted">
				{{ t('faktura', 'Deductible part of the depreciation (counts in the cash-basis summary): {amount}', { amount: money(register.totals.deductible) }) }}
			</p>
		</template>
		<AssetDialog
			v-if="editing"
			:companyId="companyId"
			:asset="editing.asset"
			:receiptLine="editing.receiptLine"
			:rules="register?.rules ?? {}"
			:smallBusiness="smallBusiness"
			@close="closed"
			@saved="saved" />
	</div>
</template>

<script setup>
import { mdiPlus } from '@mdi/js'
import { n, t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import AssetDialog from './AssetDialog.vue'
import { api, errorText } from '../api.js'
import { formatMoney } from '../dunning.js'
import { methodLabel } from './assets.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	viewer: { type: Boolean, default: false },
	smallBusiness: { type: Boolean, default: false },
	/** booked receipt line to take over right away */
	receiptLine: { type: Number, default: null },
})

const emit = defineEmits(['receiptDone'])

const thisYear = new Date().getFullYear()
const years = Array.from({ length: 10 }, (_, i) => thisYear + 1 - i)
const year = ref(thisYear)
const register = ref(null)
const loading = ref(true)
const error = ref('')
const editing = ref(null)

/** @param {number} cents amount */
function money(cents) {
	return formatMoney(cents, 'EUR')
}

/** @param {string} ymd date */
function formatDate(ymd) {
	return ymd ? new Date(ymd + 'T00:00:00').toLocaleDateString() : ''
}

/** Loads the register of the chosen year */
let requestId = 0
async function load() {
	const id = ++requestId
	loading.value = true
	error.value = ''
	try {
		const result = await api.assets.list(props.companyId, year.value)
		if (id === requestId) {
			register.value = result
		}
	} catch (e) {
		if (id === requestId) {
			error.value = errorText(e)
		}
	} finally {
		if (id === requestId) {
			loading.value = false
		}
	}
}

/** The dialog is closed; a receipt taken over is not offered again */
function closed() {
	editing.value = null
	if (props.receiptLine) {
		emit('receiptDone')
	}
}

/** After saving or deleting in the dialog */
async function saved() {
	closed()
	await load()
}

onMounted(async () => {
	await load()
	if (props.receiptLine && register.value && !props.viewer) {
		editing.value = { asset: null, receiptLine: props.receiptLine }
	}
})
</script>

<style scoped>
.assets {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
	max-width: 1200px;
}

.assets__header {
	display: flex;
	align-items: flex-end;
	gap: 16px;
	flex-wrap: wrap;
	margin-bottom: 8px;
}

.assets__header h2 {
	margin: 0 auto 8px 0;
}

.assets__year {
	min-width: 120px;
}

.assets__empty {
	margin-top: 32px;
}

.assets__scroll {
	overflow-x: auto;
}

.assets__table {
	width: 100%;
	border-collapse: collapse;
	margin-top: 12px;
}

.assets__table th {
	text-align: start;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.assets__table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
}

.assets__table tbody tr {
	cursor: pointer;
}

.assets__table tbody tr:hover {
	background-color: var(--color-background-hover);
}

.assets__table tfoot td {
	font-weight: bold;
	border-bottom: none;
}

.assets__row--done {
	color: var(--color-text-maxcontrast);
}

.assets__name {
	font-weight: 500;
}

.num {
	text-align: end;
	white-space: nowrap;
}

.muted {
	color: var(--color-text-maxcontrast);
}
</style>
