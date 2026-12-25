<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="design">
		<h3>{{ t('faktura', 'Invoice design') }}</h3>
		<p class="design__hint">
			{{ t('faktura', 'Applies to new PDFs. Issued invoices keep the PDF they were issued with.') }}
		</p>
		<NcNoteCard v-if="message" :type="message.type" :text="message.text" />
		<NcLoadingIcon v-if="!form" :size="32" />
		<div v-else class="design__columns">
			<fieldset class="design__form" :disabled="!canEdit || busy">
				<div class="design__group">
					<span class="design__label">{{ t('faktura', 'Layout') }}</span>
					<NcCheckboxRadioSwitch
						v-for="layout in layouts"
						:key="layout.value"
						v-model="form.layout"
						type="radio"
						name="layout"
						:value="layout.value">
						{{ layout.label }}
					</NcCheckboxRadioSwitch>
				</div>

				<div v-if="form.layout === 'custom'" class="design__group">
					<NcTextArea
						v-model="form.customTemplate"
						class="design__template"
						:label="t('faktura', 'Own template (Twig)')"
						:error="!!errors.customTemplate"
						:helperText="errors.customTemplate || t('faktura', 'Runs in a sandbox. Extend _base.html.twig and override the blocks styles, logo, meta or content. Mandatory invoice details stay in the base template.')"
						resize="vertical"
						rows="14" />
					<div class="design__buttons">
						<NcButton variant="tertiary" @click="form.customTemplate = starterTemplate">
							{{ t('faktura', 'Insert example') }}
						</NcButton>
					</div>
				</div>

				<div class="design__group">
					<span class="design__label">{{ t('faktura', 'Font') }}</span>
					<NcCheckboxRadioSwitch
						v-for="font in fonts"
						:key="font.value"
						v-model="form.font"
						type="radio"
						name="font"
						:value="font.value">
						{{ font.label }}
					</NcCheckboxRadioSwitch>
				</div>

				<NcTextField
					v-model="form.tagline"
					:label="t('faktura', 'Tagline under the company name')"
					:helperText="errors.tagline ? t('faktura', errors.tagline) : t('faktura', 'For example: Software development and IT consulting. Layouts Clear and Accent only.')"
					:error="!!errors.tagline"
					:maxlength="100" />

				<div class="design__group">
					<NcCheckboxRadioSwitch v-model="form.qrCode" type="switch">
						{{ t('faktura', 'Payment box with QR code for banking apps') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch v-model="form.foldMarks" type="switch">
						{{ t('faktura', 'Fold and punch marks') }}
					</NcCheckboxRadioSwitch>
					<p class="design__hint">
						{{ t('faktura', 'Layouts Clear and Accent only. The QR code appears on invoices in euro with an IBAN and a due date.') }}
					</p>
					<NcNoteCard v-if="form.qrCode && missingIban" type="warning">
						{{ t('faktura', 'Your company has no IBAN yet, so invoices show neither the payment box nor the QR code.') }}
						<a href="#/settings/company" class="design__link">{{ t('faktura', 'Enter IBAN under Company') }}</a>
					</NcNoteCard>
					<NcNoteCard v-else-if="form.qrCode && currency !== 'EUR'" type="info">
						{{ t('faktura', 'The QR code only works for payments in euro. Your invoices show the payment box without it.') }}
					</NcNoteCard>
				</div>

				<div class="design__group">
					<label class="design__label" for="design-accent">{{ t('faktura', 'Accent colour') }}</label>
					<div class="design__color">
						<input id="design-accent" v-model="form.accent" type="color">
						<code>{{ form.accent }}</code>
					</div>
				</div>

				<div class="design__group">
					<span class="design__label">{{ t('faktura', 'Logo') }}</span>
					<img
						v-if="hasLogo"
						class="design__logo"
						:src="logoSrc"
						:alt="t('faktura', 'Logo')">
					<div class="design__buttons">
						<NcButton @click="chooseLogo">
							{{ hasLogo ? t('faktura', 'Replace logo') : t('faktura', 'Choose logo from files') }}
						</NcButton>
						<NcButton v-if="hasLogo" variant="tertiary" @click="removeLogo">
							{{ t('faktura', 'Remove logo') }}
						</NcButton>
					</div>
					<p class="design__hint">
						{{ t('faktura', 'PNG or JPEG, at most 1 MB.') }}
					</p>
					<NcCheckboxRadioSwitch
						v-for="position in positions"
						:key="position.value"
						v-model="form.logoPosition"
						type="radio"
						name="logoPosition"
						:value="position.value">
						{{ position.label }}
					</NcCheckboxRadioSwitch>
				</div>

				<NcTextArea
					v-model="form.footerText"
					:label="t('faktura', 'Additional footer line')"
					:helperText="errors.footerText ? t('faktura', errors.footerText) : t('faktura', 'For example managing director or commercial register details.')"
					:error="!!errors.footerText"
					rows="2" />

				<div class="design__buttons">
					<NcButton variant="primary" :disabled="!canEdit || busy || !dirty" @click="save">
						{{ t('faktura', 'Save design') }}
					</NcButton>
				</div>
			</fieldset>

			<div class="design__preview">
				<div class="design__preview-head">
					<span class="design__label">{{ t('faktura', 'Preview') }}</span>
					<NcLoadingIcon v-if="previewLoading" :size="20" />
				</div>
				<iframe
					v-if="previewUrl"
					:src="previewUrl"
					:title="t('faktura', 'Preview of a sample invoice')"
					@load="previewLoading = false" />
			</div>
		</div>
	</section>
</template>

<script setup>
import { getFilePickerBuilder, showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api, errorText, hasFieldErrors } from '../api.js'
import { guardInput } from '../unsaved.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	canEdit: { type: Boolean, default: false },
	/** The company has no IBAN: then invoices have no payment box */
	missingIban: { type: Boolean, default: false },
	currency: { type: String, default: 'EUR' },
})

