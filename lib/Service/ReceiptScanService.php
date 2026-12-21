<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Klaus Fischer
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Faktura\Service;

use DateTimeImmutable;
use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Expense\Ai\AnthropicReceiptReader;
use OCA\Faktura\Expense\Ai\ReceiptAiPrompt;
use OCA\Faktura\Expense\Ai\ReceiptAiSettings;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCA\Faktura\Expense\ReceiptTextParser;
use OCA\Faktura\Expense\SupplierMemory;
use OCA\Faktura\Vendor\Smalot\PdfParser\Parser;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\ImageToTextOpticalCharacterRecognition;
use OCP\TaskProcessing\TaskTypes\TextToText;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Suggestions for an expense draft from its receipt file, best source first:
 *
 * 1. structured e-invoice (ZUGFeRD/Factur-X, XRechnung CII/UBL): exact
 * 2. text layer of a PDF: heuristic
 * 3. OCR of a scan or photo through Nextcloud's task processing
 *    ("core:image2text:ocr"), only if an OCR provider app is installed;
 *    runs asynchronously, the editor polls scanResult()
 *
 * With AI reading switched on by the admin (ReceiptAiSettings), receipts
 * that are no e-invoice are read by the Claude API right away (also photos
 * and scans), or their text goes to the Nextcloud Assistant as a background
 * task ("core:text2text") whose result the editor polls like OCR. The
 * heuristic stays the fallback whenever the AI gives no usable answer.
 *
 * Nothing is stored; the suggestion only prefills the editor.
 */
class ReceiptScanService {
	private const OCR_TYPE = ImageToTextOpticalCharacterRecognition::ID;
	private const OCR_MIME = ['image/png', 'image/jpeg', 'image/webp', 'image/tiff', 'application/pdf'];
	/** Below this, a PDF's text layer is treated as missing (scanned PDF) */
	private const MIN_TEXT = 30;
	/** Custom id of an Assistant task for a stored draft: receipt-draft:<company>:<expense> */
	public const DRAFT_TASK = 'receipt-draft:';

