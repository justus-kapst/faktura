<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="accounting">
		<h2>{{ t('faktura', 'Accounting export') }}</h2>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="loading" :size="32" />
		<template v-else-if="data">
			<NcNoteCard v-if="!data.formats.length" type="info">
				{{ t('faktura', 'No booking export is available for the country of this company yet.') }}
			</NcNoteCard>
			<template v-else>
				<p class="muted">
					{{ t('faktura', 'Bookings of issued invoices and credit notes, booked expenses and received payments for your tax advisor.') }}
					{{ data.settings.personalDebtors ? t('faktura', 'Each customer is booked on a debtor account of their own.') : t('faktura', 'Customers are booked on one collective debtor account.') }}
				</p>
				<div class="accounting__row">
					<NcSelect
						v-model="year"
						class="accounting__select"
						:inputLabel="t('faktura', 'Year')"
						:options="years"
						:clearable="false"
						@update:modelValue="loadPreview" />
					<NcSelect
						v-model="period"
						class="accounting__select"
						:inputLabel="t('faktura', 'Period')"
						:options="periods"
						:reduce="(o) => o.value"
						:clearable="false"
						@update:modelValue="loadPreview" />
					<NcSelect
						v-if="data.formats.length > 1"
						v-model="format"
						class="accounting__select"
						:inputLabel="t('faktura', 'Format')"
						:options="data.formats.map((f) => ({ value: f, label: formatLabel(f) }))"
						:reduce="(o) => o.value"
						:clearable="false"
						@update:modelValue="loadPreview" />
					<!-- A link ignores "disabled", so there is only one when it can be used -->
					<NcButton variant="primary" :href="canDownload ? downloadUrl : undefined" :disabled="!canDownload">
						{{ t('faktura', 'Download {format}', { format: formatLabel(format) }) }}
					</NcButton>
					<NcButton
						v-if="format === 'datev'"
						:href="canDownload ? receiptsUrl : undefined"
						:disabled="!canDownload"
						:title="t('faktura', 'ZIP with the booking file and the receipt images for DATEV Belegtransfer; the bookings link to their receipts')">
						{{ t('faktura', 'Download with receipt images') }}
					</NcButton>
				</div>
				<NcNoteCard v-if="needsNumbers" type="warning">
					{{ t('faktura', 'DATEV needs the consultant and client number. Enter them in the settings below and save.') }}
				</NcNoteCard>
				<p v-if="preview" class="muted">
					{{ n('faktura', '%n booking from {from} to {to}', '%n bookings from {from} to {to}', preview.count, { from: formatDate(preview.from), to: formatDate(preview.until) }) }}
				</p>
				<NcNoteCard v-if="preview?.warnings.length" type="warning">
					<ul>
						<li v-for="(w, i) in preview.warnings" :key="i">
							{{ exportWarning(w) }}
						</li>
					</ul>
				</NcNoteCard>

				<ChangedFigures :changed="preview?.changed" />
				<LateRecords :late="preview?.late" />

				<h3>{{ t('faktura', 'Settings') }}</h3>
				<NcNoteCard type="warning">
					{{ t('faktura', 'The default accounts are a suggestion. Please agree the accounts and tax keys with your tax advisor before the first export.') }}
				</NcNoteCard>
				<form class="accounting__form" @submit.prevent="save">
					<div class="accounting__grid">
						<NcSelect
							v-model="form.chart"
							:inputLabel="t('faktura', 'Chart of accounts')"
							:options="Object.keys(data.charts)"
							:clearable="false"
							:disabled="!owner"
							@update:modelValue="changeChart" />
						<template v-if="format === 'datev'">
							<NcTextField
								v-model="form.consultantNumber"
								:label="t('faktura', 'Consultant number')"
								inputmode="numeric"
								:disabled="!owner"
								:error="!!fieldErrors.consultantNumber"
								:helperText="fieldErrors.consultantNumber ? t('faktura', fieldErrors.consultantNumber) : ''" />
							<NcTextField
								v-model="form.clientNumber"
								:label="t('faktura', 'Client number')"
								inputmode="numeric"
								:disabled="!owner"
								:error="!!fieldErrors.clientNumber"
								:helperText="fieldErrors.clientNumber ? t('faktura', fieldErrors.clientNumber) : ''" />
							<NcTextField
								v-model="form.accountLength"
								:label="t('faktura', 'G/L account length')"
								inputmode="numeric"
								:disabled="!owner"
								:error="!!fieldErrors.accountLength"
								:helperText="fieldErrors.accountLength ? t('faktura', fieldErrors.accountLength) : ''" />
							<NcSelect
								v-model="form.fiscalYearStartMonth"
								:inputLabel="t('faktura', 'Fiscal year starts')"
								:options="monthNames.map((label, i) => ({ value: i + 1, label }))"
								:reduce="(o) => o.value"
								:clearable="false"
								:disabled="!owner" />
						</template>
					</div>
					<div class="accounting__group">
						<h4>{{ t('faktura', 'Customers') }}</h4>
						<NcCheckboxRadioSwitch v-model="form.personalDebtors" :disabled="!owner">
							{{ t('faktura', 'Personal debtor account per customer') }}
						</NcCheckboxRadioSwitch>
						<p class="muted">
							{{ t('faktura', 'Off: all customers are booked on the collective debtor account. On: each customer gets an account of their own (customer field "Debtor account"); customers without one get the next free number on the next export. The tax advisor has to create the accounts or import the customer list.') }}
						</p>
						<div v-if="form.personalDebtors" class="accounting__grid">
							<NcTextField
								v-model="form.firstDebtorAccount"
								:label="t('faktura', 'First debtor account')"
								inputmode="numeric"
								:disabled="!owner"
								:error="!!fieldErrors.firstDebtorAccount"
								:helperText="fieldErrors.firstDebtorAccount ? t('faktura', fieldErrors.firstDebtorAccount) : ''" />
						</div>
					</div>
					<div class="accounting__group">
						<h4>{{ t('faktura', 'Suppliers') }}</h4>
						<NcCheckboxRadioSwitch v-model="form.personalCreditors" :disabled="!owner">
							{{ t('faktura', 'Personal creditor account per supplier') }}
						</NcCheckboxRadioSwitch>
						<p class="muted">
							{{ t('faktura', 'Off: expenses are booked directly against bank or cash. On: each supplier (recognised by VAT ID, otherwise by name) gets a creditor account; the expense is booked against it on the receipt date and the payment on the payment date. New suppliers get the next free number on the next export.') }}
						</p>
						<div v-if="form.personalCreditors" class="accounting__grid">
							<NcTextField
								v-model="form.firstCreditorAccount"
								:label="t('faktura', 'First creditor account')"
								inputmode="numeric"
								:disabled="!owner"
								:error="!!fieldErrors.firstCreditorAccount"
								:helperText="fieldErrors.firstCreditorAccount ? t('faktura', fieldErrors.firstCreditorAccount) : ''" />
						</div>
						<table v-if="creditors.length" v-stack-table class="accounting__creditors">
							<thead>
								<tr>
									<th>{{ t('faktura', 'Supplier') }}</th>
									<th>{{ t('faktura', 'Creditor account') }}</th>
								</tr>
							</thead>
							<tbody>
								<tr v-for="c in creditors" :key="c.id">
									<td>{{ c.name }}</td>
									<td>
										<NcTextField
											v-model="c.edit"
											:label="t('faktura', 'Creditor account')"
											labelOutside
											inputmode="numeric"
											:disabled="!owner"
											:error="!!c.error"
											:helperText="c.error ? t('faktura', c.error) : ''"
											@blur="saveCreditor(c)" />
									</td>
								</tr>
							</tbody>
						</table>
					</div>
					<div v-for="group in groups" :key="group.title" class="accounting__group">
						<h4>{{ group.title }}</h4>
						<div class="accounting__grid">
							<NcTextField
								v-for="item in group.items"
								:key="item.key"
								v-model="form.accounts[item.key]"
								:label="item.label"
								inputmode="numeric"
								:disabled="!owner"
								:error="!!fieldErrors['accounts.' + item.key]"
								:helperText="fieldErrors['accounts.' + item.key] ? t('faktura', fieldErrors['accounts.' + item.key]) : ''" />
						</div>
					</div>
					<NcButton
						v-if="owner"
						type="submit"
						variant="primary"
						:disabled="saving">
						{{ t('faktura', 'Save') }}
					</NcButton>
				</form>
			</template>
		</template>
	</div>
