<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<section class="banksync">
		<h3>{{ t('faktura', 'Bank sync') }}</h3>
		<p class="banksync__hint">
			{{ t('faktura', 'Faktura fetches the booked transactions of your bank accounts once a day and books payments that clearly belong to an open invoice. Everything else waits under Bank for you. The CSV and CAMT import keeps working alongside.') }}
		</p>
		<p class="banksync__hint">
			{{ t('faktura', 'The bank access goes through Enable Banking, a licensed account information service under PSD2. You need your own (free) Enable Banking application.') }}
		</p>
		<details class="banksync__guide" :open="guideOpen">
			<summary>{{ t('faktura', 'Guide: connect Enable Banking step by step') }}</summary>
			<ol>
				<li v-for="(step, i) in guideSteps" :key="i">
					{{ step }}
				</li>
			</ol>
			<p>
				<a :href="docsUrl" target="_blank" rel="noopener noreferrer">{{ t('faktura', 'Detailed guide (opens GitHub)') }} ↗</a>
			</p>
		</details>
		<NcNoteCard type="warning">
			<p>{{ t('faktura', 'Without a contract an Enable Banking application runs in "restricted mode": it can only read the accounts you linked to it yourself in the Enable Banking control panel. Enable Banking describes this mode as meant for evaluation and individual, non-commercial use. Whether using it for a business account is allowed is not clear; check the Enable Banking terms or ask them.') }}</p>
		</NcNoteCard>

		<NcLoadingIcon v-if="!data && !loadError" :size="32" />
		<NcNoteCard v-else-if="loadError" type="error" :text="loadError" />
		<template v-else>
			<NcNoteCard v-if="!canEdit" type="info" :text="t('faktura', 'Only owners can change the bank sync settings and connect banks.')" />
			<template v-else>
				<h4>{{ t('faktura', 'Settings') }}</h4>
				<fieldset class="banksync__form" :disabled="busy">
					<EntityForm v-model="form" :fields="fields" :errors="errors" />
					<div class="banksync__key">
						<label class="banksync__label" for="banksync-key">{{ t('faktura', 'Private key of the application (.pem)') }}</label>
						<p class="banksync__muted">
							<template v-if="data.hasKey && !replaceKey">
								{{ t('faktura', 'A key is stored (encrypted). It is never shown again.') }}
							</template>
							<template v-else>
								{{ t('faktura', 'The key file you downloaded when you registered the application at Enable Banking. It is stored encrypted and never sent back to the browser.') }}
							</template>
						</p>
						<template v-if="!data.hasKey || replaceKey">
							<input
								id="banksync-key"
								type="file"
								accept=".pem,.key,application/x-pem-file,text/plain"
								@change="onKeyFile">
							<p v-if="keyName" class="banksync__muted">
								{{ t('faktura', 'Selected: {file}', { file: keyName }) }}
							</p>
						</template>
						<div v-else class="banksync__row">
							<NcButton variant="tertiary" @click="replaceKey = true">
								{{ t('faktura', 'Replace key') }}
							</NcButton>
							<NcButton variant="tertiary" @click="removeKey">
								{{ t('faktura', 'Remove key') }}
							</NcButton>
						</div>
						<p v-if="errors.privateKey" class="banksync__error">
							{{ t('faktura', errors.privateKey) }}
						</p>
					</div>
					<div class="banksync__redirect">
						<span class="banksync__label">{{ t('faktura', 'Redirect URL') }}</span>
						<p class="banksync__muted">
							{{ t('faktura', 'Enter this address under "Redirect URLs" of your application in the Enable Banking control panel. The bank sends you back to it after the login.') }}
						</p>
						<div class="banksync__row">
							<code class="banksync__code">{{ data.redirectUrl }}</code>
							<NcButton variant="tertiary" @click="copy(data.redirectUrl)">
								{{ t('faktura', 'Copy') }}
							</NcButton>
						</div>
					</div>
					<div class="banksync__row">
						<NcButton variant="primary" @click="save()">
							{{ t('faktura', 'Save bank sync settings') }}
						</NcButton>
						<NcButton :disabled="!data.hasKey || !data.settings.applicationId" @click="test">
							{{ t('faktura', 'Check access to Enable Banking') }}
						</NcButton>
					</div>
				</fieldset>
				<NcNoteCard v-if="message" :type="message.type">
					<p>{{ message.text }}</p>
					<p v-if="message.detail" class="banksync__muted">
						{{ message.detail }}
					</p>
				</NcNoteCard>
			</template>

			<h4>{{ t('faktura', 'Connected banks') }}</h4>
			<p v-if="!data.settings.enabled" class="banksync__muted">
				{{ t('faktura', 'The bank sync is off. Turn it on and save to connect a bank.') }}
			</p>
			<div v-if="canEdit && data.settings.enabled" class="banksync__row">
				<NcButton @click="connecting = true">
					<template #icon>
						<NcIconSvgWrapper :path="mdiBankPlus" />
					</template>
					{{ t('faktura', 'Connect a bank') }}
				</NcButton>
			</div>
			<p v-if="!data.connections.length" class="banksync__muted">
				{{ t('faktura', 'No bank connected yet.') }}
			</p>
			<ul v-else class="banksync__list">
				<li v-for="c in data.connections" :key="c.id" class="banksync__connection">
					<NcIconSvgWrapper class="banksync__icon" :path="mdiBankOutline" />
					<div class="banksync__body">
						<div class="banksync__title">
							<strong>{{ c.institution }}</strong>
							<span class="banksync__badge" :class="'banksync__badge--' + connectionState(c).type">{{ connectionState(c).text }}</span>
							<span v-if="c.running || busyId === c.id" class="banksync__badge">{{ t('faktura', 'fetching') }}</span>
						</div>
						<div v-if="c.lastError" class="banksync__error">
							{{ errorHint(c.lastResult?.errorKind) }}
							<span class="banksync__muted">({{ c.lastError }})</span>
						</div>
						<div v-else-if="c.lastSyncAt" class="banksync__muted">
							{{ t('faktura', 'Last fetch {time}: {result}', { time: formatTime(c.lastSyncAt), result: resultSummary(c.lastResult) }) }}
						</div>
						<table v-if="c.accounts.length" v-stack-table class="banksync__accounts">
							<tbody>
								<tr v-for="a in c.accounts" :key="a.uid">
									<td>
										{{ a.name || t('faktura', 'Account') }}
										<div class="banksync__muted">
											{{ a.iban || '' }}
										</div>
									</td>
									<td class="banksync__target">
										<NcSelect
											:modelValue="targetOption(a)"
											:options="targetOptions"
											:inputLabel="t('faktura', 'Book into')"
											:disabled="!canEdit"
											:clearable="false"
											@update:modelValue="(o) => assign(c, a, o)" />
									</td>
								</tr>
							</tbody>
						</table>
					</div>
					<div class="banksync__actions">
						<NcButton
							v-if="c.status === 'active'"
							:disabled="busyId !== null || c.running || !data.settings.enabled"
							@click="syncNow(c)">
							{{ t('faktura', 'Fetch now') }}
						</NcButton>
						<NcButton
							v-if="canEdit && c.status !== 'pending' && (c.status !== 'active' || c.expiresSoon)"
							variant="primary"
							:disabled="!data.settings.enabled"
							@click="reconnect(c)">
							{{ t('faktura', 'Connect again') }}
						</NcButton>
						<NcActions v-if="canEdit" forceMenu>
							<NcActionButton v-if="c.status === 'active' && !c.expiresSoon" @click="reconnect(c)">
								{{ t('faktura', 'Renew access') }}
							</NcActionButton>
							<NcActionButton closeAfterClick @click="remove(c)">
								{{ t('faktura', 'Disconnect') }}
							</NcActionButton>
						</NcActions>
					</div>
				</li>
			</ul>
		</template>
		<ConnectBankDialog
			v-if="connecting"
			:companyId="companyId"
			:countries="data.countries"
			:defaultCountry="defaultCountry"
			@close="connecting = false" />
	</section>