	public function __construct(
		private CompanyAccess $access,
		private CompanyMapper $companies,
		private ExpenseMapper $expenses,
		private ExpenseLineMapper $lines,
		private CountryRegistry $countries,
		private IRootFolder $rootFolder,
		private InboundInvoiceReader $einvoices,
		private ReceiptTextParser $textParser,
		private IManager $taskProcessing,
		private ReceiptAiSettings $ai,
		private AnthropicReceiptReader $claude,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{status: 'done'|'pending'|'none', suggestion?: array<string, mixed>, taskId?: int, ocrAvailable?: bool}
	 */
	public function scan(string $userId, int $companyId, string $path): array {
		$this->access->requireEditor($userId, $companyId);
		$file = $this->file($userId, $path);
		if ($file->getSize() > InboundInvoiceReader::MAX_BYTES) {
			return ['status' => 'none', 'ocrAvailable' => false];
		}
		$suggestion = $this->suggest($companyId, $file);
		if ($suggestion !== null && $suggestion['format'] === 'pdf_text' && isset($suggestion['text']) && $this->ai->usesAssistant()) {
			$taskId = $this->scheduleAssistant($userId, $companyId, (string)$suggestion['text'], self::customId($companyId));
			unset($suggestion['text']);
			if ($taskId !== null) {
				// The heuristic result is shown if the AI takes too long
				return ['status' => 'pending', 'taskId' => $taskId, 'ai' => true, 'suggestion' => $suggestion];
			}
		}
		if ($suggestion !== null) {
			unset($suggestion['text']);
			return ['status' => 'done', 'suggestion' => $suggestion];
		}

		$ocr = $this->ocrAvailable($userId);
		if ($ocr && in_array($file->getMimetype(), self::OCR_MIME, true)) {
			try {
				$task = new Task(self::OCR_TYPE, ['input' => [$file->getId()]], Application::APP_ID, $userId, self::customId($companyId));
				$this->taskProcessing->scheduleTask($task);
				return ['status' => 'pending', 'taskId' => (int)$task->getId()];
			} catch (Throwable $e) {
				$this->logger->warning('Could not schedule OCR for a receipt', ['exception' => $e]);
			}
		}
		return ['status' => 'none', 'ocrAvailable' => $ocr];
	}

	/**
	 * Synchronous part of scan(): e-invoice data or the text layer of a PDF.
	 *
	 * @return array<string, mixed>|null
	 */
	public function suggest(int $companyId, File $file): ?array {
		if ($file->getSize() > InboundInvoiceReader::MAX_BYTES) {
			return null;
		}
		$content = $file->getContent();
		$invoice = $this->einvoices->read($content);
		if ($invoice !== null) {
			return $this->checkOwn($companyId, $invoice);
		}
		$text = str_starts_with($content, '%PDF') ? $this->pdfText($content) : '';
		if ($this->ai->usesAnthropic()) {
			$read = $this->readWithClaude($companyId, $content, $file->getMimetype(), $text);
			if ($read !== null) {
				return $read + ($text !== '' ? ['text' => mb_substr($text, 0, 20000)] : []);
			}
		}
		if ($text !== '') {
			if (mb_strlen(trim($text)) >= self::MIN_TEXT) {
				$suggestion = $this->parseText($companyId, $text, 'pdf_text');
				// For recognising fixed costs by a text anywhere on the receipt
				return $suggestion !== null ? $suggestion + ['text' => mb_substr($text, 0, 20000)] : null;
			}
		}
		return null;
	}

	/**
	 * State of an OCR task started by scan().
	 *
	 * @return array{status: 'done'|'pending'|'failed'|'none', suggestion?: array<string, mixed>}
	 */
	public function result(string $userId, int $companyId, int $taskId): array {
		$this->access->requireEditor($userId, $companyId);
		try {
			$task = $this->taskProcessing->getTask($taskId);
		} catch (Throwable) {
			throw new DoesNotExistException('Task not found');
		}
		// Only the user's own receipt tasks of this company
		if ($task->getUserId() !== $userId || $task->getAppId() !== Application::APP_ID || $task->getCustomId() !== self::customId($companyId)) {
			throw new DoesNotExistException('Task not found');
		}
		$ai = $task->getTaskTypeId() === TextToText::ID;
		return match ($task->getStatus()) {
			Task::STATUS_SUCCESSFUL => $ai ? $this->assistantResult($companyId, $task) : $this->ocrResult($companyId, $task),
			Task::STATUS_FAILED, Task::STATUS_CANCELLED => $ai ? $this->assistantResult($companyId, $task) : ['status' => 'failed'],
			default => ['status' => 'pending'],
		};
	}

	/**
	 * Suggestion from a finished (or failed) Nextcloud Assistant task; falls
	 * back to the heuristic on the receipt text sent with the task.
	 *
	 * @return array{status: 'done'|'none', suggestion?: array<string, mixed>}
	 */
	private function assistantResult(int $companyId, Task $task): array {
		$suggestion = $this->fromAssistant($companyId, $task);
		return $suggestion !== null ? ['status' => 'done', 'suggestion' => $suggestion] : ['status' => 'none'];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function fromAssistant(int $companyId, Task $task): ?array {
		$answer = $task->getStatus() === Task::STATUS_SUCCESSFUL ? ($task->getOutput()['output'] ?? null) : null;
		$decoded = is_string($answer) ? ReceiptAiPrompt::decode($answer) : null;
		$suggestion = $decoded !== null ? ReceiptAiPrompt::normalize($decoded, $this->rates($companyId)) : null;
		$prompt = $task->getInput()['input'] ?? '';
		$text = is_string($prompt) && preg_match('/<document>\n(.*)\n<\/document>$/s', $prompt, $m) === 1 ? $m[1] : '';
		$rules = $text !== '' ? $this->parseText($companyId, $text, 'pdf_text') : null;
		if ($suggestion !== null) {
			return $this->checkOwn($companyId, ReceiptAiPrompt::checked($suggestion, $rules));
		}
		return $rules;
	}

	/**
	 * Sends the receipt text to the Nextcloud Assistant ("core:text2text").
	 *
	 * @return ?int task id, null when no provider is set up or scheduling failed
	 */
	public function scheduleAssistant(string $userId, int $companyId, string $text, string $customId): ?int {
		try {
			if (!in_array(TextToText::ID, $this->taskProcessing->getAvailableTaskTypeIds(false, $userId), true)) {
				return null;
			}
			$company = $this->companies->find($companyId);
			$prompt = ReceiptAiPrompt::textPrompt($company->getCountryCode(), [$company->getName()], $company->getVatId(), $text);
			$task = new Task(TextToText::ID, ['input' => $prompt], Application::APP_ID, $userId, $customId);
			$this->taskProcessing->scheduleTask($task);
			return (int)$task->getId();
		} catch (Throwable $e) {
			$this->logger->warning('Receipt AI: could not schedule a Nextcloud Assistant task', ['exception' => $e]);
			return null;
		}
	}

	/**
	 * For a draft created from a heuristic reading (receipt inbox, upload):
	 * asks the Nextcloud Assistant in the background; ReceiptAiListener
	 * fills in the answer if nobody has changed the draft meanwhile.
	 *
	 * @param array<string, mixed> $suggestion as returned by suggest(), with its text
	 */
	public function improveDraftLater(string $userId, int $companyId, int $expenseId, array $suggestion): void {
		if (($suggestion['format'] ?? null) === 'pdf_text' && is_string($suggestion['text'] ?? null) && $this->ai->usesAssistant()) {
			$this->scheduleAssistant($userId, $companyId, $suggestion['text'], self::DRAFT_TASK . $companyId . ':' . $expenseId);
		}
	}

	/** @return array<string, mixed>|null */
	private function readWithClaude(int $companyId, string $content, string $mime, string $text): ?array {
		$company = $this->companies->find($companyId);
		$instruction = ReceiptAiPrompt::instruction($company->getCountryCode(), [$company->getName()], $company->getVatId());
		$answer = $this->claude->read($content, $mime, $text, $instruction);
		$suggestion = $answer !== null ? ReceiptAiPrompt::normalize($answer, $this->rates($companyId)) : null;
		if ($suggestion === null) {
			return null;
		}
		$rules = mb_strlen(trim($text)) >= self::MIN_TEXT ? $this->parseText($companyId, $text, 'pdf_text') : null;
		return $this->checkOwn($companyId, ReceiptAiPrompt::checked($suggestion, $rules));
	}

	/** @return array{status: 'done'|'none', suggestion?: array<string, mixed>} */
	private function ocrResult(int $companyId, Task $task): array {
		$texts = $task->getOutput()['output'] ?? [];
		$text = is_array($texts) ? implode("\n", array_filter($texts, 'is_string')) : '';
		$suggestion = $this->parseText($companyId, $text, 'ocr');
		return $suggestion !== null ? ['status' => 'done', 'suggestion' => $suggestion] : ['status' => 'none'];
	}

	private function ocrAvailable(string $userId): bool {
		try {
			return in_array(self::OCR_TYPE, $this->taskProcessing->getAvailableTaskTypeIds(false, $userId), true);
		} catch (Throwable) {
			return false;
		}
	}

	private function file(string $userId, string $path): File {
		try {
			$node = $this->rootFolder->getUserFolder($userId)->get($path);
		} catch (NotFoundException) {
			throw new ValidationException(['filePath' => 'File not found']);
		}
		if (!$node instanceof File) {
			throw new ValidationException(['filePath' => 'Not a file']);
		}
		return $node;
	}

	private function pdfText(string $content): string {
		try {
			return (new Parser())->parseContent($content)->getText();
		} catch (Throwable) {
			return '';
		}
	}

	/** @return array<string, mixed>|null */
	private function parseText(int $companyId, string $text, string $format): ?array {
		$company = $this->companies->find($companyId);
		$suggestion = $this->textParser->parse($text, $this->rates($companyId), $company->getVatId(), $format, [$company->getName()]);
		return $suggestion !== null ? $this->checkOwn($companyId, $suggestion) : null;
	}

	/** @return list<string> VAT rates of the company's country today, e.g. ['20', '13', '10', '0'] */
	private function rates(int $companyId): array {
		$rates = [];
		foreach ($this->countries->get($this->companies->find($companyId)->getCountryCode())->getVatRates(new DateTimeImmutable()) as $rate) {
			$rates[] = str_contains($rate->rate, '.') ? rtrim(rtrim($rate->rate, '0'), '.') : $rate->rate;
		}
		return array_values(array_unique($rates));
	}

	/**
	 * Adds warnings that need the company's data: own invoice, duplicate.
	 *
	 * @param array<string, mixed> $suggestion
	 * @return array<string, mixed>
	 */
	private function checkOwn(int $companyId, array $suggestion): array {
		$suggestion = $this->learn($companyId, $suggestion);
		$vatId = $suggestion['supplierVatId'] ?? null;
		$number = $suggestion['invoiceNumber'] ?? null;
		if (is_string($number) && $this->expenses->existsReceipt($companyId, $number, is_string($vatId) ? $vatId : null, $suggestion['supplierName'] ?? null)) {
			$suggestion['warnings'][] = 'duplicate';
		}
		$own = $this->companies->find($companyId)->getVatId();
		if (is_string($vatId) && $own !== null && strcasecmp((string)preg_replace('/\s+/', '', $own), $vatId) === 0) {
			// The company is the seller: an outgoing invoice, not a receipt
			$suggestion['warnings'][] = 'own_invoice';
		}
		return $suggestion;
	}

	/**
	 * Takes over name, category, VAT rate and split of the supplier's last
	 * checked expense (see SupplierMemory).
	 *
	 * @param array<string, mixed> $suggestion
	 * @return array<string, mixed>
	 */
	private function learn(int $companyId, array $suggestion): array {
		$vatId = is_string($suggestion['supplierVatId'] ?? null) ? $suggestion['supplierVatId'] : null;
		$name = is_string($suggestion['supplierName'] ?? null) ? $suggestion['supplierName'] : null;
		try {
			$checked = $this->expenses->findLatestChecked($companyId, $vatId, $vatId === null ? $name : null);
			if ($checked === null) {
				return $suggestion;
			}
			return SupplierMemory::apply($suggestion, $checked, $this->lines->findByExpense($companyId, (int)$checked->getId()));
		} catch (Throwable $e) {
			$this->logger->warning('Receipt scan: cannot apply the supplier\'s last expense', ['exception' => $e]);
			return $suggestion;
		}
	}

	private static function customId(int $companyId): string {
		return 'receipt:' . $companyId;
	}
}
