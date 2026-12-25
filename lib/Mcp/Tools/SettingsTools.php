<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Mcp\Tools;

use OCA\Faktura\Mcp\Args;
use OCA\Faktura\Mcp\Schema;
use OCA\Faktura\Mcp\Tool;
use OCA\Faktura\Mcp\ToolProvider;
use OCA\Faktura\Service\AccountingExportService;
use OCA\Faktura\Service\CompanyService;
use OCA\Faktura\Service\DesignService;
use OCA\Faktura\Service\DunningService;
use OCA\Faktura\Service\MemberService;

/**
 * Company settings. The inputs are the same objects the settings pages
 * send; read the current values first and send them back changed.
 */
class SettingsTools implements ToolProvider {
	public function __construct(
		private CompanyService $companies,
		private DesignService $design,
		private DunningService $dunning,
		private AccountingExportService $accounting,
		private MemberService $members,
	) {
	}

	public function tools(): array {
		$settings = fn (string $what) => Schema::company(['settings' => ['type' => 'object', 'description' => $what . ' as returned by the matching get tool, with the changes applied']], ['settings']);
		$member = ['userId' => Schema::string('Nextcloud user ID')];
		return [
			new Tool('create_company', 'settings', 'Create company',
				'Creates a new company (own business); the user becomes its owner.',
				Schema::object(self::companyProperties(), ['name', 'countryCode']),
				fn (Args $a, string $u) => $this->companies->create($u, $a->all())->jsonSerialize() + ['role' => 'owner']),
			new Tool('update_company', 'settings', 'Update company',
				'Changes company master data; only the given fields change.',
				Schema::company(self::companyProperties()),
				function (Args $a, string $u) {
					$companyId = $a->companyId();
					$current = $this->companies->get($u, $companyId)->jsonSerialize();
					return $this->companies->update($u, $companyId, array_merge($current, $a->input(['companyId'])));
				}, idempotent: true),
			new Tool('get_design', 'settings', 'Get design', 'Layout, accent colour, font, logo and texts of the PDFs.', Schema::company(),
				fn (Args $a, string $u) => $this->design->get($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('update_design', 'settings', 'Update design', 'Changes the PDF design.', $settings('Design settings'),
				fn (Args $a, string $u) => $this->design->update($u, $a->companyId(), $a->array('settings')),
				idempotent: true),
			new Tool('update_dunning_settings', 'settings', 'Update dunning settings', 'Changes reminder levels, fees, interest and the limit for small rests.',
				$settings('Dunning settings (see get_dunning_settings)'),
				// Automatic sending is switched on in the app only, never by an assistant
				fn (Args $a, string $u) => $this->dunning->updateSettings($u, $a->companyId(), array_diff_key($a->array('settings'), ['auto' => true])),
				idempotent: true),
			new Tool('get_accounting_settings', 'settings', 'Get accounting settings', 'Accounts and export settings for DATEV/RZL.', Schema::company(),
				fn (Args $a, string $u) => $this->accounting->settings($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('update_accounting_settings', 'settings', 'Update accounting settings', 'Changes accounts and export settings.',
				$settings('Accounting settings'),
				fn (Args $a, string $u) => $this->accounting->updateSettings($u, $a->companyId(), $a->array('settings')),
				idempotent: true),
			new Tool('list_creditors', 'settings', 'List creditor accounts', 'Suppliers with their creditor account for accounting exports.', Schema::company(),
				fn (Args $a, string $u) => $this->accounting->listCreditors($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('update_creditor', 'settings', 'Update creditor account', 'Sets the creditor account of a supplier.',
				Schema::company(['id' => Schema::int('ID of the creditor'), 'account' => Schema::string('Account number')], ['id', 'account']),
				fn (Args $a, string $u) => $this->accounting->updateCreditor($u, $a->companyId(), $a->int('id'), $a->string('account')),
				idempotent: true),
			new Tool('list_members', 'settings', 'List members', 'Nextcloud users with access to the company and their roles.', Schema::company(),
				fn (Args $a, string $u) => $this->members->list($u, $a->companyId()),
				readOnly: true, idempotent: true),
			new Tool('add_member', 'settings', 'Add member', 'Gives a Nextcloud user access to the company.',
				Schema::company($member + ['role' => Schema::string('Role', MemberService::ROLES)], ['userId', 'role']),
				fn (Args $a, string $u) => $this->members->add($u, $a->companyId(), $a->string('userId'), $a->string('role'))),
			new Tool('set_member_role', 'settings', 'Change member role', 'Changes the role of a member.',
				Schema::company($member + ['role' => Schema::string('Role', MemberService::ROLES)], ['userId', 'role']),
				fn (Args $a, string $u) => $this->members->setRole($u, $a->companyId(), $a->string('userId'), $a->string('role')),
				idempotent: true),
			new Tool('remove_member', 'settings', 'Remove member', 'Removes a user\'s access to the company.',
				Schema::company($member, ['userId']),
				function (Args $a, string $u): array {
					$this->members->remove($u, $a->companyId(), $a->string('userId'));
					return ['removed' => $a->string('userId')];
				}, destructive: true, idempotent: true),
		];
	}

	/** @return array<string, array<string, mixed>> */
	private static function companyProperties(): array {
		return [
			'name' => Schema::string('Company name'),
			'legalForm' => Schema::string('Legal form'),
			'street' => Schema::string('Street and number'),
			'postalCode' => Schema::string('Postal code'),
			'city' => Schema::string('City'),
			'countryCode' => Schema::string('AT or DE', ['AT', 'DE']),
			'email' => Schema::string('E-mail'),
			'phone' => Schema::string('Phone'),
			'website' => Schema::string('Website'),
			'vatId' => Schema::string('VAT ID (UID)'),
			'taxNumber' => Schema::string('Tax number'),
			'registerCourt' => Schema::string('Register court'),
			'registerNumber' => Schema::string('Register number'),
			'iban' => Schema::string('IBAN'),
			'bic' => Schema::string('BIC'),
			'bankName' => Schema::string('Bank name'),
			'sepaCreditorId' => Schema::string('SEPA creditor ID'),
			'peppolId' => Schema::string('Peppol participant ID'),
			'smallBusiness' => Schema::bool('Small business (no VAT)'),
			'smallBusinessSince' => Schema::string('YYYY-MM-DD, first day of the current small business setting, not in the future. Send it with a change; left out, the new setting counts for all years, also in reports of earlier ones'),
			'vatCashBasis' => Schema::bool('VAT on cash basis (Ist-Versteuerung)'),
			'inputTaxYears' => Schema::string('Austria, cash-basis VAT: years like "2026, 2027" in which input tax counts by receipt date, because the turnover of the year before was above EUR 2,000,000. Otherwise it counts when the invoice is paid'),
			'vatCashBasisSince' => Schema::string('YYYY-01-01, first day of the current method (vatCashBasis); invoices from before stay with the other method. Send it with a change; left out, the new method counts for all years'),
			'showVatReturn' => Schema::bool('Show the advance VAT return although the company is a small business (e.g. reverse charge as recipient)'),
			'cashBook' => Schema::bool('Show the cash book (default for new companies: true). Turning it off only hides a book already started'),
			'currency' => Schema::string('Currency, e.g. EUR'),
			'receiptsFolder' => Schema::string('Folder in Nextcloud Files for archived documents'),
		];
	}
}
