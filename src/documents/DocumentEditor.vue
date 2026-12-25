<!--
  - SPDX-FileCopyrightText: 2026 Klaus Fischer
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

<template>
	<div class="editor">
		<EditorBar
			:backLabel="backLabel || (isTemplate ? t('faktura', 'Recurring invoices') : t('faktura', 'Back'))"
			:title="barTitle"
			:status="doc && !isTemplate ? statusLabel(doc.status) : ''"
			:statusClass="doc?.status === 'final' ? 'final' : ''"
			:saveState="doc && editable ? saveState : ''"
			@back="$emit('close')">
			<template v-if="doc && editable">
				<NcButton variant="tertiary" :disabled="busy" @click="preview">
					<template #icon>
						<NcIconSvgWrapper :path="mdiFilePdfBox" />
					</template>
					{{ t('faktura', 'Preview PDF') }}
				</NcButton>
				<NcButton
					class="editor__save"
					:disabled="busy || !dirty"
					:title="t('faktura', 'Changes are saved automatically. Ctrl+S saves now.')"
					@click="save()">
					{{ t('faktura', 'Save') }}
				</NcButton>
				<NcButton
					v-if="!paper && !isTemplate"
					variant="primary"
					:disabled="busy"
					@click="checkAndConfirm">
					{{ t('faktura', 'Finalize') }}
				</NcButton>
				<template v-else-if="paper">
					<NcButton :disabled="busy" @click="setStatus('sent')">
						{{ t('faktura', 'Mark as sent') }}
					</NcButton>
					<NcButton :disabled="busy" @click="downloadQuote">
						{{ t('faktura', 'Download PDF') }}
					</NcButton>
					<NcButton variant="primary" :disabled="busy" @click="openSendMail">
						{{ t('faktura', 'Send by e-mail') }}
					</NcButton>
				</template>
			</template>
			<NcActions v-if="doc && !isTemplate && !isViewer" forceMenu>
				<NcActionButton v-if="doc.type === 'invoice' && doc.status === 'final'" :disabled="busy" @click="derive('credit_note')">
					{{ t('faktura', 'Create correction') }}
				</NcActionButton>
				<NcActionButton
					v-for="type in nextTypes"
					:key="type"
					:disabled="busy"
					@click="derive(type)">
					{{ deriveLabel(type) }}
				</NcActionButton>
				<NcActionButton v-if="canAskDownPayment" :disabled="busy" @click="openDownPayment">
					{{ t('faktura', 'Create down payment invoice') }}
				</NcActionButton>
				<NcActionButton v-if="doc.type !== 'credit_note' && !doc.prepayment" :disabled="busy" @click="copy">
					{{ t('faktura', 'Copy to a new draft') }}
				</NcActionButton>
				<NcActionButton v-if="['invoice', 'quote'].includes(doc.type) && !doc.prepayment" @click="repeat = true">
					{{ t('faktura', 'Repeat (recurring invoice)') }}
				</NcActionButton>
				<NcActionButton v-if="editable" @click="remove">
					{{ t('faktura', 'Delete draft') }}
				</NcActionButton>
			</NcActions>
		</EditorBar>
		<div v-if="!doc && loadError" class="editor__content">
			<NcNoteCard type="error" :text="loadError" />
		</div>
		<NcLoadingIcon v-else-if="!doc" :size="32" class="editor__loading" />
		<div v-else class="editor__content">
			<span v-if="conflict" ref="conflictNote" />
			<NcNoteCard v-if="conflict === 'gone'" type="warning" :text="t('faktura', 'This draft does not exist any more. It may have been deleted by someone else or in another window.')" />
			<NcNoteCard v-else-if="conflict" type="warning">
				<p>{{ t('faktura', 'This draft was changed in the meantime, by someone else or in another window. So that those changes are not overwritten, nothing is saved here any more. Loading the current version discards what was entered here since the last save.') }}</p>
				<div class="editor__fix">
					<NcButton @click="load">
						{{ t('faktura', 'Load the current version') }}
					</NcButton>
				</div>
			</NcNoteCard>
			<NcNoteCard v-if="message" v-reveal="message.background ? null : message" :type="message.type">
				<p>{{ message.text }}</p>
				<div v-if="message.fix" class="editor__fix">
					<NcButton v-if="message.fix.company" @click="fixCompany">
						{{ t('faktura', 'Complete company data') }}
					</NcButton>
					<NcButton v-if="message.fix.smallBusiness" @click="keepWithoutVat">
						{{ t('faktura', 'May still be without VAT') }}
					</NcButton>
					<NcButton v-if="message.fix.customer && form.customerId" @click="openCustomerEdit">
						{{ t('faktura', 'Complete customer data') }}
					</NcButton>
				</div>
				<div v-if="message.retry" class="editor__fix">
					<NcButton :disabled="busy" @click="message.retry">
						{{ t('faktura', 'Try again') }}
					</NcButton>
				</div>
			</NcNoteCard>
			<NcNoteCard
				v-if="isTemplate"
				type="info"
				:text="t('faktura', 'Changes apply to invoices created from now on. Placeholders: {month}, {quarter}, {year}, {period}.', {}, undefined, { escape: false })" />
			<NcNoteCard v-if="editable && openDownPayments.length" type="warning">
				<p v-for="d in openDownPayments" :key="d.id">
					{{ t('faktura', 'Down payment invoice {number} is not deducted here:', { number: d.number }) }}
					{{ d.reason ? t('faktura', d.reason) : t('faktura', 'It was paid after this draft was created. Delete the draft and create the invoice again from the order.') }}
					<a href="#" @click.prevent="$emit('open', d.id, 'invoice')">{{ t('faktura', 'Open') }}</a>
				</p>
			</NcNoteCard>
			<div v-if="viewMode" class="docview">
				<div class="docview__paper">
					<!-- key: loads the PDF once it is stored -->
					<iframe
						:key="doc.pdfFileId"
						:src="api.documents.pdfUrl(companyId, doc.id) + '#view=FitH&navpanes=0'"
						:title="t('faktura', 'PDF of {number}', { number: doc.number ?? '' })"
						class="docview__pdf" />
				</div>
				<aside class="docview__side">
					<div class="docview__summary">
						<strong v-if="doc.type === 'invoice'" class="docview__amount">
							{{ openCentsOf(doc) > 0
								? t('faktura', '{amount} open', { amount: money(openCentsOf(doc)) })
								: money(doc.grossTotal) }}
						</strong>
						<strong v-else-if="doc.type !== 'delivery_note'" class="docview__amount">{{ money(doc.grossTotal) }}</strong>
						<span class="badge" :class="'badge--' + rowStatus.key">{{ rowStatus.label }}</span>
						<span class="docview__customer">{{ customerName }}</span>
						<span v-if="madeFrom" class="docview__customer">
							{{ t('faktura', 'Created from') }}
							<a href="#" @click.prevent="$emit('open', madeFrom.id, madeFrom.type)">{{ madeFrom.number ?? typeLabel(madeFrom.type) }}</a>
						</span>
					</div>
					<div class="docview__actions">
						<NcButton
							v-if="!isViewer && (doc.status === 'final' || paper)"
							:variant="doc.sentAt ? 'secondary' : 'primary'"
							:disabled="busy"
							@click="openSendMail">
							<template #icon>
								<NcIconSvgWrapper :path="mdiEmailOutline" />
							</template>
							{{ doc.sentAt ? t('faktura', 'Send again') : t('faktura', 'Send by e-mail') }}
						</NcButton>
						<NcButton :href="api.documents.pdfUrl(companyId, doc.id, true)">
							<template #icon>
								<NcIconSvgWrapper :path="mdiDownload" />
							</template>
							{{ t('faktura', 'Download PDF') }}
						</NcButton>
						<template v-if="!isViewer && paper">
							<NcButton variant="primary" :disabled="busy" @click="derive('invoice')">
								{{ doc.type === 'quote' ? t('faktura', 'Accept and create invoice') : t('faktura', 'Create invoice') }}
							</NcButton>
							<NcButton v-if="doc.type === 'quote' && doc.status === 'sent'" :disabled="busy" @click="setStatus('rejected')">
								{{ t('faktura', 'Mark as rejected') }}
							</NcButton>
						</template>
					</div>
					<ol class="timeline" :aria-label="t('faktura', 'History')">
						<li v-for="step in timeline" :key="step.key" :class="{ 'timeline--done': step.at }">
							<span>{{ step.label }}</span>
							<span v-if="step.at" class="timeline__when">{{ step.at }}</span>
							<span v-if="step.detail" class="timeline__detail">{{ step.detail }}</span>
						</li>
					</ol>
					<section class="docview__files">
						<h3>{{ t('faktura', 'Files') }}</h3>
						<ul>
							<li>
								<a :href="api.documents.pdfUrl(companyId, doc.id)" target="_blank">{{ t('faktura', 'Open PDF') }}</a>
								<span v-if="doc.status === 'final'" class="muted"> · {{ t('faktura', 'with embedded e-invoice') }}</span>
							</li>
							<li v-if="doc.status === 'final'">
								<a :href="api.documents.xmlUrl(companyId, doc.id)">{{ t('faktura', 'Download XML') }}</a>
							</li>
							<li v-if="doc.status === 'final' && doc.countryCode === 'AT'">
								<a :href="api.documents.ebInterfaceUrl(companyId, doc.id)" :title="t('faktura', 'Austrian e-invoice format, e.g. for e-rechnung.gv.at')">{{ t('faktura', 'Download ebInterface') }}</a>
							</li>
							<li v-if="doc.status === 'final'">
								<a
									href="#"
									:title="t('faktura', 'UBL file in the Peppol BIS Billing 3.0 format, for upload to a Peppol access point')"
									@click.prevent="downloadPeppol">{{ t('faktura', 'Download Peppol UBL') }}</a>
							</li>
						</ul>
					</section>
					<PaymentPanel
						v-if="doc.status === 'final'"
						:key="'payments-' + doc.id"
						:companyId="companyId"
						:document="doc"
						@changed="refreshDoc" />
					<p class="docview__hint">
						{{ doc.type === 'quote'
							? t('faktura', 'Sent quotes cannot be changed. For a new version, create a new quote.')
							: paper
								? t('faktura', 'This document was handed out and cannot be changed. For a new version, copy it to a new draft.')
								: t('faktura', 'This document is finalized and cannot be changed. To correct it, create a correction (credit note).') }}
					</p>
				</aside>
			</div>

			<div v-else class="doc">
				<div class="doc__sheet">
					<div class="doc__head">
						<div ref="customerBox" class="doc__customer">
							<div v-if="selectedCustomer && !changingCustomer" class="custcard">
								<span class="custcard__avatar" aria-hidden="true">{{ initials(selectedCustomer.name) }}</span>
								<div class="custcard__main">
									<strong class="custcard__name">{{ selectedCustomer.name }}</strong>
									<span v-for="(row, k) in customerLines(selectedCustomer)" :key="k" class="custcard__line">{{ row }}</span>
									<span class="custcard__tags">
										<span v-if="selectedCustomer.customerNumber" class="chip">{{ t('faktura', 'Cust. no. {number}', { number: selectedCustomer.customerNumber }) }}</span>
										<span v-if="doc.type === 'invoice'" class="chip">{{ t('faktura', 'Payment terms {days} days', { days: paymentDays }) }}</span>
										<span v-if="selectedCustomer.buyerReference" class="chip">{{ t('faktura', 'Leitweg-ID') }}</span>
										<span v-if="!selectedCustomer.email" class="chip chip--warn">{{ t('faktura', 'No e-mail') }}</span>
									</span>
									<span v-if="editable" class="custcard__actions">
										<NcButton variant="tertiary" size="small" @click="openCustomerEdit">
											{{ t('faktura', 'Edit') }}
										</NcButton>
										<NcButton variant="tertiary" size="small" @click="changeCustomer">
											{{ t('faktura', 'Change') }}
										</NcButton>
									</span>
								</div>
							</div>
							<!-- Above the field: its list opens downwards and would cover the button -->
							<NcButton
								v-if="editable && (!selectedCustomer || changingCustomer)"
								class="doc__newcustomer"
								variant="tertiary"
								size="small"
								@click="openCustomerCreate">
								<template #icon>
									<NcIconSvgWrapper :path="mdiAccountPlusOutline" />
								</template>
								{{ t('faktura', 'New customer') }}
							</NcButton>
							<NcSelect
								v-if="!selectedCustomer || changingCustomer"
								:inputLabel="t('faktura', 'Customer') + ' *'"
								:placeholder="t('faktura', 'Search by name or number …')"
								:disabled="!editable"
								:options="customerOptions"
								:modelValue="selectedCustomer"
								label="name"
								:filterBy="(option, label, search) => option.isNew || (option.name + ' ' + option.customerNumber).toLowerCase().includes(search.toLowerCase())"
								@search="(text) => { if (text) customerSearch = text }"
								@update:modelValue="selectCustomer"
								@close="changingCustomer = false">
								<template #option="option">
									<span class="doc__option">{{ option.name }}</span>
								</template>
								<template #no-options>
									{{ t('faktura', 'No customer found.') }}
								</template>
							</NcSelect>
							<span v-if="errors.customerId" class="doc__error">{{ errText('customerId') }}</span>
							<p v-if="referenced" class="doc__ref">
								{{ t('faktura', 'Correction of') }}
								<a href="#" @click.prevent="$emit('open', referenced.id)">{{ referenced.number }}</a>
							</p>
							<p v-if="madeFrom" class="doc__ref">
								{{ t('faktura', 'Created from') }}
								<a href="#" @click.prevent="$emit('open', madeFrom.id, madeFrom.type)">{{ madeFrom.number ?? typeLabel(madeFrom.type) }}</a>
							</p>
						</div>

						<dl class="doc__meta">
							<template v-if="!isTemplate">
								<dt>{{ t('faktura', 'Number') }}</dt>
								<dd><span class="hintchip">{{ doc.number ?? t('faktura', 'assigned on finalizing') }}</span></dd>
							</template>
							<dt><label :for="'issue-' + doc.id">{{ t('faktura', 'Date') }}</label></dt>
							<dd>
								<DateField
									:id="'issue-' + doc.id"
									v-model="form.issueDate"
									:ariaLabel="t('faktura', 'Date')"
									:hint="isTemplate ? t('faktura', 'day of creation') : paper ? '' : t('faktura', 'day of finalizing')"
									:disabled="!editable"
									:error="!!errors.issueDate" />
							</dd>
							<dt><label :for="'from-' + doc.id">{{ t('faktura', 'Service') }}</label></dt>
							<dd class="doc__period">
								<DateField
									:id="'from-' + doc.id"
									v-model="form.serviceDateFrom"
									:ariaLabel="t('faktura', 'Delivery date / from')"
									:hint="doc.prepayment ? t('faktura', 'not yet known') : t('faktura', 'as date')"
									:disabled="!editable"
									:error="!!errors.serviceDateFrom" />
								<span aria-hidden="true">–</span>
								<DateField
									v-model="form.serviceDateTo"
									:ariaLabel="t('faktura', 'Delivery until')"
									:hint="t('faktura', 'single day')"
									:disabled="!editable"
									:error="!!errors.serviceDateTo" />
								<NcActions v-if="editable && !isTemplate" :aria-label="t('faktura', 'Choose period')">
									<NcActionButton @click="setPeriod('lastMonth')">
										{{ t('faktura', 'Last month') }}
									</NcActionButton>
									<NcActionButton @click="setPeriod('thisMonth')">
										{{ t('faktura', 'This month') }}
									</NcActionButton>
									<NcActionButton @click="setPeriod('today')">
										{{ t('faktura', 'Today') }}
									</NcActionButton>
								</NcActions>
								<span v-if="errors.serviceDateTo" class="doc__error">{{ errText('serviceDateTo') }}</span>
							</dd>
							<template v-if="doc.type === 'invoice'">
								<dt><label :for="'due-' + doc.id">{{ t('faktura', 'Due') }}</label></dt>
								<dd>
									<DateField
										:id="'due-' + doc.id"
										v-model="form.dueDate"
										:ariaLabel="t('faktura', 'Due date')"
										:hint="dueHint"
										:disabled="!editable"
										:error="!!errors.dueDate" />
								</dd>
							</template>
							<template v-if="doc.type === 'quote'">
								<dt><label :for="'valid-' + doc.id">{{ t('faktura', 'Valid until') }}</label></dt>
								<dd>
									<DateField
										:id="'valid-' + doc.id"
										v-model="form.validUntil"
										:ariaLabel="t('faktura', 'Valid until')"
										:hint="validHint"
										:disabled="!editable"
										:error="!!errors.validUntil" />
									<span v-if="errors.validUntil" class="doc__error">{{ errText('validUntil') }}</span>
								</dd>
							</template>
						</dl>
					</div>

					<input
						v-model="form.title"
						class="doc__title"
						:disabled="!editable"
						:placeholder="isTemplate ? t('faktura', 'Invoice') : doc.prepayment ? t('faktura', 'Down payment invoice') : typeLabel(doc.type)"
						:title="t('faktura', 'Optional, replaces the word Invoice')"
						:aria-label="t('faktura', 'Title')">
					<span v-if="errors.title" class="doc__error">{{ errText('title') }}</span>

					<NcTextArea
						v-model="form.introText"
						class="doc__text"
						:disabled="!editable"
						:label="t('faktura', 'Text before the items')"
						:error="!!errors.introText"
						:helperText="errText('introText')"
						resize="vertical" />

					<LineGrid
						v-model:lines="form.lines"
						class="doc__lines"
						:editable="editable"
						:units="options.units"
						:vatRates="options.vatRates"
						:articles="articles"
						:smallBusiness="taxFree"
						:errors="errors"
						:showOrderPosition="!!form.buyerReference"
						:currency="doc.currency" />

					<NcTextArea
						v-model="form.outroText"
						class="doc__text"
						:disabled="!editable"
						:label="t('faktura', 'Text after the items')"
						:error="!!errors.outroText"
						:helperText="errText('outroText')"
						resize="vertical" />
				</div>

				<aside class="doc__side">
					<section class="sidecard totals" :aria-label="t('faktura', 'Total')">
						<div><span>{{ t('faktura', 'Net total') }}</span><span>{{ money(summary.net) }}</span></div>
						<div v-for="group in summary.groups.filter((g) => g.category === 'S')" :key="group.rate">
							<span>{{ t('faktura', 'VAT {rate} %', { rate: formatDecimal(group.rate, 0) }) }}</span><span>{{ money(group.tax) }}</span>
						</div>
						<div class="totals__gross">
							<span>{{ t('faktura', 'Total') }}</span><span>{{ money(summary.gross) }}</span>
						</div>
						<p v-if="doc.type === 'delivery_note'" class="muted">
							{{ t('faktura', 'Prices are not printed on the delivery note. They are kept for the invoice.') }}
						</p>
						<p v-if="!taxFree && props.smallBusiness && doc.type !== 'credit_note'" class="muted">
							{{ t('faktura', 'With VAT, because the supply was made before the company became a small business.') }}
						</p>
						<p v-if="taxFree" class="muted">
							{{ props.smallBusiness || doc.type === 'credit_note'
								? t('faktura', 'Small business: no VAT is charged.')
								: t('faktura', 'No VAT, because the supply was made while the company was still a small business.') }}
						</p>
						<p v-else-if="doc.type === 'invoice' && !isTemplate" class="muted">
							{{ t('faktura', 'Due {date}', { date: dueDateText }) }}
						</p>
						<p v-if="discountText || discountDropped" class="muted">
							{{ discountText || t('faktura', 'No cash discount: collected by direct debit') }}
						</p>
					</section>

					<section v-if="isTemplate && schedule" class="sidecard">
						<h3>{{ t('faktura', 'Schedule') }}</h3>
						<dl class="schedule">
							<dt>{{ t('faktura', 'Frequency') }}</dt>
							<dd>{{ frequencyLabel(schedule.frequency) }}</dd>
							<dt>{{ t('faktura', 'Next invoice') }}</dt>
							<dd>{{ schedule.nextDate ? formatDate(schedule.nextDate) : '–' }}</dd>
							<dt>{{ t('faktura', 'Status') }}</dt>
							<dd>
								{{ !schedule.active ? t('faktura', 'Paused') : !schedule.nextDate ? t('faktura', 'Ended') : t('faktura', 'Active') }}
							</dd>
						</dl>
						<p class="muted">
							{{ modeLabel(schedule.mode) }}
						</p>
						<p v-for="error in schedule.errors" :key="error" class="schedule__error">
							{{ t('faktura', error) }}
						</p>
						<div v-if="!isViewer" class="check__fix">
							<NcButton size="small" @click="scheduleEdit = true">
								{{ t('faktura', 'Edit schedule') }}
							</NcButton>
							<NcButton size="small" variant="tertiary" @click="toggleSchedule">
								{{ schedule.active ? t('faktura', 'Pause') : t('faktura', 'Resume') }}
							</NcButton>
						</div>
					</section>

					<section v-if="checkable" class="sidecard" aria-live="polite">
						<h3>{{ t('faktura', 'Ready to finalize?') }}</h3>
						<p v-if="!form.customerId" class="check check--todo">
							{{ t('faktura', 'Choose a customer.') }}
						</p>
						<p v-else-if="!hasItems" class="check check--todo">
							{{ t('faktura', 'Add at least one item.') }}
						</p>
						<p v-else-if="check.state === 'ok'" class="check check--ok">
							{{ t('faktura', 'All data for the invoice and e-invoice is complete.') }}
						</p>
						<template v-else-if="check.state === 'missing'">
							<p class="check check--todo">
								{{ check.text }}
							</p>
							<div class="check__fix">
								<NcButton v-if="check.fix.company" size="small" @click="fixCompany">
									{{ t('faktura', 'Complete company data') }}
								</NcButton>
								<NcButton v-if="check.fix.smallBusiness" size="small" @click="keepWithoutVat">
									{{ t('faktura', 'May still be without VAT') }}
								</NcButton>
								<NcButton v-if="check.fix.customer && form.customerId" size="small" @click="openCustomerEdit">
									{{ t('faktura', 'Complete customer data') }}
								</NcButton>
							</div>
						</template>
						<p v-else class="muted">
							{{ t('faktura', 'Checked after saving.') }}
						</p>
					</section>

					<details class="sidecard more" :open="showMore">
						<summary>
							{{ t('faktura', 'More details') }}
							<span v-if="moreSummary" class="muted">· {{ moreSummary }}</span>
						</summary>
						<div class="more__fields">
							<NcTextField
								v-model="form.buyerReference"
								:disabled="!editable"
								:label="t('faktura', 'Buyer reference / Leitweg-ID')"
								:error="!!errors.buyerReference"
								:helperText="errText('buyerReference') || (form.buyerReference ? t('faktura', 'Order positions can now be entered per line.') : '')" />
							<NcSelect
								v-if="doc.type === 'invoice'"
								:inputLabel="t('faktura', 'Payment')"
								:disabled="!editable"
								:options="paymentMeansOptions"
								:modelValue="paymentMeansOptions.find((o) => o.value === form.paymentMeans)"
								label="label"
								:clearable="false"
								@update:modelValue="(o) => (form.paymentMeans = o.value)" />
							<div v-if="doc.type === 'invoice' && !doc.prepayment" class="more__discount">
								<NcTextField
									v-model="form.discountPercent"
									inputmode="decimal"
									:disabled="!editable"
									:label="t('faktura', 'Cash discount in %')"
									:error="!!errors.discountPercent"
									:helperText="errText('discountPercent')" />
								<NcTextField
									v-model="form.discountDays"
									type="number"
									min="0"
									max="365"
									:disabled="!editable"
									:label="t('faktura', 'if paid within (days)')"
									:error="!!errors.discountDays"
									:helperText="errText('discountDays')" />
							</div>
							<p v-if="discountDropped" class="muted">
								{{ discountDropped }}
							</p>
							<NcSelect
								:inputLabel="t('faktura', 'Document language')"
								:disabled="!editable"
								:options="languages"
								:modelValue="languages.find((l) => l.value === form.language)"
								label="label"
								:clearable="false"
								@update:modelValue="(l) => (form.language = l.value)" />
						</div>
					</details>
				</aside>
			</div>
		</div>

		<ConfirmDialog
			v-if="confirmFinalize"
			:name="t('faktura', 'Finalize document?')"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { confirmFinalize = false } },
				{ label: t('faktura', 'Finalize only'), variant: 'secondary', callback: () => finalize() },
				{ label: t('faktura', 'Finalize and download'), variant: 'secondary', callback: () => finalize('download') },
				{ label: t('faktura', 'Finalize and send by e-mail'), variant: 'primary', callback: () => finalize('mail') },
			]"
			@update:open="(open) => { if (!open) confirmFinalize = false }">
			<NcNoteCard
				v-for="note in dateNotes"
				:key="note.kind"
				type="warning"
				:text="dateNoteText(note)" />
			<NcNoteCard v-if="discountHint" type="info" :text="discountHint" />
			<ul class="fk-dialog__facts">
				<li>{{ t('faktura', 'The document gets the next number.') }}</li>
				<li>{{ t('faktura', 'It can no longer be changed afterwards.') }}</li>
				<li>{{ t('faktura', 'PDF and e-invoice are stored in your files.') }}</li>
			</ul>
			<p v-if="customerEmail" class="muted">
				{{ t('faktura', '"Finalize and send by e-mail" then opens the e-mail to {email} for review before sending.', { email: customerEmail }) }}
			</p>
		</ConfirmDialog>

		<ConfirmDialog
			v-if="downPayment"
			:name="t('faktura', 'Create down payment invoice')"
			:input="downPayment.percent"
			:busy="busy"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { downPayment = null } },
				{ label: t('faktura', 'Create draft'), variant: 'primary', disabled: busy, callback: () => { createDownPayment(); return false } },
			]"
			@update:open="(open) => { if (!open) downPayment = null }">
			<NcTextField
				v-model="downPayment.percent"
				inputmode="decimal"
				:label="t('faktura', 'Down payment in % of the total')"
				:error="!!downPayment.error"
				:helperText="downPayment.error || downPaymentAmount" />
			<ul class="fk-dialog__facts">
				<li v-if="doc.type === 'quote' && doc.status !== 'accepted'">
					{{ t('faktura', 'The quote is marked as accepted.') }}
				</li>
				<li>{{ t('faktura', 'VAT on a down payment is due when the money arrives.') }}</li>
				<li>{{ t('faktura', 'Once it is paid, "Create invoice" takes it off the final invoice.') }}</li>
			</ul>
		</ConfirmDialog>

		<RecurringDialog
			v-if="scheduleEdit && schedule"
			:companyId="companyId"
			:profile="schedule"
			@close="scheduleEdit = false"
			@saved="(saved) => { schedule = saved; scheduleEdit = false }" />

		<RecurringDialog
			v-if="repeat"
			:companyId="companyId"
			:documentId="doc.id"
			@close="repeat = false"
			@saved="onRepeat" />

		<SendMailDialog
			v-if="sendMail"
			:companyId="companyId"
			:documentId="doc.id"
			@close="sendMail = false"
			@sent="onSent" />

		<EntityDialog
			v-if="customerEdit"
			v-model="customerEdit"
			:name="customerEdit.id ? t('faktura', 'Edit customer') : t('faktura', 'New customer')"
			:placeholder="t('faktura', 'New customer')"
			:fields="customerFieldList"
			:errors="customerEditErrors"
			:error="customerEditError"
			:preview="customerPreview(customerEdit)"
			:buttons="[
				{ label: t('faktura', 'Cancel'), variant: 'tertiary', callback: () => { customerEdit = null } },
				{ label: t('faktura', 'Save'), variant: 'primary', callback: saveCustomer },
			]"
			@update:open="(open) => { if (!open) customerEdit = null }" />
	</div>
