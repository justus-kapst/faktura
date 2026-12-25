<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Integration\Service;

use OCA\Faktura\Db\BankEntry;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\MappingRequiredException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Export\Accounting\AccountingSettings;
use OCA\Faktura\Export\Accounting\BookingCollector;
use OCA\Faktura\Payment\Import\CamtParser;
use OCA\Faktura\Service\AuditLogService;
use OCA\Faktura\Service\BankAccountService;
use OCA\Faktura\Service\BankImportService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\ExpenseService;
use OCA\Faktura\Service\PaymentService;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

final class BankImportServiceTest extends TestCase {
	private const TABLES = ['faktura_expense_parts', 'faktura_expense_lines', 'faktura_expenses', 'faktura_document_lines', 'faktura_document_taxes', 'faktura_documents', 'faktura_payments',
		'faktura_bank_entries', 'faktura_bank_imports', 'faktura_bank_accounts', 'faktura_customers', 'faktura_number_ranges', 'faktura_audit_log', 'faktura_company_users'];
	private const USER = 'faktura-bank-test';

	private DocumentService $documents;
	private BankImportService $bank;
	private int $companyId;
	private int $customerId;

	protected function setUp(): void {
		$users = Server::get(IUserManager::class);
		if (!$users->userExists(self::USER)) {
			$users->createUser(self::USER, 'Test-Password-' . bin2hex(random_bytes(8)));
		}
		$this->documents = Server::get(DocumentService::class);
		$this->bank = Server::get(BankImportService::class);
		$this->companyId = Server::get(CompanyService::class)->create(self::USER, [
			'name' => 'Muster IT e.U.', 'countryCode' => 'AT', 'vatId' => 'ATU12345678', 'iban' => 'AT611904300234573201',
			'street' => 'Hauptstraße 1', 'postalCode' => '1010', 'city' => 'Wien',
		])->getId();
		$this->customerId = Server::get(CustomerService::class)->create(self::USER, $this->companyId, [
			'name' => 'Beispiel GmbH', 'countryCode' => 'AT', 'street' => 'Hauptplatz 1', 'city' => 'Linz', 'postalCode' => '4020',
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

	/** Final invoice, net amount + 20 % VAT. */
	private function invoice(string $net = '100'): Document {
		$draft = $this->documents->create(self::USER, $this->companyId, [
			'type' => 'invoice', 'customerId' => $this->customerId,
			'lines' => [['name' => 'Beratung', 'quantity' => '1', 'unitCode' => 'C62', 'unitPrice' => $net, 'vatRateKey' => 'standard']],
		]);
		return $this->documents->finalize(self::USER, $this->companyId, $draft->getId());
	}

	private function reload(Document $d): Document {
		return $this->documents->get(self::USER, $this->companyId, $d->getId())['document'];
	}

	private static function camt(string ...$entries): string {
		return '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt>'
			. '<GrpHdr><MsgId>1</MsgId><CreDtTm>2026-12-09T00:00:00</CreDtTm></GrpHdr><Stmt><Id>1</Id>'
			. '<Acct><Id><IBAN>AT611904300234573201</IBAN></Id></Acct>' . implode('', $entries) . '</Stmt></BkToCstmrStmt></Document>';
	}

	private static function entry(string $amount, string $text, string $ref, string $name = 'Beispiel GmbH', string $iban = 'AT022050302101023600', string $sign = 'CRDT'): string {
		return "<Ntry><Amt Ccy=\"EUR\">$amount</Amt><CdtDbtInd>$sign</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>2026-12-08</Dt></BookgDt>"
			. "<AcctSvcrRef>$ref</AcctSvcrRef><BkTxCd/><NtryDtls><TxDtls><RltdPties><Dbtr><Nm>$name</Nm></Dbtr><DbtrAcct><Id><IBAN>$iban</IBAN></Id></DbtrAcct></RltdPties>"
			. "<RmtInf><Ustrd>$text</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry>";
	}

	public function testImportBooksCertainMatchesAndKeepsTheRestOpen(): void {
		$a = $this->invoice('100');   // 120.00
		$b = $this->invoice('50');    // 60.00
		$xml = self::camt(
			self::entry('120.00', 'Rechnung ' . $a->getNumber(), 'R1'),
			self::entry('30.00', 'Teilzahlung ' . $b->getNumber(), 'R2'),
			self::entry('9.99', 'Irgendwas', 'R3', 'Fremd'),
		);

		$result = $this->bank->import(self::USER, $this->companyId, 'auszug.xml', $xml);

		self::assertSame('camt053', $result['import']->getSource());
		self::assertSame(3, $result['import']->getEntryCount());
		self::assertSame(1, $result['import']->getBookedCount());
		self::assertSame(2, $result['open']);
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());
		self::assertSame('open', $this->reload($b)->getPaymentStatus());

		$open = $this->bank->entries(self::USER, $this->companyId, 'open');
		self::assertCount(2, $open);
		$partial = array_values(array_filter($open, static fn ($e) => $e['amount'] === 3000))[0];
		self::assertSame('confirm', $partial['matchStatus']);
		self::assertSame($b->getId(), $partial['proposals'][0]['allocations'][0]['documentId']);

		// The user confirms the partial payment
		$this->bank->confirm(self::USER, $this->companyId, $partial['id'], [['documentId' => $b->getId(), 'amount' => '30.00']]);
		self::assertSame('partial', $this->reload($b)->getPaymentStatus());
		self::assertSame(3000, $this->reload($b)->getPaidTotal());

		// Re-import of the same file: everything is a duplicate
		$again = $this->bank->import(self::USER, $this->companyId, 'auszug.xml', $xml);
		self::assertSame(0, $again['import']->getEntryCount());
		self::assertSame(3, $again['import']->getDuplicateCount());

		$booked = $this->bank->entries(self::USER, $this->companyId, 'booked');
		self::assertCount(2, $booked);
		self::assertSame($b->getNumber(), array_values(array_filter($booked, static fn ($e) => $e['amount'] === 3000))[0]['payments'][0]['documentNumber']);
	}

	public function testPaymentLessCashDiscountSettlesTheInvoice(): void {
		$documents = Server::get(DocumentService::class);
		$template = $this->invoice();
		$make = function () use ($documents, $template): Document {
			$draft = $documents->copy(self::USER, $this->companyId, (int)$template->getId());
			$input = ['type' => 'invoice', 'discountPercent' => '2', 'discountDays' => '14'] + DocumentService::copyInput($draft, $documents->get(self::USER, $this->companyId, (int)$draft->getId())['lines']);
			$documents->update(self::USER, $this->companyId, (int)$draft->getId(), $input);
			return $documents->finalize(self::USER, $this->companyId, (int)$draft->getId());
		};
		$invoice = $make();
		$reduced = $invoice->getGrossTotal() - \OCA\Faktura\Payment\CashDiscount::amount($invoice);
		$amount = number_format($reduced / 100, 2, '.', '');
		$service = Server::get(BankImportService::class);
		$result = $service->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry($amount, 'Rechnung ' . $invoice->getNumber(), 'SKONTO-1')));
		self::assertSame(1, $result['import']->getBookedCount());
		self::assertSame('paid', $this->reload($invoice)->getPaymentStatus());

		// Undoing the transaction takes the discount back as well
		$entry = $service->entries(self::USER, $this->companyId, 'booked')[0];
		$service->reopen(self::USER, $this->companyId, $entry['id']);
		self::assertSame(['open', 0], [$this->reload($invoice)->getPaymentStatus(), $this->reload($invoice)->getPaidTotal()]);
		$open = $service->entries(self::USER, $this->companyId, 'open')[0];
		self::assertContains('amount_discount', $open['proposals'][0]['reasons']);
		self::assertSame($invoice->getGrossTotal() - $reduced, $open['proposals'][0]['allocations'][0]['discount']);
		// By hand without the discount: the rest stays open
		$service->confirm(self::USER, $this->companyId, $open['id'], [['documentId' => $invoice->getId(), 'amount' => $amount]]);
		self::assertSame('partial', $this->reload($invoice)->getPaymentStatus());
	}

