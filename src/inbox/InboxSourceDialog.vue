<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<AppDialog
		:name="title"
		:input="form"
		:busy="saving"
		size="large"
		@update:open="(open) => { if (!open) $emit('close') }">
		<NcLoadingIcon v-if="!form" :size="32" />
		<form v-else class="source" @submit.prevent="save">
			<div class="source__tabs fk-tabs" role="tablist">
				<button
					v-for="(tabDef, i) in tabs"
					:key="tabDef.key"
					type="button"
					role="tab"
					class="source__tab"
					:class="{ 'source__tab--active': i === activeTab }"
					:aria-selected="i === activeTab ? 'true' : 'false'"
					@click="activeTab = i">
					{{ tabDef.label }}
					<span v-if="tabHasError(tabDef)" class="source__tab-error">!</span>
				</button>
			</div>
			<NcNoteCard
				v-if="message"
				v-reveal="message"
				:type="message.type"
				:text="message.text" />

			<template v-if="tab.key === 'general'">
				<EntityForm v-model="form" :fields="generalFields" :errors="errors" />
			</template>

			<template v-else-if="tab.key === 'connection'">
				<p class="source__muted">
					{{ t('faktura', 'Use the IMAP access of your mail provider. Many providers (Gmail, Outlook, GMX, …) need an app password created in the account settings; logins with two-factor codes or OAuth are not supported.') }}
				</p>
				<EntityForm v-model="form" :fields="connectionFields" :errors="errors" />
				<div class="source__test">
					<NcButton :disabled="testing" @click="test">
						{{ t('faktura', 'Test connection') }}
					</NcButton>
					<NcLoadingIcon v-if="testing" :size="20" />
					<span v-else-if="testResult?.ok" class="source__ok">
						{{ n('faktura', 'Connected, %n folder found', 'Connected, %n folders found', testResult.mailboxes.length) }}
					</span>
					<span v-else-if="testResult" class="source__error">
						{{ errorHint(testResult.kind) }} ({{ testResult.error }})
					</span>
				</div>
				<NcSelect
					v-if="mailboxes.length"
					class="source__mailbox"
					:inputLabel="t('faktura', 'Mail folder to check')"
					:options="mailboxes"
					:modelValue="form.mailbox"
					:clearable="false"
					@update:modelValue="(v) => form.mailbox = v" />
				<NcTextField
					v-else
					v-model="form.mailbox"
					class="source__mailbox"
					:label="t('faktura', 'Mail folder to check')"
					:error="!!errors.mailbox"
					:helperText="errors.mailbox ? t('faktura', errors.mailbox) : t('faktura', 'Usually INBOX. Test the connection to choose from the list.')" />
			</template>

			<template v-else-if="tab.key === 'rules'">
				<p class="source__muted">
					{{ t('faktura', 'A mail is taken if any rule matches; a rule matches if all its filled fields match. Without rules every mail with a suitable attachment is taken. Texts are found anywhere, upper and lower case do not matter; write /…/ for a regular expression.') }}
				</p>
				<div v-for="(rule, i) in form.rules" :key="i" class="source__rule">
					<div class="source__rule-fields">
						<NcTextField
							v-for="field in ruleFields"
							:key="field.key"
							v-model="rule[field.key]"
							:label="field.label"
							:error="!!ruleErrors[i + '.' + field.key]"
							:helperText="ruleErrors[i + '.' + field.key] ? t('faktura', ruleErrors[i + '.' + field.key]) : (field.hint ?? '')" />
					</div>
					<NcButton variant="tertiary" :aria-label="t('faktura', 'Remove rule')" @click="form.rules.splice(i, 1)">
						<template #icon>
							<NcIconSvgWrapper :path="mdiDelete" />
						</template>
					</NcButton>
				</div>
				<NcButton variant="secondary" @click="form.rules.push({ from: '', to: '', subject: '', filename: '', exclude: '' })">
					{{ t('faktura', 'Add rule') }}
				</NcButton>
				<EntityForm v-model="form" :fields="filterFields" :errors="errors" />
			</template>

			<template v-else-if="tab.key === 'folder'">
				<div class="source__path">
					<NcTextField
						v-model="form.path"
						:label="t('faktura', 'Folder in your files')"
						:error="!!errors.path"
						:helperText="errors.path ? t('faktura', errors.path) : ''" />
					<NcButton @click="pickFolder('path')">
						{{ t('faktura', 'Choose') }}
					</NcButton>
				</div>
				<EntityForm v-model="form" :fields="folderFields" :errors="errors" />
			</template>

			<template v-else-if="tab.key === 'after'">
				<EntityForm v-model="form" :fields="afterFields" :errors="errors" />
				<div v-if="form.type === 'imap'" class="source__path">
					<NcTextField
						v-model="form.targetFolder"
						:label="t('faktura', 'Store attachments in')"
						:error="!!errors.targetFolder"
						:helperText="errors.targetFolder ? t('faktura', errors.targetFolder) : t('faktura', 'Folder in your files. Empty: the inbox folder of the receipts folder (…/Eingang).')" />
					<NcButton @click="pickFolder('targetFolder')">
						{{ t('faktura', 'Choose') }}
					</NcButton>
				</div>
			</template>

			<div class="source__actions">
				<NcButton variant="tertiary" @click="$emit('close')">
					{{ t('faktura', 'Cancel') }}
				</NcButton>
				<NcButton type="submit" variant="primary" :disabled="saving">
					{{ t('faktura', 'Save') }}
				</NcButton>
			</div>
		</form>
	</AppDialog>