</template>

<script setup>
import { mdiAccountPlusOutline, mdiDownload, mdiEmailOutline, mdiFilePdfBox, mdiTrashCanOutline } from '@mdi/js'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import ConfirmDialog from '../components/ConfirmDialog.vue'
import DateField from '../components/DateField.vue'
import EditorBar from '../components/EditorBar.vue'
import EntityDialog from '../components/EntityDialog.vue'
import RecurringDialog from '../recurring/RecurringDialog.vue'
import LineGrid from './LineGrid.vue'
import PaymentPanel from './PaymentPanel.vue'
import SendMailDialog from './SendMailDialog.vue'
import { answerLost, api, draftSaver, errorText, withValues } from '../api.js'
import { confirmAction } from '../confirm.js'
import { dateNoteText, isPaper, listStatus, localToday, missingDataText, openCents, statusLabel, typeLabel } from '../documents.js'
import { customerFields, customerPreview } from '../fields.js'
import { addDays, formatDate, formatDecimal, initials, inputDecimal, periodPreset } from '../format.js'
import { centsToDecimal, parseDecimal, percentOf, sendDecimal, totals, typedLineNet } from '../money.js'
import { frequencyLabel, modeLabel, warnSkipped } from '../recurring.js'
import { vReveal } from '../reveal.js'
import { smallBusinessFor } from '../smallBusiness.js'
import { currentCompany, isViewer, returnTo, setLeaveGuard } from '../store.js'

