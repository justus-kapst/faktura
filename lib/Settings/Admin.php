<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Settings;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Expense\Ai\ReceiptAiSettings;
use OCA\Faktura\Mcp\McpServer;
use OCA\Faktura\Mcp\McpSettings;
use OCA\Faktura\Mcp\Tool;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\TaskTypes\TextToText;
use OCP\Util;

/**
 * Admin settings page of Faktura (Administration settings → Faktura):
 * MCP server on/off and the tool groups it offers; reading receipts with AI.
 */
class Admin implements ISettings {
	public function __construct(
		private McpSettings $settings,
		private McpServer $server,
		private IURLGenerator $urls,
		private ReceiptAiSettings $receiptAi,
		private IManager $taskProcessing,
	) {
	}

	public function getForm(): TemplateResponse {
		Util::addScript(Application::APP_ID, Application::APP_ID . '-admin');
		$tools = [];
		foreach ($this->server->allTools() as $tool) {
			$tools[$tool->group][] = $tool;
		}
		return new TemplateResponse(Application::APP_ID, 'admin', [
			'enabled' => $this->settings->isEnabled(),
			'groups' => McpSettings::GROUPS,
			'enabledGroups' => $this->settings->enabledGroups(),
			'defaultGroups' => McpSettings::defaultGroups(),
			'toolNames' => array_map(static fn (array $list): array => array_map(static fn (Tool $t): string => $t->name, $list), $tools),
			'endpoint' => $this->urls->linkToRouteAbsolute('faktura.mcp.post'),
			'receiptAi' => $this->receiptAi->toArray(),
			'receiptAiDefaultModel' => ReceiptAiSettings::DEFAULT_MODEL,
			'assistantAvailable' => $this->assistantAvailable(),
		], '');
	}

	private function assistantAvailable(): bool {
		try {
			return in_array(TextToText::ID, $this->taskProcessing->getAvailableTaskTypeIds(), true);
		} catch (\Throwable) {
			return false;
		}
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 10;
	}
}