const layouts = [
	{ value: 'klar', label: t('faktura', 'Clear (letterhead with name or logo, payment box)') },
	{ value: 'akzent', label: t('faktura', 'Accent (coloured header band, date tiles)') },
	{ value: 'classic', label: t('faktura', 'Classic') },
	{ value: 'modern', label: t('faktura', 'Modern (coloured band and table header)') },
	{ value: 'compact', label: t('faktura', 'Compact (small type, more items per page)') },
	{ value: 'custom', label: t('faktura', 'Own template (for advanced users)') },
]

const starterTemplate = `{# Own layout: extends the built-in base template and overrides blocks. #}
{% extends '_base.html.twig' %}
{% block styles %}
	h1 { color: {{ design.accent }}; letter-spacing: 1pt; }
	table.lines th { border-bottom: 1.5pt solid {{ design.accent }}; }
{% endblock %}
{% block logo %}
<div style="position: absolute; top: 10mm; left: 0; font-size: 14pt; color: {{ design.accent }};">{{ seller.name }}</div>
{{ parent() }}
{% endblock %}
`
const fonts = [
	{ value: 'lato', label: 'Lato' },
	{ value: 'dejavu', label: 'DejaVu Sans' },
]
const positions = [
	{ value: 'right', label: t('faktura', 'Logo on the right') },
	{ value: 'left', label: t('faktura', 'Logo on the left') },
]

const form = ref(null)
const saved = ref('')
const hasLogo = ref(false)
const logoVersion = ref(0)
const busy = ref(false)
const errors = ref({})
const message = ref(null)
const previewUrl = ref('')
const previewLoading = ref(false)

const dirty = computed(() => form.value !== null && JSON.stringify(settings()) !== saved.value)
const logoSrc = computed(() => api.companies.logoUrl(props.companyId) + '?v=' + logoVersion.value)

guardInput(() => dirty.value, () => busy.value)

/** The editable settings, without server-only fields. */
function settings() {
	const { layout, accent, logoPosition, footerText, customTemplate, font, tagline, qrCode, foldMarks } = form.value
	return { layout, accent, logoPosition, footerText: footerText ?? '', customTemplate: customTemplate ?? '', font, tagline: tagline ?? '', qrCode, foldMarks }
}

/** @param {object} data design from the server */
function apply(data) {
	form.value = {
		layout: data.layout,
		accent: data.accent,
		logoPosition: data.logoPosition,
		footerText: data.footerText ?? '',
		customTemplate: data.customTemplate ?? '',
		font: data.font ?? 'lato',
		tagline: data.tagline ?? '',
		qrCode: data.qrCode ?? true,
		foldMarks: data.foldMarks ?? true,
	}
	saved.value = JSON.stringify(settings())
	hasLogo.value = data.hasLogo
}