const props = defineProps({
	companyId: { type: Number, required: true },
	id: { type: Number, required: true },
	/** { vatRates, units } of the company */
	options: { type: Object, required: true },
	smallBusiness: { type: Boolean, default: false },
	/** where the back button leads to, if not to the list */
	backLabel: { type: String, default: '' },
})

const emit = defineEmits(['close', 'open'])

const AUTOSAVE_DELAY = 1500
/** same as DocumentFinalizer::DEFAULT_PAYMENT_DAYS */
const DEFAULT_PAYMENT_DAYS = 14

const doc = ref(null)
const form = ref({ lines: [] })
const savedJson = ref('')
const customers = ref([])
const articles = ref([])
const errors = ref({})
const message = ref(null)
const busy = ref(false)
const confirmFinalize = ref(false)
/** what is unusual about the date, asked in the same dialog */
const dateNotes = ref([])
/** what to know before finalizing, see DocumentService::hints() */
const hints = ref([])
const discountHint = computed(() => {
	if (hints.value.some((h) => h.kind === 'direct_debit')) {
		return t('faktura', 'The invoice is collected by direct debit, so the agreed cash discount falls away: the full amount of {total} is collected.', { total: money(doc.value.grossTotal) }, undefined, { escape: false })
	}
	const hint = hints.value.find((h) => h.kind === 'discount')
	if (!hint) {
		return ''
	}
	const values = { discount: money(hint.discount), refund: money(hint.refund), total: money(doc.value.grossTotal) }
	return hint.refund < doc.value.grossTotal
		? t('faktura', 'The customer has taken a cash discount of {discount} on the invoice. So only {refund} are to be paid back, not {total}: that is what was received.', values, undefined, { escape: false })
		: t('faktura', 'The customer has taken a cash discount of {discount} on the invoice. This correction still pays back its full amount of {refund}. If the discount is to be deducted for the corrected items as well, please lower their prices first.', values, undefined, { escape: false })
})
const showMore = ref(false)
const customerBox = ref(null)
const changingCustomer = ref(false)
const referenced = ref(null)
/** the document this one was created from */
const madeFrom = ref(null)
/** open dialog for a down payment invoice: { percent, error } */
const downPayment = ref(null)
/** recurring schedule of a template */
const schedule = ref(null)
const scheduleEdit = ref(false)
/** state of the background save: in flight, failed */
const saving = ref(false)
const saveFailed = ref(false)
/** result of the finalize check of the saved draft */
const check = ref({ state: 'idle', text: '', fix: {} })
/** the draft on the server is another one ("changed") or deleted ("gone"): nothing is saved any more */
const conflict = ref('')
const conflictNote = ref(null)
const loadError = ref('')
let deleted = false
/** the user chose to leave without saving */
let discarded = false
const languages = [
	{ value: 'de', label: t('faktura', 'German') },
	{ value: 'en', label: t('faktura', 'English') },
]
const paymentMeansOptions = [
	{ value: null, label: t('faktura', 'Automatic (direct debit if a SEPA mandate exists)') },
	{ value: 'transfer', label: t('faktura', 'Bank transfer') },
	{ value: 'direct_debit', label: t('faktura', 'SEPA direct debit') },
]

