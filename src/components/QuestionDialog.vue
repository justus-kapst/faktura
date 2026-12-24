<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Question before a single action, opened with confirmAction() (confirm.js):
  what it is about (name, details, amount) as an entry like in the lists,
  below it what happens. Destructive actions have a red button.
-->
<template>
	<AppDialog
		:name="title"
		size="small"
		dialogClass="fk-question"
		:buttons="buttons"
		@update:open="(open) => { if (!open) answer(false) }">
		<div v-if="subject" class="fk-question__subject">
			<div class="fk-question__what">
				<strong>{{ subject.name }}</strong>
				<span v-if="subject.details" class="fk-question__details">{{ subject.details }}</span>
			</div>
			<span v-if="subject.amount" class="fk-question__amount">{{ subject.amount }}</span>
		</div>
		<p v-for="line in lines" :key="line">
			{{ line }}
		</p>
		<p v-if="link">
			<a
				:href="link.href"
				target="_blank"
				rel="noopener"
				class="fk-question__link">{{ link.label }} ↗</a>
		</p>
	</AppDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import { onBeforeUnmount } from 'vue'
import AppDialog from './AppDialog.vue'
import { addDialogGuard } from '../store.js'

const props = defineProps({
	/** the question */
	title: { type: String, required: true },
	/** what it is about: { name, details?, amount? } */
	subject: { type: Object, default: null },
	/** what happens, one paragraph per entry */
	lines: { type: Array, default: () => [] },
	/** something to look at before answering: { href, label } */
	link: { type: Object, default: null },
	/** label of the confirming button */
	action: { type: String, required: true },
	/** path of the icon on the confirming button (@mdi/js) */
	icon: { type: String, default: '' },
	/** deletes, revokes or cancels something */
	destructive: { type: Boolean, default: false },
})

/** "close": the answer, true or false */
const emit = defineEmits(['close'])

const buttons = [
	{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => answer(false) },
	{
		label: props.action,
		variant: props.destructive ? 'error' : 'primary',
		icon: props.icon ? `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="${props.icon}" /></svg>` : undefined,
		callback: () => answer(true),
	},
]
let answered = false

/** @param {boolean} yes the first answer counts; closing the dialog follows every button */
function answer(yes) {
	if (!answered) {
		answered = true
		emit('close', yes)
	}
}

// Whoever leaves the view with the question open does not want it. The question
// whether to leave is not affected: it opens after the others have been asked
onBeforeUnmount(addDialogGuard(async () => {
	answer(false)
	return true
}))
</script>

<style>
.modal-container:has(.fk-question) {
	width: min(520px, calc(100vw - 32px)) !important;
}

.fk-question__subject {
	display: flex;
	flex-wrap: wrap;
	align-items: baseline;
	justify-content: space-between;
	gap: 4px 24px;
	margin: 10px 0 16px;
	padding: 14px 16px;
	border-radius: var(--border-radius-container, 12px);
	background-color: var(--color-background-hover);
}

.fk-question__what {
	flex: 1 1 200px;
	min-width: 0;
	overflow-wrap: anywhere;
}

.fk-question__details {
	display: block;
	color: var(--color-text-maxcontrast);
}

.fk-question__link {
	text-decoration: underline;
}

.fk-question__amount {
	font-size: 1.2em;
	font-weight: 600;
	font-variant-numeric: tabular-nums;
	white-space: nowrap;
}

/* The red of Nextcloud's buttons is a pale one; here it has to stand out */
.fk-question .dialog__actions .button-vue--error {
	border-color: transparent;
	background-color: var(--color-element-error, var(--color-error));
	color: var(--color-main-background);
}

.fk-question .dialog__actions .button-vue--error:hover:not(:disabled) {
	background-color: color-mix(in srgb, var(--color-element-error, var(--color-error)) 85%, var(--color-main-text));
}

/* Phones: a card as high as its content instead of the whole screen,
   buttons over the whole width, the action above "Cancel" */
@media (max-width: 700px) {
	.modal-container.modal-container:has(.fk-question) {
		position: relative;
		top: auto;
		height: auto;
		max-height: calc(100dvh - 32px);
		border-radius: var(--border-radius-container-large, 16px);
	}

	.modal-container:has(.fk-question) .modal-container__content {
		padding: 18px 20px 8px;
	}

	.fk-question .dialog__actions {
		flex-direction: column-reverse;
		align-items: stretch;
		gap: 12px;
	}

	.fk-question .dialog__actions .button-vue {
		width: 100%;
		min-height: 44px;
	}
}
</style>
