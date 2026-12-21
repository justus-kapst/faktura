<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense\Ai;

use OCA\Faktura\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Admin settings for reading receipts with AI. Off by default.
 *
 * - "assistant": the text of the receipt goes to Nextcloud's own AI
 *   (Task processing, "Free text to text prompt"), i.e. whatever provider the
 *   admin set up in the Nextcloud Assistant: a local model (llm2), or OpenAI
 *   and compatible services through the OpenAI integration app. Runs in the
 *   background; results arrive after a short while.
 * - "anthropic": the receipt file itself (PDF or image) goes to the Claude
 *   API of Anthropic with the admin's API key. The content leaves this
 *   server; the admin page says so.
 *
 * The API key is stored as a sensitive app config value (encrypted at rest,
 * hidden in config listings) and never sent back to the browser.
 */
class ReceiptAiSettings {
	public const MODES = ['off', 'assistant', 'anthropic'];
	public const DEFAULT_MODEL = 'claude-opus-5-5';
	private const KEY_MODE = 'receipt_ai_mode';
	private const KEY_MODEL = 'receipt_ai_model';
	private const KEY_API_KEY = 'receipt_ai_api_key';

	public function __construct(
		private IAppConfig $config,
	) {
	}

	public function mode(): string {
		$mode = $this->config->getValueString(Application::APP_ID, self::KEY_MODE, 'off');
		return in_array($mode, self::MODES, true) ? $mode : 'off';
	}

	public function model(): string {
		return $this->config->getValueString(Application::APP_ID, self::KEY_MODEL, '') ?: self::DEFAULT_MODEL;
	}

	public function apiKey(): string {
		return $this->config->getValueString(Application::APP_ID, self::KEY_API_KEY, '', true);
	}

	/** Whether receipts are sent to Anthropic now (mode and key set) */
	public function usesAnthropic(): bool {
		return $this->mode() === 'anthropic' && $this->apiKey() !== '';
	}

	public function usesAssistant(): bool {
		return $this->mode() === 'assistant';
	}

	/**
	 * @param ?string $apiKey null keeps the stored key, '' deletes it
	 */
	public function save(string $mode, string $model, ?string $apiKey): void {
		$this->config->setValueString(Application::APP_ID, self::KEY_MODE, in_array($mode, self::MODES, true) ? $mode : 'off');
		$model = trim($model);
		$this->config->setValueString(Application::APP_ID, self::KEY_MODEL, preg_match('/^[a-z0-9][a-z0-9.\-]{2,80}$/', $model) === 1 ? $model : '');
		if ($apiKey === '') {
			$this->config->deleteKey(Application::APP_ID, self::KEY_API_KEY);
		} elseif ($apiKey !== null) {
			$this->config->setValueString(Application::APP_ID, self::KEY_API_KEY, trim($apiKey), true, true);
		}
	}

	/** @return array{mode: string, model: string, hasApiKey: bool} for the admin page; never the key */
	public function toArray(): array {
		return ['mode' => $this->mode(), 'model' => $this->model(), 'hasApiKey' => $this->apiKey() !== ''];
	}
}