async function load() {
	form.value = null
	try {
		apply(await api.companies.design(props.companyId))
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
	}
}

let timer = null
/** Re-renders the sample invoice shortly after the last change. */
function schedulePreview() {
	clearTimeout(timer)
	timer = setTimeout(renderPreview, 400)
}

/** Points the preview frame at a freshly rendered sample invoice. */
async function renderPreview() {
	if (!form.value) {
		return
	}
	const data = settings()
	if (data.layout === 'custom' && data.customTemplate.trim() === '') {
		return
	}
	previewLoading.value = true
	if (data.customTemplate === '') {
		delete data.customTemplate
		previewUrl.value = api.companies.designPreviewUrl(props.companyId, { ...data, v: Date.now() }) + '#toolbar=0&view=FitH'
		return
	}
	// A template is too long for the URL: keep it in the session first
	try {
		await api.companies.storeDesignPreview(props.companyId, data)
		errors.value = {}
		previewUrl.value = api.companies.designPreviewUrl(props.companyId, { stored: 1, v: Date.now() }) + '#toolbar=0&view=FitH'
	} catch (e) {
		errors.value = e.fields ?? {}
		previewLoading.value = false
		if (!hasFieldErrors(e)) {
			showError(errorText(e))
		}
	}
}

async function save() {
	busy.value = true
	errors.value = {}
	message.value = null
	try {
		apply(await api.companies.updateDesign(props.companyId, settings()))
		showSuccess(t('faktura', 'Design saved'))
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = { type: 'error', text: errorText(e) }
	} finally {
		busy.value = false
	}
}

async function chooseLogo() {
	let path
	try {
		path = await getFilePickerBuilder(t('faktura', 'Choose logo'))
			.setMultiSelect(false)
			.setMimeTypeFilter(['image/png', 'image/jpeg'])
			.addButton({ label: t('faktura', 'Use as logo'), variant: 'primary', callback: () => {} })
			.build()
			.pick()
	} catch {
		// closed without choosing
		return
	}
	busy.value = true
	try {
		const data = await api.companies.setLogo(props.companyId, path)
		hasLogo.value = data.hasLogo
		logoVersion.value++
		schedulePreview()
	} catch (e) {
		showError(e.fields?.logo ? t('faktura', e.fields.logo) : errorText(e))
	} finally {
		busy.value = false
	}
}

async function removeLogo() {
	busy.value = true
	try {
		hasLogo.value = (await api.companies.removeLogo(props.companyId)).hasLogo
		schedulePreview()
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

watch(() => props.companyId, load, { immediate: true })
watch(() => form.value && JSON.stringify(settings()), (value) => {
	if (value) {
		schedulePreview()
	}
})
onBeforeUnmount(() => clearTimeout(timer))
</script>

<style scoped>
.design {
	margin-top: 40px;
}

.design__link {
	font-weight: bold;
	text-decoration: underline;
}

.design__hint {
	color: var(--color-text-maxcontrast);
}

.design__columns {
	display: flex;
	flex-wrap: wrap;
	gap: 24px;
	margin-top: 12px;
}

.design__form {
	flex: 1 1 280px;
	display: flex;
	flex-direction: column;
	gap: 16px;
	border: none;
	padding: 0;
	margin: 0;
}

.design__label {
	display: block;
	font-weight: bold;
	margin-bottom: 4px;
}

.design__template :deep(textarea) {
	font-family: monospace;
	font-size: 12px;
}

.design__color {
	display: flex;
	align-items: center;
	gap: 8px;
}

.design__color input {
	width: 48px;
	height: 34px;
	padding: 2px;
	cursor: pointer;
}

.design__logo {
	display: block;
	max-width: 200px;
	max-height: 80px;
	margin-bottom: 8px;
	background: var(--color-background-dark);
	padding: 4px;
	border-radius: var(--border-radius);
}

.design__buttons {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.design__preview {
	flex: 1 1 380px;
}

.design__preview-head {
	display: flex;
	align-items: center;
	gap: 8px;
}

.design__preview iframe {
	width: 100%;
	aspect-ratio: 210 / 297;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius);
	background: white;
}
</style>