</template>

<script setup>
import { mdiDelete } from '@mdi/js'
import { getFilePickerBuilder } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AppDialog from '../components/AppDialog.vue'
import EntityForm from '../components/EntityForm.vue'
import { api, errorText } from '../api.js'
import { vReveal } from '../reveal.js'
import { errorHint, splitErrors } from './inbox.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** existing source, or { type } for a new one */
	source: { type: Object, required: true },
})

const emit = defineEmits(['saved', 'close'])

const FILE_TYPES = ['pdf', 'xml', 'image']
const SETTINGS = {
	imap: ['host', 'port', 'security', 'verifyCertificate', 'username', 'mailbox', 'onlyUnread', 'maxAgeDays', 'maxMessageMb', 'maxMessagesPerRun', 'rules', 'markSeen', 'flag', 'moveTo', 'targetFolder', 'addNote', 'fileTypes', 'minImageKb', 'skipDuplicateFiles', 'notify'],
	folder: ['path', 'recursive', 'filenameFilter', 'afterImport', 'moveTo', 'maxFilesPerRun', 'fileTypes', 'minImageKb', 'skipDuplicateFiles', 'notify'],
}

const form = ref(null)
const errors = ref({})
const ruleErrors = ref({})
const message = ref(null)
const saving = ref(false)
const testing = ref(false)
const testResult = ref(null)
const activeTab = ref(0)

const isNew = computed(() => !props.source.id)
const title = computed(() => {
	if (props.source.type === 'imap') {
		return isNew.value ? t('faktura', 'Add mailbox') : t('faktura', 'Mailbox "{name}"', { name: props.source.name })
	}
	return isNew.value ? t('faktura', 'Add folder') : t('faktura', 'Folder "{name}"', { name: props.source.name })
})

