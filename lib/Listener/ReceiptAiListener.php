<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Listener;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Db\Expense;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Service\ExpenseImportService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\ReceiptScanService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Fills a receipt-inbox draft with the answer of the Nextcloud Assistant
 * (see ReceiptScanService::improveDraftLater()), but only while the draft is
 * untouched: once a person has saved it, their values win and the answer is
 * dropped.
 *
 * Nextcloud concept: task processing runs AI tasks in the background and
 * dispatches TaskSuccessfulEvent when one is done; the task's custom id
 * tells which draft it belongs to.
 *
 * @template-implements IEventListener<Event>
 */
class ReceiptAiListener implements IEventListener {
	public function __construct(
		private ExpenseMapper $expenses,
		private ExpenseService $expenseService,
		private ReceiptScanService $scans,
		private ExpenseImportService $imports,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof TaskSuccessfulEvent) {
			return;
		}
		$task = $event->getTask();
		if ($task->getAppId() !== Application::APP_ID
			|| preg_match('/^' . preg_quote(ReceiptScanService::DRAFT_TASK, '/') . '(\d+):(\d+)$/', (string)$task->getCustomId(), $m) !== 1
			|| $task->getUserId() === null) {
			return;
		}
		[$companyId, $expenseId] = [(int)$m[1], (int)$m[2]];
		try {
			/** @var Expense $expense */
			$expense = $this->expenses->findInCompany($companyId, $expenseId);
			if (!self::untouched($expense)) {
				return;
			}
			$suggestion = $this->scans->fromAssistant($companyId, $task);
			if ($suggestion === null || ($suggestion['format'] ?? null) !== 'ai') {
				return;
			}
			// What the AI does not know stays as it is (note from the mail, payment day, …)
			$input = ExpenseImportService::input($suggestion) + array_filter([
				'supplierName' => $expense->getSupplierName(),
				'supplierVatId' => $expense->getSupplierVatId(),
				'supplierCountry' => $expense->getSupplierCountry(),
				'receiptNumber' => $expense->getReceiptNumber(),
				'receiptDate' => $expense->getReceiptDate(),
				'paidOn' => $expense->getPaidOn(),
				'paymentMethod' => $expense->getPaymentMethod(),
				'note' => $this->imports->withWarnings((string)$task->getUserId(), $expense->getNote(), $suggestion),
			], fn ($v) => $v !== null && $v !== '');
			$updated = $this->expenseService->update($task->getUserId(), $companyId, $expenseId, $input);
			// Still unchecked by a person: keep it out of the supplier memory
			$updated->setUpdatedAt((int)$updated->getCreatedAt());
			$this->expenses->update($updated);
		} catch (Throwable $e) {
			$this->logger->warning('Receipt AI: could not fill in a draft from the Nextcloud Assistant', ['exception' => $e, 'expense' => $expenseId]);
		}
	}

	private static function untouched(Expense $e): bool {
		return $e->getStatus() === 'draft' && $e->getFixedCostId() === null
			&& (int)$e->getUpdatedAt() - (int)$e->getCreatedAt() <= ExpenseMapper::CHECKED_AFTER_SECONDS;
	}
}
