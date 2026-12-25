<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Mcp;

use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Mcp\McpServer;
use OCA\Faktura\Mcp\McpSettings;
use OCA\Faktura\Service\CashBookService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/** Tool calls through the MCP server against the real services and database. */
final class McpServerTest extends TestCase {
	private const TABLES = ['faktura_cash_books', 'faktura_cash_entries', 'faktura_cash_counts', 'faktura_cash_closings', 'faktura_sepa_mandates', 'faktura_bank_accounts', 'faktura_payments', 'faktura_expense_lines', 'faktura_expenses', 'faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_customers',
		'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];

	private McpServer $server;
	private McpSettings $settings;
	/** @var list<int> */
	private array $companyIds = [];
	private int $id = 0;

	protected function setUp(): void {
		$this->server = Server::get(McpServer::class);
		$this->settings = Server::get(McpSettings::class);
		$this->settings->save(true, McpSettings::defaultGroups());
	}

	protected function tearDown(): void {
		$this->settings->save(true, McpSettings::defaultGroups());
		$db = Server::get(IDBConnection::class);
		foreach ($this->companyIds as $id) {
			foreach (self::TABLES as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($id)))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
		}
	}

	private function company(): array {
		$company = Server::get(CompanyService::class)->create('mcp-alice', [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'email' => 'office@muster.test',
			'iban' => 'AT611904300234573201', 'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		]);
		$this->companyIds[] = $company->getId();
		$customer = Server::get(CustomerService::class)->create('mcp-alice', $company->getId(), [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Ring 2', 'postalCode' => '8010', 'city' => 'Graz',
		]);
		return [$company->getId(), $customer->getId()];
	}

	/** @return array{0: bool, 1: mixed} isError and decoded JSON */
	private function call(string $user, string $tool, array $arguments = []): array {
		$response = $this->server->handle(['jsonrpc' => '2.0', 'id' => ++$this->id, 'method' => 'tools/call',
			'params' => ['name' => $tool, 'arguments' => $arguments]], $user)['body'];
		self::assertArrayHasKey('result', $response, json_encode($response));
		return [$response['result']['isError'], json_decode($response['result']['content'][0]['text'], true)];
	}

	public function testDraftWorkflow(): void {
		[$companyId, $customerId] = $this->company();
		[$error, $draft] = $this->call('mcp-alice', 'create_document_draft', [
			'companyId' => $companyId, 'type' => 'invoice', 'customerId' => $customerId,
			'lines' => [['name' => 'Programmierung', 'quantity' => 12.5, 'unitCode' => 'HUR', 'unitPrice' => '95']],
		]);
		self::assertFalse($error, json_encode($draft));
		self::assertSame('draft', $draft['status']);
		self::assertSame(118750, $draft['netTotal']);
		self::assertSame('12.5', $draft['lines'][0]['quantity']);

		[$error, $updated] = $this->call('mcp-alice', 'update_document_draft', ['companyId' => $companyId, 'id' => $draft['id'], 'title' => 'Dezember']);
		self::assertFalse($error);
		self::assertSame('Dezember', $updated['title']);
		self::assertCount(1, $updated['lines'], 'lines stay when not given');

		[$error, $list] = $this->call('mcp-alice', 'list_documents', ['companyId' => $companyId, 'query' => 'beispiel']);
		self::assertFalse($error);
		self::assertSame([$draft['id']], array_column($list['documents'], 'id'));
		self::assertSame('Beispiel GmbH', $list['documents'][0]['customerName']);

		[$error, $check] = $this->call('mcp-alice', 'check_document', ['companyId' => $companyId, 'id' => $draft['id']]);
		self::assertFalse($error, json_encode($check));
	}

	public function testOtherUsersSeeNothingAndDisabledGroupsAreRefused(): void {
		[$companyId] = $this->company();
		[$error, $result] = $this->call('mcp-bob', 'list_customers', ['companyId' => $companyId]);
		self::assertTrue($error);
		self::assertSame('forbidden', $result['error']);

		$response = $this->server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
			'params' => ['name' => 'finalize_document', 'arguments' => ['companyId' => $companyId, 'id' => 1]]], 'mcp-alice')['body'];
		self::assertSame(-32602, $response['error']['code']);

		$this->settings->save(true, ['read', 'drafts', 'master_data']);
		[$error, $customer] = $this->call('mcp-alice', 'create_customer', ['companyId' => $companyId, 'name' => 'Neu AG', 'countryCode' => 'DE']);
		self::assertFalse($error, json_encode($customer));
		self::assertSame('Neu AG', $customer['name']);
	}

