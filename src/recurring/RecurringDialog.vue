<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="profile ? t('faktura', 'Edit schedule') : t('faktura', 'Set up recurring invoice')"
		:input="form"
		:busy="busy"
		size="normal"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<form class="recurring-dialog" @submit.prevent="save">
			<p v-if="!profile" class="fk-dialog__intro">
				{{ t('faktura', 'The items and texts of this document are copied into a template. You can change the template at any time; invoices already created stay as they are.') }}
			</p>
			<NcNoteCard
				v-if="error"
				v-reveal="error"
				type="error"
				:text="error" />
			<NcSelect
				v-model="frequency"
				:inputLabel="t('faktura', 'Frequency')"
				:options="frequencies"
				label="label"
				:clearable="false" />
			<div class="recurring-dialog__dates">
				<NcTextField
					v-model="form.startDate"
					type="date"
					:label="t('faktura', 'First invoice on') + ' *'"
					:error="!!fields.startDate"
					:helperText="fields.startDate ? t('faktura', fields.startDate) : ''" />
				<NcTextField
					v-model="form.endDate"
					type="date"
					:label="t('faktura', 'Last invoice on or before')"
					:error="!!fields.endDate"
					:helperText="fields.endDate ? t('faktura', fields.endDate) : t('faktura', 'Leave empty to continue until stopped')" />
			</div>
			<div>
				<span class="recurring-dialog__label">{{ t('faktura', 'When an invoice is due') }}</span>
				<NcCheckboxRadioSwitch
					v-for="mode in modes"
					:key="mode.value"
					v-model="form.mode"
					type="radio"
					name="mode"
					:value="mode.value">
					{{ mode.label }}
				</NcCheckboxRadioSwitch>
			</div>
			<MailServerNote v-if="form.mode === 'send'" :status="mailServer" />
			<p class="recurring-dialog__hint">
				{{ t('faktura', 'Placeholders in title, texts and items: {month}, {quarter}, {year} and {period} are replaced with the service period of each invoice.', {}, undefined, { escape: false }) }}
			</p>
		</form>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AppDialog from '../components/AppDialog.vue'
import MailServerNote from '../components/MailServerNote.vue'
import { api, errorText } from '../api.js'
import { frequencyOptions, modeOptions, warnSkipped } from '../recurring.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** document to copy (when creating) */
	documentId: { type: Number, default: null },
	/** existing schedule (when editing) */
	profile: { type: Object, default: null },
})
const emit = defineEmits(['close', 'saved'])

const frequencies = frequencyOptions()
const modes = modeOptions()
function firstOfNextMonth() {
	const d = new Date()
	return new Date(d.getFullYear(), d.getMonth() + 1, 1, 12).toISOString().slice(0, 10)
}
const form = ref({
	frequency: props.profile?.frequency ?? 'monthly',
	startDate: props.profile?.startDate ?? firstOfNextMonth(),
	endDate: props.profile?.endDate ?? '',
	mode: props.profile?.mode ?? 'draft',
	active: props.profile?.active ?? true,
})
const frequency = computed({
	get: () => frequencies.find((f) => f.value === form.value.frequency),
	set: (option) => { form.value.frequency = option.value },
})
const busy = ref(false)
const error = ref('')
const fields = ref({})
const mailServer = ref(null)

onMounted(async () => {
	try {
		mailServer.value = await api.documents.mailServer(props.companyId)
	} catch {
		// only a hint
	}
})

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: t('faktura', 'Save'),
		variant: 'primary',
		disabled: busy.value,
		callback: () => {
			save()
			// keep the dialog open until the server has answered
			return false
		},
	},
])

/** Creates or updates the schedule. */
async function save() {
	busy.value = true
	error.value = ''
	fields.value = {}
	try {
		const data = { ...form.value, endDate: form.value.endDate || null }
		const saved = props.profile
			? await api.recurring.update(props.companyId, props.profile.id, data)
			: await api.recurring.create(props.companyId, { ...data, documentId: props.documentId })
		emit('saved', warnSkipped(saved))
	} catch (e) {
		fields.value = e.fields ?? {}
		error.value = Object.keys(fields.value).length ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.recurring-dialog {
	/* room for the floating label of a first input; the dialog content clips at its top edge */
	padding-top: 8px;
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}

.recurring-dialog__dates {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr));
	gap: 12px;
}

.recurring-dialog__label {
	display: block;
	font-weight: bold;
	margin-bottom: 4px;
}

.recurring-dialog__hint {
	color: var(--color-text-maxcontrast);
}
</style>
