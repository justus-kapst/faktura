<?php
// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later
/** @var array $_ */
/** @var \OCP\IL10N $l */
?>
<style>
	#faktura-admin-mcp .faktura-mcp-group-item { margin-bottom: 14px; }
	#faktura-admin-mcp .faktura-mcp-group-item label { font-weight: bold; }
	#faktura-admin-mcp .faktura-mcp-group-hint,
	#faktura-admin-mcp .faktura-mcp-group-tools { margin: 6px 0 0 30px !important; }
	#faktura-admin-mcp .faktura-mcp-group-tools { font-family: monospace; font-size: 0.85em; color: var(--color-text-maxcontrast); }
	#faktura-admin-mcp .faktura-mcp-switch {
		max-width: 720px; margin: 16px 0 24px; padding: 14px 18px;
		border: 2px solid var(--color-border-dark); border-left-width: 6px;
		border-radius: var(--border-radius-large); background: var(--color-background-hover);
	}
	#faktura-admin-mcp .faktura-mcp-switch.is-on { border-color: var(--color-success); }
	#faktura-admin-mcp .faktura-mcp-switch label { font-size: 1.15em; font-weight: bold; }
	#faktura-admin-mcp .faktura-mcp-switch .settings-hint { margin: 6px 0 0 30px; }
	#faktura-admin-mcp fieldset { border: 0; margin: 0; padding: 0; min-width: 0; }
	#faktura-admin-mcp fieldset:disabled { opacity: 0.5; }
</style>
<div id="faktura-admin-mcp" class="section" data-endpoint="<?php p($_['endpoint']); ?>">
	<h2><?php p($l->t('MCP server for AI assistants')); ?></h2>
	<p class="settings-hint">
		<?php p($l->t('With the Model Context Protocol (MCP), AI assistants such as Claude can work with Faktura: answer questions about invoices and customers or prepare drafts. Every user connects with their own Nextcloud app password and only sees the companies they are a member of, with the same rights as in the app.')); ?>
	</p>

	<div id="faktura-mcp-switch" class="faktura-mcp-switch<?php if ($_['enabled']) {
		print_unescaped(' is-on');
	} ?>">
		<input type="checkbox" id="faktura-mcp-enabled" class="checkbox" <?php if ($_['enabled']) {
			print_unescaped('checked');
		} ?>>
		<label for="faktura-mcp-enabled"><?php p($l->t('Enable MCP server')); ?></label>
		<p id="faktura-mcp-state-off" class="settings-hint" <?php if ($_['enabled']) {
			print_unescaped('hidden');
		} ?>><?php p($l->t('The MCP server is off: AI assistants cannot access Faktura. Only enable it if users of this Nextcloud really want to work with Faktura through an AI assistant.')); ?></p>
		<p id="faktura-mcp-state-on" class="settings-hint" <?php if (!$_['enabled']) {
			print_unescaped('hidden');
		} ?>><?php p($l->t('The MCP server is on: users can connect AI assistants with an app password, limited to the tools allowed below.')); ?></p>
	</div>

	<fieldset id="faktura-mcp-details" <?php if (!$_['enabled']) {
		print_unescaped('disabled');
	} ?>>
	<p>
		<label for="faktura-mcp-endpoint"><?php p($l->t('Server address for MCP clients')); ?></label><br>
		<input type="text" id="faktura-mcp-endpoint" readonly value="<?php p($_['endpoint']); ?>" style="width: min(100%, 560px);">
	</p>
	<p class="settings-hint">
		<?php p($l->t('Authentication: create an app password under Personal settings → Security → Devices & sessions and send it as "Authorization: Bearer <app password>" (or with HTTP Basic auth and the user name).')); ?>
	</p>

	<h3><?php p($l->t('Allowed tools')); ?></h3>
	<p class="settings-hint">
		<?php p($l->t('By default only reading and creating drafts is allowed. Everything else changes data, issues documents or sends e-mail on behalf of the user; enable it only if your users want that.')); ?>
	</p>
	<ul id="faktura-mcp-groups">
		<?php foreach ($_['groups'] as $key => [$label, $description, $default]) { ?>
			<li class="faktura-mcp-group-item">
				<input type="checkbox" id="faktura-mcp-group-<?php p($key); ?>" class="checkbox faktura-mcp-group" value="<?php p($key); ?>"
					<?php if (in_array($key, $_['enabledGroups'], true)) {
						print_unescaped('checked');
					} ?>>
				<label for="faktura-mcp-group-<?php p($key); ?>">
					<?php p($l->t($label)); ?><?php if ($default) { ?> <em>(<?php p($l->t('default')); ?>)</em><?php } ?>
				</label>
				<p class="settings-hint faktura-mcp-group-hint"><?php p($l->t($description)); ?></p>
				<p class="faktura-mcp-group-tools"><?php p(implode(', ', $_['toolNames'][$key] ?? [])); ?></p>
			</li>
		<?php } ?>
	</ul>
	</fieldset>
	<p><span id="faktura-mcp-status" class="msg" aria-live="polite"></span></p>
