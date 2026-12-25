<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Service;

use OCA\Faktura\Country\CountryRegistry;
use OCA\Faktura\Db\Company;
use OCA\Faktura\Db\CompanyMapper;
use OCA\Faktura\Db\CompanyUser;
use OCA\Faktura\Db\CompanyUserMapper;
use OCA\Faktura\Db\SepaMandate;
use OCA\Faktura\Db\SepaMandateMapper;
use OCA\Faktura\EInvoice\PeppolId;
use OCA\Faktura\Exception\ValidationException;
use OCA\Faktura\Payment\Sepa\CreditorIdentifier;
use OCA\Faktura\Validation\Validator;
use OCP\AppFramework\Db\TTransactional;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * Company master data. The user who creates a company becomes its owner.
 */
class CompanyService {
	use TTransactional;

	public function __construct(
		private IDBConnection $db,
		private CompanyMapper $companies,
		private CompanyUserMapper $memberships,
		private CompanyAccess $access,
		private CountryRegistry $countries,
		private AuditLogService $audit,
		private ITimeFactory $time,
		private SepaMandateMapper $mandates,
		private DocumentService $documents,
	) {
	}

	/** @return list<array{company: Company, role: string}> */
	public function listForUser(string $userId): array {
		$result = [];
		foreach ($this->memberships->findByUser($userId) as $membership) {
			$result[] = ['company' => $this->companies->find($membership->getCompanyId()), 'role' => $membership->getRole()];
		}
		return $result;
	}

	public function get(string $userId, int $companyId): Company {
		$this->access->requireMember($userId, $companyId);
		return $this->companies->find($companyId);
	}

	/**
	 * @param array<string, mixed> $input
	 * @throws ValidationException
	 */
	public function create(string $userId, array $input): Company {
		$company = new Company();
		// New companies are offered the cash book unless it was deselected
		$this->apply($company, $input + ['cashBook' => true]);
		$now = $this->time->getTime();
		$company->setCreatedAt($now);
		$company->setUpdatedAt($now);
		$company->setArchiveUserId($userId);
		if ($company->getReceiptsFolder() === null && $this->archivesOtherCompanies($userId)) {
			// Keep the archives of several companies apart (equal invoice numbers)
			$company->setReceiptsFolder(DocumentExportService::DEFAULT_ROOT . '/' . self::folderName($company->getName()));
		}

		return $this->atomic(function () use ($company, $userId, $now): Company {
			$company = $this->companies->insert($company);
			$membership = new CompanyUser();
			$membership->setCompanyId($company->getId());
			$membership->setUserId($userId);
			$membership->setRole(CompanyAccess::ROLE_OWNER);
			$membership->setCreatedAt($now);
			$this->memberships->insert($membership);
			$this->audit->record($company->getId(), $userId, 'company', $company->getId(), 'create', ['name' => $company->getName()]);
			return $company;
		}, $this->db);
	}

	/**
	 * @param array<string, mixed> $input
	 * @throws ValidationException
	 */
	public function update(string $userId, int $companyId, array $input): Company {
		$this->access->requireOwner($userId, $companyId);
		$company = $this->companies->find($companyId);
		$before = $company->jsonSerialize();
		$oldCreditorId = (string)$company->getSepaCreditorId();
		$this->apply($company, $input);
		$changes = AuditDiff::changes($before, $company->jsonSerialize());
		if ($changes === []) {
			return $company;
		}
		$company->setUpdatedAt($this->time->getTime());
		return $this->atomic(function () use ($company, $userId, $companyId, $changes, $oldCreditorId): Company {
			$company = $this->companies->update($company);
			$this->amendCreditorId($companyId, $oldCreditorId, (string)$company->getSepaCreditorId());
			$this->audit->record($companyId, $userId, 'company', $companyId, 'update', ['changes' => $changes]);
			if (array_intersect_key($changes, ['smallBusiness' => true, 'smallBusinessSince' => true]) !== []) {
				$this->documents->followTaxSetting($companyId);
			}
			return $company;
		}, $this->db);
	}

	/**
	 * A new SEPA creditor identifier is a mandate amendment for every mandate
	 * the banks already know: the next collection reports the old one
	 * (OrgnlCdtrSchmeId). Changing back before that clears it again.
	 */
	private function amendCreditorId(int $companyId, string $old, string $new): void {
		if ($old === '' || $new === '' || $old === $new || !CreditorIdentifier::isValid($old)) {
			return;
		}
		foreach ($this->mandates->findAllInCompany($companyId, 100000) as $mandate) {
			if ($mandate->getLastUsedOn() === null || $mandate->getStatus() !== SepaMandate::STATUS_ACTIVE) {
				continue;
			}
			if ($mandate->getAmendedFromCreditorId() === null) {
				$mandate->setAmendedFromCreditorId($old);
			} elseif ($mandate->getAmendedFromCreditorId() === $new) {
				$mandate->setAmendedFromCreditorId(null);
			} else {
				continue;
			}
			$mandate->setUpdatedAt($this->time->getTime());
			$this->mandates->update($mandate);
		}
	}