</template>

<script setup>
import { mdiBankOutline, mdiBankPlus, mdiLinkOff, mdiTrashCanOutline } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import EntityForm from '../components/EntityForm.vue'
import ConnectBankDialog from './ConnectBankDialog.vue'
import { api, errorText, hasFieldErrors } from '../api.js'
import { confirmAction } from '../confirm.js'
import { connectionState, errorHint, resultSummary, settingsFields } from './banksync.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	/** owners change the settings and connect banks */
	canEdit: { type: Boolean, default: false },
	/** country of the company, preselected when connecting */
	defaultCountry: { type: String, default: 'DE' },
})

const data = ref(null)
const loadError = ref('')
const form = ref({})
const errors = ref({})
const message = ref(null)
const busy = ref(false)
const busyId = ref(null)
const replaceKey = ref(false)
const keyPem = ref('')
const keyName = ref('')
const connecting = ref(false)
const bankAccounts = ref([])
/** open while nothing is set up yet */
const guideOpen = computed(() => !!data.value && !data.value.hasKey && !data.value.connections.length)

const fields = settingsFields()

const docsUrl = 'https://github.com/k-fischer/faktura/blob/main/docs/bank-sync.md'
const guideSteps = [
	t('faktura', 'Sign up at enablebanking.com and open Control Panel → API applications → "Register new application". Choose the environment "Production", not "Sandbox" (a sandbox only knows test banks).'),
	t('faktura', 'Let the browser generate the key. It downloads the file <application ID>.pem; keep it safe. Best do this on a computer; on a phone look for the file in the downloads folder.'),
	t('faktura', 'Enter the redirect URL shown below under "Redirect URLs" of the application, exactly as shown (use "Copy").'),
	t('faktura', 'Click "Activate by linking accounts" and log in at your bank. Choose the country by the first two letters of the IBAN (DE… → Germany, even if the bank, like N26, is also listed under Austria) and the usage type "business" for a business account or "personal" for a private one. Confirm in your banking app.'),
	t('faktura', 'Here: enter the application ID, upload the .pem file, turn on the bank sync, save and click "Check access to Enable Banking".'),
	t('faktura', 'Click "Connect a bank" with the same country and kind of account, log in at the bank and then choose under "Book into" the Faktura bank account the transactions go to.'),
]

