<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Country\At\AtCountryModule;
use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\ExpenseLineMapper;
use OCA\Faktura\Db\ExpenseMapper;
use OCA\Faktura\Expense\Ai\AnthropicReceiptReader;
use OCA\Faktura\Expense\Ai\ReceiptAiSettings;
use OCA\Faktura\Expense\InboundInvoiceReader;
use OCA\Faktura\Expense\ReceiptTextParser;
use OCA\Faktura\Service\CompanyAccess;
use OCA\Faktura\Service\ReceiptScanService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ReceiptScanServiceTest extends TestCase {
	private IManager&MockObject $tasks;
	private Folder&MockObject $folder;
	private ReceiptScanService $service;
	private string $aiMode = 'off';
	private ?array $claudeAnswer = null;

	protected function setUp(): void {
		$this->tasks = $this->createMock(IManager::class);
		$this->service = $this->service($this->tasks);
	}

	private function service(IManager $tasks): ReceiptScanService {
		$ai = $this->createMock(ReceiptAiSettings::class);
		$ai->method('usesAnthropic')->willReturnCallback(fn () => $this->aiMode === 'anthropic');
		$ai->method('usesAssistant')->willReturnCallback(fn () => $this->aiMode === 'assistant');
		$claude = $this->createMock(AnthropicReceiptReader::class);
		$claude->method('read')->willReturnCallback(fn () => $this->claudeAnswer);
		$company = new Company();
		$company->setCountryCode('AT');
		$company->setVatId('ATU12345678');
		$company->setName('Muster IT e.U.');
		$companies = $this->createMock(CompanyMapper::class);
		$companies->method('find')->willReturn($company);
		$this->folder = $this->createMock(Folder::class);
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturn($this->folder);
		return new ReceiptScanService(
			$this->createMock(CompanyAccess::class), $companies, $this->createMock(ExpenseMapper::class), $this->createMock(ExpenseLineMapper::class), new CountryRegistry([new AtCountryModule()]), $root,
			new InboundInvoiceReader(), new ReceiptTextParser(), $tasks, $ai, $claude, new NullLogger(),
		);
	}

	private function photo(): File&MockObject {
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(1000);
		$file->method('getContent')->willReturn("\xFF\xD8\xFF\xE0 jpeg");
		$file->method('getMimetype')->willReturn('image/jpeg');
		$file->method('getId')->willReturn(42);
		$this->folder->method('get')->willReturn($file);
		return $file;
	}

	public function testPhotoWithoutOcrProvider(): void {
		$this->photo();
		$this->tasks->method('getAvailableTaskTypeIds')->willReturn([]);
		$this->tasks->expects($this->never())->method('scheduleTask');
		$this->assertSame(['status' => 'none', 'ocrAvailable' => false], $this->service->scan('alice', 7, '/bon.jpg'));
	}

	public function testPhotoIsSentToOcr(): void {
		$this->photo();
		$this->tasks->method('getAvailableTaskTypeIds')->willReturn(['core:image2text:ocr']);
		$this->tasks->expects($this->once())->method('scheduleTask')->willReturnCallback(function (Task $task): void {
			$this->assertSame(['input' => [42]], $task->getInput());
			$this->assertSame('alice', $task->getUserId());
			$this->assertSame('receipt:7', $task->getCustomId());
			$task->setId(99);
		});
		$this->assertSame(['status' => 'pending', 'taskId' => 99], $this->service->scan('alice', 7, '/bon.jpg'));
	}

	public function testOcrResultIsParsed(): void {
		$task = new Task('core:image2text:ocr', ['input' => [42]], 'faktura', 'alice', 'receipt:7');
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setOutput(['output' => ["Café Central\nSumme EUR 12,40\n10 %\n02.12.2026"]]);
		$this->tasks->method('getTask')->willReturn($task);
		$result = $this->service->result('alice', 7, 99);
		$this->assertSame('done', $result['status']);
		$this->assertSame('ocr', $result['suggestion']['format'] ?? null);
		$this->assertSame([['amount' => '12.40', 'vatRate' => '10', 'category' => 'other', 'description' => '']], $result['suggestion']['lines'] ?? null);
	}

	public function testForeignTasksAreHidden(): void {
		foreach ([['bob', 'receipt:7', 'faktura'], ['alice', 'receipt:8', 'faktura'], ['alice', 'receipt:7', 'other_app']] as [$user, $custom, $app]) {
			$tasks = $this->createMock(IManager::class);
			$tasks->method('getTask')->willReturn(new Task('core:image2text:ocr', [], $app, $user, $custom));
			try {
				$this->service($tasks)->result('alice', 7, 99);
				$this->fail("Task of $user/$custom/$app was returned");
			} catch (DoesNotExistException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	private function pdf(): File&MockObject {
		$dompdf = new \OCA\Faktura\Vendor\Dompdf\Dompdf();
		$dompdf->loadHtml('<p>Herr</p><p>Max Muster</p><p>Ring 1</p><p>1010 Wien</p><p>Rechnung Nr. 2026/0815 vom 03.11.2026</p><p>Gesamtbetrag EUR 90,00</p><p>Elektro Huber GmbH, UID ATU87654321</p>');
		$dompdf->render();
		$content = (string)$dompdf->output();
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(strlen($content));
		$file->method('getContent')->willReturn($content);
		$file->method('getMimetype')->willReturn('application/pdf');
		$file->method('getId')->willReturn(43);
		$this->folder->method('get')->willReturn($file);
		return $file;
	}

	public function testClaudeAnswerIsUsedAndChecked(): void {
		$this->aiMode = 'anthropic';
		$this->claudeAnswer = [
			'supplierName' => 'Elektro Huber GmbH', 'supplierVatId' => 'ATU 87654321', 'supplierCountry' => 'at', 'invoiceNumber' => '2026/0815',
			'issueDate' => '2026-11-03', 'dueDate' => null, 'currency' => 'EUR', 'total' => '90.00', 'creditNote' => false, 'paymentMethod' => 'card',
			'lines' => [['description' => 'Kabel', 'amount' => '60,00', 'vatRate' => '20'], ['description' => 'Buch', 'amount' => '30.00', 'vatRate' => '10%']],
		];
		$this->pdf();
		$result = $this->service->scan('alice', 7, '/a.pdf');
		$s = $result['suggestion'];
		$this->assertSame('ai', $s['format']);
		$this->assertSame('ATU87654321', $s['supplierVatId']);
		$this->assertSame('AT', $s['supplierCountry']);
		$this->assertSame(['60.00', '30.00'], array_column($s['lines'], 'amount'));
		$this->assertSame(['20', '10'], array_column($s['lines'], 'vatRate'));
		$this->assertArrayNotHasKey('text', $s);
	}

	public function testUnusableClaudeAnswerFallsBackToRules(): void {
		$this->aiMode = 'anthropic';
		$this->claudeAnswer = null;
		$this->pdf();
		$s = $this->service->scan('alice', 7, '/a.pdf')['suggestion'];
		$this->assertSame('pdf_text', $s['format']);
		$this->assertSame('Elektro Huber GmbH', $s['supplierName']);
	}

	public function testAssistantRunsInTheBackgroundWithTheRuleResultAsFallback(): void {
		$this->aiMode = 'assistant';
		$this->pdf();
		$this->tasks->method('getAvailableTaskTypeIds')->willReturn(['core:text2text']);
		$this->tasks->expects($this->once())->method('scheduleTask')->willReturnCallback(function (Task $task): void {
			$this->assertSame('core:text2text', $task->getTaskTypeId());
			$this->assertStringContainsString('Muster IT e.U.', $task->getInput()['input']);
			$this->assertStringContainsString('Elektro Huber GmbH', $task->getInput()['input']);
			$task->setId(5);
		});
		$result = $this->service->scan('alice', 7, '/a.pdf');
		$this->assertSame('pending', $result['status']);
		$this->assertTrue($result['ai']);
		$this->assertSame('pdf_text', $result['suggestion']['format']);
	}

	public function testAssistantAnswerAndBrokenAnswer(): void {
		$prompt = "Read this.\n\nText of the document:\n<document>\nShop GmbH\nRechnung Nr. 77\nSumme 3,00\n</document>";
		$task = new Task('core:text2text', ['input' => $prompt], 'faktura', 'alice', 'receipt:7');
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setOutput(['output' => "Here you go:\n```json\n{\"supplierName\": \"Shop GmbH\", \"invoiceNumber\": \"77\", \"total\": \"3.00\", \"lines\": [{\"description\": null, \"amount\": \"3.00\", \"vatRate\": \"20\"}]}\n```"]);
		$this->tasks->method('getTask')->willReturn($task);
		$s = $this->service->result('alice', 7, 5)['suggestion'];
		$this->assertSame('ai', $s['format']);
		$this->assertSame('77', $s['invoiceNumber']);

		$task->setOutput(['output' => 'Sorry, I cannot help with that.']);
		$s = $this->service->result('alice', 7, 5)['suggestion'];
		$this->assertSame('pdf_text', $s['format'], 'rules on the text sent with the task');
		$this->assertSame('77', $s['invoiceNumber']);
	}
}