const isTemplate = computed(() => doc.value?.status === 'template')
const editable = computed(() => !isViewer.value && (doc.value?.status === 'draft' || isTemplate.value))
/** A correction follows the tax setting of its invoice, everything else that of the company on the day of the supply */
const taxFree = computed(() => (doc.value?.type === 'credit_note' ? !!doc.value.smallBusiness : smallBusinessFor(currentCompany.value ?? { smallBusiness: props.smallBusiness }, doc.value ?? {}, form.value ?? {}, localToday())))
const dirty = computed(() => editable.value && JSON.stringify(payload()) !== savedJson.value)
const hasItems = computed(() => payload().lines.length > 0)
const selectedCustomer = computed(() => customers.value.find((c) => c.id === form.value.customerId) ?? null)
const customerEmail = computed(() => selectedCustomer.value?.email ?? '')
const barTitle = computed(() => {
	if (!doc.value) {
		return ''
	}
	if (isTemplate.value) {
		return t('faktura', 'Template for recurring invoice')
	}
	const label = doc.value.prepayment ? t('faktura', 'Down payment invoice') : typeLabel(doc.value.type)
	return (label + ' ' + (doc.value.number ?? '')).trim()
})
const saveState = computed(() => (saving.value ? 'saving' : saveFailed.value ? 'error' : dirty.value ? 'dirty' : 'saved'))
/** Quotes, order confirmations and delivery notes are sent, not finalized */
const paper = computed(() => isPaper(doc.value?.type))
/** Invoices and corrections are checked live; papers and templates are never finalized */
const checkable = computed(() => editable.value && !isTemplate.value && !paper.value)
const paymentDays = computed(() => selectedCustomer.value?.paymentTermsDays ?? currentCompany.value?.paymentTermsDays ?? DEFAULT_PAYMENT_DAYS)
const dueDateText = computed(() => formatDate(form.value.dueDate || addDays(form.value.issueDate || localToday(), paymentDays.value)))
/** Shown in the empty due date: what the finalization will fill in */
const dueHint = computed(() => (isTemplate.value
	? n('faktura', '+%n day', '+%n days', paymentDays.value)
	: t('faktura', '+{days} days · {date}', { days: paymentDays.value, date: dueDateText.value })))

/** Shown in the empty "valid until": what sending the quote will fill in */
const validHint = computed(() => {
	const days = currentCompany.value?.quoteValidDays ?? null
	return days === null
		? t('faktura', 'not limited')
		: t('faktura', '+{days} days · {date}', { days, date: formatDate(addDays(form.value.issueDate || localToday(), days)) })
})

/** What can follow, apart from the main button of the page */
const nextTypes = computed(() => ({
	quote: ['order_confirmation', 'delivery_note'],
	order_confirmation: ['delivery_note'],
	invoice: doc.value?.status === 'final' && !doc.value.prepayment ? ['delivery_note'] : [],
}[doc.value?.type] ?? []))
const canAskDownPayment = computed(() => ['quote', 'order_confirmation'].includes(doc.value?.type) && doc.value.status !== 'rejected')
const openDownPayments = computed(() => doc.value?.openDownPayments ?? [])

/** Finalized invoices and sent quotes are shown as the document, not as a form */
const viewMode = computed(() => !!doc.value && !editable.value && !isTemplate.value && doc.value.status !== 'draft')
const rowStatus = computed(() => listStatus(doc.value, localToday()))
const customerName = computed(() => doc.value?.customerSnapshot?.name ?? selectedCustomer.value?.name ?? '')

/** @param {object} d document */
function openCentsOf(d) {
	return openCents(d)
}

/** Steps of the document's life, with time where reached */
const timeline = computed(() => {
	const d = doc.value
	const when = (ts) => (ts ? formatTimestamp(ts) : null)
	const steps = [{ key: 'created', label: t('faktura', 'Created'), at: when(d.createdAt) }]
	if (isPaper(d.type)) {
		steps.push({ key: 'sent', label: t('faktura', 'Sent'), at: d.sentAt ? when(d.sentAt) : (d.status !== 'draft' ? '✓' : null), detail: d.sentTo ?? '' })
		if (d.type !== 'quote') {
			return steps
		}
		steps.push({ key: 'answer', label: d.status === 'rejected' ? statusLabel('rejected') : statusLabel('accepted'), at: ['accepted', 'rejected'].includes(d.status) ? '✓' : null })
		return steps
	}
	steps.push({ key: 'final', label: t('faktura', 'Finalized'), at: when(d.finalizedAt) })
	steps.push({ key: 'sent', label: t('faktura', 'Sent'), at: when(d.sentAt), detail: d.sentTo ?? '' })
	if (d.type === 'invoice') {
		steps.push({ key: 'paid', label: d.paymentStatus === 'paid' && d.writtenOff > 0 ? t('faktura', 'Written off') : t('faktura', 'Paid'), at: d.paymentStatus === 'paid' ? '✓' : null })
	}
	return steps
})