</template>

<script setup>
import { showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import ChangedFigures from './ChangedFigures.vue'
import LateRecords from './LateRecords.vue'
import { accountGroups, exportWarning } from '../accounting.js'
import { api, errorText } from '../api.js'
import { formatDate } from '../documents.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	owner: { type: Boolean, default: false },
})

const now = new Date()
const years = Array.from({ length: 6 }, (_, i) => now.getFullYear() - i)
const monthNames = Array.from({ length: 12 }, (_, i) => new Date(2000, i, 1).toLocaleDateString(undefined, { month: 'long' }))
const periods = [
	...monthNames.map((name, i) => ({ value: String(i + 1).padStart(2, '0'), label: name })),
	...[1, 2, 3, 4].map((q) => ({ value: 'Q' + q, label: t('faktura', 'Quarter {q}', { q }) })),
	{ value: 'year', label: t('faktura', 'Whole year') },
]
const previous = new Date(now.getFullYear(), now.getMonth() - 1, 1)
const year = ref(previous.getFullYear())
const period = ref(String(previous.getMonth() + 1).padStart(2, '0'))
const format = ref('')
const data = ref(null)
const categories = ref([])
const preview = ref(null)
const loading = ref(true)
const saving = ref(false)
const error = ref('')
const fieldErrors = ref({})
const form = reactive({ chart: '', consultantNumber: '', clientNumber: '', accountLength: '4', fiscalYearStartMonth: 1, accounts: {}, personalDebtors: false, firstDebtorAccount: '', personalCreditors: false, firstCreditorAccount: '' })
const creditors = ref([])

