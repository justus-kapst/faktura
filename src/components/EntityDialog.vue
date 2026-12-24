<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Large edit dialog for master data (customers, articles): a header that previews
  the entry as it is typed, the form in section cards with a navigation on the side.
  Other attributes (buttons, isForm, @submit, @update:open) go to NcDialog.
-->
<template>
	<NcDialog
		:name="name"
		size="large"
		:dialogClasses="['entity-dialog', 'fk-dialog', { 'entity-dialog--compact': compact }]"
		contentClasses="entity-dialog__content">
		<header class="entity-dialog__hero">
			<span class="entity-dialog__avatar" :class="{ 'entity-dialog__avatar--empty': !preview.title }" aria-hidden="true">
				{{ preview.title ? initials(preview.title) : '+' }}
			</span>
			<div class="entity-dialog__headline">
				<strong class="entity-dialog__title" :class="{ 'entity-dialog__title--empty': !preview.title }">
					{{ preview.title || placeholder }}
				</strong>
				<span v-if="preview.subtitle" class="entity-dialog__subtitle">{{ preview.subtitle }}</span>
			</div>
			<NcCheckboxRadioSwitch
				v-if="archivable"
				:modelValue="!!modelValue.archived"
				type="switch"
				class="entity-dialog__archived"
				@update:modelValue="emit('update:modelValue', { ...modelValue, archived: $event })">
				{{ t('faktura', 'Archived') }}
			</NcCheckboxRadioSwitch>
		</header>
		<NcNoteCard
			v-if="error"
			v-reveal="error"
			type="error"
			class="entity-dialog__error"
			:text="error" />
		<fieldset class="entity-dialog__fields" :disabled="readonly">
			<EntityForm
				class="entity-dialog__form"
				:modelValue="modelValue"
				:fields="fields"
				:errors="errors"
				sectioned
				@update:modelValue="emit('update:modelValue', $event)" />
		</fieldset>
	</NcDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { computed, onMounted } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import EntityForm from './EntityForm.vue'
import { initials } from '../format.js'
import { vReveal } from '../reveal.js'
import { guardInput } from '../unsaved.js'

const props = defineProps({
	name: { type: String, required: true },
	modelValue: { type: Object, required: true },
	fields: { type: Array, required: true },
	errors: { type: Object, default: () => ({}) },
	/** general save error above the form */
	error: { type: String, default: '' },
	/** { title, subtitle } shown in the header */
	preview: { type: Object, required: true },
	/** header text while the name is still empty */
	placeholder: { type: String, default: '' },
	/** shows the archive switch in the header */
	archivable: { type: Boolean, default: false },
	readonly: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue'])

guardInput(() => props.modelValue)

/** Short forms (articles) get a lower dialog */
const compact = computed(() => props.fields.length <= 10)

// Start in the first field rather than on the archive switch; the dialog sets its focus first.
// Someone who is already typing in a field keeps it, or the text ends up in the wrong one.
onMounted(() => setTimeout(() => {
	const form = document.querySelector('.entity-dialog .entity-form__body')
	if (!form?.contains(document.activeElement)) {
		form?.querySelector('input')?.focus()
	}
}, 150))
</script>

<!-- The dialog is teleported to the body, so these rules cannot be scoped -->
<style>
.modal-container:has(.entity-dialog) {
	width: min(1040px, calc(100vw - 32px)) !important;
	max-width: none !important;
	height: min(780px, calc(100vh - 48px)) !important;
	max-height: none !important;
}

.modal-container:has(.entity-dialog--compact) {
	height: min(600px, calc(100vh - 48px)) !important;
}

.entity-dialog {
	height: 100%;
	min-height: 0;
	display: flex;
	flex-direction: column;
}

.entity-dialog .dialog__wrapper {
	flex: 1;
	min-height: 0;
}

.entity-dialog .entity-dialog__content {
	display: flex;
	flex-direction: column;
	min-height: 0;
	height: 100%;
	overflow: hidden;
	padding-bottom: 0;
}

/* only there to disable the fields */
.entity-dialog__fields {
	display: contents;
}

.entity-dialog__hero {
	display: flex;
	align-items: center;
	gap: 14px;
	margin: 4px 0 16px;
	padding: 14px 18px;
	border-radius: var(--border-radius-container, 12px);
	background: linear-gradient(120deg, var(--color-primary-element-light), var(--color-background-dark));
}

.entity-dialog__avatar {
	flex: 0 0 48px;
	display: grid;
	place-items: center;
	width: 48px;
	height: 48px;
	border-radius: 50%;
	background-color: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-size: 1.15em;
	font-weight: 600;
}

.entity-dialog__avatar--empty {
	background-color: var(--color-main-background);
	color: var(--color-text-maxcontrast);
	border: 2px dashed var(--color-border-dark);
}

.entity-dialog__headline {
	flex: 1;
	min-width: 0;
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.entity-dialog__title {
	font-size: 1.25em;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.entity-dialog__title--empty {
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}

.entity-dialog__subtitle {
	color: var(--color-text-maxcontrast);
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.entity-dialog__error {
	margin: 0 0 12px !important;
}

.entity-dialog__form {
	flex: 1;
	min-height: 0;
}
</style>
