<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Common frame for all dialogs of the app: left-aligned title, generous padding,
  buttons in their own row. Attributes (buttons, isForm, @update:open, ...) go to
  NcDialog. Give "Cancel"/"Close" variant 'tertiary' so the actual choice stands out.
  A dialog in which something can be entered passes it as "input", so that it is
  not lost with the back button of the browser (see unsaved.js).

  Helper classes for the content:
    .fk-dialog__intro  muted lead text below the title
    .fk-dialog__panel  tinted box that groups related fields or facts
    .fk-dialog__facts  list of consequences (inside a panel look)
    .fk-dialog__empty  centred empty state
-->
<template>
	<NcDialog
		:name="name"
		:size="size === 'large' ? 'large' : 'normal'"
		:dialogClasses="['fk-dialog', 'fk-dialog--' + size, dialogClass]"
		:contentClasses="['fk-dialog__content', contentClass]">
		<slot />
		<template v-if="$slots.actions" #actions>
			<slot name="actions" />
		</template>
	</NcDialog>
</template>

<script setup>
import NcDialog from '@nextcloud/vue/components/NcDialog'
import { guardInput } from '../unsaved.js'

const props = defineProps({
	name: { type: String, required: true },
	/** small (confirmations), normal (forms) or large (tables, many fields) */
	size: { type: String, default: 'normal' },
	dialogClass: { type: [String, Array, Object], default: '' },
	contentClass: { type: [String, Array, Object], default: '' },
	/** what was entered so far, or whether there is anything; null while it is loading */
	input: { type: null, default: null },
	/** saving right now; leaving waits for the result */
	busy: { type: Boolean, default: false },
})

guardInput(() => props.input, () => props.busy)
</script>

<style>
.modal-container:has(.fk-dialog--small) {
	width: min(600px, calc(100vw - 32px)) !important;
	max-width: none !important;
}

.modal-container:has(.fk-dialog--normal) {
	width: min(720px, calc(100vw - 32px)) !important;
	max-width: none !important;
}

.modal-container:has(.fk-dialog--large) {
	width: min(1040px, calc(100vw - 32px)) !important;
	max-width: none !important;
}

.modal-container:has(.fk-dialog) .modal-container__content {
	padding: 22px 28px 10px;
}

.modal-container:has(.fk-dialog) .dialog__name {
	text-align: start;
	margin-inline: 0 40px;
	margin-block-end: 6px;
	font-weight: 600;
}

.fk-dialog .fk-dialog__content {
	padding-inline-end: 0;
	line-height: 1.55;
}

.fk-dialog .fk-dialog__content > p + p {
	margin-top: 10px;
}

.fk-dialog__intro {
	margin-bottom: 16px;
	color: var(--color-text-maxcontrast);
}

.fk-dialog__panel,
.fk-dialog__facts {
	margin: 14px 0 4px;
	padding: 14px 16px;
	border-radius: var(--border-radius-container, 12px);
	background-color: var(--color-background-hover);
}

.fk-dialog__facts {
	display: flex;
	flex-direction: column;
	gap: 8px;
	list-style: none;
}

.fk-dialog__facts li {
	position: relative;
	padding-inline-start: 22px;
}

.fk-dialog__facts li::before {
	content: '';
	position: absolute;
	inset-inline-start: 4px;
	top: 0.6em;
	width: 7px;
	height: 7px;
	border-radius: 50%;
	background-color: var(--color-primary-element);
}

.fk-dialog__empty {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 12px;
	padding: 28px 16px;
	border: 2px dashed var(--color-border);
	border-radius: var(--border-radius-container, 12px);
	color: var(--color-text-maxcontrast);
	text-align: center;
}

.fk-dialog .muted {
	color: var(--color-text-maxcontrast);
}

.fk-dialog .dialog__actions {
	gap: 10px;
	margin-block: 20px 8px !important;
	padding-inline: 0 !important;
}
</style>
