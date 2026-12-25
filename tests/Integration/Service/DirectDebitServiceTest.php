<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use DOMDocument;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\SepaMandate;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Payment\Sepa\TargetCalendar;
use OCA\Faktura\Service\BankAccountService;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DirectDebitService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\PaymentService;
use OCA\Faktura\Service\SepaMandateService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class DirectDebitServiceTest extends TestCase {
	private const TABLES = ['faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments',
		'faktura_sepa_run_items', 'faktura_sepa_runs', 'faktura_sepa_mandates', 'faktura_bank_entries', 'faktura_bank_imports', 'faktura_bank_accounts',
		'faktura_expense_lines', 'faktura_expenses', 'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-sepa-test';

	private DocumentService $documents;
	private SepaMandateService $mandates;
	private DirectDebitService $debits;
	private int $companyId;
	private int $customerId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->documents = Server::get(DocumentService::class);
		$this->mandates = Server::get(SepaMandateService::class);
		$this->debits = Server::get(DirectDebitService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'iban' => 'AT611904300234573201',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'sepaCreditorId' => 'de98 zzz0 9999 9999 99',
		])->getId();
		$this->customerId = Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'kind' => 'business', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020',
		])->getId();
	}

	protected function tearDown(): void {
		$db = Server::get(IDBConnection::class);
		foreach (self::TABLES as $table) {
			$qb = $db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		}
		$qb = $db->getQueryBuilder();
		$qb->delete('faktura_companies')->where($qb->expr()->eq('id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		$folder = Server::get(IRootFolder::class)->getUserFolder(self::USER);
		if ($folder->nodeExists('Faktura')) {
			$folder->get('Faktura')->delete();
		}
	}

	private function invoice(string $net = '100', ?string $paymentMeans = null): Document {
		$draft = $this->documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $this->customerId, 'paymentMeans' => $paymentMeans,
			'lines' => [['name' => 'Wartung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $net, 'vatRateKey' => 'standard']],
		]);
		return $this->documents->finalize(self::USER, $this->companyId, $draft->getId());
	}

	private function reload(Document $d): Document {
		return $this->documents->get(self::USER, $this->companyId, $d->getId())['document'];
	}

	private function mandate(array $extra = []): SepaMandate {
		return $this->mandates->create(self::USER, $this->companyId, $extra + [
			'customerId' => $this->customerId, 'debtorIban' => 'AT02 2050 3021 0102 3600',
			'signedOn' => $this->mandates->today(),
		]);
	}

	private static function date(string $modify): string {
		return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Vienna')))->modify($modify)->format('Y-m-d');
	}

	private static function businessDay(int $n): string {
		return TargetCalendar::addBusinessDays(self::date('+0 days'), $n);
	}

	private static function assertValidXml(DOMDocument $dom, string $version): void {
		$previous = libxml_use_internal_errors(true);
		libxml_clear_errors();
		// Nextcloud blocks external entity loading, so pass the schema as a string
		$valid = $dom->schemaValidateSource((string)file_get_contents(__DIR__ . '/../../Fixtures/xsd/' . $version . '.xsd'));
		$errors = array_map(static fn ($e) => trim($e->message), libxml_get_errors());
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		self::assertTrue($valid, implode("\n", $errors));
	}

	public function testMandateValidation(): void {
		$m = $this->mandate();
		self::assertMatchesRegularExpression('/^K?[0-9A-Za-z\-]+-1$/', $m->getMandateReference());
		self::assertSame('Beispiel GmbH', $m->getDebtorName());
		self::assertSame('AT022050302101023600', $m->getDebtorIban());
		self::assertSame('first', $m->getSequenceState());

		try {
			$this->mandate(['mandateReference' => $m->getMandateReference()]);
			self::fail('Duplicate reference accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('mandateReference', $e->errors);
		}
		try {
			$this->mandate(['debtorIban' => 'AT022050302101023601', 'signedOn' => self::date('+1 day')]);
			self::fail('Invalid IBAN accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('debtorIban', $e->errors);
			self::assertArrayHasKey('signedOn', $e->errors);
		}
		$consumer = Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Max Muster', 'kind' => 'consumer', 'countryCode' => 'AT',
		])->getId();
		try {
			$this->mandate(['customerId' => $consumer, 'scheme' => 'B2B']);
			self::fail('B2B mandate for a consumer accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('scheme', $e->errors);
		}

		$listed = $this->mandates->list(self::USER, $this->companyId, $this->customerId);
		self::assertCount(1, $listed);
		self::assertTrue($listed[0]['usable']);
		self::assertSame('Beispiel GmbH', $listed[0]['customerName']);
	}

	public function testMandateCanRememberTheAccountAtTheCustomer(): void {
		$customers = Server::get(CustomerService::class);
		$this->mandate(['saveAccount' => true, 'debtorName' => 'Beispiel GmbH', 'debtorBic' => 'SPLNAT21']);
		$this->mandate(['saveAccount' => true, 'mandateReference' => 'M-2']);
		$this->mandate(['debtorIban' => 'DE89 3704 0044 0532 0130 00', 'mandateReference' => 'M-3']);
		self::assertSame(
			[['holder' => 'Beispiel GmbH', 'iban' => 'AT022050302101023600', 'bic' => 'SPLNAT21']],
			$customers->get(self::USER, $this->companyId, $this->customerId)->jsonSerialize()['bankAccounts'],
		);

		// the customer form edits the list; a form without the key keeps it
		$customer = $customers->update(self::USER, $this->companyId, $this->customerId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT',
			'bankAccounts' => [['holder' => 'Beispiel GmbH', 'iban' => 'AT022050302101023600'], ['iban' => 'de89370400440532013000']],
		]);
		self::assertSame(['AT022050302101023600', 'DE89370400440532013000'], array_column($customer->getBankAccountList(), 'iban'));
		$customer = $customers->update(self::USER, $this->companyId, $this->customerId, ['name' => 'Beispiel GmbH', 'countryCode' => 'AT']);
		self::assertCount(2, $customer->getBankAccountList());
	}

	public function testRunLifecycle(): void {
		$mandate = $this->mandate();
		$a = $this->invoice('100'); // 120.00
		$b = $this->invoice('50');  // 60.00
		$date = self::businessDay(3);

		// The invoice announces the collection on its due date (pre-notification)
		$announced = TargetCalendar::onOrAfter(substr((string)$a->getDueDate(), 0, 10));
		$snapshot = json_decode((string)$a->getCustomerSnapshot(), true);
		self::assertEquals([
			'mandate_reference' => $mandate->getMandateReference(), 'debtor_iban' => 'AT022050302101023600',
			'debtor_name' => 'Beispiel GmbH', 'scheme' => 'CORE', 'creditor_id' => 'DE98ZZZ09999999999',
			'collection_date' => $announced,
		], $snapshot['sepa_direct_debit']);

		$candidates = $this->debits->candidates(self::USER, $this->companyId, $date);
		self::assertSame([], $candidates['creditorMissing']);
		self::assertCount(2, $candidates['items']);
		self::assertSame('FRST', $candidates['items'][0]['mandate']['sequenceType']);
		self::assertNull($candidates['items'][0]['blockedReason']);

		// A first collection combines both invoices into one transaction
		$run = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$a->getId(), $b->getId()], 'collectionDate' => $date]);
		self::assertSame(1, $run['itemCount']);
		self::assertSame(18000, $run['total']);
		self::assertCount(2, $run['items']);
		self::assertSame('FRST', $run['items'][0]['sequenceType']);
		// ... so it is not collected earlier, even if the file date is earlier
		self::assertSame(max($date, $announced), $run['items'][0]['collectionDate']);

		$xml = $this->debits->xml(self::USER, $this->companyId, $run['id'])['xml'];
		$dom = new DOMDocument();
		$dom->loadXML($xml);
		self::assertValidXml($dom, 'pain.008.001.08');
		self::assertStringContainsString('<CtrlSum>180.00</CtrlSum>', $xml);
		self::assertStringContainsString('DE98ZZZ09999999999', $xml);
		self::assertStringContainsString('Rechnungen ' . $a->getNumber() . ', ' . $b->getNumber(), $xml);

		$m = Server::get(\OCA\Faktura\Db\SepaMandateMapper::class)->findInCompany($this->companyId, $mandate->getId());
		self::assertSame('recurring', $m->getSequenceState());
		self::assertSame(max($date, $announced), substr((string)$m->getLastUsedOn(), 0, 10));

		// Pending invoices cannot be collected twice
		$candidates = $this->debits->candidates(self::USER, $this->companyId, $date);
		self::assertSame('pending', $candidates['items'][0]['blockedReason']);
		try {
			$this->debits->create(self::USER, $this->companyId, ['documentIds' => [$a->getId()], 'collectionDate' => $date]);
			self::fail('Pending invoice collected twice');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('documentIds.0', $e->errors);
		}
		// A used mandate can only be revoked, not deleted
		try {
			$this->mandates->delete(self::USER, $this->companyId, $mandate->getId());
			self::fail('Used mandate deleted');
		} catch (FinalizationException $e) {
			self::assertSame('mandate_used', $e->reason);
		}

		// Cancelling resets the mandate
		$this->debits->cancel(self::USER, $this->companyId, $run['id']);
		$m = Server::get(\OCA\Faktura\Db\SepaMandateMapper::class)->findInCompany($this->companyId, $mandate->getId());
		self::assertSame('first', $m->getSequenceState());
		self::assertNull($m->getLastUsedOn());

		// New file: first collection for A, then a recurring one for B
		$first = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$a->getId()], 'collectionDate' => $date]);
		$second = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$b->getId()], 'collectionDate' => self::businessDay(25), 'painVersion' => 'pain.008.001.02']);
		self::assertSame('RCUR', $second['items'][0]['sequenceType']);
		$dom->loadXML($this->debits->xml(self::USER, $this->companyId, $second['id'])['xml']);
		self::assertValidXml($dom, 'pain.008.001.02');

		// The older file cannot be cancelled while a later one uses the mandate
		try {
			$this->debits->cancel(self::USER, $this->companyId, $first['id']);
			self::fail('Older run cancelled');
		} catch (FinalizationException $e) {
			self::assertSame('sepa_run_later', $e->reason);
		}

		$this->bookCollected($first['id']);
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());
		self::assertSame('open', $this->reload($b)->getPaymentStatus());
		$runs = $this->debits->runs(self::USER, $this->companyId);
		self::assertSame(['created', 'paid', 'cancelled'], array_column($runs, 'status'));
		self::assertSame($a->getNumber(), $runs[1]['items'][0]['documentNumber']);
	}

	private static function camt(string $amount, string $sign, string $e2e, string $text, string $ref, string $charges = '', string $returnInfo = ''): string {
		return '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt>'
			. '<GrpHdr><MsgId>1</MsgId><CreDtTm>2026-12-09T00:00:00</CreDtTm></GrpHdr><Stmt><Id>1</Id>'
			. '<Acct><Id><IBAN>AT611904300234573201</IBAN></Id></Acct>'
			. "<Ntry><Amt Ccy=\"EUR\">$amount</Amt><CdtDbtInd>$sign</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>2026-12-08</Dt></BookgDt>"
			. "<AcctSvcrRef>$ref</AcctSvcrRef><BkTxCd/><NtryDtls><TxDtls><Refs><EndToEndId>$e2e</EndToEndId></Refs>$charges"
			. '<RltdPties><Dbtr><Nm>Beispiel GmbH</Nm></Dbtr><DbtrAcct><Id><IBAN>AT022050302101023600</IBAN></Id></DbtrAcct></RltdPties>'
			. "<RmtInf><Ustrd>$text</Ustrd></RmtInf>$returnInfo</TxDtls></NtryDtls></Ntry></Stmt></BkToCstmrStmt></Document>";
	}

	public function testReturnDebitReopensTheInvoice(): void {
		$this->mandate();
		$a = $this->invoice('100'); // 120.00
		$run = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$a->getId()], 'collectionDate' => self::businessDay(3)]);
		$e2e = $run['items'][0]['endToEndId'];
		$bank = Server::get(BankImportService::class);

		// The collection arrives and is matched by the invoice number
		$bank->import(self::USER, $this->companyId, 'in.xml', self::camt('120.00', 'CRDT', $e2e, 'Rechnung ' . $a->getNumber(), 'C1'));
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());

		// The debtor's bank returns it (with a fee of 3.50)
		$result = $bank->import(self::USER, $this->companyId, 'ret.xml', self::camt('123.50', 'DBIT', $e2e, 'RUECKLASTSCHRIFT MD06', 'R1'));
		self::assertSame(1, $result['import']->getBookedCount());
		self::assertSame('open', $this->reload($a)->getPaymentStatus());
		self::assertSame(0, $this->reload($a)->getPaidTotal());
		$booked = array_values(array_filter($bank->entries(self::USER, $this->companyId, 'booked'), static fn ($e) => $e['amount'] < 0));
		self::assertSame($e2e, $booked[0]['sepaReturn']['endToEndId']);
		self::assertSame('MD06', $booked[0]['sepaReturn']['reason'], 'reason code from the text');
		self::assertSame([], $booked[0]['sepaReturn']['revokeMandates'], 'a refund does not end the mandate');
		self::assertSame(-12000, $booked[0]['payments'][0]['amount']);
		self::assertSame('MD06', $this->debits->runs(self::USER, $this->companyId)[0]['items'][0]['returnReason']);

		// The fee becomes a draft expense
		$expenses = Server::get(ExpenseService::class);
		$fee = $expenses->get(self::USER, $this->companyId, (int)$booked[0]['feeExpenseId']);
		self::assertSame('draft', $fee['expense']->getStatus());
		self::assertSame(350, $fee['expense']->getGrossTotal());
		self::assertSame(0, $fee['expense']->getTaxTotal());
		self::assertSame('2026-12-08', substr((string)$fee['expense']->getPaidOn(), 0, 10));

		// The invoice can be collected again
		$candidates = $this->debits->candidates(self::USER, $this->companyId, self::businessDay(3));
		self::assertNull($candidates['items'][0]['blockedReason']);

		// Undo restores the payment and blocks the invoice again
		$bank->reopen(self::USER, $this->companyId, $booked[0]['id']);
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());
		$runs = $this->debits->runs(self::USER, $this->companyId);
		self::assertNull($runs[0]['items'][0]['returnedOn']);
		self::assertNull($runs[0]['items'][0]['returnReason']);
		self::assertSame([], $expenses->search(self::USER, $this->companyId), 'draft fee expense deleted');
	}

	public function testReturnReasonAndChargesFromCamt(): void {
		$mandate = $this->mandate();
		$a = $this->invoice('100'); // 120.00
		$run = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$a->getId()], 'collectionDate' => self::businessDay(3)]);
		$e2e = $run['items'][0]['endToEndId'];
		$bank = Server::get(BankImportService::class);
		$bank->import(self::USER, $this->companyId, 'in.xml', self::camt('120.00', 'CRDT', $e2e, 'Rechnung ' . $a->getNumber(), 'C1'));

		// Amount without the fee, charges reported separately, reason in RtrInf
		$bank->import(self::USER, $this->companyId, 'ret.xml', self::camt('120.00', 'DBIT', $e2e, 'Retoure', 'R1',
			'<Chrgs><Amt Ccy="EUR">4.20</Amt></Chrgs>',
			'<RtrInf><Rsn><Cd>AC04</Cd></Rsn></RtrInf>'));
		$booked = array_values(array_filter($bank->entries(self::USER, $this->companyId, 'booked'), static fn ($e) => $e['amount'] < 0));
		self::assertSame('AC04', $booked[0]['returnReason']);
		self::assertSame('AC04', $booked[0]['sepaReturn']['reason']);
		// Account closed: suggest revoking the mandate, until it is revoked
		self::assertSame([['id' => $mandate->getId(), 'reference' => $mandate->getMandateReference()]], $booked[0]['sepaReturn']['revokeMandates']);
		$this->mandates->revoke(self::USER, $this->companyId, $mandate->getId());
		$booked = array_values(array_filter($bank->entries(self::USER, $this->companyId, 'booked'), static fn ($e) => $e['amount'] < 0));
		self::assertSame([], $booked[0]['sepaReturn']['revokeMandates']);
		$fee = Server::get(ExpenseService::class)->get(self::USER, $this->companyId, (int)$booked[0]['feeExpenseId']);
		self::assertSame(420, $fee['expense']->getGrossTotal());

		// A booked fee expense blocks the undo
		Server::get(ExpenseService::class)->book(self::USER, $this->companyId, (int)$booked[0]['feeExpenseId']);
		try {
			$bank->reopen(self::USER, $this->companyId, $booked[0]['id']);
			self::fail('Reopened despite booked fee');
		} catch (FinalizationException $e) {
			self::assertSame('fee_expense_booked', $e->reason);
		}
		self::assertSame('open', $this->reload($a)->getPaymentStatus(), 'rolled back');
	}

	public function testDraftSaysThatTheCashDiscountFallsAway(): void {
		$create = fn (array $data = [], string $status = 'draft'): Document => $this->documents->create(self::USER, $this->companyId, $data + [
			'type' => 'invoice', 'customerId' => $this->customerId, 'discountPercent' => '2', 'discountDays' => 10,
			'lines' => [['name' => 'Wartung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => '100', 'vatRateKey' => 'standard']],
		], $status);
		$hints = fn (Document $d): array => $this->documents->check(self::USER, $this->companyId, (int)$d->getId())['hints'];
		$draft = $create();
		self::assertFalse($this->documents->collectedByDirectDebit($draft));
		self::assertSame([], $hints($draft));

		$this->mandate();
		self::assertTrue($this->documents->collectedByDirectDebit($draft));
		self::assertTrue($this->documents->collectedByDirectDebit($create([], 'template')));
		self::assertFalse($this->documents->collectedByDirectDebit($create(['type' => 'quote'])));
		self::assertFalse($this->documents->collectedByDirectDebit($create(['customerId' => null])));
		self::assertSame([['kind' => 'direct_debit', 'discount' => 240]], $hints($draft));
		$final = $this->documents->finalize(self::USER, $this->companyId, $draft->getId());
		self::assertNull($final->getDiscountPercentE6());
		self::assertFalse($this->documents->collectedByDirectDebit($final), 'only for drafts');

		// By transfer the discount stays, and nothing is to be said
		$transfer = $create(['paymentMeans' => 'transfer']);
		self::assertSame([], $hints($transfer));
		self::assertNotNull($this->documents->finalize(self::USER, $this->companyId, $transfer->getId())->getDiscountPercentE6());
		self::assertSame([], $hints($create(['discountPercent' => null, 'discountDays' => null])));
	}

	public function testPaymentMeansPerInvoice(): void {
		// Direct debit asked for, but no mandate yet: finalizing fails
		try {
			$this->invoice('10', 'direct_debit');
			self::fail('direct debit without mandate');
		} catch (FinalizationException $e) {
			self::assertSame('direct_debit', $e->reason);
		}
		$this->mandate();
		$transfer = $this->invoice('10', 'transfer');
		self::assertSame('transfer', $transfer->getPaymentMeans());
		self::assertArrayNotHasKey('sepa_direct_debit', json_decode((string)$transfer->getCustomerSnapshot(), true));
		$debit = $this->invoice('20', 'direct_debit');
		self::assertArrayHasKey('sepa_direct_debit', json_decode((string)$debit->getCustomerSnapshot(), true));

		$items = array_column($this->debits->candidates(self::USER, $this->companyId, null)['items'], null, 'documentId');
		self::assertSame('transfer', $items[$transfer->getId()]['blockedReason']);
		self::assertNull($items[$debit->getId()]['blockedReason']);
		try {
			$this->documents->create(self::USER, $this->companyId, ['type' => 'invoice', 'customerId' => $this->customerId, 'paymentMeans' => 'cheque']);
			self::fail('invalid payment means');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('paymentMeans', $e->errors);
		}
	}

	public function testMandateAmendmentIsReportedOnce(): void {
		$mandate = $this->mandate();
		$date = self::businessDay(3);
		$this->debits->create(self::USER, $this->companyId, ['documentIds' => [$this->invoice('10')->getId()], 'collectionDate' => $date]);
		$mapper = Server::get(\OCA\Faktura\Db\SepaMandateMapper::class);

		// The debtor moves to another bank
		$this->mandates->update(self::USER, $this->companyId, $mandate->getId(), ['debtorName' => 'Beispiel GmbH', 'debtorIban' => 'DE89 3704 0044 0532 0130 00']);
		$m = $mapper->findInCompany($this->companyId, $mandate->getId());
		self::assertSame('DE89370400440532013000', $m->getDebtorIban());
		self::assertSame('AT022050302101023600', $m->getAmendedFromIban());

		$run = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$this->invoice('20')->getId()], 'collectionDate' => $date]);
		$xml = $this->debits->xml(self::USER, $this->companyId, $run['id'])['xml'];
		self::assertStringContainsString('<AmdmntInd>true</AmdmntInd>', $xml);
		self::assertStringContainsString('<Id>SMNDA</Id>', $xml);
		self::assertNull($mapper->findInCompany($this->companyId, $mandate->getId())->getAmendedFromIban());

		// Cancelling the file restores the pending amendment
		$this->debits->cancel(self::USER, $this->companyId, $run['id']);
		self::assertSame('AT022050302101023600', $mapper->findInCompany($this->companyId, $mandate->getId())->getAmendedFromIban());

		// Back to the old account: nothing to report any more
		$this->mandates->update(self::USER, $this->companyId, $mandate->getId(), ['debtorName' => 'Beispiel GmbH', 'debtorIban' => 'AT022050302101023600']);
		self::assertNull($mapper->findInCompany($this->companyId, $mandate->getId())->getAmendedFromIban());
	}

	public function testMandateReferenceAndCreditorIdAmendment(): void {
		$mandate = $this->mandate();
		$old = $mandate->getMandateReference();
		$date = self::businessDay(3);
		$this->debits->create(self::USER, $this->companyId, ['documentIds' => [$this->invoice('10')->getId()], 'collectionDate' => $date]);
		$mapper = Server::get(\OCA\Faktura\Db\SepaMandateMapper::class);

		try {
			$this->mandates->update(self::USER, $this->companyId, $mandate->getId(), ['debtorName' => 'Beispiel GmbH', 'mandateReference' => 'NEU 1']);
			self::fail('Invalid reference accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('mandateReference', $e->errors);
		}
		$this->mandates->update(self::USER, $this->companyId, $mandate->getId(), ['debtorName' => 'Beispiel GmbH', 'mandateReference' => 'NEU-1']);
		// The company gets a new creditor identifier
		Server::get(CompanyService::class)->update(self::USER, $this->companyId, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'iban' => 'AT611904300234573201',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien', 'sepaCreditorId' => 'AT61ZZZ01234567890',
		]);
		$m = $mapper->findInCompany($this->companyId, $mandate->getId());
		self::assertSame('NEU-1', $m->getMandateReference());
		self::assertSame($old, $m->getAmendedFromReference());
		self::assertSame('DE98ZZZ09999999999', $m->getAmendedFromCreditorId());

		$run = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$this->invoice('20')->getId()], 'collectionDate' => $date, 'painVersion' => 'pain.008.001.02']);
		$xml = $this->debits->xml(self::USER, $this->companyId, $run['id'])['xml'];
		$dom = new DOMDocument();
		$dom->loadXML($xml);
		self::assertValidXml($dom, 'pain.008.001.02');
		self::assertStringContainsString('<MndtId>NEU-1</MndtId>', $xml);
		self::assertStringContainsString('<OrgnlMndtId>' . $old . '</OrgnlMndtId>', $xml);
		self::assertStringContainsString('<OrgnlCdtrSchmeId>', $xml);
		self::assertStringContainsString('<Id>DE98ZZZ09999999999</Id>', $xml);
		$m = $mapper->findInCompany($this->companyId, $mandate->getId());
		self::assertNull($m->getAmendedFromReference());
		self::assertNull($m->getAmendedFromCreditorId());

		// Cancelling restores both, changing the reference back clears it
		$this->debits->cancel(self::USER, $this->companyId, $run['id']);
		$m = $mapper->findInCompany($this->companyId, $mandate->getId());
		self::assertSame($old, $m->getAmendedFromReference());
		self::assertSame('DE98ZZZ09999999999', $m->getAmendedFromCreditorId());
		$this->mandates->update(self::USER, $this->companyId, $mandate->getId(), ['debtorName' => 'Beispiel GmbH', 'mandateReference' => $old]);
		self::assertNull($mapper->findInCompany($this->companyId, $mandate->getId())->getAmendedFromReference());
	}

	public function testRevokedMandateAndMissingCreditor(): void {
		$mandate = $this->mandate();
		$a = $this->invoice();
		$this->mandates->revoke(self::USER, $this->companyId, $mandate->getId());
		// Without a usable mandate the invoice asks for a transfer as before
		$later = $this->invoice();
		self::assertArrayNotHasKey('sepa_direct_debit', json_decode((string)$later->getCustomerSnapshot(), true));
		$candidates = $this->debits->candidates(self::USER, $this->companyId, null);
		self::assertSame('revoked', $candidates['items'][0]['blockedReason']);
		try {
			$this->debits->create(self::USER, $this->companyId, ['documentIds' => [$a->getId()], 'collectionDate' => self::businessDay(2)]);
			self::fail('Revoked mandate used');
		} catch (ValidationException $e) {
			self::assertStringContainsString('revoked', $e->errors['documentIds.0']);
		}

		try {
			$this->debits->create(self::USER, $this->companyId, ['documentIds' => [$a->getId()], 'collectionDate' => self::date('+0 days')]);
			self::fail('Collection today accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('collectionDate', $e->errors);
		}
		$saturday = (new \DateTimeImmutable(self::businessDay(5)))->modify('next saturday')->format('Y-m-d');
		try {
			$this->debits->create(self::USER, $this->companyId, ['documentIds' => [$a->getId()], 'collectionDate' => $saturday]);
			self::fail('Collection on a Saturday accepted');
		} catch (ValidationException $e) {
			self::assertSame('Not a bank business day (weekend or TARGET holiday)', $e->errors['collectionDate']);
		}
	}

	public function testRunAndManualPaymentsUseTheChosenBankAccount(): void {
		$accounts = Server::get(BankAccountService::class);
		$main = $accounts->create(self::USER, $this->companyId, ['name' => 'Giro', 'iban' => 'AT611904300234573201']);
		$second = $accounts->create(self::USER, $this->companyId, ['name' => 'Inkasso', 'iban' => 'AT341904300234573299', 'bic' => 'BKAUATWW']);
		$this->mandate();
		$date = self::businessDay(3);

		// Default: the account with the IBAN printed on invoices
		self::assertSame($main->getId(), $this->debits->candidates(self::USER, $this->companyId, $date)['bankAccountId']);

		$run = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$this->invoice('10')->getId()], 'collectionDate' => $date, 'bankAccountId' => $second->getId()]);
		self::assertSame($second->getId(), $run['bankAccountId']);
		$xml = $this->debits->xml(self::USER, $this->companyId, $run['id'])['xml'];
		self::assertMatchesRegularExpression('#<CdtrAcct>\s*<Id>\s*<IBAN>AT341904300234573299</IBAN>#', $xml);

		$this->bookCollected($run['id']);
		$payments = Server::get(\OCA\Faktura\Db\PaymentMapper::class)->findByDocument($this->companyId, $run['items'][0]['documentId']);
		self::assertSame([$second->getId()], array_map(static fn ($p) => $p->getBankAccountId(), $payments));

		// Manual payments
		$payments = Server::get(PaymentService::class);
		$invoice = $this->invoice('10', 'transfer');
		$payment = $payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '5', 'paidOn' => '2026-12-10', 'method' => 'transfer', 'bankAccountId' => $second->getId()]);
		self::assertSame($second->getId(), $payment->getBankAccountId());
		try {
			$payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '1', 'paidOn' => '2026-12-10', 'method' => 'cash', 'bankAccountId' => $main->getId()]);
			self::fail('Cash payment with a bank account accepted');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('bankAccountId', $e->errors);
		}
		$accounts->update(self::USER, $this->companyId, $main->getId(), ['name' => 'Giro', 'iban' => 'AT611904300234573201', 'archived' => true]);
		try {
			$payments->add(self::USER, $this->companyId, $invoice->getId(), ['amount' => '1', 'paidOn' => '2026-12-10', 'method' => 'transfer', 'bankAccountId' => $main->getId()]);
			self::fail('Archived account accepted');
		} catch (ValidationException $e) {
			self::assertSame('The bank account is archived', $e->errors['bankAccountId']);
		}
	}

	/** CAMT statement with several entries [date, amount, CRDT|DBIT, EndToEndId, text], in this order. */
	private static function statement(array ...$rows): string {
		$entries = '';
		foreach ($rows as [$date, $amount, $sign, $e2e, $text]) {
			$ref = substr(md5($date . $amount . $sign . $e2e . $text), 0, 12);
			$entries .= "<Ntry><Amt Ccy=\"EUR\">$amount</Amt><CdtDbtInd>$sign</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>$date</Dt></BookgDt>"
				. "<AcctSvcrRef>$ref</AcctSvcrRef><BkTxCd/><NtryDtls><TxDtls><Refs><EndToEndId>$e2e</EndToEndId></Refs>"
				. "<RmtInf><Ustrd>$text</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry>";
		}
		return '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt>'
			. '<GrpHdr><MsgId>1</MsgId><CreDtTm>2026-12-09T00:00:00</CreDtTm></GrpHdr><Stmt><Id>1</Id>'
			. '<Acct><Id><IBAN>AT611904300234573201</IBAN></Id></Acct>' . $entries . '</Stmt></BkToCstmrStmt></Document>';
	}

	/** @return array{id: int, e2e: string} */
	private function collect(Document ...$documents): array {
		$run = $this->debits->create(self::USER, $this->companyId, [
			'documentIds' => array_map(static fn (Document $d) => $d->getId(), $documents), 'collectionDate' => self::businessDay(3),
		]);
		return ['id' => (int)$run['id'], 'e2e' => $run['items'][0]['endToEndId']];
	}

	public function testReturnListedBeforeItsCreditLeavesTheInvoiceOpen(): void {
		$this->mandate();
		$a = $this->invoice('100'); // 120.00
		$e2e = $this->collect($a)['e2e'];
		$bank = Server::get(BankImportService::class);
		// Newest first, like most online banking exports
		$result = $bank->import(self::USER, $this->companyId, 'a.xml', self::statement(
			['2026-12-12', '123.50', 'DBIT', $e2e, 'RUECKLASTSCHRIFT MD06'],
			['2026-12-10', '120.00', 'CRDT', $e2e, 'Rechnung ' . $a->getNumber()],
		));
		self::assertSame(2, $result['import']->getBookedCount());
		self::assertSame('open', $this->reload($a)->getPaymentStatus());
		self::assertSame(0, $this->reload($a)->getPaidTotal());
	}

	public function testCreditImportedAfterItsReturnIsNotBookedAutomatically(): void {
		$this->mandate();
		$a = $this->invoice('100');
		$e2e = $this->collect($a)['e2e'];
		$bank = Server::get(BankImportService::class);
		$bank->import(self::USER, $this->companyId, 'new.xml', self::statement(['2026-12-12', '120.00', 'DBIT', $e2e, 'RUECKLASTSCHRIFT']));
		$bank->import(self::USER, $this->companyId, 'old.xml', self::statement(['2026-12-10', '120.00', 'CRDT', $e2e, 'Rechnung ' . $a->getNumber()]));
		self::assertSame('open', $this->reload($a)->getPaymentStatus());
		$open = $bank->entries(self::USER, $this->companyId, 'open');
		self::assertCount(1, $open);
		self::assertSame('2026-12-12', $open[0]['returnedOn'], 'the user sees why');

		// The customer pays by transfer after the return: booked as usual
		$bank->import(self::USER, $this->companyId, 'later.xml', self::statement(['2026-12-15', '120.00', 'CRDT', 'NOTPROVIDED', 'Beispiel GmbH ' . $a->getNumber()]));
		self::assertCount(1, $bank->entries(self::USER, $this->companyId, 'open'), 'only the old credit is left');
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());
	}

	/** Written off, collected after all and returned: the loss is back, and nothing in a pending file is written off. */
	public function testWrittenOffInvoice(): void {
		$payments = Server::get(PaymentService::class);
		$input = ['writtenOffOn' => self::date('+0 days'), 'reason' => 'Insolvenz'];
		$this->mandate();
		$a = $this->invoice('100');
		$run = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$a->getId()], 'collectionDate' => self::businessDay(3)]);
		try {
			$payments->writeOff(self::USER, $this->companyId, (int)$a->getId(), $input);
			self::fail('The file may still bring the money');
		} catch (FinalizationException $e) {
			self::assertStringContainsString('direct debit', $e->getMessage());
		}
		$this->debits->cancel(self::USER, $this->companyId, $run['id']);
		$payments->writeOff(self::USER, $this->companyId, (int)$a->getId(), $input);
		self::assertSame([], $this->debits->candidates(self::USER, $this->companyId, self::businessDay(3))['items']);

		// Transferred and returned by the bank
		$paid = $payments->add(self::USER, $this->companyId, (int)$a->getId(), ['amount' => '50', 'paidOn' => self::date('+0 days')]);
		self::assertSame(7000, $this->reload($a)->getWrittenOff());
		$payments->record($this->companyId, (int)$a->getId(), -5000, self::date('+0 days'), 'transfer', 'SEPA return MD06', null, self::USER);
		self::assertSame([12000, 'paid', 0], [$this->reload($a)->getWrittenOff(), $this->reload($a)->getPaymentStatus(), $this->reload($a)->getOverpaid()]);
		self::assertNotNull($paid->getId());
	}

	public function testBookAsPaidLeavesReturnedInvoicesOpen(): void {
		$this->mandate();
		$first = $this->invoice('10');
		$this->bookCollected($this->collect($first)['id']);
		$a = $this->invoice('100');
		$b = $this->invoice('50');
		$run = $this->collect($a, $b);
		$bank = Server::get(BankImportService::class);
		// The bank shows the file as one amount; the return comes before "Book as paid"
		$bank->import(self::USER, $this->companyId, 'a.xml', self::statement(['2026-12-12', '120.00', 'DBIT', $run['e2e'], 'RUECKLASTSCHRIFT']));

		// The bank collected the file, so it cannot be cancelled any more
		try {
			$this->debits->cancel(self::USER, $this->companyId, $run['id']);
			self::fail('File with a return cancelled');
		} catch (FinalizationException $e) {
			self::assertSame('sepa_run_returned', $e->reason);
		}

		$this->bookCollected($run['id']);
		self::assertSame('open', $this->reload($a)->getPaymentStatus());
		self::assertSame('paid', $this->reload($b)->getPaymentStatus());
	}

	public function testOutgoingPaymentsThatNameAnInvoiceAreNoReturns(): void {
		$this->mandate();
		$a = $this->invoice('100');
		$run = $this->collect($a);
		$this->bookCollected($run['id']);
		$bank = Server::get(BankImportService::class);
		$number = $a->getNumber();
		$result = $bank->import(self::USER, $this->companyId, 'a.xml', self::statement(
			['2026-12-14', '120.00', 'DBIT', 'NOTPROVIDED', "Gutschrift zu $number"],
			['2026-12-14', '120.00', 'DBIT', 'NOTPROVIDED', "HI TECH GmbH $number"],
			['2026-12-14', '2500.00', 'DBIT', 'NOTPROVIDED', "Ruecklastschrift $number"],
		));
		self::assertSame(0, $result['import']->getBookedCount());
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());

		// A return without EndToEndId is recognised by its reason code
		$result = $bank->import(self::USER, $this->companyId, 'b.xml', self::statement(['2026-12-15', '123.50', 'DBIT', 'NOTPROVIDED', "Retoure $number MD06"]));
		self::assertSame(1, $result['import']->getBookedCount());
		self::assertSame('open', $this->reload($a)->getPaymentStatus());
	}

	public function testReturnDebitIsBookedByHandAndUndone(): void {
		$this->mandate();
		$a = $this->invoice('100');
		$b = $this->invoice('50');
		$run = $this->collect($a, $b); // one collection for both, EndToEndId "<number>+1"
		$this->bookCollected($run['id']);
		$bank = Server::get(BankImportService::class);
		$bank->import(self::USER, $this->companyId, 'a.xml', self::statement(
			['2026-12-14', '183.50', 'DBIT', 'NOTPROVIDED', 'Rechnungen ' . $a->getNumber() . ', ' . $b->getNumber()],
			['2026-12-14', '2500.00', 'DBIT', 'NOTPROVIDED', 'Lieferant ' . $a->getNumber()],
		));
		$open = array_column($bank->entries(self::USER, $this->companyId, 'open'), null, 'amount');
		self::assertNull($open[-250000]['returnOf']);
		self::assertSame([$a->getNumber(), $b->getNumber()], array_column($open[-18350]['returnOf']['documents'], 'number'));
		self::assertSame(350, $open[-18350]['returnOf']['fee']);

		$entry = $bank->bookReturnDebit(self::USER, $this->companyId, $open[-18350]['id']);
		self::assertSame('booked', $entry->getStatus());
		self::assertSame(self::USER, $entry->getResolvedBy());
		self::assertSame('open', $this->reload($a)->getPaymentStatus());
		self::assertSame('open', $this->reload($b)->getPaymentStatus());
		self::assertNull($this->debits->candidates(self::USER, $this->companyId, null)['items'][0]['blockedReason'], 'can be collected again');

		$bank->reopen(self::USER, $this->companyId, $open[-18350]['id']);
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());
		self::assertNull($this->debits->runs(self::USER, $this->companyId)[0]['items'][0]['returnedOn']);
		self::assertSame([], Server::get(ExpenseService::class)->search(self::USER, $this->companyId));

		$this->expectException(FinalizationException::class);
		$bank->bookReturnDebit(self::USER, $this->companyId, $open[-250000]['id']);
	}

	public function testInvoicesToBePaidByTransferAreNotCollected(): void {
		$this->mandate();
		$this->expectException(ValidationException::class);
		$this->collect($this->invoice('10', 'transfer'));
	}

	private function correct(Document $invoice, ?string $net = null): Document {
		$draft = $this->documents->derive(self::USER, $this->companyId, $invoice->getId(), 'credit_note');
		if ($net !== null) {
			$this->documents->update(self::USER, $this->companyId, $draft->getId(), [
				'customerId' => $this->customerId, 'referencedDocumentId' => $invoice->getId(),
				'lines' => [['name' => 'Wartung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $net, 'vatRateKey' => 'standard']],
			]);
		}
		return $this->documents->finalize(self::USER, $this->companyId, $draft->getId());
	}

	private function pay(Document $d, string $amount): void {
		Server::get(PaymentService::class)->add(self::USER, $this->companyId, $d->getId(), ['amount' => $amount, 'paidOn' => '2026-12-15']);
	}

	private function received(Document $d): int {
		return Server::get(PaymentService::class)->received($this->reload($d));
	}

	private function openAmount(Document $d): int {
		return PaymentService::openAmount($this->reload($d));
	}

	public function testCollectedInFullAlthoughCorrectedMeanwhile(): void {
		$this->mandate();
		[$a, $b] = [$this->invoice('100'), $this->invoice('50')];
		$run = $this->collect($a, $b);
		$full = $this->correct($a);
		$part = $this->correct($b, '20');
		self::assertSame([0, 0], [$this->openAmount($full), $this->openAmount($part)], 'nothing was collected yet');

		$this->bookCollected($run['id']);
		self::assertSame([12000, 6000], [$this->received($a), $this->received($b)]);
		self::assertSame([12000, 2400], [$this->openAmount($full), $this->openAmount($part)], 'to be paid back');

		$this->pay($full, '120');
		$this->pay($part, '24');
		foreach ([$a, $b, $full, $part] as $d) {
			self::assertSame('paid', $this->reload($d)->getPaymentStatus());
		}
	}

	public function testReturnOfACorrectedInvoiceLeavesNothingToPayBack(): void {
		$this->mandate();
		$a = $this->invoice('100');
		$run = $this->collect($a);
		$credit = $this->correct($a, '40');
		$this->bookCollected($run['id']);
		self::assertSame(4800, $this->openAmount($credit));
		$bank = Server::get(BankImportService::class);
		$bank->import(self::USER, $this->companyId, 'a.xml', self::statement(['2026-12-14', '120.00', 'DBIT', $run['e2e'], 'RUECKLASTSCHRIFT']));
		self::assertSame([0, 0], [$this->received($a), $this->openAmount($credit)]);
		self::assertSame(7200, $this->openAmount($a));
	}

	public function testReturnAfterTheRefundIsOwedAgain(): void {
		$this->mandate();
		[$a, $b] = [$this->invoice('100'), $this->invoice('50')];
		[$first, $second] = [$this->collect($a), $this->collect($b)];
		$full = $this->correct($a);
		$part = $this->correct($b, '20');
		$bank = Server::get(BankImportService::class);
		foreach ([$first, $second] as $run) {
			$this->bookCollected($run['id']);
		}
		$this->pay($full, '120');
		$this->pay($part, '24');
		$bank->import(self::USER, $this->companyId, 'a.xml', self::statement(['2026-12-14', '120.00', 'DBIT', $first['e2e'], 'RUECKLASTSCHRIFT']));
		$bank->import(self::USER, $this->companyId, 'b.xml', self::statement(['2026-12-14', '60.00', 'DBIT', $second['e2e'], 'RUECKLASTSCHRIFT']));
		self::assertSame([12000, 6000], [$this->openAmount($a), $this->openAmount($b)]);

		// Nothing ever arrived: the payment on the credit note only closed it
		$c = $this->invoice('10');
		$credit = $this->correct($c);
		$this->pay($credit, '12');
		self::assertSame('paid', $this->reload($c)->getPaymentStatus());
	}

	public function testReturnBeforeBookedAsPaidTakesNothingFromTheCorrection(): void {
		$this->mandate();
		$a = $this->invoice('100');
		$run = $this->collect($a);
		$credit = $this->correct($a);
		Server::get(BankImportService::class)->import(self::USER, $this->companyId, 'a.xml', self::statement(['2026-12-14', '120.00', 'DBIT', $run['e2e'], 'RUECKLASTSCHRIFT']));
		$this->bookCollected($run['id']);
		self::assertSame([0, 0, 0], [$this->received($a), $this->openAmount($a), $this->openAmount($credit)]);
	}

	public function testMoneyThatIsBookedAlreadyIsNotBookedAgain(): void {
		$this->mandate();
		// Corrected before the file: only the rest is collected
		$a = $this->invoice('100');
		$this->correct($a, '40');
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('faktura_documents')->set('finalized_at', $qb->createNamedParameter(time() - 60))
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))->executeStatement();
		$first = $this->collect($a);
		$this->pay($a, '72');
		$this->bookCollected($first['id']);
		self::assertSame(7200, $this->received($a));

		// Corrected after the file, and the bank import was faster
		$b = $this->invoice('50');
		$second = $this->collect($b);
		$this->pay($b, '60');
		$credit = $this->correct($b);
		$this->bookCollected($second['id']);
		self::assertSame([6000, 6000], [$this->received($b), $this->openAmount($credit)]);
	}

	/** As if the collection day of the run (or of one invoice in it) had come. */
	private function collectedToday(int $runId, ?int $documentId = null): void {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->update('faktura_sepa_run_items')->set('collection_date', $qb->createNamedParameter($this->mandates->today()))
			->where($qb->expr()->eq('run_id', $qb->createNamedParameter($runId)));
		if ($documentId !== null) {
			$qb->andWhere($qb->expr()->eq('document_id', $qb->createNamedParameter($documentId)));
		}
		$qb->executeStatement();
	}

	private function bookCollected(int $runId): void {
		$this->collectedToday($runId);
		$this->debits->markPaid(self::USER, $this->companyId, $runId, []);
	}

	/** Before, invoices were booked before the bank collected them, even with a date in the future. */
	public function testOnlyWhatTheBankHasCollectedIsBookedAsPaid(): void {
		$this->mandate();
		$this->bookCollected($this->collect($this->invoice('10'))['id']);
		$a = $this->invoice('100');
		$b = $this->invoice('50');
		$run = $this->collect($a, $b);
		foreach ([[], ['paidOn' => $this->mandates->today()], ['paidOn' => self::date('+30 days')]] as $input) {
			try {
				$this->debits->markPaid(self::USER, $this->companyId, $run['id'], $input);
				self::fail('Booked before the collection');
			} catch (FinalizationException $e) {
				self::assertSame('sepa_run_status', $e->reason);
			} catch (ValidationException $e) {
				self::assertSame(['paidOn' => 'Must not be in the future'], $e->errors);
			}
		}
		self::assertSame([0, 0], [$this->received($a), $this->received($b)]);

		$this->collectedToday($run['id'], $a->getId());
		self::assertSame('created', $this->debits->markPaid(self::USER, $this->companyId, $run['id'], [])['status']);
		self::assertSame([12000, 0], [$this->received($a), $this->received($b)]);
		try {
			$this->debits->cancel(self::USER, $this->companyId, $run['id']);
			self::fail('Cancelled a file that was collected');
		} catch (FinalizationException $e) {
			self::assertSame('sepa_run_status', $e->reason);
		}
		// Deleted because the bank gave the money back: the second step must not book it again
		$payments = Server::get(PaymentService::class);
		$payments->delete(self::USER, $this->companyId, (int)$payments->list(self::USER, $this->companyId, (int)$a->getId())[0]->getId());
		$this->collectedToday($run['id'], $b->getId());
		self::assertSame('paid', $this->debits->markPaid(self::USER, $this->companyId, $run['id'], [])['status']);
		self::assertSame([0, 6000], [$this->received($a), $this->received($b)]);
	}

	/** The suggestion names the day that will be in the file. */
	public function testCandidatesShowTheDayAnnouncedOnTheInvoice(): void {
		$this->mandate();
		$invoice = $this->invoice('100');
		$item = $this->debits->candidates(self::USER, $this->companyId, null)['items'][0];
		$run = $this->debits->create(self::USER, $this->companyId, ['documentIds' => [$invoice->getId()], 'collectionDate' => $this->debits->candidates(self::USER, $this->companyId, null)['collectionDate']]);
		self::assertSame($run['items'][0]['collectionDate'], $item['collectionDate']);
		self::assertGreaterThanOrEqual($item['dueDate'], $item['collectionDate']);
	}
}