/** Fields hidden under "More details", listed when they are filled in */
const moreSummary = computed(() => [
	form.value.buyerReference,
	form.value.paymentMeans ? paymentMeansOptions.find((o) => o.value === form.value.paymentMeans)?.label : null,
	Number(parseDecimal(form.value.discountPercent)) > 0 ? t('faktura', '{percent} % cash discount', { percent: form.value.discountPercent }) : null,
	form.value.language !== 'de' ? languages.find((l) => l.value === form.value.language)?.label : null,
].filter(Boolean).join(', '))

let keySeq = 0
/**
 *
 * @param d
 */
function toForm(d) {
	return {
		customerId: d.customerId,
		title: d.title ?? '',
		issueDate: d.issueDate ?? '',
		serviceDateFrom: d.serviceDateFrom ?? '',
		serviceDateTo: d.serviceDateTo ?? '',
		dueDate: d.dueDate ?? '',
		validUntil: d.validUntil ?? '',
		buyerReference: d.buyerReference ?? '',
		paymentMeans: d.paymentMeans ?? null,
		discountPercent: inputDecimal(d.discountPercent ?? ''),
		discountDays: String(d.discountDays ?? ''),
		language: d.language || 'de',
		introText: d.introText ?? '',
		outroText: d.outroText ?? '',
		referencedDocumentId: d.referencedDocumentId,
		lines: d.lines.map((l) => ({
			...l,
			key: ++keySeq,
			// A line from the time as a small business may have none
			vatRateKey: l.vatRateKey ?? 'standard',
			quantity: inputDecimal(l.quantity),
			unitPrice: inputDecimal(l.unitPrice),
			discountPercent: l.discountPercent === '0' ? '' : inputDecimal(l.discountPercent),
		})),
	}
}

/**
 *
 */
function payload() {
	const { lines, ...header } = form.value
	return {
		...header,
		discountPercent: sendDecimal(header.discountPercent),
		lines: (lines ?? []).filter((l) => !isBlankLine(l)).map(({ articleId, name, description, quantity, unitCode, unitPrice, discountPercent, vatRateKey, orderPosition, deductsDocumentId }) => (
			{
				articleId,
				name,
				description,
				quantity: sendDecimal(quantity),
				unitCode,
				unitPrice: sendDecimal(unitPrice),
				discountPercent: sendDecimal(discountPercent),
				vatRateKey,
				orderPosition: orderPosition || null,
				deductsDocumentId: deductsDocumentId ?? null,
			})),
	}
}

/**
 * A line the user has not touched yet (the empty line a new document starts with)
 *
 * @param {object} line editor line
 */
function isBlankLine(line) {
	return !line.articleId && !line.name?.trim() && !line.description?.trim() && !String(line.unitPrice ?? '').trim()
}

/** @param {object} line editor line */
function lineNet(line) {
	return typedLineNet(line.quantity, line.unitPrice, line.discountPercent)
}

/**
 * Address block of a customer for the card
 *
 * @param {object} c customer
 */
function customerLines(c) {
	return [
		c.contactName,
		c.street,
		[[c.postalCode, c.city].filter(Boolean).join(' '), c.countryCode].filter(Boolean).join(', '),
		c.vatId,
		c.email,
	].filter((l) => l?.trim())
}

/** Pauses or resumes the schedule of a template */
async function toggleSchedule() {
	try {
		schedule.value = warnSkipped(await api.recurring.update(props.companyId, schedule.value.id, { ...schedule.value, active: !schedule.value.active }))
	} catch (e) {
		showError(errorText(e))
	}
}

/** Lets the user pick another customer */
async function changeCustomer() {
	changingCustomer.value = true
	await nextTick()
	customerBox.value?.querySelector('input')?.focus()
}

/** @param {string} preset "lastMonth", "thisMonth" or "today" */
function setPeriod(preset) {
	const [from, to] = periodPreset(preset, localToday())
	form.value.serviceDateFrom = from
	form.value.serviceDateTo = to === from ? '' : to
}

const summary = computed(() => {
	const rates = Object.fromEntries((props.options.vatRates ?? []).map((r) => [r.key, r]))
	return totals(form.value.lines.map((line) => ({
		net: lineNet(line) ?? 0n,
		category: taxFree.value ? 'E' : (rates[line.vatRateKey]?.category ?? 'S'),
		rate: taxFree.value ? '0' : (rates[line.vatRateKey]?.rate ?? '0'),
	})))
})

/** The invoice will be collected by direct debit: chosen, or because the customer has a mandate */
const byDirectDebit = computed(() => form.value.paymentMeans === 'direct_debit'
	|| (!form.value.paymentMeans && !!doc.value?.directDebit && form.value.customerId === doc.value.customerId))

/** Why the cash discount of the form does not count */
const discountDropped = computed(() => {
	if (doc.value?.type !== 'invoice' || !(Number(parseDecimal(form.value.discountPercent)) > 0) || !byDirectDebit.value) {
		return ''
	}
	return form.value.paymentMeans === 'direct_debit'
		? t('faktura', 'With direct debit there is no cash discount: the full amount is collected.')
		: t('faktura', 'The customer has a SEPA mandate. The full amount is collected by direct debit, so there is no cash discount. To grant it, choose "Bank transfer" as payment.')
})

/** Amount and last day of the cash discount, as the finalization will compute them */
const discountText = computed(() => {
	const percent = parseDecimal(form.value.discountPercent)
	const days = parseInt(form.value.discountDays, 10)
	if (doc.value?.type !== 'invoice' || !(Number(percent) > 0) || Number.isNaN(days) || byDirectDebit.value) {
		return ''
	}
	const params = { percent: formatDecimal(percent, 0), amount: money(summary.value.gross - percentOf(summary.value.gross, percent)) }
	return isTemplate.value
		? t('faktura', '{amount} with {percent} % cash discount', params)
		: t('faktura', '{amount} with {percent} % cash discount until {date}', { ...params, date: formatDate(addDays(form.value.issueDate || localToday(), days)) })
})

const downPaymentAmount = computed(() => {
	const percent = parseDecimal(downPayment.value?.percent)
	return Number(percent) > 0 && Number(percent) <= 100
		? t('faktura', 'About {amount}', { amount: money(percentOf(summary.value.gross, percent)) })
		: ''
})

/**
 *
 * @param cents
 */
function money(cents) {
	return formatDecimal(centsToDecimal(cents)) + ' ' + (doc.value?.currency ?? '')
}

/**
 *
 * @param key
 */
function errText(key) {
	return errors.value[key] ? t('faktura', errors.value[key]) : ''
}

/**
 *
 * @param d
 */
function apply(d) {
	doc.value = d
	form.value = toForm(d)
	savedJson.value = JSON.stringify(payload())
	errors.value = {}
}

/**
 *
 */
async function load() {
	doc.value = null
	message.value = null
	conflict.value = ''
	loadError.value = ''
	saveFailed.value = false
	let answers
	try {
		answers = await Promise.all([
			api.documents.get(props.companyId, props.id),
			api.customers.list(props.companyId),
			api.articles.list(props.companyId),
		])
	} catch (e) {
		loadError.value = errorText(e)
		return
	}
	const [d, c, a] = answers
	customers.value = c
	articles.value = a
	apply(d)
	showMore.value = !!(form.value.buyerReference || form.value.paymentMeans || form.value.discountPercent || form.value.language !== 'de')
	referenced.value = null
	madeFrom.value = null
	if (d.sourceDocumentId) {
		api.documents.get(props.companyId, d.sourceDocumentId)
			.then((r) => { madeFrom.value = { id: r.id, number: r.number, type: r.type } })
			.catch(() => {})
	}
	if (d.referencedDocumentId) {
		api.documents.get(props.companyId, d.referencedDocumentId)
			.then((r) => { referenced.value = { id: r.id, number: r.number } })
			.catch(() => {})
	}
	runCheck()
	schedule.value = null
	if (d.status === 'template') {
		api.recurring.list(props.companyId)
			.then((rows) => { schedule.value = rows.find((r) => r.template?.id === d.id) ?? null })
			.catch(() => {})
	}
	if (editable.value && form.value.lines.length === 0) {
		// Start with one line to type into; blank lines are not saved
		addLine()
		if (!form.value.customerId) {
			await nextTick()
			customerBox.value?.querySelector('input')?.focus()
		}
	}
}

/**
 *
 * @param customer
 */
function selectCustomer(customer) {
	changingCustomer.value = false
	if (customer?.isNew) {
		openCustomerCreate()
		return
	}
	form.value.customerId = customer?.id ?? null
	if (customer?.buyerReference && !form.value.buyerReference) {
		form.value.buyerReference = customer.buyerReference
	}
}

/**
 *
 * @param data
 */
function addLine(data = {}) {
	form.value.lines.push({
		key: ++keySeq,
		articleId: null,
		name: '',
		description: '',
		quantity: '1',
		unitCode: 'C62',
		unitPrice: '',
		discountPercent: '',
		vatRateKey: 'standard',
		orderPosition: '',
		...data,
	})
}

let inFlight = Promise.resolve(true)
const update = draftSaver((data) => api.documents.update(props.companyId, props.id, data))
let autosaveTimer = null
let saveError = ''

