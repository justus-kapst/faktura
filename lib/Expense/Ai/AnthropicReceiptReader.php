<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Expense\Ai;

use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads a receipt with the Claude API (Messages API, structured output).
 *
 * The file goes as a document (PDF) or an image block, so layout, footers
 * and scans are read as a person would see them; other files go as text.
 * Nextcloud's HTTP client is used instead of Anthropic's PHP SDK so the
 * admin's proxy and certificate settings apply and no further library has
 * to be bundled.
 */
class AnthropicReceiptReader {
	public const URL = 'https://api.anthropic.com/v1/messages';
	public const API_VERSION = '2026-10-21';
	/** Larger files are not sent (API limit 32 MB per request, base64 grows by a third) */
	public const MAX_BYTES = 10 * 1024 * 1024;
	private const IMAGE_MIME = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

	public function __construct(
		private IClientService $clients,
		private ReceiptAiSettings $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @param string $mime of $content
	 * @param string $text the text layer, used when the file cannot be sent
	 * @return array<string, mixed>|null the decoded answer, null on any failure
	 */
	public function read(string $content, string $mime, string $text, string $instruction): ?array {
		$key = $this->settings->apiKey();
		if ($key === '') {
			return null;
		}
		if (strlen($content) <= self::MAX_BYTES && $mime === 'application/pdf') {
			$file = ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($content)]];
		} elseif (strlen($content) <= self::MAX_BYTES && in_array($mime, self::IMAGE_MIME, true)) {
			$file = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($content)]];
		} elseif (trim($text) !== '') {
			$file = ['type' => 'text', 'text' => "<document>\n" . mb_substr($text, 0, 30000) . "\n</document>"];
		} else {
			return null;
		}
		$body = [
			'model' => $this->settings->model(),
			'max_tokens' => 4096,
			'system' => $instruction,
			'output_config' => [
				'effort' => 'low',
				'format' => ['type' => 'json_schema', 'schema' => ReceiptAiPrompt::schema()],
			],
			'messages' => [[
				'role' => 'user',
				'content' => [$file, ['type' => 'text', 'text' => 'Read this receipt.']],
			]],
		];
		try {
			$response = $this->clients->newClient()->post(self::URL, [
				'json' => $body,
				'timeout' => 90,
				'headers' => [
					'x-api-key' => $key,
					'anthropic-version' => self::API_VERSION,
					'content-type' => 'application/json',
				],
			]);
			$data = json_decode((string)$response->getBody(), true, 64, JSON_THROW_ON_ERROR);
		} catch (Throwable $e) {
			// Never log the request: it holds the key and the receipt
			$this->logger->warning('Receipt AI: the Claude API request failed: ' . self::reason($e));
			return null;
		}
		if (!is_array($data) || ($data['stop_reason'] ?? null) !== 'end_turn') {
			$this->logger->info('Receipt AI: no usable answer from the Claude API', ['stop_reason' => is_array($data) ? ($data['stop_reason'] ?? null) : null]);
			return null;
		}
		foreach ($data['content'] ?? [] as $block) {
			if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
				return ReceiptAiPrompt::decode($block['text']);
			}
		}
		return null;
	}

	/** HTTP status and the API's error message, without request data */
	private static function reason(Throwable $e): string {
		$message = get_class($e);
		if (method_exists($e, 'getResponse') && ($r = $e->getResponse()) !== null && method_exists($r, 'getStatusCode')) {
			$message .= ' ' . $r->getStatusCode();
			try {
				$error = json_decode((string)$r->getBody(), true, 8, JSON_THROW_ON_ERROR)['error']['message'] ?? null;
				if (is_string($error)) {
					$message .= ': ' . mb_substr($error, 0, 300);
				}
			} catch (Throwable) {
			}
		}
		return $message;
	}
}
