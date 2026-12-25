<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="dunning-settings">
		<h3>{{ t('faktura', 'Payment reminders') }}</h3>
		<p class="dunning-settings__hint">
			{{ t('faktura', 'Waiting days count from the due date for the first level and from the previous reminder for later levels. Fees and interest carry no VAT.') }}
		</p>
		<NcNoteCard v-if="message" :type="message.type" :text="message.text" />
		<NcLoadingIcon v-if="!form" :size="32" />
		<fieldset v-else class="dunning-settings__form" :disabled="!canEdit || busy">
			<div v-for="(level, i) in form.levels" :key="i" class="dunning-settings__level">
				<div class="dunning-settings__row">
					<span class="dunning-settings__number">{{ i + 1 }}.</span>
					<NcTextField v-model="level.name" :label="t('faktura', 'Name')" :error="!!errors[`levels.${i}.name`]" />
					<NcTextField
						v-model="level.days"
						type="number"
						min="0"
						:label="t('faktura', 'Waiting days')"
						:error="!!errors[`levels.${i}.days`]" />
					<AmountField
						v-model="level.fee"
						:currency="currentCompany?.currency ?? 'EUR'"
						:label="t('faktura', 'Fee')"
						:error="errors[`levels.${i}.fee`] ?? ''"
						@update:modelValue="delete errors[`levels.${i}.fee`]" />
					<NcTextField
						v-model="level.deadlineDays"
						type="number"
						min="1"
						:label="t('faktura', 'Days to pay')"
						:error="!!errors[`levels.${i}.deadlineDays`]" />
					<NcButton
						v-if="form.levels.length > 1"
						variant="tertiary"
						:aria-label="t('faktura', 'Remove level')"
						@click="form.levels.splice(i, 1)">
						×
					</NcButton>
				</div>
				<NcTextArea
					v-model="level.text"
					:label="t('faktura', 'Letter text (empty: standard text)')"
					rows="3"
					resize="vertical" />
			</div>
			<p class="dunning-settings__hint">
				{{ t('faktura', 'Placeholders: {number}, {date}, {amount}, {open}, {total}, {deadline}.', {}, undefined, { escape: false }) }}
			</p>
			<NcButton v-if="form.levels.length < 5" variant="tertiary" @click="addLevel">
				{{ t('faktura', 'Add level') }}
			</NcButton>

			<NcTextField
				v-model="form.interestRate"
				class="dunning-settings__rate"
				:label="t('faktura', 'Default interest in % p.a. (empty: none)')"
				:error="!!errors.interestRate"
				:helperText="t('faktura', 'Statutory rates depend on the country and change with the base rate. Please check the current rate.')" />

			<div class="dunning-settings__auto">
				<h4>{{ t('faktura', 'Automatic dunning') }}</h4>
				<NcCheckboxRadioSwitch
					v-for="mode in modes"
					:key="mode.value"
					v-model="form.auto.mode"
					type="radio"
					name="dunning-auto-mode"
					:value="mode.value">
					{{ mode.label }}
				</NcCheckboxRadioSwitch>
				<template v-if="form.auto.mode !== 'off'">
					<div class="dunning-settings__auto-row">
						<NcSelect
							v-model="form.auto.maxLevel"
							:inputLabel="t('faktura', 'Automatically up to')"
							:options="levelOptions"
							:reduce="(o) => o.value"
							:clearable="false" />
						<NcTextField
							v-model="form.auto.hour"
							type="number"
							min="0"
							max="23"
							:label="t('faktura', 'From (hour of the day)')"
							:error="!!errors['auto.hour']" />
					</div>
					<NcNoteCard v-if="form.auto.mode === 'send'" type="warning">
						{{ t('faktura', 'Reminders are sent by e-mail to your customers without asking you first. A copy goes to the company e-mail address.') }}
					</NcNoteCard>
					<MailServerNote v-if="form.auto.mode === 'send'" :status="mailServer" />
					<ul class="dunning-settings__rules">
						<li>{{ t('faktura', 'Checked once a day. A reminder is only due when the waiting days of its level have passed and the payment deadline of the previous reminder is over.') }}</li>
						<li>{{ t('faktura', 'Never automatic: invoices paid by direct debit, invoices marked "Do not remind automatically", customers without an e-mail address, and repeating the highest level.') }}</li>
						<li>{{ t('faktura', 'Fees and interest are only charged to business customers; private customers get the reminder without them.') }}</li>
						<li>{{ t('faktura', 'With bank sync, nothing is sent while the bank data is older than two days.') }}</li>
						<li>{{ t('faktura', 'Reminders are issued in the name of the owner who saves these settings.') }}</li>
					</ul>
					<p v-if="lastRun" class="dunning-settings__hint">
						{{ lastRunText }}
					</p>
				</template>
			</div>

			<details class="dunning-settings__more" :open="!!errors.smallRest">
				<summary>{{ t('faktura', 'More settings') }}</summary>
				<NcTextField
					v-model="form.smallRest"
					class="dunning-settings__rate"
					:label="t('faktura', 'No automatic reminder below')"
					:error="!!errors.smallRest"
					:helperText="errors.smallRest ? t('faktura', errors.smallRest) : t('faktura', 'Only for invoices that are mostly paid, for example when cents are missing. Up to 100. Reminders by hand stay possible. 0: every rest is reminded.')" />
			</details>

			<NcButton
				v-if="canEdit"
				variant="primary"
				:disabled="busy"
				@click="save">
				{{ t('faktura', 'Save reminder settings') }}
			</NcButton>
		</fieldset>
	</section>
</template>