/**
 * Stores the current form. The form itself is not replaced by the answer,
 * so typing and focus are not disturbed by a background save.
 *
 * @param {boolean} quiet no toast (background and implicit saves)
 * @param {boolean} background nobody waits for it: wrong fields are only marked
 * @return {Promise<boolean>} saved
 */
function save(quiet = false, background = false) {
	// An autosave still waiting would take the message away again
	clearTimeout(autosaveTimer)
	inFlight = inFlight.then(() => persist(quiet, background))
	return inFlight
}

/**
 * Whether someone else changed, finalized or deleted the draft. Saving again
 * would overwrite that, so it stops until the user decides.
 *
 * @param {Error} e API error
 */
function isConflict(e) {
	if (e.status === 404) {
		conflict.value = 'gone'
	} else if (e.status === 409 && ['changed', 'immutable', 'status'].includes(e.code)) {
		conflict.value = 'changed'
	} else {
		return false
	}
	saveError = errorText(e)
	clearTimeout(autosaveTimer)
	message.value = null
	showConflict()
	return true
}

/** The note is at the top, the user may be far below */
async function showConflict() {
	await nextTick()
	conflictNote.value?.scrollIntoView?.({ block: 'center' })
}

/**
 * Errors of the sent lines for the lines on screen, where blank ones are in between
 *
 * @param {object} fields field errors of the server, keyed like "lines.0.name"
 * @param {number[]} keys of the lines that were sent
 */
function gridErrors(fields, keys) {
	return Object.fromEntries(Object.entries(fields).map(([field, text]) => [
		field.replace(/^lines\.(\d+)/, (_, i) => 'lines.' + form.value.lines.findIndex((l) => l.key === keys[i])),
		text,
	]))
}

/**
 * @param {boolean} quiet no toast
 * @param {boolean} background no banner for wrong fields
 */
async function persist(quiet, background) {
	if (!dirty.value) {
		return true
	}
	if (conflict.value) {
		showConflict()
		return false
	}
	const data = payload()
	const sentKeys = form.value.lines.filter((l) => !isBlankLine(l)).map((l) => l.key)
	saving.value = true
	try {
		doc.value = await update(data, doc.value.revision)
		savedJson.value = JSON.stringify(data)
		errors.value = {}
		saveFailed.value = false
		if (message.value?.type === 'error') {
			message.value = null
		}
		if (!quiet) {
			showSuccess(t('faktura', 'Saved'))
		}
		runCheck()
		return true
	} catch (e) {
		errors.value = gridErrors(e.fields ?? {}, sentKeys)
		saveFailed.value = true
		if (answerLost(e)) {
			// It may be stored: also going back to the text before has to be saved
			savedJson.value = ''
		}
		if (isConflict(e)) {
			return false
		}
		const fieldErrors = Object.keys(errors.value).length > 0
		saveError = fieldErrors ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
		if (errors.value.buyerReference || errors.value.discountPercent || errors.value.discountDays) {
			showMore.value = true
		}
		// A background save only marks the fields; the banner is for everything the user waits for.
		// Nor does it scroll to its message while the user is typing
		message.value = background && fieldErrors
			? null
			: { type: 'error', text: saveError, background }
		return false
	} finally {
		saving.value = false
	}
}

watch(() => editable.value && JSON.stringify(payload()), () => {
	clearTimeout(autosaveTimer)
	discarded = false
	// Wait while a line is still being typed (description without price yet)
	if (dirty.value && !conflict.value && !form.value.lines.some((l) => !isBlankLine(l) && String(l.unitPrice ?? '').trim() === '')) {
		autosaveTimer = setTimeout(() => save(true, true), AUTOSAVE_DELAY)
	}
})

let checkSeq = 0
/** Asks the server whether the saved draft could be finalized now */
async function runCheck() {
	if (!checkable.value || !form.value.customerId) {
		check.value = { state: 'idle', text: '', fix: {} }
		return
	}
	const seq = ++checkSeq
	try {
		await api.documents.check(props.companyId, props.id)
		if (seq === checkSeq) {
			check.value = { state: 'ok', text: '', fix: {} }
		}
	} catch (e) {
		if (seq === checkSeq) {
			const m = finalizeError(e)
			check.value = { state: 'missing', text: m.text, fix: m.fix }
		}
	}
}

/**
 *
 */
async function preview() {
	// Open the window synchronously so popup blockers allow it
	const win = window.open('', '_blank')
	if (dirty.value && !(await save(true))) {
		win?.close()
		return
	}
	if (win) {
		win.location.href = api.documents.pdfUrl(props.companyId, props.id)
	}
}

const sendMail = ref(false)
const repeat = ref(false)

/** Schedule created: show it in the list of recurring invoices. */
function onRepeat() {
	repeat.value = false
	showSuccess(t('faktura', 'Recurring invoice set up.'))
	window.location.hash = '/recurring'
}

/** Saves pending changes, then opens the send dialog. */
async function openSendMail() {
	if (dirty.value && !(await save(true))) {
		return
	}
	sendMail.value = true
}

/** @param {object} result the updated document */
function onSent(result) {
	sendMail.value = false
	apply(result)
	showSuccess(t('faktura', 'E-mail sent to {to}.', { to: result.sentTo }))
}

/** Payments changed: reload the document for its payment state */
async function refreshDoc() {
	try {
		doc.value = await api.documents.get(props.companyId, props.id)
	} catch {
		// the panel shows its own state; the header catches up on the next load
	}
}