const targetOptions = computed(() => [
	{ value: null, label: t('faktura', 'Do not fetch') },
	...bankAccounts.value.filter((b) => !b.archived).map((b) => ({ value: b.id, label: b.iban ? `${b.name} (${b.iban})` : b.name })),
	{ value: 'new', label: t('faktura', 'New bank account in Faktura') },
])

onMounted(load)

/** Loads settings, connections and own bank accounts */
async function load() {
	try {
		const [view, accounts] = await Promise.all([api.bankSync.get(props.companyId), api.bank.accounts(props.companyId)])
		bankAccounts.value = accounts
		show(view)
	} catch (e) {
		loadError.value = errorText(e)
	}
}

/** @param {object} view settings and connections from the server */
function show(view) {
	data.value = view
	form.value = { ...view.settings }
}

/**
 * @param {number} seconds unix time
 * @return {string}
 */
function formatTime(seconds) {
	return new Date(seconds * 1000).toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' })
}

/** @param {Event} event change of the file input */
async function onKeyFile(event) {
	const file = event.target.files?.[0]
	keyPem.value = file ? await file.text() : ''
	keyName.value = file ? file.name : ''
}

/** @param {string} text text to copy */
async function copy(text) {
	try {
		await navigator.clipboard.writeText(text)
		showSuccess(t('faktura', 'Copied'))
	} catch {
		showError(t('faktura', 'Copying failed, please select the address by hand.'))
	}
}

async function save(extra = {}) {
	busy.value = true
	errors.value = {}
	message.value = null
	try {
		const payload = { ...form.value, ...extra }
		if (keyPem.value) {
			payload.privateKey = keyPem.value
		}
		show(await api.bankSync.save(props.companyId, payload))
		keyPem.value = ''
		keyName.value = ''
		replaceKey.value = false
		showSuccess(t('faktura', 'Bank sync settings saved'))
	} catch (e) {
		errors.value = e.fields ?? {}
		message.value = { type: 'error', text: hasFieldErrors(e) ? t('faktura', 'Please check the highlighted fields.') : errorText(e) }
	} finally {
		busy.value = false
	}
}