	public function testZipArchiveWithSeveralStatements(): void {
		$a = $this->invoice('100');
		$day1 = self::camt(self::entry('120.00', 'Rechnung ' . $a->getNumber(), 'R1'));
		$day2 = self::camt(self::entry('9.99', 'Irgendwas', 'R2', 'Fremd'));
		$month = self::camt(self::entry('120.00', 'Rechnung ' . $a->getNumber(), 'R1'), self::entry('9.99', 'Irgendwas', 'R2', 'Fremd'));
		$path = tempnam(sys_get_temp_dir(), 'faktura-test');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString('01.xml', $day1);
		$zip->addFromString('02.xml', $day2);
		$zip->addFromString('monat.xml', $month);
		$zip->close();
		$content = (string)file_get_contents($path);
		unlink($path);

		$result = $this->bank->import(self::USER, $this->companyId, 'auszuege.zip', $content);
		self::assertSame('camt053', $result['import']->getSource());
		self::assertSame(2, $result['import']->getEntryCount(), 'overlapping monthly statement taken once');
		self::assertSame(1, $result['import']->getBookedCount());
		self::assertSame('AT611904300234573201', $result['import']->getAccountIban());
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());
	}

	public function testBankAccountsAreAssignedAndKeepTheirCsvMapping(): void {
		$accounts = Server::get(BankAccountService::class);
		// First CAMT import creates the first account with the statement IBAN
		$a = $this->invoice('100');
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('120.00', 'Rechnung ' . $a->getNumber(), 'A1')));
		$list = $accounts->list(self::USER, $this->companyId);
		self::assertCount(1, $list);
		self::assertSame('Bankkonto', $list[0]->getName());
		self::assertSame('AT611904300234573201', $list[0]->getIban());
		$main = (int)$list[0]->getId();
		$accounts->update(self::USER, $this->companyId, $main, ['name' => 'Girokonto', 'iban' => 'AT611904300234573201', 'ledgerAccount' => '2810']);

		// A second account; a CSV without IBAN now needs a choice
		$second = $accounts->create(self::USER, $this->companyId, ['name' => 'Sparbuch', 'iban' => 'AT48 3200 0000 1234 5864']);
		self::assertSame('AT483200000012345864', $second->getIban());
		$csv = "Buchungsdatum;Betrag;Auftraggeber;Verwendungszweck\n08.12.2026;5,00;Bank;Zinsen\n";
		$mapping = ['columns' => ['bookingDate' => 'Buchungsdatum', 'amount' => 'Betrag', 'counterpartyName' => 'Auftraggeber', 'remittance' => 'Verwendungszweck']];
		try {
			$this->bank->import(self::USER, $this->companyId, 'spar.csv', $csv, $mapping, true);
			self::fail('account must be chosen');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('bankAccountId', $e->errors);
		}
		$result = $this->bank->import(self::USER, $this->companyId, 'spar.csv', $csv, $mapping, true, (int)$second->getId());
		self::assertSame((int)$second->getId(), $result['import']->getBankAccountId());
		self::assertNull($this->bank->csvMapping(self::USER, $this->companyId, $main));
		self::assertSame('Buchungsdatum', $this->bank->csvMapping(self::USER, $this->companyId, (int)$second->getId())['columns']['bookingDate']);

		// A CAMT file of the first account is assigned by IBAN even when the other one was chosen
		$b = $this->invoice('50');
		$camt = $this->bank->import(self::USER, $this->companyId, 'b.xml', self::camt(self::entry('60.00', 'Rechnung ' . $b->getNumber(), 'B1')), null, false, (int)$second->getId());
		self::assertSame($main, $camt['import']->getBankAccountId());
		self::assertStringContainsString('Girokonto', implode(' ', $camt['import']->jsonSerialize()['warnings']));

		// The payment remembers the account; the booking export uses its G/L account
		$payments = Server::get(PaymentMapper::class)->findForExport($this->companyId, '2026-01-01', '2100-01-01');
		self::assertSame([$main, $main], array_column($payments, 'bank_account_id'));
		$company = Server::get(CompanyMapper::class)->find($this->companyId);
		$bookings = Server::get(BookingCollector::class)->collect($company, AccountingSettings::of($company), '2026-01-01', '2100-01-01')['bookings'];
		$paymentAccounts = array_map(static fn ($b) => $b->account, array_values(array_filter($bookings, static fn ($b) => $b->kind === 'payment')));
		self::assertSame(['2810', '2810'], $paymentAccounts);
	}

	public function testLearnedIbanHelpsNextTime(): void {
		$a = $this->invoice('100');
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('120.00', $a->getNumber(), 'X1', 'B. GmbH', 'AT483200000012345864')));
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());

		// Same payer account, no invoice number, unknown name: amount 35 + learned IBAN 25 = suggestion only
		$b = $this->invoice('10');
		$this->bank->import(self::USER, $this->companyId, 'b.xml', self::camt(self::entry('12.00', 'Danke', 'X2', 'Buchhaltung', 'AT483200000012345864')));
		$open = $this->bank->entries(self::USER, $this->companyId, 'open');
		self::assertSame('confirm', $open[0]['matchStatus']);
		self::assertContains('iban', $open[0]['proposals'][0]['reasons']);
		self::assertSame($b->getId(), $open[0]['proposals'][0]['allocations'][0]['documentId']);

		// With a matching name as well it is booked automatically (35 + 25 + 20)
		$c = $this->invoice('20');
		$this->bank->import(self::USER, $this->companyId, 'c.xml', self::camt(self::entry('24.00', 'Danke', 'X3', 'Beispiel Ges.m.b.H.', 'AT483200000012345864')));
		self::assertSame('paid', $this->reload($c)->getPaymentStatus());
	}

	public function testIgnoreAndReopenBookedEntryDeletesPayments(): void {
		$a = $this->invoice('100');
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('120.00', $a->getNumber(), 'Y1'), self::entry('5.00', 'Zinsen', 'Y2', 'Bank')));
		$booked = $this->bank->entries(self::USER, $this->companyId, 'booked')[0];
		$this->bank->reopen(self::USER, $this->companyId, $booked['id']);
		self::assertSame('open', $this->reload($a)->getPaymentStatus());
		self::assertCount(2, $this->bank->entries(self::USER, $this->companyId, 'open'));

		$interest = array_values(array_filter($this->bank->entries(self::USER, $this->companyId, 'open'), static fn ($e) => $e['amount'] === 500))[0];
		$entry = $this->bank->ignore(self::USER, $this->companyId, $interest['id']);
		self::assertSame(BankEntry::STATUS_IGNORED, $entry->getStatus());
		self::assertCount(1, $this->bank->entries(self::USER, $this->companyId, 'ignored'));
	}

	public function testRefundOfAnInvoicePaidTooMuch(): void {
		$payments = Server::get(PaymentService::class);
		$a = $this->invoice('100');
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('120.00', $a->getNumber(), 'O1')));
		$payments->add(self::USER, $this->companyId, (int)$a->getId(), ['amount' => '120', 'paidOn' => '2026-12-08']);
		self::assertSame(12000, $this->reload($a)->getOverpaid());
		self::assertSame([[$a->getId(), true, 12000]], array_map(static fn (array $d): array => [$d['id'], $d['refund'], $d['openAmount']], $this->bank->openDocuments(self::USER, $this->companyId)));

		// More money for it is no refund and still named as paid already
		$debit = static fn (string $amount, string $text, string $ref): string => str_replace(['Dbtr>', 'DbtrAcct>'], ['Cdtr>', 'CdtrAcct>'], self::entry($amount, $text, $ref, sign: 'DBIT'));
		$this->bank->import(self::USER, $this->companyId, 'b.xml', self::camt(self::entry('119.00', $a->getNumber(), 'O2'), $debit('50.00', 'Rückzahlung ' . $a->getNumber(), 'O3')));
		$open = array_column($this->bank->entries(self::USER, $this->companyId, 'open'), null, 'amount');
		self::assertSame([[], [$a->getId()]], [$open[11900]['proposals'], array_column($open[11900]['settled'], 'documentId')]);
		self::assertSame([$a->getId(), []], [$open[-5000]['proposals'][0]['allocations'][0]['documentId'], $open[-5000]['settled']]);
		$this->bank->confirm(self::USER, $this->companyId, $open[-5000]['id'], [['documentId' => $a->getId(), 'amount' => '50']]);
		self::assertSame([7000, 'paid'], [$this->reload($a)->getOverpaid(), $this->reload($a)->getPaymentStatus()]);

		// The exact rest is booked by itself
		self::assertSame(1, $this->bank->import(self::USER, $this->companyId, 'c.xml', self::camt($debit('70.00', 'Rückzahlung ' . $a->getNumber(), 'O4')))['import']->getBookedCount());
		self::assertSame([0, 'paid', 12000], [$this->reload($a)->getOverpaid(), $this->reload($a)->getPaymentStatus(), $payments->received($this->reload($a))]);
		$booked = array_column($this->bank->entries(self::USER, $this->companyId, 'booked'), null, 'amount');
		$this->bank->reopen(self::USER, $this->companyId, $booked[-7000]['id']);
		self::assertSame(7000, $this->reload($a)->getOverpaid());

		$this->expectException(ValidationException::class);
		$this->bank->confirm(self::USER, $this->companyId, $booked[-7000]['id'], [['documentId' => $this->invoice('100')->getId(), 'amount' => '70']]);
	}

	/** The customer pays after all: the transfer is booked by itself and brings the loss back. */
	public function testPaymentOfAWrittenOffInvoice(): void {
		$a = $this->invoice('100');
		$payments = Server::get(PaymentService::class);
		$payments->writeOff(self::USER, $this->companyId, (int)$a->getId(), ['writtenOffOn' => substr((string)$a->getIssueDate(), 0, 10), 'reason' => 'Insolvenz']);
		self::assertSame([[$a->getId(), 12000, 12000]], array_map(static fn (array $d): array => [$d['id'], $d['openAmount'], $d['writtenOff']], $this->bank->openDocuments(self::USER, $this->companyId)));
		self::assertSame(1, $this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('120.00', $a->getNumber(), 'W1')))['import']->getBookedCount());
		self::assertSame([0, 0, 'paid', 12000], [$this->reload($a)->getWrittenOff(), $this->reload($a)->getOverpaid(), $this->reload($a)->getPaymentStatus(), $this->reload($a)->getPaidTotal()]);
		// Paid once more: that is too much
		$this->bank->import(self::USER, $this->companyId, 'b.xml', self::camt(self::entry('119.00', $a->getNumber(), 'W2')));
		self::assertCount(1, $this->bank->entries(self::USER, $this->companyId, 'open'));

		$booked = $this->bank->entries(self::USER, $this->companyId, 'booked');
		$this->bank->reopen(self::USER, $this->companyId, $booked[0]['id']);
		self::assertSame([12000, 'paid'], [$this->reload($a)->getWrittenOff(), $this->reload($a)->getPaymentStatus()]);
	}

	public function testConfirmValidatesAmountsAndDirection(): void {
		$a = $this->invoice('100');
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('50.00', 'x', 'Z1', 'Fremd', 'AT483200000012345864')));
		$entry = $this->bank->entries(self::USER, $this->companyId, 'open')[0];
		try {
			$this->bank->confirm(self::USER, $this->companyId, $entry['id'], [['documentId' => $a->getId(), 'amount' => '50.01']]);
			self::fail('more than the transaction');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('allocations', $e->errors);
		}
		$credit = $this->documents->derive(self::USER, $this->companyId, $a->getId(), 'credit_note');
		$credit = $this->documents->finalize(self::USER, $this->companyId, $credit->getId());
		$this->expectException(ValidationException::class);
		$this->bank->confirm(self::USER, $this->companyId, $entry['id'], [['documentId' => $credit->getId(), 'amount' => '10']]);
	}

	public function testPreviewStoresNothingAndFlagsTheSamePeriodInAnotherFormat(): void {
		$a = $this->invoice('100'); // 120.00
		$xml = self::camt(self::entry('120.00', 'Rechnung ' . $a->getNumber(), 'P1'), self::entry('7.00', 'Spende', 'P2', 'Verein'));

		$preview = $this->bank->preview(self::USER, $this->companyId, $xml);
		self::assertSame(['new', 'new'], array_column($preview['rows'], 'status'));
		self::assertSame([true, false], array_column($preview['rows'], 'booked'));
		self::assertSame([], $this->bank->entries(self::USER, $this->companyId, 'open'), 'preview stores nothing');
		self::assertSame([], $this->bank->history(self::USER, $this->companyId));
		self::assertSame('open', $this->reload($a)->getPaymentStatus());

		$this->bank->import(self::USER, $this->companyId, 'a.xml', $xml);
		self::assertSame(['duplicate', 'duplicate'], array_column($this->bank->preview(self::USER, $this->companyId, $xml)['rows'], 'status'));

		// The same period as CSV: other fingerprints, but same day, amount and counterparty
		$csv = "Buchungsdatum;Betrag;Auftraggeber;Verwendungszweck\n08.12.2026;120,00;Beispiel GmbH;Re " . $a->getNumber() . "\n"
			. "08.12.2026;7,00;Verein;Spende Dez\n08.12.2026;7,00;Verein;zweite Spende\n08.12.2026;9,00;Andere;Neu\n";
		$mapping = ['columns' => ['bookingDate' => 'Buchungsdatum', 'amount' => 'Betrag', 'counterpartyName' => 'Auftraggeber', 'remittance' => 'Verwendungszweck']];
		$accountId = (int)$this->bank->history(self::USER, $this->companyId)[0]->getBankAccountId();
		$rows = $this->bank->preview(self::USER, $this->companyId, $csv, $mapping, $accountId)['rows'];
		// Each stored entry explains one transaction only: the second 7.00 is new
		self::assertSame(['possible_duplicate', 'possible_duplicate', 'new', 'new'], array_column($rows, 'status'));

		// Possible duplicates the user leaves out are not imported
		$result = $this->bank->import(self::USER, $this->companyId, 'b.csv', $csv, $mapping, false, $accountId, [0, 1]);
		self::assertSame(2, $result['import']->getEntryCount());
		self::assertSame(2, $result['import']->getDuplicateCount());
	}

	public function testCsvNeedsMappingOnceThenUsesStoredOne(): void {
		$a = $this->invoice('100');
		$csv = "Buchungsdatum;Betrag;Auftraggeber;Verwendungszweck\n08.12.2026;120,00;Beispiel GmbH;" . $a->getNumber() . "\n";
		try {
			$this->bank->import(self::USER, $this->companyId, 'konto.csv', $csv);
			self::fail('mapping required');
		} catch (MappingRequiredException $e) {
			self::assertSame(';', $e->delimiter);
			self::assertSame('Buchungsdatum', $e->preview[0][0]);
		}
		$mapping = ['columns' => ['bookingDate' => 'Buchungsdatum', 'amount' => 'Betrag', 'counterpartyName' => 'Auftraggeber', 'remittance' => 'Verwendungszweck']];
		$result = $this->bank->import(self::USER, $this->companyId, 'konto.csv', $csv, $mapping, true);
		self::assertSame(1, $result['import']->getBookedCount());
		self::assertSame('Buchungsdatum', $this->bank->csvMapping(self::USER, $this->companyId)['columns']['bookingDate']);

		$b = $this->invoice('10');
		$second = $this->bank->import(self::USER, $this->companyId, 'konto2.csv', "Buchungsdatum;Betrag;Auftraggeber;Verwendungszweck\n09.12.2026;12,00;Beispiel GmbH;" . $b->getNumber() . "\n");
		self::assertSame('csv', $second['import']->getSource());
		self::assertSame('paid', $this->reload($b)->getPaymentStatus());
	}

	private static function vrExport(string $amount, string $reference): string {
		return "\u{FEFF}Bezeichnung Auftragskonto;IBAN Auftragskonto;BIC Auftragskonto;Bankname Auftragskonto;Buchungstag;Valutadatum;Name Zahlungsbeteiligter;IBAN Zahlungsbeteiligter;BIC (SWIFT-Code) Zahlungsbeteiligter;Buchungstext;Verwendungszweck;Betrag;Waehrung;Saldo nach Buchung;Bemerkung;Gekennzeichneter Umsatz;Glaeubiger ID;Mandatsreferenz\r\n"
			. "Geschäftskonto;DE89370400440532013000;GENODEF1XXX;VR Bank;08.12.2026;08.12.2026;Beispiel GmbH;DE02100100100006820101;PBNKDEFF;Gutschrift;$reference;$amount;EUR;1000;;;;\r\n";
	}

	public function testKnownBankExportImportsWithoutMapping(): void {
		$a = $this->invoice('100');
		$result = $this->bank->import(self::USER, $this->companyId, 'Umsaetze.csv', self::vrExport('120,00', (string)$a->getNumber()));
		self::assertSame('Volksbank / Raiffeisenbank DE (VR Banking)', $result['preset']);
		self::assertSame(1, $result['import']->getBookedCount());
		self::assertSame('paid', $this->reload($a)->getPaymentStatus());
		self::assertNull($this->bank->csvMapping(self::USER, $this->companyId));
	}

	public function testStoredMappingThatFitsWinsOverPreset(): void {
		// The company maps the payer from "Buchungstext" on purpose; the stored mapping must be used.
		$this->bank->saveCsvMapping(self::USER, $this->companyId, ['columns' => [
			'bookingDate' => 'Buchungstag', 'amount' => 'Betrag', 'counterpartyName' => 'Buchungstext', 'remittance' => 'Verwendungszweck',
		]]);
		$result = $this->bank->import(self::USER, $this->companyId, 'Umsaetze.csv', self::vrExport('5,00', 'Spende'));
		self::assertNull($result['preset']);
		$entries = $this->bank->entries(self::USER, $this->companyId, 'open');
		self::assertSame('Gutschrift', $entries[0]['counterpartyName']);
	}

	public function testStoredMappingThatDoesNotFitAsksAgain(): void {
		$this->bank->saveCsvMapping(self::USER, $this->companyId, ['columns' => ['bookingDate' => 'Buchungsdatum', 'amount' => 'Betrag']]);
		$this->expectException(MappingRequiredException::class);
		$this->bank->import(self::USER, $this->companyId, 'other.csv', "Datum;Umsatz\n08.12.2026;12,00\n");
	}

	public function testPaypalExportIsDetected(): void {
		$a = $this->invoice('100');
		$csv = "\"Datum\",\"Name\",\"Status\",\"Währung\",\"Brutto\",\"Gebühr\",\"Transaktionscode\",\"Rechnungsnummer\"\n"
			. '"08.12.2026","Beispiel GmbH","Abgeschlossen","EUR","120,00","-4,20","PP-1","' . $a->getNumber() . "\"\n";
		$result = $this->bank->import(self::USER, $this->companyId, 'paypal.csv', $csv);
		self::assertSame('paypal', $result['import']->getSource());
		$payments = Server::get(PaymentService::class)->list(self::USER, $this->companyId, $a->getId());
		self::assertSame('paypal', $payments[0]->getMethod());
		self::assertSame(12000, $payments[0]->getAmount());
	}

	public function testOtherUsersHaveNoAccess(): void {
		$this->expectException(\OCA\Faktura\Exception\ForbiddenException::class);
		$this->bank->entries('someone-else', $this->companyId, 'open');
	}

	private const CSV_MAPPING = ['columns' => ['bookingDate' => 'Datum', 'amount' => 'Betrag', 'counterpartyName' => 'Name', 'remittance' => 'Text']];

	private function csv(string ...$rows): string {
		return "Datum;Betrag;Name;Text\n" . implode("\n", $rows) . "\n";
	}

	public function testEqualTransactionsOfTwoOwnAccountsAreBothImported(): void {
		$accounts = Server::get(BankAccountService::class);
		$a = (int)$accounts->create(self::USER, $this->companyId, ['name' => 'A', 'iban' => 'DE89370400440532013000'])->getId();
		$b = (int)$accounts->create(self::USER, $this->companyId, ['name' => 'B', 'iban' => 'DE02120300000000202051'])->getId();
		$csv = $this->csv('31.12.2026;-5,00;Bank;Kontoführung');
		foreach ([[$a, 1], [$b, 1], [$a, 0], [$b, 0]] as $i => [$account, $new]) {
			$result = $this->bank->import(self::USER, $this->companyId, 'k.csv', $csv, self::CSV_MAPPING, false, $account);
			self::assertSame($new, $result['import']->getEntryCount(), "import $i");
		}
		self::assertEqualsCanonicalizing([$a, $b], array_column($this->bank->entries(self::USER, $this->companyId, 'open'), 'bankAccountId'));
	}

	public function testPlaceholderReferencesDoNotHideTransactions(): void {
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('100.00', 'eins', 'NONREF', 'Fremd')));
		$result = $this->bank->import(self::USER, $this->companyId, 'b.xml', self::camt(self::entry('999.00', 'zwei', 'NONREF', 'Fremd')));
		self::assertSame(1, $result['import']->getEntryCount());

		// Stored by an older version under the hash of the placeholder: not doubled
		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('faktura_bank_entries')->set('fingerprint', $qb->createNamedParameter(hash('sha256', "camt053\nNONREF")))
			->where($qb->expr()->eq('company_id', $qb->createNamedParameter($this->companyId)))
			->andWhere($qb->expr()->eq('amount', $qb->createNamedParameter(10000)))->executeStatement();
		$again = $this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('100.00', 'eins', 'NONREF', 'Fremd')));
		self::assertSame(0, $again['import']->getEntryCount());
		self::assertSame([['index' => 0, 'bookingDate' => '2026-12-08', 'amount' => 10000, 'currency' => 'EUR', 'counterpartyName' => 'Fremd', 'remittance' => 'eins']], $again['possibleDuplicates']);
	}

	public function testPossibleDuplicatesAreImportedOnlyWhenAskedFor(): void {
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('7.00', 'Spende', 'P2', 'Verein')));
		$csv = $this->csv('08.12.2026;7,00;Verein;Spende Dez');
		$account = (int)$this->bank->history(self::USER, $this->companyId)[0]->getBankAccountId();
		$result = $this->bank->import(self::USER, $this->companyId, 'b.csv', $csv, self::CSV_MAPPING, false, $account);
		self::assertSame(0, $result['import']->getEntryCount());
		self::assertCount(1, $result['possibleDuplicates']);
		// The user ticked it in the preview: an empty list of transactions to skip
		$result = $this->bank->import(self::USER, $this->companyId, 'b.csv', $csv, self::CSV_MAPPING, false, $account, []);
		self::assertSame(1, $result['import']->getEntryCount());
		self::assertSame([], $result['possibleDuplicates']);
	}

	public function testPreviewRowsStayInFileOrder(): void {
		$rows = $this->bank->preview(self::USER, $this->companyId, self::camt(
			str_replace('2026-12-08', '2026-12-10', self::entry('1.00', 'neu', 'O1', 'Fremd')), self::entry('2.00', 'alt', 'O2', 'Fremd'),
		))['rows'];
		self::assertSame([0, 1], array_column($rows, 'index'));
		self::assertSame([100, 200], array_column($rows, 'amount'));
	}

	public function testDeletingABankPaymentReopensTheTransaction(): void {
		$a = $this->invoice('100');
		$b = $this->invoice('100');
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('120.00', $a->getNumber(), 'D1')));
		$payments = Server::get(PaymentService::class);
		$payments->delete(self::USER, $this->companyId, (int)$payments->list(self::USER, $this->companyId, $a->getId())[0]->getId());
		self::assertSame('open', $this->reload($a)->getPaymentStatus());
		$open = $this->bank->entries(self::USER, $this->companyId, 'open');
		self::assertCount(1, $open);
		self::assertCount(0, $this->bank->entries(self::USER, $this->companyId, 'booked'));

		// Split over two invoices: only as a whole
		$this->bank->confirm(self::USER, $this->companyId, $open[0]['id'], [['documentId' => $a->getId(), 'amount' => '70'], ['documentId' => $b->getId(), 'amount' => '50']]);
		try {
			$payments->delete(self::USER, $this->companyId, (int)$payments->list(self::USER, $this->companyId, $a->getId())[0]->getId());
			self::fail('Part of a bank transaction deleted');
		} catch (FinalizationException $e) {
			self::assertSame('bank_payment', $e->reason);
		}
		$this->bank->reopen(self::USER, $this->companyId, $open[0]['id']);
		self::assertSame('open', $this->reload($b)->getPaymentStatus());
	}

	public function testBookedReceiptShowsWhatIsNotAssigned(): void {
		$a = $this->invoice('100');
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('500.00', 'x', 'U1', 'Fremd')));
		$id = $this->bank->entries(self::USER, $this->companyId, 'open')[0]['id'];
		$this->bank->confirm(self::USER, $this->companyId, $id, [['documentId' => $a->getId(), 'amount' => '120']]);
		self::assertSame(38000, $this->bank->entries(self::USER, $this->companyId, 'booked')[0]['unassigned']);
	}

	private static function debit(string $amount, string $ref, string $name = 'Büro AG'): string {
		return str_replace(['Dbtr>', 'DbtrAcct>'], ['Cdtr>', 'CdtrAcct>'], self::entry($amount, 'Rechnung 77', $ref, $name, sign: 'DBIT'));
	}

	public function testDebitBecomesADraftExpense(): void {
		$expenses = Server::get(ExpenseService::class);
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::debit('120.00', 'D1')));
		$id = $this->bank->entries(self::USER, $this->companyId, 'open')[0]['id'];
		self::assertSame([], $this->bank->expensesFor(self::USER, $this->companyId, $id));
		$entry = $this->bank->assignExpense(self::USER, $this->companyId, $id);
		self::assertSame('booked', $entry->getStatus());
		$draft = $expenses->get(self::USER, $this->companyId, $entry->getExpenseId());
		// No input VAT is guessed for an unknown supplier: the receipt must show it
		self::assertSame(['draft', 'Büro AG', '2026-12-08', 'transfer', 12000, 0], [
			$draft['expense']->getStatus(), $draft['expense']->getSupplierName(), substr((string)$draft['expense']->getPaidOn(), 0, 10),
			$draft['expense']->getPaymentMethod(), $draft['expense']->getGrossTotal(), $draft['expense']->getDeductibleTax(),
		]);
		// The receipt is not there yet, so its date is asked for before booking
		self::assertNull($draft['expense']->getReceiptDate());

		// Deleting the draft gives the transaction back
		$expenses->delete(self::USER, $this->companyId, $entry->getExpenseId());
		self::assertNull($this->bank->entries(self::USER, $this->companyId, 'open')[0]['expenseId'] ?? null);
		self::assertCount(1, $this->bank->entries(self::USER, $this->companyId, 'open'));
	}

	public function testDebitIsAssignedToARecordedExpense(): void {
		$expenses = Server::get(ExpenseService::class);
		$input = ['supplierName' => 'Büro AG', 'receiptDate' => '2026-12-01', 'lines' => [['category' => 'office', 'amount' => '120', 'vatRate' => '20', 'description' => 'Papier']]];
		$open = $expenses->create(self::USER, $this->companyId, $input);
		$cash = $expenses->create(self::USER, $this->companyId, ['paymentMethod' => 'cash', 'paidOn' => '2026-12-01'] + $input);
		$old = $expenses->create(self::USER, $this->companyId, ['paidOn' => '2026-01-01'] + $input);
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::debit('120.00', 'D1'), self::debit('60.00', 'D2')));
		$ids = array_column($this->bank->entries(self::USER, $this->companyId, 'open'), 'id', 'amount');
		self::assertSame([(int)$open->getId()], array_column($this->bank->expensesFor(self::USER, $this->companyId, $ids[-12000]), 'id'));
		foreach ([$cash, $old] as $wrong) {
			try {
				$this->bank->assignExpense(self::USER, $this->companyId, $ids[-12000], (int)$wrong->getId());
				self::fail('Assigned to an expense that does not fit');
			} catch (ValidationException $e) {
				self::assertArrayHasKey('expenseId', $e->errors);
			}
		}
		$this->bank->assignExpense(self::USER, $this->companyId, $ids[-12000], (int)$open->getId());
		$expense = $expenses->get(self::USER, $this->companyId, (int)$open->getId())['expense'];
		self::assertSame('2026-12-08', substr((string)$expense->getPaidOn(), 0, 10));
		$expenses->book(self::USER, $this->companyId, (int)$open->getId());

		// The next one of this supplier starts with its category and rate
		$entry = $this->bank->assignExpense(self::USER, $this->companyId, $ids[-6000]);
		$line = $expenses->get(self::USER, $this->companyId, $entry->getExpenseId())['lines'][0];
		self::assertSame(['office', 'Papier', 5000, 1000], [$line->getCategory(), $line->getDescription(), $line->getNet(), $line->getTax()]);
	}

	/** An invoice booked months ago is paid less 2 % cash discount; reopening the debit makes it unpaid again */
	public function testDebitPaysABookedInvoiceLessCashDiscount(): void {
		$expenses = Server::get(ExpenseService::class);
		$book = function (string $amount, string $date) use ($expenses): int {
			$id = (int)$expenses->create(self::USER, $this->companyId, ['supplierName' => 'Büro AG', 'receiptDate' => $date, 'lines' => [['category' => 'office', 'amount' => $amount, 'vatRate' => '20']]])->getId();
			return (int)$expenses->book(self::USER, $this->companyId, $id, unpaid: true)->getId();
		};
		$more = $book('150.00', '2026-08-01');
		$discounted = $book('122.45', '2026-08-01');
		$exact = $book('120.00', '2026-08-02');
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::debit('120.00', 'D1')));
		$entry = $this->bank->entries(self::USER, $this->companyId, 'open')[0]['id'];
		self::assertSame([[$exact, true, 0], [$discounted, true, 245], [$more, true, 0]], array_map(static fn (array $e): array => [$e['id'], $e['unpaid'], $e['discount']], $this->bank->expensesFor(self::USER, $this->companyId, $entry)));

		$this->bank->assignExpense(self::USER, $this->companyId, $entry, $discounted);
		$read = $expenses->get(self::USER, $this->companyId, $discounted);
		self::assertSame(['2026-12-08', 'transfer', 245, false], [substr((string)$read['expense']->getPaidOn(), 0, 10), $read['expense']->getPaymentMethod(), $read['discount']['amount'], $read['unpayable']]);
		self::assertEqualsCanonicalizing([$more, $exact], array_map(static fn ($e): int => (int)$e->getId(), $expenses->unpaid(self::USER, $this->companyId)));

		$this->bank->reopen(self::USER, $this->companyId, $entry);
		self::assertSame([null, null], [$expenses->get(self::USER, $this->companyId, $discounted)['expense']->getPaidOn(), $expenses->get(self::USER, $this->companyId, $discounted)['discount']]);

		// Paid by hand before: the bank only confirms it
		$expenses->pay(self::USER, $this->companyId, $exact, ['paidOn' => '2026-12-07']);
		$mapper = Server::get(\OCA\Faktura\Db\ExpenseMapper::class);
		$paid = $mapper->findInCompany($this->companyId, $exact);
		$paid->setPaidAt($paid->getPaidAt() - 60);
		$mapper->update($paid);
		$this->bank->assignExpense(self::USER, $this->companyId, $entry, $exact);
		$this->bank->reopen(self::USER, $this->companyId, $entry);
		self::assertSame('2026-12-07', substr((string)$expenses->get(self::USER, $this->companyId, $exact)['expense']->getPaidOn(), 0, 10));
	}

	public function testDebitPaysPartOfAnExpense(): void {
		$expenses = Server::get(\OCA\Faktura\Service\ExpenseService::class);
		$book = fn (string $supplier): int => (int)$expenses->book(self::USER, $this->companyId, (int)$expenses->create(self::USER, $this->companyId, [
			'supplierName' => $supplier, 'receiptNumber' => 'T-778', 'receiptDate' => '2026-08-01', 'lines' => [['category' => 'office', 'amount' => '500', 'vatRate' => '20']],
		])->getId(), unpaid: true)->getId();
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::debit('120.00', 'D1') . self::debit('130.00', 'D2')));
		$entries = array_column($this->bank->entries(self::USER, $this->companyId, 'open'), null, 'amount');
		[$a, $b] = [$entries[-12000]['id'], $entries[-13000]['id']];
		$payee = $entries[-12000]['counterpartyName'];
		$book('Somebody else entirely');
		$other = $expenses->unpaid(self::USER, $this->companyId)[0];
		$other->setReceiptNumber('X-999');
		Server::get(\OCA\Faktura\Db\ExpenseMapper::class)->update($other);
		$id = $book($payee);
		$offered = fn (int $entry): array => array_map(static fn (array $e): array => [$e['id'], $e['discount'], $e['leavesOpen']], $this->bank->expensesFor(self::USER, $this->companyId, $entry));
		self::assertSame([[$id, 0, 38000]], $offered($a));

		$this->bank->assignExpense(self::USER, $this->companyId, $a, $id);
		self::assertSame([[$id, 0, 25000]], $offered($b));
		$this->bank->assignExpense(self::USER, $this->companyId, $b, $id);
		self::assertSame([25000, false], [$expenses->get(self::USER, $this->companyId, $id)['open'], $expenses->get(self::USER, $this->companyId, $id)['unpayable']]);

		$expenses->pay(self::USER, $this->companyId, $id, ['paidOn' => '2026-12-20']);
		self::assertTrue($expenses->get(self::USER, $this->companyId, $id)['unpayable']);
		try {
			$this->bank->reopen(self::USER, $this->companyId, $a);
			self::fail('A part was taken back although the rest is paid');
		} catch (FinalizationException $e) {
			self::assertSame('expense_payment', $e->reason);
		}
		$expenses->unpay(self::USER, $this->companyId, $id);
		$this->bank->reopen(self::USER, $this->companyId, $a);
		self::assertSame([37000, 1], [$expenses->get(self::USER, $this->companyId, $id)['open'], count($expenses->get(self::USER, $this->companyId, $id)['parts'])]);
	}

	public function testMoneyInIsNoExpense(): void {
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('9.99', 'x', 'C1', 'Fremd')));
		$this->expectException(FinalizationException::class);
		$this->bank->assignExpense(self::USER, $this->companyId, $this->bank->entries(self::USER, $this->companyId, 'open')[0]['id']);
	}

	/**
	 * Two processes book the same transaction. Both start while this process
	 * holds the company's lock, so both are past every check made before it.
	 */
	public function testConcurrentConfirmationsBookOnce(): void {
		$db = Server::get(IDBConnection::class);
		if ($db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			self::markTestSkipped('SQLite has no row locks');
		}
		$a = $this->invoice('100');
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(self::entry('50.00', 'x', 'C1', 'Fremd')));
		$id = $this->bank->entries(self::USER, $this->companyId, 'open')[0]['id'];
		$procs = $outputs = [];
		$db->beginTransaction();
		try {
			Server::get(AuditLogService::class)->lock($this->companyId);
			foreach ([0, 1] as $i) {
				$procs[$i] = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/confirm.php', self::USER, (string)$this->companyId, (string)$id, (string)$a->getId()],
					[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $outputs[$i]);
			}
			sleep(4);
		} finally {
			$db->commit();
		}
		$results = [];
		foreach ($procs as $i => $proc) {
			$results[] = trim(stream_get_contents($outputs[$i][1]) . stream_get_contents($outputs[$i][2]));
			proc_close($proc);
		}
		sort($results);
		self::assertSame(['bank_entry_status', 'booked'], $results);
		self::assertSame(5000, $this->reload($a)->getPaidTotal());
	}

	/** Two invoices of the same amount; the customer pays the first one twice. */
	public function testASecondPaymentOfAPaidInvoiceIsNotBookedOnAnotherOne(): void {
		// The account of the customer is known from an earlier payment
		$this->bank->import(self::USER, $this->companyId, '0.xml', self::camt(self::entry('60.00', $this->invoice('50')->getNumber(), 'R0')));
		$paid = $this->invoice('100');
		$other = $this->invoice('100');
		$twice = [self::entry('120.00', 'Rechnung ' . $paid->getNumber(), 'R1'), self::entry('120.00', 'Rechnung ' . $paid->getNumber() . ' ', 'R2')];
		// Both in one file: the invoice is settled by the first one
		$this->bank->import(self::USER, $this->companyId, 'a.xml', self::camt(...$twice));
		// By the daily fetch, which books by stricter rules
		$account = Server::get(BankAccountService::class)->listActive($this->companyId)[0];
		$this->bank->importSynced(self::USER, $this->companyId, 'sync', (new CamtParser())->parse(str_replace('<Dt>2026-12-08</Dt>', '<Dt>2026-12-09</Dt>', self::camt(self::entry('120.00', $paid->getNumber() . ' nochmals', 'R3')))), $account, true);

		self::assertSame(['paid', 12000], [$this->reload($paid)->getPaymentStatus(), $this->reload($paid)->getPaidTotal()]);
		self::assertSame('open', $this->reload($other)->getPaymentStatus());
		$open = $this->bank->entries(self::USER, $this->companyId, 'open');
		self::assertCount(2, $open);
		foreach ($open as $entry) {
			self::assertSame('confirm', $entry['matchStatus']);
			self::assertSame([['documentId' => $paid->getId(), 'number' => $paid->getNumber()]], $entry['settled']);
		}

		// Without a number the amount and the known account are enough, as before
		$this->bank->import(self::USER, $this->companyId, 'b.xml', str_replace('<Dt>2026-12-08</Dt>', '<Dt>2026-12-10</Dt>', self::camt(self::entry('120.00', 'Danke', 'R4'))));
		self::assertSame('paid', $this->reload($other)->getPaymentStatus());
	}
}