/** @param {number} seconds unix timestamp */
function formatTimestamp(seconds) {
	return new Date(seconds * 1000).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

/**
 * Checks first, so missing data shows as a message instead of a JSON error page
 */
async function downloadPeppol() {
	busy.value = true
	try {
		await api.documents.ublCheck(props.companyId, props.id)
		window.location.assign(api.documents.ublUrl(props.companyId, props.id))
	} catch (e) {
		message.value = { type: 'error', text: e.missing?.length ? missingDataText(e.missing, 'peppol') : errorText(e) }
	} finally {
		busy.value = false
	}
}

/** Downloads the PDF. A quote gets its number when it is sent, so a draft is marked as sent first. */
async function downloadQuote() {
	if (!form.value.customerId || form.value.lines.every(isBlankLine)) {
		// An empty quote must not use up a number
		showError(t('faktura', 'Please choose a customer and enter at least one line first.'))
		return
	}
	if (await confirmAction({
		title: doc.value.type === 'quote' ? t('faktura', 'Download this quote?') : t('faktura', 'Download this document?'),
		lines: [doc.value.type === 'quote'
			? t('faktura', 'The quote gets its number and is marked as sent. It can no longer be changed afterwards.')
			: t('faktura', 'The document gets its number and is marked as sent. It can no longer be changed afterwards.')],
		action: t('faktura', 'Mark as sent and download'),
		icon: mdiDownload,
	}) && await setStatus('sent')) {
		downloadPdf()
	}
}

/** Saves the PDF instead of showing it */
function downloadPdf() {
	window.location.assign(api.documents.pdfUrl(props.companyId, props.id, true))
}

/**
 * @param {''|'mail'|'download'} next what follows once the document is finalized
 */
async function finalize(next = '') {
	confirmFinalize.value = false
	if (dirty.value && !(await save(true))) {
		return
	}
	busy.value = true
	try {
		// Only the files are missing once it is final, and opening the PDF may have stored them meanwhile
		const revision = doc.value.status === 'draft' ? doc.value.revision : undefined
		const result = await api.documents.finalize(props.companyId, props.id, revision)
		apply(result)
		message.value = result.warning
			? { type: 'warning', text: t('faktura', withValues(result.warning)), retry: () => finalize(next) }
			: { type: 'success', text: t('faktura', 'Finalized as {number}. PDF and e-invoice are stored in your files.', { number: result.number }) }
		if (next === 'mail' && !result.warning) {
			sendMail.value = true
		} else if (next === 'download' && !result.warning) {
			downloadPdf()
		}
	} catch (e) {
		if (!isConflict(e)) {
			message.value = finalizeError(e)
		}
	} finally {
		busy.value = false
	}
}

/** The turnover is above a limit, see SmallBusinessMonitor */
const SMALL_BUSINESS_ERRORS = {
	small_business_previous: t('faktura', 'The turnover of the year before was above the small business limit, so this invoice must show VAT. Turn off "Small business" in the company settings, then the VAT rates apply. If the supply was still made before 1 January, enter its date here: then no VAT is due.'),
	small_business_limit: t('faktura', 'With this invoice the turnover exceeds the small business limit, so it must show VAT. Turn off "Small business" in the company settings, then the VAT rates apply again.'),
	small_business_when_paid: t('faktura', 'If this invoice is paid this year, the turnover exceeds the small business limit, and the invoice must show VAT. Turn off "Small business" in the company settings, then the VAT rates apply.'),
}

/** The user knows better than the turnover counted by Faktura */
async function keepWithoutVat() {
	if (!await confirmAction({
		title: t('faktura', 'Invoice without VAT all the same?'),
		lines: [
			t('faktura', 'Faktura cannot tell what does not count for the limit, for example the sale of assets or services taxable in another country.')
			+ (currentCompany.value?.countryCode === 'DE' ? ' ' + t('faktura', 'What is only paid next year does not count this year either.') : ''),
			t('faktura', 'If you confirm, Faktura no longer blocks invoices because of this limit in this year, also recurring ones. If the turnover counts after all, you owe the VAT yourself.'),
		],
		action: t('faktura', 'I have checked it'),
	})) {
		return
	}
	busy.value = true
	try {
		await api.documents.smallBusinessChecked(props.companyId, props.id)
		message.value = null
		await runCheck()
	} catch (e) {
		message.value = { type: 'error', text: errorText(e) }
	} finally {
		busy.value = false
	}
}

/**
 * Message for a failed finalization check, with buttons that lead to the fix
 *
 * @param {Error} e API error
 */
function finalizeError(e) {
	if (e.code === 'tax_status') {
		// The draft has to be saved again although nothing was typed
		savedJson.value = ''
	}
	const missing = e.missing ?? []
	return {
		type: 'error',
		text: (e.code in SMALL_BUSINESS_ERRORS && !props.smallBusiness ? t('faktura', 'By the turnover, the company was no longer a small business on the day of this supply, so the invoice must show VAT. In the company settings, enter an earlier day from which the change of "Small business" counts.') : SMALL_BUSINESS_ERRORS[e.code])
			?? (e.code === 'direct_debit'
				? t('faktura', 'The invoice is to be paid by direct debit, but the customer has no usable SEPA mandate (or the creditor identifier or IBAN of the company is missing).')
				: (missing.length ? missingDataText(missing) : errorText(e))),
		fix: {
			company: missing.some((k) => k.startsWith('seller.')) || e.code in SMALL_BUSINESS_ERRORS,
			smallBusiness: e.code in SMALL_BUSINESS_ERRORS,
			customer: missing.some((k) => k.startsWith('buyer.')),
		},
	}
}

/**
 * Saves, checks that the document can be finalized, and only then asks for confirmation
 */
async function checkAndConfirm() {
	if (dirty.value && !(await save(true))) {
		return
	}
	if (!hasItems.value) {
		message.value = { type: 'error', text: t('faktura', 'There are no items yet. Please add at least one before finalizing.') }
		return
	}
	busy.value = true
	message.value = null
	try {
		const result = await api.documents.check(props.companyId, props.id)
		dateNotes.value = result?.dateNotes ?? []
		hints.value = result?.hints ?? []
		confirmFinalize.value = true
	} catch (e) {
		message.value = finalizeError(e)
	} finally {
		busy.value = false
	}
}

/** Opens the company settings and comes back here after saving. */
function fixCompany() {
	returnTo.hash = (props.id && window.location.hash.replace(/^#\/?/, '')) || null
	window.location.hash = '/settings'
}

const customerFieldList = customerFields()
const customerEdit = ref(null)
const customerEditErrors = ref({})
const customerEditError = ref('')

/** last text typed into the customer search: probably the name of the new one */
const customerSearch = ref('')

/** The customers, and at the end the way to a new one with the name just typed */
const customerOptions = computed(() => (customerSearch.value.trim()
	? [...customers.value, { id: 'new', isNew: true, name: t('faktura', 'Create customer "{name}"', { name: customerSearch.value.trim() }, undefined, { escape: false }) }]
	: customers.value))

/** Opens an empty customer in the dialog; saving selects it. */
function openCustomerCreate() {
	customerEdit.value = { kind: 'business', countryCode: currentCompany.value?.countryCode ?? 'AT', name: customerSearch.value.trim() }
	customerEditErrors.value = {}
	customerEditError.value = ''
}

/** Opens the selected customer in a dialog, without leaving the document. */
function openCustomerEdit() {
	const customer = customers.value.find((c) => c.id === form.value.customerId)
	if (customer) {
		customerEdit.value = { ...customer }
		customerEditErrors.value = {}
		customerEditError.value = ''
	}
}

/**
 * Saves the customer from the dialog; returns false to keep the dialog open on errors
 */
async function saveCustomer() {
	try {
		const id = customerEdit.value.id
		const saved = id
			? await api.customers.update(props.companyId, id, customerEdit.value)
			: await api.customers.create(props.companyId, customerEdit.value)
		if (id) {
			customers.value = customers.value.map((c) => (c.id === saved.id ? saved : c))
		} else {
			customers.value = [...customers.value, saved]
			customerSearch.value = ''
			selectCustomer(saved)
		}
		customerEdit.value = null
		if (message.value?.fix) {
			message.value = null
		}
		runCheck()
		showSuccess(t('faktura', 'Saved'))
	} catch (e) {
		customerEditErrors.value = e.fields ?? {}
		customerEditError.value = Object.keys(customerEditErrors.value).length ? t('faktura', 'Please check the highlighted fields.') : errorText(e)
		return false
	}
}

/**
 * @param {string} status new status of the quote
 * @return {Promise<boolean>} whether it worked
 */
async function setStatus(status) {
	if (dirty.value && !(await save(true))) {
		return false
	}
	busy.value = true
	try {
		apply(await api.documents.setStatus(props.companyId, props.id, status))
		return true
	} catch (e) {
		showError(errorText(e))
		return false
	} finally {
		busy.value = false
	}
}

/** New draft with the same customer, texts and lines */
async function copy() {
	if (dirty.value && !(await save(true))) {
		return
	}
	busy.value = true
	try {
		emit('open', (await api.documents.copy(props.companyId, props.id)).id)
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

/** @param {string} type document type to create */
function deriveLabel(type) {
	return {
		order_confirmation: t('faktura', 'Create order confirmation'),
		delivery_note: t('faktura', 'Create delivery note'),
	}[type]
}

/** Asks for the share; the quote or order has to be complete for that */
async function openDownPayment() {
	if (dirty.value && !(await save(true))) {
		return
	}
	downPayment.value = { percent: '30', error: '' }
}

async function createDownPayment() {
	busy.value = true
	try {
		const created = await api.documents.downPayment(props.companyId, props.id, sendDecimal(downPayment.value.percent))
		downPayment.value = null
		// The closed dialog must not ask about its input any more
		await nextTick()
		emit('open', created.id, created.type)
	} catch (e) {
		if (downPayment.value) {
			downPayment.value.error = errorText(e)
		}
	} finally {
		busy.value = false
	}
}

/** @param {string} type of the document to create from this one */
async function derive(type) {
	if (dirty.value && !(await save(true))) {
		return
	}
	busy.value = true
	try {
		const created = await api.documents.derive(props.companyId, props.id, type)
		emit('open', created.id, created.type)
	} catch (e) {
		showError(errorText(e))
	} finally {
		busy.value = false
	}
}

/**
 *
 */
async function remove() {
	if (!await confirmAction({
		title: t('faktura', 'Delete this draft?'),
		subject: { name: barTitle.value, details: customerName.value, amount: money(doc.value.grossTotal) },
		action: t('faktura', 'Delete'),
		icon: mdiTrashCanOutline,
		destructive: true,
	})) {
		return
	}
	busy.value = true
	try {
		clearTimeout(autosaveTimer)
		await inFlight
		await api.documents.remove(props.companyId, props.id, await update.settle(doc.value.revision))
		deleted = true
		emit('close')
	} catch (e) {
		if (!isConflict(e)) {
			showError(errorText(e))
		}
	} finally {
		busy.value = false
	}
}

/**
 * A draft without customer, lines or texts: the user opened "New" and went back
 */
function isEmptyDraft() {
	const p = payload()
	return doc.value?.status === 'draft' && !p.customerId && p.lines.length === 0
		&& !p.title && !p.introText && !p.outroText && !p.buyerReference
}

/**
 * Before leaving: drop an untouched new draft, save pending changes.
 * Returns false (stay) when saving fails, unless the user gives the changes up.
 */
async function beforeLeave() {
	if (deleted || discarded || !doc.value || !editable.value) {
		return true
	}
	// What it sent may differ from what is on screen now
	await inFlight
	if (isEmptyDraft()) {
		try {
			await api.documents.remove(props.companyId, props.id, await update.settle(doc.value.revision))
			deleted = true
		} catch {
			// keeping an empty draft is harmless
		}
		return true
	}
	if (!dirty.value || await save(true)) {
		return true
	}
	discarded = await confirmAction({
		title: t('faktura', 'Leave without saving?'),
		lines: [
			t('faktura', 'The latest changes could not be saved: {error}', { error: saveError }, undefined, { escape: false }),
			t('faktura', 'What was changed since then is lost.'),
		],
		action: t('faktura', 'Leave without saving'),
		destructive: true,
	})
	return discarded
}

/** @param {KeyboardEvent} event Ctrl+S / Cmd+S saves the draft */
function onKeydown(event) {
	if ((event.ctrlKey || event.metaKey) && event.key === 's' && editable.value) {
		event.preventDefault()
		save()
	}
}

/** @param {BeforeUnloadEvent} event closing the tab with unsaved changes */
function onBeforeUnload(event) {
	if (dirty.value) {
		event.preventDefault()
	}
}

watch(() => props.id, load)
onMounted(() => {
	setLeaveGuard(beforeLeave)
	window.addEventListener('keydown', onKeydown)
	window.addEventListener('beforeunload', onBeforeUnload)
	load()
})
onBeforeUnmount(() => {
	clearTimeout(autosaveTimer)
	setLeaveGuard(null)
	window.removeEventListener('keydown', onKeydown)
	window.removeEventListener('beforeunload', onBeforeUnload)
	// Left without the in-app navigation (browser back): save in the background
	if (!deleted && !discarded && !conflict.value && doc.value && editable.value) {
		const { companyId, id } = props
		const data = payload()
		// A save under way changes the revision, so wait for it
		if (isEmptyDraft()) {
			inFlight.then(() => update.settle(doc.value.revision)).then((revision) => api.documents.remove(companyId, id, revision)).catch(() => {})
		} else if (dirty.value || saving.value) {
			inFlight.then(() => JSON.stringify(data) !== savedJson.value && update(data, doc.value.revision))
				.catch((e) => showError(t('faktura', 'Your changes to the draft could not be saved: {error}', { error: errorText(e) })))
		}
	}
})
</script>

<style scoped>
.editor {
	min-height: 100%;
}

.editor__loading {
	margin-top: 48px;
}

.editor__content {
	padding: 16px 16px 48px;
	max-width: 1440px;
}

.docview {
	display: grid;
	grid-template-columns: minmax(0, 1.3fr) minmax(320px, 1fr);
	gap: 24px;
	align-items: start;
}

.docview__paper {
	background-color: var(--color-background-dark);
	border-radius: var(--border-radius-large);
	padding: 12px;
	position: sticky;
	top: 8px;
}

.docview__pdf {
	width: 100%;
	height: calc(100vh - 140px);
	min-height: 480px;
	border: none;
	background-color: white;
}

.docview__side {
	display: flex;
	flex-direction: column;
	gap: 16px;
}

.docview__summary {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 12px;
}

.docview__amount {
	font-size: 1.6em;
	font-variant-numeric: tabular-nums;
}

.docview__customer {
	flex-basis: 100%;
	color: var(--color-text-maxcontrast);
}

.docview__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.docview__files h3 {
	margin: 0 0 4px;
	font-size: 1em;
}

.docview__files ul {
	margin: 0;
	padding: 0;
	list-style: none;
}

.docview__files a {
	text-decoration: underline;
}

.docview__hint {
	color: var(--color-text-maxcontrast);
	margin: 0;
}

.timeline {
	list-style: none;
	margin: 0;
	padding: 0 0 0 20px;
	border-inline-start: 2px solid var(--color-border);
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.timeline li {
	position: relative;
	display: flex;
	flex-wrap: wrap;
	gap: 0 8px;
	color: var(--color-text-maxcontrast);
}

.timeline li::before {
	content: '';
	position: absolute;
	inset-inline-start: -28px;
	top: 4px;
	width: 14px;
	height: 14px;
	border-radius: 50%;
	border: 2px solid var(--color-border-dark);
	background-color: var(--color-main-background);
}

.timeline li.timeline--done {
	color: var(--color-main-text);
}

.timeline li.timeline--done::before {
	border-color: var(--color-success);
	background-color: var(--color-success);
}

.timeline__when,
.timeline__detail {
	color: var(--color-text-maxcontrast);
}

.timeline__detail {
	flex-basis: 100%;
}

.badge {
	border-radius: var(--border-radius-pill);
	padding: 2px 10px;
	background-color: var(--color-background-dark);
	white-space: nowrap;
}

.badge--open,
.badge--sent {
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

.badge--partial {
	background-color: var(--color-warning);
	color: var(--color-warning-text, black);
}

.badge--paid,
.badge--accepted,
.badge--final {
	background-color: var(--color-success);
	color: var(--color-success-text, #fff);
}

.badge--expired,
.badge--overdue,
.badge--rejected {
	background-color: var(--color-error);
	color: var(--color-error-text, #fff);
}

@media (max-width: 1024px) {
	.docview {
		grid-template-columns: minmax(0, 1fr);
	}

	.docview__paper {
		position: static;
		order: 2;
	}

	.docview__pdf {
		height: 70vh;
	}
}

.editor__fix {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 8px;
}

/* Editable document: the sheet that goes out, with a desk beside it */
.doc {
	display: grid;
	grid-template-columns: minmax(0, 1fr) 280px;
	gap: 16px;
	align-items: start;
}

.doc__sheet {
	background-color: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container, 12px);
	padding: clamp(12px, 2vw, 24px);
	box-shadow: 0 1px 3px rgb(0 0 0 / 8%);
}

.doc__head {
	display: grid;
	/* below each other when there is no room for both, also with the navigation open */
	grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr));
	gap: 16px 24px;
	align-items: start;
}

.doc__ref {
	margin: 8px 0 0;
	color: var(--color-text-maxcontrast);
}

.doc__ref a {
	text-decoration: underline;
}

.custcard {
	display: grid;
	grid-template-columns: auto minmax(0, 1fr);
	gap: 12px;
	padding: 12px 14px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.custcard__avatar {
	display: grid;
	place-items: center;
	width: 40px;
	height: 40px;
	border-radius: 50%;
	background-color: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	font-weight: bold;
}

.custcard__main {
	display: flex;
	flex-direction: column;
	min-width: 0;
}

.custcard__name {
	font-size: 1.1em;
}

.custcard__line {
	color: var(--color-text-maxcontrast);
	overflow-wrap: anywhere;
}

.custcard__tags {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 6px;
	margin-top: 6px;
}

.custcard__actions {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin: 6px 0 0 -10px;
}

.chip,
.hintchip {
	display: inline-block;
	border-radius: var(--border-radius-pill);
	background-color: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
	padding: 1px 9px;
	font-size: 0.9em;
	white-space: nowrap;
}

.chip--warn {
	background-color: var(--color-warning);
	color: var(--color-warning-text, #000);
}

.hintchip {
	font-size: 1em;
	padding: 6px 10px;
	border-radius: var(--border-radius-large);
	background-color: var(--color-background-hover);
	white-space: normal;
}

.doc__meta {
	display: grid;
	align-content: start;
	grid-template-columns: max-content minmax(0, 1fr);
	gap: 6px 14px;
	align-items: center;
	margin: 0;
}

.doc__meta dt {
	color: var(--color-text-maxcontrast);
	text-align: start;
	padding: 0;
}

.doc__meta dd {
	margin: 0;
	padding: 0;
}

.doc__period {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 4px 6px;
}

.doc__error {
	flex-basis: 100%;
	color: var(--color-error-text, var(--color-error));
}

.doc__option {
	white-space: normal;
	overflow-wrap: anywhere;
}

.doc__newcustomer {
	margin-inline-start: auto;
}

.doc__title {
	display: block;
	width: 100%;
	margin: 24px 0 8px !important;
	padding: 2px 6px !important;
	height: auto !important;
	font: inherit;
	font-size: 1.6em !important;
	font-weight: bold;
	color: var(--color-main-text);
	background: transparent;
	border: 1px solid transparent;
	border-radius: var(--border-radius-large);
}

.doc__title:hover,
.doc__title:focus {
	border-color: var(--color-border-maxcontrast);
}

.doc__title:disabled {
	border-color: transparent;
}

.doc__title::placeholder {
	color: var(--color-main-text);
	font-size: inherit !important;
	font-weight: bold;
}

.doc__text {
	margin: 8px 0 16px !important;
}

.doc__lines {
	margin: 8px 0 20px;
}

.doc__side {
	display: flex;
	flex-direction: column;
	gap: 14px;
	position: sticky;
	top: 72px;
}

.sidecard {
	background-color: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-container, 12px);
	padding: 14px 16px;
}

.sidecard h3 {
	margin: 0 0 6px;
	font-size: 1em;
	font-weight: bold;
}

.sidecard p {
	margin: 6px 0 0;
}

.totals {
	font-variant-numeric: tabular-nums;
}

.totals > div {
	display: flex;
	justify-content: space-between;
	gap: 12px;
	padding: 2px 0;
}

.totals__gross {
	margin-top: 6px;
	padding-top: 8px !important;
	border-top: 1px solid var(--color-border-dark);
	font-size: 1.3em;
	font-weight: bold;
	white-space: nowrap;
}

.check {
	padding-inline-start: 24px;
	position: relative;
}

.check::before {
	position: absolute;
	inset-inline-start: 0;
	font-weight: bold;
}

.check--ok::before {
	content: '✓';
	color: var(--color-success-text, var(--color-success));
}

.check--todo::before {
	content: '!';
	color: var(--color-warning-text, var(--color-warning));
}

.check__fix {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	margin-top: 8px;
}

.schedule {
	display: grid;
	grid-template-columns: max-content minmax(0, 1fr);
	gap: 2px 12px;
	margin: 0;
}

.schedule dt,
.schedule dd {
	margin: 0;
	padding: 0;
}

.schedule dt {
	color: var(--color-text-maxcontrast);
	text-align: start;
}

.schedule__error {
	color: var(--color-error-text, var(--color-error));
}

.more summary {
	cursor: pointer;
	font-weight: bold;
}

.more summary .muted {
	font-weight: normal;
}

.more__fields {
	display: flex;
	flex-direction: column;
	gap: 10px;
	margin-top: 10px;
}

.more__fields > * {
	margin: 0 !important;
}

.more__discount {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 8px;
}

@media (max-width: 1100px) {
	.doc {
		grid-template-columns: minmax(0, 1fr);
	}

	.doc__side {
		position: static;
	}
}

@media (max-width: 600px) {
	/* saving happens automatically; keep the bar short */
	.editor__save {
		display: none !important;
	}

	.editor__content {
		padding: 8px 8px 48px;
	}

	.doc__sheet {
		padding: 12px;
	}

	/* Label above its field: the dates keep their full width */
	.doc__meta {
		grid-template-columns: minmax(0, 1fr);
		gap: 2px;
	}

	.doc__meta dt:not(:first-child) {
		margin-top: 8px;
	}
}

.muted {
	color: var(--color-text-maxcontrast);
}
</style>