	private function draft(int $companyId, int $customerId, array $extra = []): array {
		[$error, $draft] = $this->call('mcp-alice', 'create_document_draft', $extra + [
			'companyId' => $companyId, 'type' => 'invoice', 'customerId' => $customerId,
			'lines' => [['name' => 'Arbeit', 'quantity' => 1, 'unitPrice' => '100']],
		]);
		self::assertFalse($error, json_encode($draft));
		return $draft;
	}

	public function testListOfDocumentsSaysHowManyThereAre(): void {
		[$companyId, $customerId] = $this->company();
		$ids = [];
		for ($i = 0; $i < 3; $i++) {
			$ids[] = $this->draft($companyId, $customerId)['id'];
		}
		foreach (['types' => ['invoce'], 'status' => 'open', 'paymentStatus' => 'unpaid', 'from' => '01.12.2026', 'to' => '2026-02-30'] as $name => $value) {
			[$error, $refused] = $this->call('mcp-alice', 'list_documents', ['companyId' => $companyId, $name => $value]);
			self::assertTrue($error);
			self::assertStringStartsWith($name, (string)array_key_first($refused['fields']));
		}
		[, $unfiltered] = $this->call('mcp-alice', 'list_documents', ['companyId' => $companyId, 'status' => '', 'paymentStatus' => '', 'from' => '', 'to' => '', 'query' => '']);
		self::assertSame(3, $unfiltered['total'], 'An empty filter is none');
		[, $first] = $this->call('mcp-alice', 'list_documents', ['companyId' => $companyId, 'limit' => 2]);
		self::assertSame(3, $first['total']);
		self::assertCount(2, $first['documents']);
		[, $rest] = $this->call('mcp-alice', 'list_documents', ['companyId' => $companyId, 'limit' => 2, 'offset' => 2]);
		self::assertSame(3, $rest['total']);
		self::assertEqualsCanonicalizing($ids, array_column([...$first['documents'], ...$rest['documents']], 'id'));
	}

	public function testOnlyWhatIsReallyNeededIsRequired(): void {
		$this->settings->save(true, array_keys(McpSettings::GROUPS));
		[$companyId, $customerId] = $this->company();
		[$error, $mandate] = $this->call('mcp-alice', 'create_sepa_mandate', ['companyId' => $companyId, 'customerId' => $customerId, 'debtorIban' => 'DE89370400440532013000', 'signedOn' => '2026-12-01']);
		self::assertFalse($error, json_encode($mandate));
		self::assertNotSame('', $mandate['debtorName']);
		foreach (['create_bank_account' => ['name' => 'PayPal'], 'create_expense' => ['lines' => [['category' => 'other', 'amount' => '12']]]] as $tool => $input) {
			[$error, $result] = $this->call('mcp-alice', $tool, ['companyId' => $companyId] + $input);
			self::assertFalse($error, json_encode($result));
		}
	}

	public function testMovingTheServiceDateDoesNotMakeAPeriod(): void {
		[$companyId, $customerId] = $this->company();
		$draft = $this->draft($companyId, $customerId, ['serviceDateFrom' => '2026-12-10']);
		$update = fn (array $input): array => $this->call('mcp-alice', 'update_document_draft', ['companyId' => $companyId, 'id' => $draft['id']] + $input);
		$dates = static fn (array $d): array => [substr((string)$d['serviceDateFrom'], 0, 10), substr((string)$d['serviceDateTo'], 0, 10)];
		foreach (['2026-12-01', '2026-12-20'] as $day) {
			[$error, $updated] = $update(['serviceDateFrom' => $day]);
			self::assertFalse($error, json_encode($updated));
			self::assertSame([$day, $day], $dates($updated));
		}
		// A real period keeps its end
		$update(['serviceDateTo' => '2026-12-31']);
		self::assertSame(['2026-12-15', '2026-12-31'], $dates($update(['serviceDateFrom' => '2026-12-15'])[1]));
	}

