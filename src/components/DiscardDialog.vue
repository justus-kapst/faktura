<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!-- Asks before a dialog with input is closed. Escape and "X" keep the input. -->
<template>
	<ConfirmDialog
		:name="t('faktura', 'Discard what was entered?')"
		:buttons="[
			{ label: t('faktura', 'Discard'), variant: 'tertiary', callback: () => { $emit('discard') } },
			{ label: t('faktura', 'Continue editing'), variant: 'primary', callback: () => { $emit('keep') } },
		]"
		@update:open="(open) => { if (!open) $emit('keep') }">
		<p>{{ t('faktura', 'Nothing has been recorded yet.') }}</p>
	</ConfirmDialog>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import ConfirmDialog from './ConfirmDialog.vue'

defineEmits(['discard', 'keep'])
</script>
