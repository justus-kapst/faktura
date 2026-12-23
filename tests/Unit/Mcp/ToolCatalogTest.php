<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Tests\Unit\Mcp;

use OCA\Faktura\Mcp\McpSettings;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Mcp\Tools\AccountingTools;
use OCA\Faktura\Mcp\Tools\BackupTools;
use OCA\Faktura\Mcp\Tools\BankTools;
use OCA\Faktura\Mcp\Tools\CashBookTools;
use OCA\Faktura\Mcp\Tools\DocumentTools;
use OCA\Faktura\Mcp\Tools\ExpenseTools;
use OCA\Faktura\Mcp\Tools\InboxTools;
use OCA\Faktura\Mcp\Tools\MasterDataTools;
use OCA\Faktura\Mcp\Tools\PaymentTools;
use OCA\Faktura\Mcp\Tools\RecurringTools;
use OCA\Faktura\Mcp\Tools\SepaTools;
use OCA\Faktura\Mcp\Tools\SettingsTools;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Checks the tool definitions themselves (names, groups, schemas). */
final class ToolCatalogTest extends TestCase {
	/** @return list<Tool> */
	private static function tools(): array {
		$tools = [];
		foreach ([DocumentTools::class, MasterDataTools::class, PaymentTools::class, ExpenseTools::class, RecurringTools::class,
			BankTools::class, SepaTools::class, AccountingTools::class, SettingsTools::class, InboxTools::class, BackupTools::class, CashBookTools::class] as $class) {
			// tools() only builds the definitions; the services are used when a tool runs
			/** @var ToolProvider $provider */
			$provider = (new ReflectionClass($class))->newInstanceWithoutConstructor();
			array_push($tools, ...$provider->tools());
		}
		return $tools;
	}

	public function testNamesAreUniqueAndValid(): void {
		$names = array_map(static fn (Tool $t): string => $t->name, self::tools());
		self::assertSame(count($names), count(array_unique($names)));
		foreach ($names as $name) {
			self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]{2,63}$/', $name);
		}
	}

	public function testEveryGroupIsKnownAndUsed(): void {
		$used = array_unique(array_map(static fn (Tool $t): string => $t->group, self::tools()));
		self::assertSame([], array_values(array_diff($used, array_keys(McpSettings::GROUPS))));
		self::assertSame([], array_values(array_diff(array_keys(McpSettings::GROUPS), $used)));
	}

	public function testDefaultGroupsOnlyReadOrCreateDrafts(): void {
		self::assertSame(['read', 'drafts'], McpSettings::defaultGroups());
		foreach (self::tools() as $tool) {
			if ($tool->group === 'read') {
				self::assertTrue($tool->readOnly, $tool->name . ' is in the read group but not read-only');
			}
			if (in_array($tool->group, McpSettings::defaultGroups(), true)) {
				self::assertFalse($tool->destructive, $tool->name . ' is destructive but enabled by default');
			}
		}
	}

	public function testSchemasAreObjectsWithKnownRequiredProperties(): void {
		foreach (self::tools() as $tool) {
			$schema = json_decode(json_encode($tool->inputSchema, JSON_THROW_ON_ERROR), true);
			self::assertSame('object', $schema['type'], $tool->name);
			self::assertNotSame('', $tool->description, $tool->name);
			foreach ($schema['required'] ?? [] as $required) {
				self::assertArrayHasKey($required, $schema['properties'], $tool->name . ': ' . $required);
			}
			// tools/list must serialise properties as a JSON object, also when empty
			self::assertStringContainsString('"properties":{', json_encode($tool->inputSchema, JSON_THROW_ON_ERROR), $tool->name);
		}
	}

	public function testSettingsDefaultsAndStorage(): void {
		$store = [];
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(static function (string $app, string $key, string $default = '') use (&$store) {
			return $store[$key] ?? $default;
		});
		$config->method('getValueBool')->willReturnCallback(static function (string $app, string $key, bool $default = false) use (&$store) {
			return $store[$key] ?? $default;
		});
		$config->method('setValueString')->willReturnCallback(static function (string $app, string $key, string $value) use (&$store) {
			$store[$key] = $value;
			return true;
		});
		$config->method('setValueBool')->willReturnCallback(static function (string $app, string $key, bool $value) use (&$store) {
			$store[$key] = $value;
			return true;
		});
		$settings = new McpSettings($config);
		self::assertFalse($settings->isEnabled());
		self::assertSame(['read', 'drafts'], $settings->enabledGroups());

		$settings->save(false, ['bank', 'read', 'unknown']);
		self::assertFalse($settings->isEnabled());
		self::assertSame(['read', 'bank'], $settings->enabledGroups());
		self::assertTrue($settings->isGroupEnabled('bank'));
		self::assertFalse($settings->isGroupEnabled('drafts'));

		$settings->save(true, []);
		self::assertTrue($settings->isEnabled());
		self::assertSame([], $settings->enabledGroups());
	}
}
