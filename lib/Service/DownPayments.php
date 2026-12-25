<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Db\Document;
use OCA\Faktura\Db\DocumentLine;
use OCA\Faktura\Db\DocumentLineMapper;
use OCA\Faktura\Db\DocumentMapper;
use OCA\Faktura\Db\DocumentTaxMapper;
use OCA\Faktura\Db\PaymentMapper;
use OCA\Faktura\EInvoice\Formatter;
use OCA\Faktura\Exception\FinalizationException;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Money\Money;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Payment\CashDiscount;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Down payment invoices and their deduction in the final invoice.
 *
 * The final invoice lists the whole work and takes off each down payment
 * with negative lines, one per VAT rate. So its net, VAT and total are what
 * is still owed, and the VAT of the down payment is not charged twice
 * (AT § 11 Abs. 1 Z 4, DE § 14 Abs. 5 S. 2 UStG).
 *
 * Only down payments that were paid in full are deducted: an unpaid one has
 * to be collected or corrected first.
 */
class DownPayments {
	public function __construct(
		private DocumentMapper $documents,
		private DocumentLineMapper $lines,
		private DocumentTaxMapper $taxes,
		private PaymentMapper $payments,
	) {
	}

	/**
	 * Lines of a down payment invoice: a share of the net amount per VAT rate.
	 *
	 * @param list<DocumentLine> $lines of the quote or order confirmation
	 * @param array<string, mixed> $input percent (decimal string)
	 * @return list<array<string, mixed>>
	 */
	public function lines(Document $source, array $lines, array $input): array {
		$v = new Validator($input);
		$percent = $v->decimalE6('percent', true) ?? 0;
		if ($percent <= 0 || $percent > 100_000_000) {
			$v->addError('percent', 'Out of range');
		}
		$v->throwIfInvalid();
		$net = [];
		foreach ($lines as $line) {
			// Without VAT the rate is only kept for later, one line is enough
			$key = $source->getSmallBusiness() ? '' : (string)$line->getVatRateKey();
			$net[$key] = ($net[$key] ?? 0) + $line->getNetAmount();
		}
		$net = array_filter($net, static fn (int $amount): bool => $amount > 0);
		if ($net === []) {
			throw new ValidationException(['percent' => 'The document has no amount']);
		}
		$en = $source->getLanguage() === 'en';
		$label = str_replace('.', $en ? '.' : ',', ScaledDecimal::toString($percent));
		$name = sprintf($en ? 'Down payment of %s %% for %s %s' : 'Anzahlung %s %% zu %s %s', $label,
			['quote' => $en ? 'quote' : 'Angebot', 'order_confirmation' => $en ? 'order confirmation' : 'Auftragsbestätigung'][$source->getType()] ?? '', (string)$source->getNumber());
		$result = [];
		foreach ($net as $key => $amount) {
			$result[] = ['name' => trim($name), 'quantity' => '1', 'unitCode' => 'C62', 'vatRateKey' => $key === '' ? null : (string)$key,
				'unitPrice' => self::decimal(CashDiscount::of($amount, $percent))];
		}
		return $result;
	}

	/**
	 * Lines that take off the paid down payments of an order which no invoice
	 * has deducted yet.
	 *
	 * @return list<array<string, mixed>> in the shape DocumentService::create() expects
	 */
	public function deductions(Document $source): array {
		$result = [];
		$en = $source->getLanguage() === 'en';
		foreach ($this->ofOrder($source) as $invoice) {
			if ($this->problem($invoice) !== null || $this->deductedIn($invoice, true) !== []) {
				continue;
			}
			$date = new \DateTimeImmutable((string)$invoice->getIssueDate());
			$name = $en
				? sprintf('Less down payment, invoice %s of %s', $invoice->getNumber(), $date->format('Y-m-d'))
				: sprintf('Abzüglich Anzahlung, Rechnung %s vom %s', $invoice->getNumber(), $date->format('d.m.Y'));
			// The law asks for the amounts received and the VAT on them, so the VAT is named once per rate
			$taxes = [];
			foreach ($this->taxes->findByDocument($invoice->getCompanyId(), (int)$invoice->getId()) as $t) {
				$taxes[$t->getVatCategory() . '|' . $t->getVatRateE6()] = $t;
			}
			$f = new Formatter($en ? 'en' : 'de');
			foreach ($this->lines->findByDocument($invoice->getCompanyId(), (int)$invoice->getId()) as $line) {
				$key = $line->getVatCategory() . '|' . $line->getVatRateE6();
				$t = $taxes[$key] ?? null;
				unset($taxes[$key]);
				$money = static fn (int $cents): string => $f->money(Money::ofMinor($cents, $invoice->getCurrency()));
				$description = $t === null || $t->getTaxAmount() === 0 ? null : sprintf(
					$en ? 'Received: %s net + %s VAT %s = %s' : 'Erhalten: %s netto + %s USt %s = %s',
					$money($t->getBaseAmount()), $f->percent(ScaledDecimal::toString((int)$line->getVatRateE6())), $money($t->getTaxAmount()), $money($t->getBaseAmount() + $t->getTaxAmount()));
				$result[] = ['name' => $name, 'description' => $description, 'quantity' => '1', 'unitCode' => 'C62', 'vatRateKey' => $line->getVatRateKey(),
					'unitPrice' => self::decimal(-$line->getNetAmount()), 'deductsDocumentId' => $invoice->getId()];
			}
		}
		return $result;
	}