	/**
	 * Full replacement: fields missing from the input are cleared, except
	 * cashBook and businessStart, which stay as they are. The days since when
	 * the tax settings count stay too, unless the setting changes: without a
	 * day, the new one counts for all years.
	 *
	 * @param array<string, mixed> $input
	 */
	private function apply(Company $c, array $input): void {
		$v = new Validator($input);
		$c->setName((string)$v->string('name', true));
		$c->setLegalForm($v->string('legalForm', false, 64));
		$country = $v->country('countryCode');
		if ($country !== null && !$this->countries->has($country)) {
			$v->addError('countryCode', 'Country not supported yet');
		}
		$c->setCountryCode((string)$country);
		$c->setStreet($v->string('street'));
		$c->setPostalCode($v->string('postalCode', false, 16));
		$c->setCity($v->string('city', false, 128));
		$c->setEmail($v->email('email'));
		$c->setPhone($v->string('phone', false, 64));
		$c->setWebsite($v->string('website'));
		$c->setVatId($v->vatId('vatId'));
		$peppol = $v->string('peppolId', false, 120);
		if ($peppol !== null && !PeppolId::isValid($peppol)) {
			$v->addError('peppolId', 'Invalid Peppol ID');
		}
		$c->setPeppolId($peppol !== null ? (string)PeppolId::parse($peppol) : null);
		$c->setTaxNumber($v->string('taxNumber', false, 32));
		$c->setRegisterNumber($v->string('registerNumber', false, 128));
		$c->setRegisterCourt($v->string('registerCourt', false, 128));
		$this->applyTaxSettings($c, $v, $input);
		$c->setShowVatReturn($v->bool('showVatReturn'));
		if (array_key_exists('cashBook', $input)) {
			$c->setCashBook($v->bool('cashBook'));
		}
		if (array_key_exists('businessStart', $input)) {
			$c->setBusinessStart($v->date('businessStart'));
		}
		if (array_key_exists('inputTaxYears', $input)) {
			$years = preg_split('/[\s,;]+/', (string)$v->string('inputTaxYears', false, 255), -1, PREG_SPLIT_NO_EMPTY) ?: [];
			if (array_filter($years, static fn (string $y): bool => preg_match('/^20\d\d$/', $y) !== 1) !== []) {
				$v->addError('inputTaxYears', 'Please enter years like 2026, 2027');
			}
			sort($years);
			$c->setInputTaxYears($years === [] ? null : implode(', ', array_unique($years)));
		}
		$currency = strtoupper((string)($v->string('currency', false, 3) ?? 'EUR'));
		if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
			$v->addError('currency', 'Invalid currency');
		}
		$c->setCurrency($currency);
		$c->setIban($v->iban('iban'));
		$c->setBic($v->bic('bic'));
		$c->setBankName($v->string('bankName', false, 128));
		$creditorId = $v->string('sepaCreditorId', false, 35);
		if ($creditorId !== null) {
			$creditorId = CreditorIdentifier::normalize($creditorId);
			if (!CreditorIdentifier::isValid($creditorId)) {
				$v->addError('sepaCreditorId', 'Invalid creditor ID');
			}
		}
		$c->setSepaCreditorId($creditorId);
		$folder = $v->string('receiptsFolder', false, 1024);
		if ($folder !== null && preg_match('#(^|/)\.\.(/|$)#', $folder) === 1) {
			$v->addError('receiptsFolder', 'Invalid folder');
		}
		$c->setReceiptsFolder($folder === null ? null : trim($folder, '/'));
		$v->throwIfInvalid();
	}

	/** @param array<string, mixed> $input */
	private function applyTaxSettings(Company $c, Validator $v, array $input): void {
		$before = [TaxHistory::SMALL_BUSINESS => (bool)$c->getSmallBusiness(), TaxHistory::CASH_BASIS => (bool)$c->getVatCashBasis()];
		$c->setSmallBusiness($v->bool('smallBusiness'));
		$c->setVatCashBasis($v->bool('vatCashBasis'));
		$now = [TaxHistory::SMALL_BUSINESS => (bool)$c->getSmallBusiness(), TaxHistory::CASH_BASIS => (bool)$c->getVatCashBasis()];
		foreach ($before as $setting => $old) {
			$field = $setting . 'Since';
			$since = $v->date($field);
			if ($old === $now[$setting] && (!array_key_exists($field, $input) || $since === TaxHistory::since($c, $setting))) {
				continue;
			}
			if ($since !== null && $setting === TaxHistory::CASH_BASIS && !str_ends_with($since, '-01-01')) {
				// AT § 17 Abs. 4 UStG; in Germany the permission counts for calendar years as well
				$v->addError($field, 'The method can only change on 1 January');
			} elseif ($since !== null && $setting === TaxHistory::SMALL_BUSINESS && $since > LocalDate::today($this->time)) {
				// New invoices follow the setting at once
				$v->addError($field, 'Must not be in the future');
			} else {
				TaxHistory::change($c, $setting, $old, $since);
			}
		}
	}

	private function archivesOtherCompanies(string $userId): bool {
		foreach ($this->memberships->findByUser($userId) as $membership) {
			if ($this->companies->find($membership->getCompanyId())->getArchiveUserId() === $userId) {
				return true;
			}
		}
		return false;
	}

	/** Company name usable as a folder name. */
	public static function folderName(string $name): string {
		$clean = trim((string)preg_replace('#[\\\\/:*?"<>|\x00-\x1f]+#u', ' ', $name));
		$clean = trim((string)preg_replace('/\s+/u', ' ', $clean), ' .');
		return mb_substr($clean !== '' ? $clean : 'Company', 0, 100);
	}
}