async function removeKey() {
	if (!await confirmAction({
		title: t('faktura', 'Remove the stored key?'),
		lines: [t('faktura', 'The bank sync stops until a key is uploaded again.')],
		action: t('faktura', 'Remove key'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return
	}
	form.value.enabled = false
	await save({ removeKey: true })
}

async function test() {
	busy.value = true
	message.value = null
	try {
		const result = await api.bankSync.test(props.companyId)
		if (!result.ok) {
			message.value = { type: 'error', text: errorHint(result.kind), detail: result.error }
		} else {
			const details = [
				t('faktura', 'Application: {name}', { name: result.name }),
				result.environment ? t('faktura', 'Environment: {environment}', { environment: result.environment }) : '',
				result.active === false ? t('faktura', 'The application is not active yet: link your accounts in the Enable Banking control panel.') : '',
			].filter(Boolean).join(' · ')
			message.value = result.redirectRegistered
				? { type: 'success', text: t('faktura', 'Enable Banking accepted the key.'), detail: details }
				: { type: 'warning', text: t('faktura', 'Enable Banking accepted the key, but the redirect URL above is not registered for the application.'), detail: details }
		}
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
	} finally {
		busy.value = false
	}
}

/**
 * @param {object} account remote account
 * @return {object} selected option
 */
function targetOption(account) {
	return targetOptions.value.find((o) => o.value === account.bankAccountId) ?? targetOptions.value[0]
}

/**
 * @param {object} c connection
 * @param {object} account remote account
 * @param {object} option chosen target
 */
async function assign(c, account, option) {
	try {
		const fresh = await api.bankSync.assign(props.companyId, c.id, [{ uid: account.uid, bankAccountId: option?.value ?? null }])
		replace(fresh)
		if (option?.value === 'new') {
			bankAccounts.value = await api.bank.accounts(props.companyId)
		}
	} catch (e) {
		showError(errorText(e))
	}
}

/** @param {object} fresh connection from the server */
function replace(fresh) {
	const i = data.value.connections.findIndex((c) => c.id === fresh.id)
	if (i >= 0) {
		data.value.connections[i] = fresh
	}
}

/** @param {object} c connection */
async function syncNow(c) {
	busyId.value = c.id
	try {
		show(await api.bankSync.sync(props.companyId, c.id))
		const fresh = data.value.connections.find((x) => x.id === c.id)
		if (fresh?.lastError) {
			showError(errorHint(fresh.lastResult?.errorKind))
		} else if (fresh) {
			showSuccess(resultSummary(fresh.lastResult))
		}
	} catch (e) {
		showError(errorText(e))
	} finally {
		busyId.value = null
	}
}

/** @param {object} c connection */
async function reconnect(c) {
	try {
		const { url } = await api.bankSync.reconnect(props.companyId, c.id)
		window.location.href = url
	} catch (e) {
		showError(errorText(e))
	}
}

/** @param {object} c connection */
async function remove(c) {
	if (!await confirmAction({
		title: t('faktura', 'Disconnect the bank?'),
		subject: { name: c.institution },
		lines: [t('faktura', 'No new transactions arrive from it. Transactions and payments already imported are kept.')],
		action: t('faktura', 'Disconnect'),
		icon: mdiLinkOff,
		destructive: true,
	})) {
		return
	}
	try {
		await api.bankSync.remove(props.companyId, c.id)
		data.value.connections = data.value.connections.filter((x) => x.id !== c.id)
	} catch (e) {
		showError(errorText(e))
	}
}
</script>

<style scoped>
.banksync__hint,
.banksync__muted {
	color: var(--color-text-maxcontrast);
}

.banksync__hint {
	margin-bottom: 12px;
	max-width: 900px;
}

.banksync__guide {
	max-width: 900px;
	margin-bottom: 12px;
	padding: 8px 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.banksync__guide summary {
	cursor: pointer;
	font-weight: 600;
}

.banksync__guide ol {
	margin: 8px 0 0;
	padding-inline-start: 24px;
	list-style: decimal;
}

.banksync__guide li {
	margin-bottom: 6px;
	overflow-wrap: anywhere;
}

.banksync h4 {
	margin-top: 24px;
}

.banksync__form {
	max-width: 900px;
}

.banksync__key,
.banksync__redirect {
	margin: 16px 0;
}

.banksync__label {
	font-weight: 600;
}

.banksync__row {
	display: flex;
	gap: 8px;
	align-items: center;
	flex-wrap: wrap;
	margin: 8px 0;
}

.banksync__code {
	padding: 4px 8px;
	border-radius: var(--border-radius);
	background: var(--color-background-dark);
	word-break: break-all;
}

.banksync__error {
	color: var(--color-error-text);
}

.banksync__list {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 1000px;
}

.banksync__connection {
	display: flex;
	gap: 12px;
	align-items: flex-start;
	padding: 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.banksync__icon {
	flex: 0 0 auto;
	margin-top: 2px;
}

.banksync__body {
	flex: 1 1 auto;
	min-width: 0;
}

.banksync__title {
	display: flex;
	gap: 8px;
	align-items: center;
	flex-wrap: wrap;
}

.banksync__badge {
	font-size: .85em;
	padding: 0 8px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
}

.banksync__badge--success {
	background: var(--color-success);
	color: var(--color-primary-element-text);
}

.banksync__badge--warning {
	background: var(--color-warning);
	color: var(--color-primary-element-text);
}

.banksync__badge--error {
	background: var(--color-error);
	color: var(--color-primary-element-text);
}

.banksync__accounts {
	margin-top: 8px;
	width: 100%;
	border-collapse: collapse;
}

.banksync__accounts td {
	padding: 4px 8px 4px 0;
	border-top: 1px solid var(--color-border);
	vertical-align: middle;
}

.banksync__target {
	width: 50%;
}

.banksync__actions {
	display: flex;
	gap: 4px;
	align-items: center;
	flex-wrap: wrap;
}
</style>