const groups = computed(() => accountGroups(form.accounts, categories.value))
const needsNumbers = computed(() => format.value === 'datev' && (!data.value?.settings.consultantNumber || !data.value?.settings.clientNumber))
const canDownload = computed(() => !!preview.value?.count && !needsNumbers.value)
const downloadUrl = computed(() => api.accounting.downloadUrl(props.companyId, format.value, year.value, period.value))
const receiptsUrl = computed(() => api.accounting.downloadUrl(props.companyId, format.value, year.value, period.value, true))

/** @param {string} f format key */
function formatLabel(f) {
	return { datev: 'DATEV', rzl: 'RZL', bmd: 'BMD' }[f] ?? f
}

/** @param {object} result settings response */
function apply(result) {
	data.value = result
	const s = result.settings
	Object.assign(form, {
		chart: s.chart,
		consultantNumber: s.consultantNumber ? String(s.consultantNumber) : '',
		clientNumber: s.clientNumber ? String(s.clientNumber) : '',
		accountLength: String(s.accountLength),
		fiscalYearStartMonth: s.fiscalYearStartMonth,
		accounts: { ...s.accounts },
		personalDebtors: !!s.personalDebtors,
		firstDebtorAccount: s.firstDebtorAccount ?? '',
		personalCreditors: !!s.personalCreditors,
		firstCreditorAccount: s.firstCreditorAccount ?? '',
	})
	if (!result.formats.includes(format.value)) {
		format.value = result.formats[0] ?? ''
	}
}

/**
 * Switching the chart starts from its default accounts.
 *
 * @param chart
 */
function changeChart(chart) {
	form.accounts = { ...(data.value.charts[chart] ?? {}) }
}

async function loadCreditors() {
	const list = await api.accounting.creditors(props.companyId)
	creditors.value = list.map((c) => ({ ...c, edit: c.account, error: '' }))
}

/**
 * Saves a changed creditor account number when the field loses focus.
 *
 * @param {object} c creditor row
 */
async function saveCreditor(c) {
	if (c.edit === c.account) {
		return
	}
	c.error = ''
	try {
		const saved = await api.accounting.updateCreditor(props.companyId, c.id, c.edit)
		c.account = saved.account
		c.edit = saved.account
		showSuccess(t('faktura', 'Creditor account saved'))
	} catch (e) {
		c.error = e.fields?.account ?? errorText(e)
	}
}

let previewId = 0

async function loadPreview() {
	if (!format.value) {
		return
	}
	const id = ++previewId
	// The figures of the period before must not stand next to the new one
	preview.value = null
	error.value = ''
	try {
		const data = await api.accounting.preview(props.companyId, format.value, year.value, period.value)
		if (id === previewId) {
			preview.value = data
		}
	} catch (e) {
		if (id === previewId) {
			preview.value = null
			error.value = errorText(e)
		}
	}
}

async function save() {
	saving.value = true
	fieldErrors.value = {}
	error.value = ''
	try {
		apply(await api.accounting.saveSettings(props.companyId, { ...form }))
		showSuccess(t('faktura', 'Settings saved'))
		await loadPreview()
	} catch (e) {
		fieldErrors.value = e.fields ?? {}
		error.value = errorText(e)
	} finally {
		saving.value = false
	}
}

onMounted(async () => {
	try {
		const [settings, list] = await Promise.all([
			api.accounting.settings(props.companyId),
			api.expenses.categories(props.companyId),
		])
		categories.value = list
		apply(settings)
		await loadCreditors()
		await loadPreview()
	} catch (e) {
		error.value = errorText(e)
	} finally {
		loading.value = false
	}
})
</script>

<style scoped>
.accounting {
	box-sizing: border-box;
	padding: 16px 24px 48px 56px;
	max-width: 1100px;
}

.accounting__row {
	display: flex;
	align-items: flex-end;
	gap: 16px;
	flex-wrap: wrap;
	margin: 12px 0;
}

.accounting__select {
	min-width: 150px;
}

.accounting__grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(min(220px, 100%), 1fr));
	gap: 8px 16px;
	align-items: end;
}

.accounting__creditors {
	margin-top: 12px;
	border-collapse: collapse;
}

.accounting__creditors th {
	text-align: start;
	padding: 4px 16px 4px 0;
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}

.accounting__creditors td {
	padding: 2px 16px 2px 0;
}

.accounting__group h4 {
	margin: 20px 0 4px;
}

.accounting__form > .button-vue {
	margin-top: 20px;
}

.muted {
	color: var(--color-text-maxcontrast);
}
</style>
