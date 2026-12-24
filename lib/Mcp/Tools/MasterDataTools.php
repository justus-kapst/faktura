<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Db\Article;
use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Money\ScaledDecimal;
use OCA\Faktura\Service\ArticleService;
use OCA\Faktura\Service\CustomerService;
use OCA\Faktura\Service\VatIdCheckService;
use OCA\Faktura\Service\VehicleService;

/** Customers, articles and vehicles. */
class MasterDataTools implements ToolProvider {
	public function __construct(
		private CustomerService $customers,
		private ArticleService $articles,
		private VatIdCheckService $vatIds,
		private VehicleService $vehicles,
	) {
	}

	public function tools(): array {
		$search = Schema::company([
			'query' => Schema::string('Search text (name, number, …)'),
			'includeArchived' => Schema::bool('Also archived entries'),
		]);
		$id = fn (string $what) => Schema::company(['id' => Schema::int('ID of the ' . $what)], ['id']);
		return [
			new Tool('list_customers', 'read', 'List customers',
				'Searches the customers of a company.', $search,
				fn (Args $a, string $u) => $this->customers->search($u, $a->companyId(), $a->optString('query'), $a->bool('includeArchived')),
				readOnly: true, idempotent: true),
			new Tool('get_customer', 'read', 'Get customer', 'A customer with all master data.', $id('customer'),
				fn (Args $a, string $u) => $this->customers->get($u, $a->companyId(), $a->int('id')),
				readOnly: true, idempotent: true),
			new Tool('list_articles', 'read', 'List articles',
				'Searches the articles (products and services with price) of a company. unitPriceE6 is the net price × 1,000,000.', $search,
				fn (Args $a, string $u) => array_map(self::presentArticle(...), $this->articles->search($u, $a->companyId(), $a->optString('query'), $a->bool('includeArchived'))),
				readOnly: true, idempotent: true),
			new Tool('get_article', 'read', 'Get article', 'An article with price and VAT rate.', $id('article'),
				fn (Args $a, string $u) => self::presentArticle($this->articles->get($u, $a->companyId(), $a->int('id'))),
				readOnly: true, idempotent: true),

			new Tool('create_customer', 'master_data', 'Create customer', 'Creates a customer.',
				self::customerSchema(true),
				fn (Args $a, string $u) => $this->customers->create($u, $a->companyId(), $a->input())),
			new Tool('update_customer', 'master_data', 'Update customer', 'Changes a customer; only the given fields change.',
				self::customerSchema(false),
				function (Args $a, string $u) {
					$companyId = $a->companyId();
					$current = $this->customers->get($u, $companyId, $a->int('id'))->jsonSerialize();
					return $this->customers->update($u, $companyId, $a->int('id'), array_merge($current, $a->input()));
				}, idempotent: true),
			new Tool('delete_customer', 'master_data', 'Delete or archive customer',
				'Deletes a customer without documents and direct debit mandates; others are archived instead.', $id('customer'),
				fn (Args $a, string $u) => ['deleted' => $this->customers->delete($u, $a->companyId(), $a->int('id'))],
				destructive: true, idempotent: true),
			new Tool('check_customer_vat_id', 'master_data', 'Check VAT ID (VIES)',
				'Checks the customer\'s VAT ID with the EU VIES service (sends the VAT ID to the European Commission) and stores the result.', $id('customer'),
				fn (Args $a, string $u) => $this->vatIds->check($u, $a->companyId(), $a->int('id'))),
			new Tool('create_article', 'master_data', 'Create article', 'Creates an article.',
				self::articleSchema(true),
				fn (Args $a, string $u) => self::presentArticle($this->articles->create($u, $a->companyId(), $a->input()))),
			new Tool('update_article', 'master_data', 'Update article', 'Changes an article; only the given fields change.',
				self::articleSchema(false),
				function (Args $a, string $u) {
					$companyId = $a->companyId();
					$current = self::presentArticle($this->articles->get($u, $companyId, $a->int('id')));
					return self::presentArticle($this->articles->update($u, $companyId, $a->int('id'), array_merge($current, $a->input())));
				}, idempotent: true),
			new Tool('delete_article', 'master_data', 'Delete article', 'Deletes an article (documents keep their copy of the line).', $id('article'),
				function (Args $a, string $u): array {
					$this->articles->delete($u, $a->companyId(), $a->int('id'));
					return ['deleted' => true];
				}, destructive: true, idempotent: true),
			new Tool('list_vehicles', 'read', 'List vehicles',
				'Vehicles of a company with their licence plates, for the "vehicle" of expense lines and cash book entries.', $search,
				fn (Args $a, string $u) => $this->vehicles->search($u, $a->companyId(), $a->optString('query'), $a->bool('includeArchived')),
				readOnly: true, idempotent: true),
			new Tool('create_vehicle', 'master_data', 'Create vehicle', 'Adds a vehicle with its licence plate.',
				Schema::company([
					'plate' => Schema::string('Licence plate, e.g. "B-AB 123"'),
					'name' => Schema::string('Name, e.g. "VW Crafter"'),
				], ['plate']),
				fn (Args $a, string $u) => $this->vehicles->create($u, $a->companyId(), $a->input())),
			new Tool('update_vehicle', 'master_data', 'Update vehicle',
				'Changes a vehicle; only the given fields change. The plate of a vehicle used on expenses cannot change.',
				Schema::company([
					'id' => Schema::int('ID of the vehicle'),
					'plate' => Schema::string('Licence plate, e.g. "B-AB 123"'),
					'name' => Schema::string('Name, e.g. "VW Crafter"'),
					'archived' => Schema::bool('No longer offered for new expenses'),
				], ['id']),
				function (Args $a, string $u) {
					$current = $this->vehicles->get($u, $a->companyId(), $a->int('id'))->jsonSerialize();
					return $this->vehicles->update($u, $a->companyId(), $a->int('id'), array_merge($current, $a->input()));
				}, idempotent: true),
			new Tool('delete_vehicle', 'master_data', 'Delete or archive vehicle',
				'Deletes a vehicle; one used on expenses is archived instead.', $id('vehicle'),
				fn (Args $a, string $u) => ['deleted' => $this->vehicles->delete($u, $a->companyId(), $a->int('id'))],
				destructive: true, idempotent: true),
		];
	}

