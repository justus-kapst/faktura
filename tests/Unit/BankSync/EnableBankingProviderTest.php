<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\BankSync;

use OCA\Faktura\BankSync\BankSyncException;
use OCA\Faktura\BankSync\EnableBanking\EnableBankingProvider;
use OCA\Faktura\BankSync\ProviderCredentials;
use OCA\Faktura\BankSync\PsuContext;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

final class EnableBankingProviderTest extends TestCase {
	private static ?string $pem = null;
	/** @var list<array{method: string, url: string, options: array<string, mixed>}> */
	private array $requests = [];
	/** @var list<array{int, array<string, mixed>}> */
	private array $responses = [];

	private function provider(): EnableBankingProvider {
		$client = $this->createMock(IClient::class);
		foreach (['get', 'post', 'delete'] as $method) {
			$client->method($method)->willReturnCallback(function (string $url, array $options) use ($method): IResponse {
				$this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
				[$status, $body] = array_shift($this->responses) ?? [500, []];
				$response = $this->createMock(IResponse::class);
				$response->method('getStatusCode')->willReturn($status);
				$response->method('getBody')->willReturn(json_encode($body));
				return $response;
			});
		}
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_800_000_000);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturn(true);
		return new EnableBankingProvider($clients, $time, $config);
	}

	private function credentials(): ProviderCredentials {
		self::$pem ??= JwtTest::key();
		return new ProviderCredentials('cf589be3-3755-465b-a8df-a90a16a31403', self::$pem);
	}

	public function testTransactionsFollowTheContinuationKeyAndForwardPsuHeaders(): void {
		$tx = TransactionMapperTest::incoming();
		$this->responses = [
			[200, ['transactions' => [$tx, ['status' => 'PDNG'] + $tx], 'continuation_key' => 'next-1']],
			[200, ['transactions' => [['entry_reference' => 'b'] + $tx, ['transaction_amount' => ['amount' => 'x']] + $tx], 'continuation_key' => null]],
		];
		$page = $this->provider()->transactions($this->credentials(), 'sess', 'acc-uid', 'AT611904300234573201', '2026-09-01', new PsuContext('203.0.113.5', 'Firefox'));
		self::assertCount(2, $page->transactions);
		self::assertSame(2, $page->skipped);
		self::assertCount(2, $this->requests);
		self::assertSame('https://api.enablebanking.com/accounts/acc-uid/transactions', $this->requests[0]['url']);
		self::assertSame(['date_from' => '2026-09-01'], $this->requests[0]['options']['query']);
		self::assertSame(['date_from' => '2026-09-01', 'continuation_key' => 'next-1'], $this->requests[1]['options']['query']);
		$headers = $this->requests[0]['options']['headers'];
		self::assertStringStartsWith('Bearer ey', $headers['Authorization']);
		self::assertSame('203.0.113.5', $headers['Psu-Ip-Address']);
		self::assertSame('Firefox', $headers['Psu-User-Agent']);
	}

	public function testBackgroundRequestsSendNoPsuHeaders(): void {
		$this->responses = [[200, ['transactions' => []]]];
		$this->provider()->transactions($this->credentials(), 'sess', 'acc', null, '2026-09-01');
		self::assertArrayNotHasKey('Psu-Ip-Address', $this->requests[0]['options']['headers']);
	}

	public function testStartAuthorization(): void {
		$this->responses = [[200, ['url' => 'https://tilisy.enablebanking.com/welcome?id=1', 'authorization_id' => 'a']]];
		$url = $this->provider()->startAuthorization($this->credentials(), 'N26', 'de', 'business', 'https://cloud.example/apps/faktura/bank-sync/callback', 'st4te', 1_815_552_000);
		self::assertSame('https://tilisy.enablebanking.com/welcome?id=1', $url);
		self::assertSame('post', $this->requests[0]['method']);
		self::assertSame([
			'access' => ['valid_until' => '2027-07-14T08:00:00.000000+00:00'],
			'aspsp' => ['name' => 'N26', 'country' => 'DE'],
			'state' => 'st4te',
			'redirect_url' => 'https://cloud.example/apps/faktura/bank-sync/callback',
			'psu_type' => 'business',
			'language' => 'de',
		], $this->requests[0]['options']['json']);
	}

	public function testCompleteAuthorization(): void {
		$this->responses = [[200, [
			'session_id' => 'sess-1',
			'access' => ['valid_until' => '2027-06-11T10:00:00.000000+00:00'],
			'accounts' => [
				['uid' => 'u1', 'account_id' => ['iban' => 'DE89 3704 0044 0532 0130 00'], 'name' => 'Geschäftskonto', 'currency' => 'EUR'],
				['uid' => 'u2', 'account_id' => ['other' => ['identification' => '123']], 'product' => 'Spaces'],
				['no' => 'uid'],
			],
		]]];
		$session = $this->provider()->completeAuthorization($this->credentials(), 'code-1');
		self::assertSame('sess-1', $session->sessionId);
		self::assertSame(strtotime('2027-06-11T10:00:00Z'), $session->validUntil);
		self::assertCount(2, $session->accounts);
		self::assertSame('DE89370400440532013000', $session->accounts[0]->iban);
		self::assertNull($session->accounts[1]->iban);
		self::assertSame('Spaces', $session->accounts[1]->name);
		self::assertSame(['code' => 'code-1'], $this->requests[0]['options']['json']);
	}

	public function testInstitutions(): void {
		$this->responses = [[200, ['aspsps' => [
			['name' => 'Sparkasse', 'country' => 'DE', 'psu_types' => ['personal'], 'maximum_consent_validity' => 7776000, 'beta' => false],
			['name' => 'N26', 'country' => 'DE', 'logo' => 'https://x/n26.png', 'psu_types' => ['business', 'personal'], 'maximum_consent_validity' => 15552000, 'beta' => true, 'bic' => 'NTSBDEB1'],
		]]]];
		$list = $this->provider()->institutions($this->credentials(), 'de');
		self::assertSame(['N26', 'Sparkasse'], array_column($list, 'name'));
		self::assertSame(180, $list[0]['maxConsentDays']);
		self::assertSame(90, $list[1]['maxConsentDays']);
		self::assertSame(['personal'], $list[1]['psuTypes']);
		self::assertSame(['country' => 'DE', 'service' => 'AIS'], $this->requests[0]['options']['query']);
	}

	public function testErrorKinds(): void {
		$cases = [
			[401, ['error' => 'EXPIRED_SESSION', 'message' => 'Session is expired'], 'expired'],
			[400, ['error' => 'REVOKED_SESSION'], 'expired'],
			[401, [], 'credentials'],
			[401, ['error' => 'UNAUTHORIZED_ACCESS'], 'credentials'],
			[429, ['error' => 'ASPSP_RATE_LIMIT_EXCEEDED'], 'rate_limit'],
			[422, ['error' => 'REDIRECT_URI_NOT_ALLOWED'], 'redirect'],
			[500, ['error' => 'ASPSP_ERROR'], 'bank'],
			[422, ['error' => 'WRONG_REQUEST_PARAMETERS'], 'internal'],
		];
		foreach ($cases as [$status, $body, $kind]) {
			$this->responses = [[$status, $body]];
			try {
				$this->provider()->deleteSession($this->credentials(), 's');
				self::fail('expected an error');
			} catch (BankSyncException $e) {
				self::assertSame($kind, $e->kind, json_encode($body));
			}
		}
		self::assertSame('Enable Banking: EXPIRED_SESSION: Session is expired', EnableBankingProvider::error(401, $cases[0][1])->getMessage());
	}

	public function testMorePagesThanCanBeReadAreAnError(): void {
		$this->responses = array_fill(0, EnableBankingProvider::MAX_PAGES, [200, ['transactions' => [], 'continuation_key' => 'more']]);
		$this->expectException(\OCA\Faktura\BankSync\BankSyncException::class);
		$this->provider()->transactions($this->credentials(), 'sess', 'acc', null, '2026-09-01');
	}
}