	public function testUpdateOfAnExpenseKeepsTheLines(): void {
		$this->settings->save(true, ['read', 'expenses']);
		[$companyId] = $this->company();
		[$error, $created] = $this->call('mcp-alice', 'create_expense', ['companyId' => $companyId, 'supplierName' => 'Shop',
			'lines' => [['category' => 'office', 'amount' => '120', 'vatRate' => '20']]]);
		self::assertFalse($error, json_encode($created));
		$id = $created['expense']['id'];
		[$error, $updated] = $this->call('mcp-alice', 'update_expense', ['companyId' => $companyId, 'id' => $id, 'note' => 'x']);
		self::assertFalse($error, json_encode($updated));
		self::assertSame('x', $updated['expense']['note']);
		self::assertSame('Shop', $updated['expense']['supplierName']);
		self::assertSame(12000, $updated['expense']['grossTotal']);
		self::assertCount(1, $updated['lines']);
	}

	public function testRepeatedPaymentIsRecordedOnce(): void {
		$this->settings->save(true, ['read', 'drafts', 'payments']);
		[$companyId, $customerId] = $this->company();
		$id = $this->draft($companyId, $customerId)['id'];
		Server::get(DocumentService::class)->finalize('mcp-alice', $companyId, $id);
		$payment = ['companyId' => $companyId, 'id' => $id, 'amount' => '120', 'paidOn' => '2026-12-10', 'requestId' => 'run-1'];
		[$error, $first] = $this->call('mcp-alice', 'record_payment', $payment);
		self::assertFalse($error, json_encode($first));
		self::assertSame(0, $first['openAmount']);
		self::assertArrayNotHasKey('overpaidAmount', $first);
		self::assertSame([], $first['cashBookIds']);
		self::assertSame($first, $this->call('mcp-alice', 'record_payment', $payment)[1]);

		// A cancelled invoice that was paid is not overpaid: the refund is open on the credit note
		$documents = Server::get(DocumentService::class);
		$credit = $documents->derive('mcp-alice', $companyId, $id, 'credit_note')->getId();
		$documents->finalize('mcp-alice', $companyId, $credit);
		self::assertArrayNotHasKey('overpaidAmount', $this->call('mcp-alice', 'list_payments', ['companyId' => $companyId, 'id' => $id])[1]);

		// Without the id it is a second payment, and the answer says that it is too much
		unset($payment['requestId']);
		$second = $this->call('mcp-alice', 'record_payment', $payment)[1];
		self::assertCount(2, $second['payments']);
		self::assertSame(12000, $second['overpaidAmount']);
	}

	public function testImpossibleYearsAreRefused(): void {
		$this->settings->save(true, ['read', 'drafts', 'payments']);
		[$companyId, $customerId] = $this->company();
		$lines = [['name' => 'Arbeit', 'quantity' => 1, 'unitPrice' => '100']];
		$message = 'The year must be between 1900 and 2100';
		[$error, $refused] = $this->call('mcp-alice', 'create_document_draft', ['companyId' => $companyId, 'type' => 'invoice', 'customerId' => $customerId, 'issueDate' => '0026-12-24', 'lines' => $lines]);
		self::assertSame([true, ['issueDate' => $message]], [$error, $refused['fields']]);
		$id = $this->draft($companyId, $customerId)['id'];
		Server::get(DocumentService::class)->finalize('mcp-alice', $companyId, $id);
		[$error, $refused] = $this->call('mcp-alice', 'record_payment', ['companyId' => $companyId, 'id' => $id, 'amount' => '120', 'paidOn' => '0026-12-24']);
		self::assertSame([true, ['paidOn' => $message]], [$error, $refused['fields']]);
	}