const tabs = computed(() => (props.source.type === 'imap'
	? [
			{ key: 'general', label: t('faktura', 'General'), fields: ['name', 'intervalMinutes'] },
			{ key: 'connection', label: t('faktura', 'Connection'), fields: ['host', 'port', 'security', 'username', 'password', 'mailbox'] },
			{ key: 'rules', label: t('faktura', 'Rules'), fields: ['rules', 'fileTypes', 'maxAgeDays', 'maxMessageMb', 'maxMessagesPerRun', 'minImageKb'] },
			{ key: 'after', label: t('faktura', 'After import'), fields: ['moveTo', 'targetFolder'] },
		]
	: [
			{ key: 'general', label: t('faktura', 'General'), fields: ['name', 'intervalMinutes'] },
			{ key: 'folder', label: t('faktura', 'Folder'), fields: ['path', 'filenameFilter', 'fileTypes', 'maxFilesPerRun', 'minImageKb'] },
			{ key: 'after', label: t('faktura', 'After import'), fields: ['moveTo'] },
		]))
const tab = computed(() => tabs.value[Math.min(activeTab.value, tabs.value.length - 1)])

const generalFields = [
	{ key: 'name', label: t('faktura', 'Name'), required: true, helper: t('faktura', 'Shown in the list and in notifications, e.g. "Invoices mailbox".') },
	{ key: 'intervalMinutes', label: t('faktura', 'Check every … minutes'), type: 'number', helper: t('faktura', '5 to 1440 minutes. The background job runs every 5 minutes at most.') },
	{ key: 'enabled', label: t('faktura', 'Active (checked automatically)'), type: 'switch' },
	{ key: 'notify', label: t('faktura', 'Notify me about new drafts and errors'), type: 'switch' },
]

const connectionFields = computed(() => [
	{ key: 'host', label: t('faktura', 'IMAP server'), required: true, helper: t('faktura', 'e.g. imap.example.org') },
	{ key: 'port', label: t('faktura', 'Port'), type: 'number', helper: t('faktura', 'Usually 993 with SSL/TLS, 143 with STARTTLS.') },
	{
		key: 'security',
		label: t('faktura', 'Encryption'),
		type: 'select',
		required: true,
		options: [
			{ value: 'ssl', label: t('faktura', 'SSL/TLS') },
			{ value: 'starttls', label: t('faktura', 'STARTTLS') },
			{ value: 'none', label: t('faktura', 'None (not recommended)') },
		],
	},
	{ key: 'username', label: t('faktura', 'User name'), required: true, helper: t('faktura', 'Usually the full e-mail address.') },
	{
		key: 'password',
		label: props.source.hasPassword ? t('faktura', 'Password (leave empty to keep it)') : t('faktura', 'Password'),
		type: 'password',
		required: !props.source.hasPassword,
		helper: t('faktura', 'Stored encrypted; it is never shown again.'),
	},
	{ key: 'verifyCertificate', label: t('faktura', 'Verify certificate'), type: 'switch' },
])

const ruleFields = [
	{ key: 'from', label: t('faktura', 'Sender contains') },
	{ key: 'to', label: t('faktura', 'Recipient contains') },
	{ key: 'subject', label: t('faktura', 'Subject contains') },
	{ key: 'filename', label: t('faktura', 'File name contains') },
	{ key: 'exclude', label: t('faktura', 'Exclude'), hint: t('faktura', 'Skip the mail if sender or subject contains this') },
]

const fileTypeFields = [
	{ key: 'section-types', type: 'section', label: t('faktura', 'Which files') },
	{ key: 'type_pdf', label: t('faktura', 'PDF files'), type: 'switch' },
	{ key: 'type_xml', label: t('faktura', 'E-invoices as XML (XRechnung, ZUGFeRD, Peppol)'), type: 'switch' },
	{ key: 'type_image', label: t('faktura', 'Images (photos, scans)'), type: 'switch' },
	{ key: 'minImageKb', label: t('faktura', 'Skip images smaller than … KB'), type: 'number', helper: t('faktura', 'Logos in e-mail signatures are images too.') },
	{ key: 'skipDuplicateFiles', label: t('faktura', 'Skip files that were already imported (same content)'), type: 'switch' },
]