</div>

<?php $ai = $_['receiptAi']; ?>
<div id="faktura-admin-receipt-ai" class="section">
	<h2><?php p($l->t('Read receipts with AI')); ?></h2>
	<p class="settings-hint">
		<?php p($l->t('Receipts that are no e-invoice (plain PDFs, scans, photos) are read by rules, which often miss the supplier or the receipt number. An AI reads them much like a person would. Off by default; every result stays a draft that a person checks before booking.')); ?>
	</p>
	<ul class="faktura-ai-modes">
		<li>
			<input type="radio" name="faktura-ai-mode" id="faktura-ai-mode-off" class="radio" value="off" <?php if ($ai['mode'] === 'off') {
				print_unescaped('checked');
			} ?>>
			<label for="faktura-ai-mode-off"><?php p($l->t('Off: read by rules only')); ?></label>
		</li>
		<li>
			<input type="radio" name="faktura-ai-mode" id="faktura-ai-mode-assistant" class="radio" value="assistant" <?php if ($ai['mode'] === 'assistant') {
				print_unescaped('checked');
			} ?>>
			<label for="faktura-ai-mode-assistant"><?php p($l->t('Nextcloud Assistant')); ?></label>
			<p class="settings-hint faktura-ai-hint">
				<?php p($l->t('The text of the receipt goes to the AI provider set up for the Nextcloud Assistant ("Free text to text prompt"): a local model on your own server, or a service such as OpenAI through its integration app. The result arrives in the background after a short while.')); ?>
				<?php if (!$_['assistantAvailable']) { ?>
					<br><strong><?php p($l->t('No provider for "Free text to text prompt" is installed yet: set one up under Administration settings → Artificial intelligence.')); ?></strong>
				<?php } ?>
			</p>
		</li>
		<li>
			<input type="radio" name="faktura-ai-mode" id="faktura-ai-mode-anthropic" class="radio" value="anthropic" <?php if ($ai['mode'] === 'anthropic') {
				print_unescaped('checked');
			} ?>>
			<label for="faktura-ai-mode-anthropic"><?php p($l->t('Claude (Anthropic API)')); ?></label>
			<p class="settings-hint faktura-ai-hint">
				<?php p($l->t('The receipt file itself (PDF or image) is sent to Anthropic and read right away, scans and photos too. Needs an API key from console.anthropic.com; each receipt costs about one cent.')); ?>
			</p>
			<p class="faktura-ai-warning">
				<?php p($l->t('Receipts leave this server: they are processed by Anthropic PBC (USA) under its commercial terms. Receipts can contain personal data. Check that this is allowed for your business (GDPR: data processing agreement, transfer to a third country) before switching it on.')); ?>
			</p>
			<p class="faktura-ai-hint">
				<label for="faktura-ai-key"><?php p($l->t('API key')); ?></label><br>
				<input type="password" id="faktura-ai-key" autocomplete="off" style="width: min(100%, 420px);"
					placeholder="<?php p($ai['hasApiKey'] ? $l->t('Stored. Enter a new key to replace it.') : 'sk-ant-…'); ?>">
				<button type="button" id="faktura-ai-key-remove" class="button" <?php if (!$ai['hasApiKey']) {
					print_unescaped('hidden');
				} ?>><?php p($l->t('Remove key')); ?></button>
			</p>
			<p class="faktura-ai-hint">
				<label for="faktura-ai-model"><?php p($l->t('Model')); ?></label><br>
				<input type="text" id="faktura-ai-model" value="<?php p($ai['model']); ?>" placeholder="<?php p($_['receiptAiDefaultModel']); ?>" style="width: min(100%, 420px);">
				<br><span class="settings-hint"><?php p($l->t('Default: %s. A smaller model such as claude-haiku-5-5 is cheaper.', [$_['receiptAiDefaultModel']])); ?></span>
			</p>
		</li>
	</ul>
	<p><button type="button" id="faktura-ai-save" class="button primary"><?php p($l->t('Save')); ?></button>
		<span id="faktura-ai-status" class="msg" aria-live="polite"></span></p>
</div>
<style>
	#faktura-admin-receipt-ai .faktura-ai-modes li { margin-bottom: 14px; }
	#faktura-admin-receipt-ai .faktura-ai-modes label { font-weight: bold; }
	#faktura-admin-receipt-ai .faktura-ai-hint { margin: 6px 0 0 30px !important; }
	#faktura-admin-receipt-ai .faktura-ai-hint label { font-weight: normal; }
	#faktura-admin-receipt-ai .faktura-ai-warning {
		max-width: 720px; margin: 8px 0 0 30px; padding: 10px 14px;
		border-left: 4px solid var(--color-warning); background: var(--color-background-hover);
		border-radius: var(--border-radius);
	}
</style>