	/** An assistant changes or deletes only the draft it has read, not what a person made of it since */
	public function testRevisionWhenChangingAndDeleting(): void {
		$this->settings->save(true, ['read', 'drafts', 'documents', 'expenses']);
		[$companyId, $customerId] = $this->company();
		$draft = $this->draft($companyId, $customerId);
		$expense = $this->call('mcp-alice', 'create_expense', ['companyId' => $companyId, 'supplierName' => 'Papier', 'lines' => [['category' => 'office', 'amount' => '12']]])[1];
		// A draft saved in the second it was created counts as untouched
		sleep(1);
		foreach ([
			['get_document', 'update_document_draft', 'delete_draft', 'title', $draft['id'], $draft['revision']],
			['get_expense', 'update_expense', 'delete_expense', 'note', $expense['expense']['id'], $expense['revision']],
		] as [$get, $update, $delete, $field, $id, $old]) {
			$of = ['companyId' => $companyId, 'id' => $id];
			// Without a revision, and with an empty one, as before
			self::assertFalse($this->call('mcp-alice', $update, $of + [$field => 'Person'])[0]);
			self::assertFalse($this->call('mcp-alice', $update, $of + [$field => 'Mensch', 'revision' => ''])[0]);
			foreach ([[$update, [$field => 'Alt']], [$delete, []]] as [$tool, $more]) {
				[$error, $refused] = $this->call('mcp-alice', $tool, $of + $more + ['revision' => $old]);
				self::assertSame([true, 'changed'], [$error, $refused['error'] ?? null], $tool);
			}
			$read = $this->call('mcp-alice', $get, $of)[1];
			self::assertSame('Mensch', ($read['expense'] ?? $read)[$field]);
			[$error, $changed] = $this->call('mcp-alice', $update, $of + [$field => 'Neu', 'revision' => $read['revision']]);
			self::assertFalse($error, json_encode($changed));
			self::assertSame('Neu', ($changed['expense'] ?? $changed)[$field]);
			self::assertSame([false, ['deleted' => true]], $this->call('mcp-alice', $delete, $of + ['revision' => $changed['revision']]));
		}
	}

	/** An assistant issues or books only what it has shown to the user */
	public function testRevisionWhenFinalizingAndBooking(): void {
		$this->settings->save(true, ['read', 'drafts', 'documents', 'expenses']);
		[$companyId, $customerId] = $this->company();
		$draft = $this->draft($companyId, $customerId);
		$of = ['companyId' => $companyId, 'id' => $draft['id']];
		$this->call('mcp-alice', 'update_document_draft', $of + ['title' => 'Neu']);
		[$error, $refused] = $this->call('mcp-alice', 'finalize_document', $of + ['revision' => $draft['revision']]);
		self::assertSame([true, 'changed'], [$error, $refused['error']]);
		$current = $this->call('mcp-alice', 'get_document', $of)[1]['revision'];
		[$error, $final] = $this->call('mcp-alice', 'finalize_document', $of + ['revision' => $current]);
		self::assertFalse($error, json_encode($final));
		self::assertSame($final['number'], $this->call('mcp-alice', 'finalize_document', $of + ['revision' => $current])[1]['number']);

		$expense = $this->call('mcp-alice', 'create_expense', ['companyId' => $companyId, 'supplierName' => 'Papier', 'receiptDate' => '2026-12-01', 'paidOn' => '2026-12-01', 'lines' => [['category' => 'office', 'amount' => '12']]])[1];
		$of = ['companyId' => $companyId, 'id' => $expense['expense']['id']];
		$this->call('mcp-alice', 'update_expense', $of + ['note' => 'Neu']);
		self::assertSame('changed', $this->call('mcp-alice', 'book_expense', $of + ['revision' => $expense['revision']])[1]['error']);
		[$error, $booked] = $this->call('mcp-alice', 'book_expense', $of + ['revision' => $this->call('mcp-alice', 'get_expense', $of)[1]['revision']]);
		self::assertFalse($error, json_encode($booked));
		self::assertSame('booked', $booked['expense']['status']);
	}