const filterFields = computed(() => [
	{ key: 'section-mails', type: 'section', label: t('faktura', 'Which mails') },
	{ key: 'onlyUnread', label: t('faktura', 'Only unread mails'), type: 'switch' },
	{ key: 'maxAgeDays', label: t('faktura', 'Only mails of the last … days'), type: 'number', helper: t('faktura', '0 = no limit. Also limits the first check of a full mailbox.') },
	{ key: 'maxMessageMb', label: t('faktura', 'Skip mails larger than … MB'), type: 'number' },
	{ key: 'maxMessagesPerRun', label: t('faktura', 'At most … mails per check'), type: 'number', helper: t('faktura', 'The rest follows in the next check.') },
	...fileTypeFields,
])

const folderFields = computed(() => [
	{ key: 'recursive', label: t('faktura', 'Include subfolders'), type: 'switch' },
	{ key: 'filenameFilter', label: t('faktura', 'Only files whose name contains'), helper: t('faktura', 'Empty: all files. /…/ for a regular expression.') },
	{ key: 'maxFilesPerRun', label: t('faktura', 'At most … files per check'), type: 'number' },
	...fileTypeFields,
])

const afterFields = computed(() => (props.source.type === 'imap'
	? [
			{ key: 'markSeen', label: t('faktura', 'Mark the mail as read'), type: 'switch' },
			{ key: 'flag', label: t('faktura', 'Flag the mail'), type: 'switch' },
			{ key: 'moveTo', label: t('faktura', 'Move the mail to the folder'), helper: t('faktura', 'Empty: the mail stays where it is. A missing folder is created.') },
			{ key: 'addNote', label: t('faktura', 'Note sender and subject on the draft'), type: 'switch' },
		]
	: [
			{
				key: 'afterImport',
				label: t('faktura', 'Imported files'),
				type: 'select',
				required: true,
				options: [
					{ value: 'keep', label: t('faktura', 'Leave them where they are') },
					{ value: 'move', label: t('faktura', 'Move them to a subfolder') },
				],
			},
			...(form.value?.afterImport === 'move'
				? [{ key: 'moveTo', label: t('faktura', 'Subfolder'), helper: t('faktura', 'Inside the checked folder, created if missing. It is never checked itself.') }]
				: []),
		]))

const mailboxes = computed(() => {
	// A list to choose from only after a successful test; before, the name is typed
	const list = testResult.value?.ok ? testResult.value.mailboxes : []
	if (!list.length) {
		return []
	}
	return form.value?.mailbox && !list.includes(form.value.mailbox) ? [form.value.mailbox, ...list] : list
})

onMounted(async () => {
	try {
		const settings = props.source.id ? props.source.settings : await api.inbox.defaults(props.companyId, props.source.type)
		form.value = {
			type: props.source.type,
			name: props.source.name ?? (props.source.type === 'imap' ? t('faktura', 'Invoices by e-mail') : t('faktura', 'Scanned receipts')),
			enabled: props.source.enabled ?? true,
			intervalMinutes: String(props.source.intervalMinutes ?? 15),
			password: '',
			...stringify(settings),
			rules: (settings.rules ?? []).map((r) => ({ ...r })),
			...Object.fromEntries(FILE_TYPES.map((type) => ['type_' + type, (settings.fileTypes ?? []).includes(type)])),
		}
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
	}
})

/**
 * Numbers as strings for the text fields.
 *
 * @param {object} settings source settings
 * @return {object}
 */
function stringify(settings) {
	return Object.fromEntries(Object.entries(settings).map(([k, v]) => [k, typeof v === 'number' ? String(v) : v]))
}

/** @return {object} settings for the API */
function settingsPayload() {
	const f = form.value
	const out = {}
	for (const key of SETTINGS[f.type]) {
		out[key] = f[key]
	}
	out.fileTypes = FILE_TYPES.filter((type) => f['type_' + type])
	return out
}

/**
 * @param {object} tabDef tab
 * @return {boolean}
 */