	/**
	 * Issued down payment invoices of an order: made from the same quote, or
	 * from a document that came from it.
	 *
	 * @return list<Document>
	 */
	public function ofOrder(Document $source): array {
		$companyId = $source->getCompanyId();
		$ids = [(int)$source->getId()];
		$parent = $source->getSourceDocumentId();
		while ($parent !== null && !in_array($parent, $ids, true)) {
			$ids[] = $parent;
			try {
				$parent = $this->documents->findInCompany($companyId, $parent)->getSourceDocumentId();
			} catch (DoesNotExistException) {
				break;
			}
		}
		$invoices = [];
		$search = $ids;
		while ($search !== []) {
			$next = [];
			foreach ($this->documents->findMadeFrom($companyId, $search) as $d) {
				if ($d->getPrepayment() && $d->getStatus() === 'final') {
					$invoices[(int)$d->getId()] = $d;
				} elseif (!in_array((int)$d->getId(), $ids, true)) {
					$ids[] = $next[] = (int)$d->getId();
				}
			}
			$search = $next;
		}
		ksort($invoices);
		return array_values($invoices);
	}

	/**
	 * Down payment invoices of the order that neither this draft nor another
	 * invoice takes off, with the reason, for a hint in the editor.
	 *
	 * @return list<array{id: int, number: ?string, reason: ?string}>
	 */
	public function notDeducted(Document $draft): array {
		if ($draft->getType() !== 'invoice' || $draft->getPrepayment() || $draft->getStatus() !== 'draft' || $draft->getSourceDocumentId() === null) {
			return [];
		}
		$result = [];
		foreach ($this->ofOrder($draft) as $invoice) {
			if ($this->deductedIn($invoice, true) === []) {
				$result[] = ['id' => (int)$invoice->getId(), 'number' => $invoice->getNumber(), 'reason' => $this->problem($invoice)];
			}
		}
		return $result;
	}

	/** @return ?string why a down payment invoice cannot be deducted */
	private function problem(Document $invoice): ?string {
		if ($invoice->getType() !== 'invoice' || !$invoice->getPrepayment() || $invoice->getStatus() !== 'final') {
			return 'This is not an issued down payment invoice.';
		}
		if ($this->documents->findCorrections($invoice->getCompanyId(), (int)$invoice->getId()) !== []) {
			return 'The down payment invoice was corrected with a credit note.';
		}
		$received = array_sum(array_map(static fn ($p): int => $p->getAmount(), $this->payments->findByDocument($invoice->getCompanyId(), (int)$invoice->getId())));
		return $received < $invoice->getGrossTotal() ? 'The down payment invoice is not paid in full yet.' : null;
	}

	/** @return list<int> other invoices that deduct it, unless they were taken back in full */
	private function deductedIn(Document $invoice, bool $drafts, ?int $except = null): array {
		$ids = [];
		foreach ($this->lines->findDeducting($invoice->getCompanyId(), (int)$invoice->getId()) as $documentId) {
			if ($documentId === $except) {
				continue;
			}
			/** @var Document $d */
			$d = $this->documents->findInCompany($invoice->getCompanyId(), $documentId);
			if ($d->getType() !== 'invoice' || ($d->getStatus() !== 'final' && !($drafts && $d->getStatus() === 'draft'))) {
				continue;
			}
			$credits = $this->documents->findCorrections($d->getCompanyId(), $documentId);
			if ($credits !== [] && array_sum(array_map(static fn (Document $c): int => $c->getGrossTotal(), $credits)) >= $d->getGrossTotal()) {
				continue;
			}
			$ids[] = $documentId;
		}
		return $ids;
	}

	/**
	 * Before an invoice is finalized: every down payment it deducts is paid,
	 * belongs to the customer, is deducted nowhere else and in full.
	 *
	 * @param list<DocumentLine> $lines
	 * @throws FinalizationException
	 */
	public function assertDeductible(Document $document, array $lines): void {
		$sums = [];
		foreach ($lines as $line) {
			if ($line->getDeductsDocumentId() !== null) {
				$key = $line->getVatCategory() . '|' . $line->getVatRateE6();
				$sums[$line->getDeductsDocumentId()][$key] = ($sums[$line->getDeductsDocumentId()][$key] ?? 0) + $line->getNetAmount();
			}
		}
		foreach ($sums as $id => $deducted) {
			/** @var Document $invoice */
			$invoice = $this->documents->findInCompany($document->getCompanyId(), $id);
			$problem = $this->problem($invoice);
			if ($problem === null && $invoice->getCustomerId() !== $document->getCustomerId()) {
				$problem = 'The down payment invoice belongs to another customer.';
			}
			if ($problem === null && $this->deductedIn($invoice, false, (int)$document->getId()) !== []) {
				$problem = 'The down payment was already deducted in another invoice.';
			}
			$owed = [];
			foreach ($this->taxes->findByDocument($document->getCompanyId(), $id) as $t) {
				$owed[$t->getVatCategory() . '|' . $t->getVatRateE6()] = -$t->getBaseAmount();
			}
			ksort($owed);
			ksort($deducted);
			if ($problem === null && $owed !== $deducted) {
				$problem = 'The down payment must be deducted in full, with the VAT rates of its invoice.';
			}
			if ($problem !== null) {
				throw new FinalizationException('down_payment', $problem);
			}
		}
	}

	private static function decimal(int $cents): string {
		return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . str_pad((string)(abs($cents) % 100), 2, '0', STR_PAD_LEFT);
	}
}
