<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="members">
		<h3>{{ t('faktura', 'Members') }}</h3>
		<p class="members__hint">
			{{ t('faktura', 'Owners manage the company settings and members. Members work with customers, articles and documents. Read-only users see everything but change nothing.') }}
		</p>
		<NcLoadingIcon v-if="!rows" :size="32" />
		<table v-else v-stack-table class="members__table">
			<tbody>
				<tr v-for="m in rows" :key="m.userId">
					<td>
						<strong>{{ m.displayName }}</strong>
						<span v-if="m.userId === me" class="members__muted"> ({{ t('faktura', 'you') }})</span>
						<div v-if="m.archive" class="members__muted">
							{{ t('faktura', 'Archived PDFs and e-invoices are stored in this user\'s files.') }}
						</div>
					</td>
					<td class="members__role">
						<NcSelect
							v-if="canEdit"
							:inputLabel="t('faktura', 'Role')"
							:options="roleOptions"
							:modelValue="roleOptions.find((r) => r.value === m.role)"
							:clearable="false"
							:disabled="busy"
							@update:modelValue="(r) => setRole(m, r.value)" />
						<span v-else>{{ roleLabel(m.role) }}</span>
					</td>
					<td class="members__actions">
						<NcActions v-if="canEdit || m.userId === me" forceMenu>
							<NcActionButton v-if="canEdit && !m.archive && m.role === 'owner'" closeAfterClick @click="setArchive(m)">
								{{ t('faktura', 'Store new archive files here') }}
							</NcActionButton>
							<NcActionButton closeAfterClick @click="remove(m)">
								{{ m.userId === me ? t('faktura', 'Leave company') : t('faktura', 'Remove from company') }}
							</NcActionButton>
						</NcActions>
					</td>
				</tr>
			</tbody>
		</table>

		<div v-if="canEdit" class="members__add">
			<NcSelect
				v-model="candidate"
				class="members__search"
				:inputLabel="t('faktura', 'Add a Nextcloud user')"
				:options="found"
				:filterable="false"
				:loading="searching"
				label="label"
				@search="search" />
			<NcSelect
				v-model="newRole"
				:inputLabel="t('faktura', 'Role')"
				:options="roleOptions"
				:clearable="false" />
			<NcButton :disabled="!candidate || busy" @click="add">
				{{ t('faktura', 'Add') }}
			</NcButton>
		</div>
	</section>
</template>

<script setup>
import { mdiAccountRemoveOutline, mdiArchiveOutline, mdiExitToApp } from '@mdi/js'
import { getCurrentUser } from '@nextcloud/auth'
import { showError } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { api, errorText } from '../api.js'
import { confirmAction } from '../confirm.js'
import { currentCompany, loadCompanies } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	canEdit: { type: Boolean, default: false },
})

const me = getCurrentUser()?.uid
const roleOptions = [
	{ value: 'owner', label: t('faktura', 'Owner') },
	{ value: 'member', label: t('faktura', 'Member') },
	{ value: 'viewer', label: t('faktura', 'Read only (e.g. tax advisor)') },
]
const rows = ref(null)
const found = ref([])
const candidate = ref(null)
const newRole = ref(roleOptions[1])
const searching = ref(false)
const busy = ref(false)
let timer = null

/** @param {string} role role key */
function roleLabel(role) {
	return roleOptions.find((r) => r.value === role)?.label ?? role
}

/**
 * Runs an API call and shows its error
 *
 * @param {Function} call returns the new member list
 */
async function run(call) {
	busy.value = true
	try {
		rows.value = await call()
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

/** @param {string} query search text */
function search(query) {
	clearTimeout(timer)
	if (query.length < 2) {
		return
	}
	timer = setTimeout(async () => {
		searching.value = true
		try {
			const members = new Set(rows.value.map((m) => m.userId))
			found.value = (await api.members.searchUsers(query)).filter((u) => !members.has(u.id))
		} catch (e) {
			showError(errorText(e))
		} finally {
			searching.value = false
		}
	}, 300)
}

async function add() {
	await run(() => api.members.add(props.companyId, candidate.value.id, newRole.value.value))
	candidate.value = null
}

/**
 * @param {object} member row
 * @param {string} role new role
 */
async function setRole(member, role) {
	await run(() => api.members.setRole(props.companyId, member.userId, role))
	if (member.userId === me) {
		await loadCompanies()
	}
}

/** @param {object} member row */
async function setArchive(member) {
	if (await confirmAction({
		title: t('faktura', 'Move the archive to this member?'),
		subject: { name: member.displayName, details: roleLabel(member.role) },
		lines: [t('faktura', 'New PDFs and e-invoices are stored in the files of this member. Files already archived stay where they are.')],
		action: t('faktura', 'Store new archive files here'),
		icon: mdiArchiveOutline,
	})) {
		run(() => api.members.setArchive(props.companyId, member.userId))
	}
}

/** @param {object} member row */
async function remove(member) {
	const self = member.userId === me
	const question = self
		? {
				title: t('faktura', 'Leave company?'),
				subject: { name: currentCompany.value?.name ?? '', details: roleLabel(member.role) },
				lines: [t('faktura', 'You will no longer see its documents. Only an owner can add you again.')],
				action: t('faktura', 'Leave company'),
				icon: mdiExitToApp,
			}
		: {
				title: t('faktura', 'Remove member?'),
				subject: { name: member.displayName, details: roleLabel(member.role) },
				lines: [t('faktura', 'This member no longer sees the company. Everything entered so far is kept.')],
				action: t('faktura', 'Remove from company'),
				icon: mdiAccountRemoveOutline,
			}
	if (!await confirmAction({ ...question, destructive: true })) {
		return
	}
	await run(async () => {
		await api.members.remove(props.companyId, member.userId)
		return rows.value.filter((m) => m.userId !== member.userId)
	})
	if (self) {
		await loadCompanies()
	}
}

onMounted(() => run(() => api.members.list(props.companyId)))
</script>

<style scoped>
.members {
	margin-top: 32px;
	max-width: 900px;
}

.members h3 {
	margin: 0 0 4px;
}

.members__hint,
.members__muted {
	color: var(--color-text-maxcontrast);
}

.members__table {
	width: 100%;
	border-collapse: collapse;
	margin: 8px 0;
}

.members__table td {
	padding: 8px;
	border-bottom: 1px solid var(--color-border);
	vertical-align: middle;
}

.members__role {
	width: 220px;
}

.members__actions {
	width: 44px;
}

.members__add {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: end;
}

.members__search {
	flex: 1 1 280px;
}
</style>