function tabHasError(tabDef) {
	return tabDef.fields.some((key) => errors.value[key])
		|| (tabDef.fields.includes('rules') && Object.keys(ruleErrors.value).length > 0)
		|| (tabDef.key === 'general' && !!errors.value.enabled)
}

/** Tries the login with the form's values */
async function test() {
	testing.value = true
	testResult.value = null
	try {
		testResult.value = await api.inbox.test(props.companyId, settingsPayload(), form.value.password, props.source.id ?? null)
	} catch (e) {
		const split = splitErrors(e.fields)
		errors.value = split.form
		testResult.value = { ok: false, kind: 'settings', error: errorText(e) }
	} finally {
		testing.value = false
	}
}

/** @param {string} key form field to fill with a folder path */
async function pickFolder(key) {
	try {
		const path = await getFilePickerBuilder(t('faktura', 'Choose folder'))
			.setMultiSelect(false)
			.allowDirectories(true)
			.setMimeTypeFilter(['httpd/unix-directory'])
			.addButton({ label: t('faktura', 'Choose'), variant: 'primary', callback: () => {} })
			.build()
			.pick()
		form.value[key] = String(path).replace(/^\/+/, '')
	} catch {
		// picker closed
	}
}

/** Saves the source */
async function save() {
	saving.value = true
	message.value = null
	errors.value = {}
	ruleErrors.value = {}
	const f = form.value
	const data = {
		name: f.name,
		enabled: f.enabled,
		intervalMinutes: f.intervalMinutes,
		settings: settingsPayload(),
	}
	if (f.type === 'imap' && f.password) {
		data.password = f.password
	}
	try {
		const saved = isNew.value
			? await api.inbox.create(props.companyId, { ...data, type: f.type })
			: await api.inbox.update(props.companyId, props.source.id, data)
		emit('saved', saved)
	} catch (e) {
		const split = splitErrors(e.fields)
		errors.value = split.form
		ruleErrors.value = split.rules
		if (errors.value.fileTypes) {
			errors.value.type_pdf = errors.value.fileTypes
		}
		message.value = { type: 'error', text: Object.keys(e.fields ?? {}).length ? t('faktura', 'Please check the highlighted fields.') : errorText(e) }
		const first = tabs.value.findIndex(tabHasError)
		if (first >= 0) {
			activeTab.value = first
		}
	} finally {
		saving.value = false
	}
}
</script>

<style scoped>
.source {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding-bottom: 8px;
}

.source__tabs {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	border-bottom: 1px solid var(--color-border);
}

.source__tab {
	padding: 8px 14px;
	border: none;
	border-bottom: 3px solid transparent;
	border-radius: 0;
	background: none;
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.source__tab--active {
	border-bottom-color: var(--color-primary-element);
	color: var(--color-main-text);
	font-weight: bold;
}

.source__tab-error {
	color: var(--color-error-text);
	font-weight: bold;
	margin-inline-start: 4px;
}

.source__muted {
	color: var(--color-text-maxcontrast);
}

.source__test,
.source__path {
	display: flex;
	gap: 8px;
	align-items: center;
}

.source__path > :first-child {
	flex: 1 1 auto;
}

.source__ok {
	color: var(--color-success-text);
}

.source__error {
	color: var(--color-error-text);
}

.source__mailbox {
	max-width: 400px;
}

.source__rule {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: flex-start;
	padding-bottom: 8px;
	border-bottom: 1px solid var(--color-border);
}

/* As many columns as fit with at least 160px each: five in a row on a
   wide dialog, one field per row at full width on a phone. */
.source__rule-fields {
	/* On a phone the delete button wraps below, so the fields get the whole width. */
	flex: 1 1 260px;
	min-width: 0;
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(min(160px, 100%), 1fr));
	gap: 8px;
}

.source__actions {
	display: flex;
	justify-content: flex-end;
	gap: 10px;
	margin: 20px 0 8px;
}
</style>
