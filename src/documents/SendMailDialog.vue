<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="t('faktura', 'Send by e-mail')"
		:input="form"
		:busy="busy"
		size="normal"
		:buttons="buttons"
		@update:open="(open) => { if (!open) $emit('close') }">
		<NcLoadingIcon v-if="!form" :size="32" />
		<form v-else class="send-mail" @submit.prevent="send">
			<MailServerNote :status="form.mailServer" />
			<NcNoteCard v-if="error" v-reveal="error" type="error">
				<p>{{ error }}</p>
				<p v-if="errorCode === 'mail_not_configured' && form.mailServer?.settingsUrl">
					<a
						:href="form.mailServer.settingsUrl"
						target="_blank"
						rel="noopener"
						class="send-mail__link">
						{{ t('faktura', 'Set up the mail server') }} ↗
					</a>
				</p>
			</NcNoteCard>
			<NcTextField
				v-model="form.to"
				:label="t('faktura', 'To') + ' *'"
				:error="!!fieldErrors.to"
				:helperText="fieldErrors.to ? t('faktura', fieldErrors.to) : t('faktura', 'Several addresses separated by commas')" />
			<NcTextField
				v-model="form.cc"
				:label="t('faktura', 'Cc')"
				:error="!!fieldErrors.cc"
				:helperText="fieldErrors.cc ? t('faktura', fieldErrors.cc) : ''" />
			<NcTextField
				v-model="form.subject"
				:label="t('faktura', 'Subject') + ' *'"
				:error="!!fieldErrors.subject"
				:helperText="fieldErrors.subject ? t('faktura', fieldErrors.subject) : ''" />
			<NcTextArea
				v-model="form.body"
				:label="t('faktura', 'Message') + ' *'"
				rows="12"
				resize="vertical"
				:error="!!fieldErrors.body" />
			<NcCheckboxRadioSwitch v-if="form.replyTo" v-model="form.copyToCompany">
				{{ t('faktura', 'Send a copy to {email}', { email: form.replyTo }) }}
			</NcCheckboxRadioSwitch>
			<p class="send-mail__attachments">
				{{ t('faktura', 'Attachments') }}: {{ form.attachments.join(', ') }}
			</p>
			<p v-if="form.mailServer?.state === 'company'" class="send-mail__hint">
				{{ t('faktura', 'Sent from {email}.', { email: form.mailServer.from }) }}
			</p>
			<p v-if="form.replyTo" class="send-mail__hint">
				{{ t('faktura', 'Replies go to {email}.', { email: form.replyTo }) }}
			</p>
			<p v-else class="send-mail__hint">
				{{ t('faktura', 'Your company has no e-mail address, so replies go to the address of this Nextcloud.') }}
			</p>
		</form>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AppDialog from '../components/AppDialog.vue'
import MailServerNote from '../components/MailServerNote.vue'
import { api, errorText, hasFieldErrors } from '../api.js'
import { mailBlocked } from '../mail.js'
import { vReveal } from '../reveal.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	documentId: { type: Number, default: null },
	/** Send a payment reminder instead of the document itself */
	dunningId: { type: Number, default: null },
})
const emit = defineEmits(['close', 'sent'])

const form = ref(null)
const busy = ref(false)
const error = ref('')
const errorCode = ref('')
const fieldErrors = ref({})

const buttons = computed(() => [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => emit('close') },
	{
		label: busy.value ? t('faktura', 'Sending …') : t('faktura', 'Send'),
		variant: 'primary',
		disabled: !form.value || busy.value || mailBlocked(form.value.mailServer),
		callback: () => {
			send()
			// keep the dialog open until the server has answered
			return false
		},
	},
])

onMounted(async () => {
	try {
		const suggestion = props.dunningId
			? await api.dunning.mailSuggestion(props.companyId, props.dunningId)
			: await api.documents.mailSuggestion(props.companyId, props.documentId)
		form.value = { ...suggestion, copyToCompany: false }
	} catch (e) {
		form.value = { to: '', cc: '', subject: '', body: '', attachments: [], replyTo: null, mailServer: null, copyToCompany: false }
		error.value = errorText(e)
	}
})

/** Sends the e-mail; the dialog stays open on errors. */
async function send() {
	if (busy.value) {
		return
	}
	busy.value = true
	error.value = ''
	errorCode.value = ''
	fieldErrors.value = {}
	try {
		const { to, cc, subject, body, copyToCompany } = form.value
		const data = { to, cc, subject, body, copyToCompany }
		const result = props.dunningId
			? await api.dunning.sendMail(props.companyId, props.dunningId, data)
			: await api.documents.sendMail(props.companyId, props.documentId, data)
		emit('sent', result)
	} catch (e) {
		fieldErrors.value = e.fields ?? {}
		errorCode.value = e.code ?? ''
		error.value = hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.send-mail {
	/* room for the floating label of a first input; the dialog content clips at its top edge */
	padding-top: 8px;
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}

.send-mail__link {
	font-weight: bold;
	text-decoration: underline;
}

.send-mail__attachments,
.send-mail__hint {
	color: var(--color-text-maxcontrast);
}
</style>
