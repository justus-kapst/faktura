<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<!--
  Expense category. The list shows every name in full, with the field of the
  tax form below it. Attributes (disabled, class) go to the select.
-->
<template>
	<NcSelect
		class="category-select"
		:inputLabel="t('faktura', 'Category')"
		:options="options"
		label="label"
		:filterBy="matches"
		:reduce="(c) => c.key"
		:clearable="false">
		<template #option="category">
			<span class="category-select__option">
				{{ category.label }}
				<small v-if="category.formField && category.formField !== category.label" class="category-select__field">{{ category.formField }}</small>
			</span>
		</template>
		<template #selected-option="category">
			<span class="category-select__chosen" :title="category.label">{{ category.label }}</span>
		</template>
	</NcSelect>
</template>

<script setup>
import { t } from '@nextcloud/l10n'
import NcSelect from '@nextcloud/vue/components/NcSelect'

defineProps({
	/** from api.expenses.categories() */
	options: { type: Array, required: true },
})

/**
 * @param {object} category option
 * @param {string} label its name
 * @param {string} search typed text
 */
function matches(category, label, search) {
	return `${label ?? ''} ${category.formField ?? ''}`.toLowerCase().includes(search.toLowerCase())
}
</script>

<style scoped>
/* As wide as its column, not at least 260px */
.category-select.v-select.select {
	min-width: 0;
}

/* The list is attached to the body, so the lines are styled themselves */
.category-select__option {
	display: block;
	white-space: normal;
	overflow-wrap: anywhere;
	line-height: 1.3;
	padding-block: 4px;
}

.category-select__field {
	display: block;
	color: var(--color-text-maxcontrast);
}

.category-select__chosen {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}
</style>
