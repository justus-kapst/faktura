<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="company-settings">
		<h2>{{ isNew ? t('faktura', 'Set up your own company') : t('faktura', 'Company settings') }}</h2>
		<p v-if="isNew" class="company-settings__intro">
			{{ t('faktura', 'Enter your own company here, the one that issues the invoices. Customers are added later under Customers.') }}
			{{ t('faktura', 'These details appear on every invoice. You can change them later; issued invoices keep the data they were issued with.') }}
		</p>
		<nav v-if="!isNew" class="company-settings__tabs" :aria-label="t('faktura', 'Company settings')">
			<a
				v-for="tab in tabs"
				:key="tab.value"
				:href="'#/settings/' + tab.value"
				class="company-settings__tab"
				:class="{ 'company-settings__tab--active': activeTab === tab.value }"
				:aria-current="activeTab === tab.value ? 'page' : undefined">
				{{ tab.label }}
			</a>
		</nav>
		<template v-if="isNew || activeTab === 'company'">
			<NcNoteCard v-if="!isNew && !canEdit" type="info" :text="t('faktura', 'Only owners can change the company settings.')" />
			<NcNoteCard
				v-if="message"
				v-reveal="message"
				:type="message.type"
				:text="message.text" />
			<form @submit.prevent="save">
				<fieldset :disabled="!canEdit || saving">
					<EntityForm v-model="form" :fields="shownFields" :errors="errors" />
				</fieldset>
				<NcNoteCard v-if="taxChange === 'since'" type="info" :text="t('faktura', 'Reports of earlier periods stay as they are. Those from the given day on are calculated with the new setting: please check returns that you have already filed for them.')" />
				<NcNoteCard v-if="taxChange === 'all'" type="warning" :text="t('faktura', 'This applies to all years, also in reports and exports of earlier periods. Record everything that is still missing for the old rules and save the reports of the earlier periods first (cash-basis summary, VAT return, accounting export).')" />
				<NcNoteCard v-if="!isNew && (!!form.smallBusiness !== !!company.smallBusiness || (form.smallBusinessSince || null) !== (company.smallBusinessSince || null))" type="info" :text="t('faktura', 'Drafts and recurring invoices are recalculated with the new setting. Drafts for supplies made before the first day entered here keep the old one: the date of supply decides or, without one, the invoice date. Please check the totals afterwards.')" />
				<div class="company-settings__actions">
					<NcButton type="submit" variant="primary" :disabled="!canEdit || saving">
						{{ isNew ? t('faktura', 'Create own company') : t('faktura', 'Save') }}
					</NcButton>
				</div>
			</form>
			<RestoreBackup v-if="isNew" />
		</template>
		<DesignSettings
			v-else-if="activeTab === 'design'"
			:companyId="company.id"
			:canEdit="canEdit"
			:missingIban="!company.iban"
			:currency="company.currency || 'EUR'" />
		<DocumentSettings v-else-if="activeTab === 'documents'" :company="company" :canEdit="canEdit" />
		<DunningSettings v-else-if="activeTab === 'dunning'" :companyId="company.id" :canEdit="canEdit" />
		<MailAccountSettings v-else-if="activeTab === 'mail'" :companyId="company.id" :canEdit="canEdit" />
		<InboxSettings v-else-if="activeTab === 'inbox'" :companyId="company.id" :canEdit="canEdit" />
		<BankSyncSettings
			v-else-if="activeTab === 'banksync'"
			:companyId="company.id"
			:canEdit="canEdit"
			:defaultCountry="company.countryCode || 'DE'" />
		<BackupSettings v-else-if="activeTab === 'backup'" :companyId="company.id" :canEdit="canEdit" />
		<MemberSettings v-else-if="activeTab === 'members'" :companyId="company.id" :canEdit="canEdit" />
	</div>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import BackupSettings from '../backup/BackupSettings.vue'
import RestoreBackup from '../backup/RestoreBackup.vue'
import BankSyncSettings from '../banksync/BankSyncSettings.vue'
import EntityForm from '../components/EntityForm.vue'
import DunningSettings from '../dunning/DunningSettings.vue'
import InboxSettings from '../inbox/InboxSettings.vue'
import MailAccountSettings from '../mail/MailAccountSettings.vue'
import DesignSettings from './DesignSettings.vue'
import DocumentSettings from './DocumentSettings.vue'
import MemberSettings from './MemberSettings.vue'
import { api, errorText } from '../api.js'
import { localToday } from '../documents.js'
import { companyFields, defaultCompanyCountry } from '../fields.js'
import { vReveal } from '../reveal.js'
import { selectCompany, upsertCompany } from '../store.js'
import { guardInput } from '../unsaved.js'

const props = defineProps({
	/** null to create a new company */
	company: { type: Object, default: null },
	/** Section: company, design, documents, dunning, mail, inbox, banksync, backup or members */
	tab: { type: String, default: 'company' },
})

const emit = defineEmits(['saved'])

