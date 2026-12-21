<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\FixedCost;

use OCA\Faktura\Db\FixedCost;
use OCA\Faktura\FixedCost\FixedCostMatcher;
use PHPUnit\Framework\TestCase;

final class FixedCostMatcherTest extends TestCase {
	private static function fc(int $id, string $supplier, int $gross, ?string $match = null, ?string $vat = null, ?string $iban = null, bool $variable = false): FixedCost {
		$fc = new FixedCost();
		$fc->setId($id);
		$fc->setSupplierName($supplier);
		$fc->setGrossTotal($gross);
		$fc->setMatchText($match);
		$fc->setSupplierVatId($vat);
		$fc->setCounterpartyIban($iban);
		$fc->setVariableAmount($variable);
		return $fc;
	}

	public function testRecognisesAReceiptByVatIdOrText(): void {
		$phone = self::fc(1, 'A1 Telekom Austria AG', 2990, "rechnung@a1.net\n/a1\\s+telekom/", 'ATU 62895905');
		$mail = self::fc(2, 'Postwerkstatt', 1500);
		$all = [$phone, $mail];
		self::assertSame($phone, FixedCostMatcher::forReceipt($all, 'ATU62895905', [], null));
		self::assertSame($phone, FixedCostMatcher::forReceipt($all, null, ['"A1" <rechnung@a1.net>'], null));
		self::assertSame($phone, FixedCostMatcher::forReceipt($all, null, ['Ihre A1   Telekom Rechnung'], null));
		// Without texts the supplier name is looked for
		self::assertSame($mail, FixedCostMatcher::forReceipt($all, null, ['Rechnung 2027-01 der POSTWERKSTATT GmbH'], 1500));
		self::assertNull(FixedCostMatcher::forReceipt($all, null, ['Baumarkt'], 1500));
	}

	public function testTheAmountDecidesBetweenTwoContractsOfOneSupplier(): void {
		$a = self::fc(1, 'A1 Telekom', 2990);
		$b = self::fc(2, 'A1 Telekom', 1990);
		self::assertSame($b, FixedCostMatcher::forReceipt([$a, $b], null, ['A1 Telekom'], 1990));
		self::assertNull(FixedCostMatcher::forReceipt([$a, $b], null, ['A1 Telekom'], null), 'unclear: none');
		self::assertNull(FixedCostMatcher::forReceipt([$a, $b], null, ['A1 Telekom'], 5000));
	}

	public function testRecognisesADebitByIbanAndAmount(): void {
		$phone = self::fc(1, 'A1 Telekom', 2990, null, null, 'AT611904300234573201');
		$rent = self::fc(2, 'Hausverwaltung Berger', 85000);
		$all = [$phone, $rent];
		self::assertSame($phone, FixedCostMatcher::forDebit($all, 'AT61 1904 3002 3457 3201', 'A1', null, 2990));
		self::assertNull(FixedCostMatcher::forDebit($all, 'AT61 1904 3002 3457 3201', 'A1', null, 3100), 'other amount');
		self::assertNull(FixedCostMatcher::forDebit($all, 'DE89370400440532013000', 'A1 Telekom', null, 2990), 'other IBAN');
		self::assertSame($rent, FixedCostMatcher::forDebit($all, null, 'HAUSVERWALTUNG BERGER', 'Miete Jänner', 85000));
	}

	public function testAVariableAmountMatchesAnyDebit(): void {
		$phone = self::fc(1, 'Magenta', 2990, null, null, null, true);
		self::assertSame($phone, FixedCostMatcher::forDebit([$phone], null, 'T-Mobile Austria (Magenta)', null, 3412));
	}
}