	public function testDownPaymentAndCashDiscount(): void {
		$this->settings->save(true, ['read', 'drafts', 'payments']);
		[$companyId, $customerId] = $this->company();
		$documents = Server::get(DocumentService::class);
		$quote = $this->draft($companyId, $customerId, ['type' => 'quote'])['id'];
		$down = (int)$documents->downPayment('mcp-alice', $companyId, $quote, ['percent' => '30'])->getId();
		$documents->finalize('mcp-alice', $companyId, $down);
		[$error, $paid] = $this->call('mcp-alice', 'record_payment', ['companyId' => $companyId, 'id' => $down, 'amount' => '36', 'paidOn' => date('Y-m-d')]);
		self::assertFalse($error, json_encode($paid));

		// Change a line of the final invoice: the deduction goes back as it was returned
		[$error, $final] = $this->call('mcp-alice', 'create_invoice_from_quote', ['companyId' => $companyId, 'quoteId' => $quote]);
		self::assertFalse($error, json_encode($final));
		$lines = array_map(static fn (array $l): array => [
			'name' => $l['name'], 'quantity' => $l['quantity'], 'unitPrice' => $l['deductsDocumentId'] === null ? '200' : $l['unitPrice'],
			'vatRateKey' => $l['vatRateKey'], 'deductsDocumentId' => $l['deductsDocumentId'],
		], $final['lines']);
		self::assertSame([null, $down], array_column($lines, 'deductsDocumentId'));
		[$error, $final] = $this->call('mcp-alice', 'update_document_draft', ['companyId' => $companyId, 'id' => $final['id'], 'lines' => $lines, 'discountPercent' => '2', 'discountDays' => 14]);
		self::assertFalse($error, json_encode($final));
		self::assertSame([null, $down], array_column($final['lines'], 'deductsDocumentId'));
		self::assertSame(20400, $final['grossTotal']);
		$documents->finalize('mcp-alice', $companyId, $final['id']);

		$payment = ['companyId' => $companyId, 'id' => $final['id'], 'amount' => '199.92', 'paidOn' => date('Y-m-d'), 'withDiscount' => true, 'requestId' => 'discount-1'];
		[$error, $state] = $this->call('mcp-alice', 'record_payment', $payment);
		self::assertFalse($error, json_encode($state));
		self::assertSame([0, 'paid'], [$state['openAmount'], $state['paymentStatus']]);
		self::assertArrayNotHasKey('overpaidAmount', $state);
		self::assertCount(2, $state['payments']);
		self::assertSame($state, $this->call('mcp-alice', 'record_payment', $payment)[1]);
		// The same id without the discount would be another payment
		[$error, $refused] = $this->call('mcp-alice', 'record_payment', ['withDiscount' => false] + $payment);
		self::assertTrue($error);
		self::assertSame(['requestId'], array_keys($refused['fields']));
		// The discount taken off again meanwhile: it is still the same request
		$payments = Server::get(PaymentMapper::class);
		[$first] = $payments->findByDocument($companyId, $payment['id']);
		[$discount] = $payments->findDiscountsOf($companyId, (int)$first->getId());
		$payments->delete($discount);
		[$error, $again] = $this->call('mcp-alice', 'record_payment', $payment);
		self::assertFalse($error, json_encode($again));
		self::assertCount(1, $payments->findByDocument($companyId, $payment['id']));
	}

	public function testCashEntryWithSeveralVatRates(): void {
		$this->settings->save(true, ['read', 'cash_book']);
		[$companyId] = $this->company();
		$mapper = Server::get(CompanyMapper::class);
		$company = $mapper->find($companyId);
		$company->setCashBook(true);
		$mapper->update($company);
		Server::get(CashBookService::class)->start('mcp-alice', $companyId, ['startDate' => date('Y-m-01'), 'openingBalance' => '0']);
		$income = ['companyId' => $companyId, 'type' => 'income', 'text' => 'Tageseinnahme'];
		[$error, $entry] = $this->call('mcp-alice', 'create_cash_entry', $income + ['lines' => [['amount' => '12', 'vatRate' => '20'], ['amount' => '11', 'vatRate' => '10']]]);
		self::assertFalse($error, json_encode($entry));
		self::assertSame(2300, $entry['amount']);
		[$error, $refused] = $this->call('mcp-alice', 'create_cash_entry', $income + ['lines' => [['amount' => '12', 'vat' => '20']]]);
		self::assertTrue($error);
		self::assertSame(['lines.0.vat'], array_keys($refused['fields']));
		[$error, $refused] = $this->call('mcp-alice', 'create_cash_entry', $income + ['vatRate' => '20']);
		self::assertTrue($error);
		self::assertSame(['amount'], array_keys($refused['fields']));
		[$error, $purchase] = $this->call('mcp-alice', 'create_cash_entry', ['companyId' => $companyId, 'type' => 'expense', 'supplierName' => 'Tankstelle', 'category' => 'vehicle', 'amount' => '6', 'vatRate' => '20', 'deductible' => true]);
		self::assertFalse($error, json_encode($purchase));
		[$error, $count] = $this->call('mcp-alice', 'record_cash_count', ['companyId' => $companyId, 'denominations' => ['1000' => 1, '200' => 3, '100' => 1], 'expected' => '17']);
		self::assertFalse($error, json_encode($count));
		[$error, $refused] = $this->call('mcp-alice', 'record_cash_count', ['companyId' => $companyId]);
		self::assertTrue($error);
		self::assertSame(['counted'], array_keys($refused['fields']));
	}
}