const tabs = [
	{ value: 'company', label: t('faktura', 'Company') },
	{ value: 'design', label: t('faktura', 'Invoice design') },
	{ value: 'documents', label: t('faktura', 'Numbers and texts') },
	{ value: 'dunning', label: t('faktura', 'Payment reminders') },
	{ value: 'mail', label: t('faktura', 'E-mail') },
	{ value: 'inbox', label: t('faktura', 'Receipt inbox') },
	{ value: 'banksync', label: t('faktura', 'Bank sync') },
	{ value: 'backup', label: t('faktura', 'Backup') },
	{ value: 'members', label: t('faktura', 'Members') },
]

const fields = companyFields()
const form = ref({})
const shownFields = computed(() => fields.filter((field) => !field.when || field.when(form.value, props.company)))
/** The data the form started with */
let stored = {}
const errors = ref({})
const saving = ref(false)
const message = ref(null)

const isNew = computed(() => props.company === null)
const activeTab = computed(() => (tabs.some((tab) => tab.value === props.tab) ? props.tab : 'company'))
const TAX_SETTINGS = ['smallBusiness', 'vatCashBasis']
/** The way VAT is treated is changed: 'all' for all years, 'since' from a day on, otherwise null */
const taxChange = computed(() => {
	const changes = isNew.value
		? []
		: TAX_SETTINGS.filter((key) => !!form.value[key] !== !!props.company[key]
			|| (form.value[key + 'Since'] || null) !== (props.company[key + 'Since'] ?? null))
	if (!changes.length) {
		return null
	}
	return changes.some((key) => !form.value[key + 'Since']) ? 'all' : 'since'
})
const canEdit = computed(() => isNew.value || props.company.role === 'owner')

function reset() {
	stored = props.company ? { ...props.company } : { countryCode: defaultCompanyCountry(), currency: 'EUR', smallBusiness: false, cashBook: true }
	form.value = { ...stored }
	errors.value = {}
	message.value = null
}

watch(() => props.company, reset, { immediate: true })
for (const key of TAX_SETTINGS) {
	watch(() => !!form.value[key], (value) => {
		if (!isNew.value) {
			// A change usually counts from the start of the year; turned back, the stored day is right again
			form.value[key + 'Since'] = value === !!props.company[key] ? props.company[key + 'Since'] ?? null : localToday().slice(0, 4) + '-01-01'
		}
	})
}
// The form is part of this view, not of its tab: what was discarded must not come back with the tab
watch(activeTab, reset)

/** @param {string|number|boolean|null|undefined} value of a field; empty and switched off are the same as never set */
function comparable(value) {
	return value === null || value === undefined || value === false ? '' : String(value)
}

guardInput(
	() => (isNew.value || activeTab.value === 'company') && fields.some(({ key }) => comparable(form.value[key]) !== comparable(stored[key])),
	() => saving.value,
)

/**
 *
 */
async function save() {
	errors.value = Object.fromEntries(fields
		.filter((f) => f.required && f.type !== 'select' && !String(form.value[f.key] ?? '').trim())
		.map((f) => [f.key, 'Required']))
	message.value = null
	if (Object.keys(errors.value).length) {
		message.value = { type: 'error', text: t('faktura', 'Please check the highlighted fields.') }
		return
	}
	saving.value = true
	try {
		const saved = isNew.value
			? await api.companies.create(form.value)
			: await api.companies.update(props.company.id, form.value)
		// Emit first: a new company replaces this form, and an unmounted component cannot emit
		emit('saved', saved)
		upsertCompany({ ...saved, role: props.company?.role ?? 'owner' })
		await selectCompany(saved.id)
		message.value = { type: 'success', text: t('faktura', 'Saved') }
	} catch (error) {
		errors.value = error.fields ?? {}
		message.value = { type: 'error', text: Object.keys(errors.value).length ? t('faktura', 'Please check the highlighted fields.') : errorText(error) }
	} finally {
		saving.value = false
	}
}
</script>

<style scoped>
.company-settings {
	max-width: 1200px;
	/* leave room for the navigation toggle button in the top left corner */
	padding: 16px 24px 48px 56px;
}

.company-settings__tabs {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	border-bottom: 1px solid var(--color-border);
	margin-bottom: 16px;
}

.company-settings__tab {
	padding: 8px 14px;
	border-bottom: 3px solid transparent;
	color: var(--color-text-maxcontrast);
}

.company-settings__tab:hover {
	color: var(--color-main-text);
}

.company-settings__tab--active {
	border-bottom-color: var(--color-primary-element);
	color: var(--color-main-text);
	font-weight: bold;
}

/* the tab already names the section */
.company-settings > :deep(section > h3:first-child) {
	display: none;
}

.company-settings__intro {
	color: var(--color-text-maxcontrast);
	margin-bottom: 16px;
}

fieldset {
	border: none;
	padding: 0;
	margin: 0;
}

.company-settings__actions {
	margin-top: 24px;
	display: flex;
	gap: 8px;
}
</style>