	/** @return array<string, mixed> */
	private static function presentArticle(Article $article): array {
		return $article->jsonSerialize() + ['unitPrice' => ScaledDecimal::toString($article->getUnitPriceE6())];
	}

	/** @return array<string, mixed> */
	private static function customerSchema(bool $create): array {
		$properties = [
			'name' => Schema::string('Name or company name'),
			'kind' => Schema::string('Kind of customer', CustomerService::KINDS),
			'customerNumber' => Schema::string('Customer number; empty = next free number'),
			'contactName' => Schema::string('Contact person'),
			'street' => Schema::string('Street and number'),
			'postalCode' => Schema::string('Postal code'),
			'city' => Schema::string('City'),
			'countryCode' => Schema::string('ISO country code, e.g. AT, DE'),
			'email' => Schema::string('E-mail address for invoices'),
			'phone' => Schema::string('Phone'),
			'vatId' => Schema::string('VAT ID (UID)'),
			'peppolId' => Schema::string('Peppol participant ID, e.g. 0088:1234567890123'),
			'buyerReference' => Schema::string('Buyer reference / Leitweg-ID'),
			'supplierNumber' => Schema::string('Our supplier number at the customer'),
			'debtorAccount' => Schema::string('Debtor account for accounting exports'),
			'paymentTermsDays' => Schema::int('Payment terms in days'),
			'bankAccounts' => Schema::array(Schema::object([
				'holder' => Schema::string('Account holder'),
				'iban' => Schema::string('IBAN'),
				'bic' => Schema::string('BIC'),
			], ['iban']), 'Bank accounts of the customer (for SEPA mandates); replaces the whole list'),
			'notes' => Schema::string('Internal notes'),
			'archived' => Schema::bool('Archived'),
		];
		return $create
			? Schema::company($properties, ['name', 'countryCode'])
			: Schema::company(['id' => Schema::int('ID of the customer')] + $properties, ['id']);
	}

	/** @return array<string, mixed> */
	private static function articleSchema(bool $create): array {
		$properties = [
			'name' => Schema::string('Name'),
			'articleNumber' => Schema::string('Article number'),
			'description' => Schema::string('Description'),
			'unitCode' => Schema::string('UN/ECE unit code, e.g. C62, HUR, DAY'),
			'unitPrice' => Schema::decimal('Net unit price.'),
			'vatRateKey' => Schema::string('VAT rate key, e.g. standard (see get_company)'),
			'archived' => Schema::bool('Archived'),
		];
		return $create
			? Schema::company($properties, ['name', 'unitPrice'])
			: Schema::company(['id' => Schema::int('ID of the article')] + $properties, ['id']);
	}
}