<script setup>
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AmountField from '../components/AmountField.vue'
import MailServerNote from '../components/MailServerNote.vue'
import { api, errorText, hasFieldErrors } from '../api.js'
import { formatDate, localToday } from '../documents.js'
import { inputDecimal } from '../format.js'
import { parseAmount, sendDecimal } from '../money.js'
import { currentCompany } from '../store.js'
import { guardInput } from '../unsaved.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	canEdit: { type: Boolean, default: false },
})

const form = ref(null)
const errors = ref({})
const message = ref(null)
const busy = ref(false)
const savedJson = ref('')
const lastRun = ref(null)
const mailServer = ref(null)

const modes = [
	{ value: 'off', label: t('faktura', 'Off: reminders only by hand') },
	{ value: 'approve', label: t('faktura', 'Propose: check daily, send after my approval under Overdue') },
	{ value: 'send', label: t('faktura', 'Send automatically') },
]

const levelOptions = computed(() => [
	{ value: 0, label: t('faktura', 'All levels') },
	...form.value.levels.slice(0, -1).map((l, i) => ({ value: i + 1, label: t('faktura', 'Level {level} ({name})', { level: i + 1, name: l.name }) })),
])

const lastRunText = computed(() => {
	const r = lastRun.value
	const when = formatDate(localToday(new Date(r.at * 1000)))
	if (r.held) {
		return t('faktura', 'Last check {date}: on hold, see the notification.', { date: when })
	}
	if (r.mode === 'approve') {
		return t('faktura', 'Last check {date}:', { date: when }) + ' ' + n('faktura', '%n reminder waiting for approval', '%n reminders waiting for approval', r.pending.length)
	}
	return t('faktura', 'Last check {date}:', { date: when }) + ' ' + n('faktura', '%n reminder sent', '%n reminders sent', r.sent.length)
		+ (r.failed.length ? ', ' + n('faktura', '%n could not be sent', '%n could not be sent', r.failed.length) : '')
})

/** @param {object} settings settings from the server */
function toForm(settings) {
	return {
		interestRate: inputDecimal(settings.interestRate),
		smallRest: inputDecimal(settings.smallRest),
		levels: settings.levels.map((l) => ({ ...l, fee: inputDecimal(l.fee), days: String(l.days), deadlineDays: String(l.deadlineDays), text: l.text ?? '' })),
		auto: {
			mode: settings.auto?.mode ?? 'off',
			maxLevel: settings.auto?.maxLevel ?? 0,
			hour: String(settings.auto?.hour ?? 9),
		},
	}
}

/** @param {object} settings settings from the server */
function apply(settings) {
	const loaded = toForm(settings)
	savedJson.value = JSON.stringify(loaded)
	form.value = loaded
}

guardInput(() => form.value !== null && JSON.stringify(form.value) !== savedJson.value, () => busy.value)

function addLevel() {
	const last = form.value.levels[form.value.levels.length - 1]
	form.value.levels.push({ name: '', days: '14', fee: last?.fee ?? '0', deadlineDays: '7', text: '' })
}

async function save() {
	busy.value = true
	errors.value = {}
	message.value = null
	try {
		const data = {
			interestRate: form.value.interestRate === '' ? null : sendDecimal(form.value.interestRate),
			smallRest: parseAmount(form.value.smallRest) ?? String(form.value.smallRest ?? ''),
			levels: form.value.levels.map((l) => ({ ...l, fee: parseAmount(l.fee) ?? String(l.fee ?? ''), text: l.text === '' ? null : l.text })),
			auto: { ...form.value.auto, maxLevel: form.value.auto.maxLevel >= form.value.levels.length ? 0 : form.value.auto.maxLevel },
		}
		apply(await api.dunning.updateSettings(props.companyId, data))
		message.value = { type: 'success', text: t('faktura', 'Saved') }
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = { type: 'error', text: hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e) }
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	try {
		apply(await api.dunning.settings(props.companyId))
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
	}
	try {
		const [state, server] = await Promise.all([api.dunning.autoState(props.companyId), api.documents.mailServer(props.companyId)])
		lastRun.value = state.lastRun
		mailServer.value = server
	} catch {
		// only extra information
	}
})
</script>

<style scoped>
.dunning-settings {
	margin-top: 32px;
}

.dunning-settings h3 {
	margin: 0 0 4px;
}

.dunning-settings__hint {
	color: var(--color-text-maxcontrast);
	margin-bottom: 8px;
}

.dunning-settings__form {
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 900px;
}

.dunning-settings__level {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding-bottom: 12px;
	border-bottom: 1px solid var(--color-border);
}

.dunning-settings__row {
	display: grid;
	grid-template-columns: 24px 2fr 1fr 1fr 1fr 44px;
	gap: 8px;
	align-items: end;
}

.dunning-settings__number {
	padding-bottom: 10px;
}

.dunning-settings__rate {
	max-width: 420px;
}

.dunning-settings__auto {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding-top: 12px;
	border-top: 1px solid var(--color-border);
}

.dunning-settings__more summary {
	cursor: pointer;
	margin-bottom: 12px;
}

.dunning-settings__auto h4 {
	margin: 0;
	font-weight: bold;
}

.dunning-settings__auto-row {
	display: grid;
	grid-template-columns: minmax(min(260px, 100%), 2fr) minmax(min(160px, 100%), 1fr);
	gap: 8px;
	align-items: end;
	max-width: 620px;
}

.dunning-settings__rules {
	list-style: disc;
	padding-inline-start: 20px;
	color: var(--color-text-maxcontrast);
}

@media (max-width: 700px) {
	.dunning-settings__auto-row {
		grid-template-columns: 1fr;
	}
}

@media (max-width: 700px) {
	.dunning-settings__row {
		grid-template-columns: 1fr 1fr;
	}
}
</style>
