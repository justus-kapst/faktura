<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Controller;

use OCA\Faktura\AppInfo\Application;
use OCA\Faktura\Payment\CashDiscount;
use OCA\Faktura\Service\DocumentService;
use OCA\Faktura\Service\IncomeTurnOfYearService;
use OCA\Faktura\Service\PaymentService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;

/** Payments of a document; responses include the updated payment status. */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class PaymentController extends Controller {
	use ApiErrors;
	use CurrentUser;

	public function __construct(
		IRequest $request,
		private PaymentService $payments,
		private IncomeTurnOfYearService $turnOfYear,
		private DocumentService $documents,
		private IUserSession $session,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/companies/{companyId}/documents/{id}/payments')]
	public function index(int $companyId, int $id): Response {
		return $this->handle(fn () => $this->state($companyId, $id));
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/payments')]
	public function create(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->payments->add($this->userId(), $companyId, $id, $this->request->getParams());
			return $this->state($companyId, $id);
		}, Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/companies/{companyId}/documents/{id}/payments/{paymentId}')]
	public function destroy(int $companyId, int $id, int $paymentId): Response {
		return $this->handle(function () use ($companyId, $id, $paymentId): array {
			$this->payments->delete($this->userId(), $companyId, $paymentId, documentId: $id);
			return $this->state($companyId, $id);
		});
	}

	/** Takes back a payment that is in the cash book. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/payments/{paymentId}/reverse')]
	public function reverse(int $companyId, int $id, int $paymentId, ?string $date = null, ?string $reason = null): Response {
		return $this->handle(function () use ($companyId, $id, $paymentId, $date, $reason): array {
			$this->payments->reverse($this->userId(), $companyId, $id, $paymentId, $date, $reason ?: null);
			return $this->state($companyId, $id);
		}, Http::STATUS_CREATED);
	}

	/** Year in which a payment around the turn of the year counts as income, null to go back to the year of the payment. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/documents/{id}/payments/{paymentId}/count-year')]
	public function countYear(int $companyId, int $id, int $paymentId, ?int $year = null): Response {
		return $this->handle(function () use ($companyId, $id, $paymentId, $year): array {
			$this->turnOfYear->choose($this->userId(), $companyId, $id, $paymentId, $year);
			return $this->state($companyId, $id);
		});
	}

	/** Settles another open invoice of the customer with what was paid too much on this one. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/set-off')]
	public function setOff(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->payments->offset($this->userId(), $companyId, $id, $this->request->getParams());
			return $this->state($companyId, $id);
		}, Http::STATUS_CREATED);
	}

	/** How much of what was paid beyond the invoice are reminder fees and interest; without an amount: what the reminders asked for. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/documents/{id}/paid-charges')]
	public function charges(int $companyId, int $id, ?string $amount = null): Response {
		return $this->handle(function () use ($companyId, $id, $amount): array {
			$this->payments->setCharges($this->userId(), $companyId, $id, $amount);
			return $this->state($companyId, $id);
		});
	}

	/** Keeps what was paid too much and no longer shows the invoice as overpaid, or shows it again. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'PUT', url: '/api/companies/{companyId}/documents/{id}/overpaid-kept')]
	public function keepOverpaid(int $companyId, int $id, bool $keep = true): Response {
		return $this->handle(function () use ($companyId, $id, $keep): array {
			$this->payments->keepOverpaid($this->userId(), $companyId, $id, $keep);
			return $this->state($companyId, $id);
		});
	}

	/** Writes off what is still open, because the customer will not pay it. Undone by deleting the entry. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/companies/{companyId}/documents/{id}/write-off')]
	public function writeOff(int $companyId, int $id): Response {
		return $this->handle(function () use ($companyId, $id): array {
			$this->payments->writeOff($this->userId(), $companyId, $id, $this->request->getParams());
			return $this->state($companyId, $id);
		}, Http::STATUS_CREATED);
	}

	/** @return array{payments: list<mixed>, cashBookIds: list<int>, cashBookStart: ?string, paidTotal: int, paymentStatus: string, openAmount: int, writtenOff: int, overpaid: array{surplus: int, charges: int}, chargesChosen: bool, overpaidKept: int, offsetTargets: list<array{id: int, number: string, issueDate: ?string, openAmount: int}>, discountAmount: int, discountUntil: ?string} */
	private function state(int $companyId, int $id): array {
		$document = $this->documents->get($this->userId(), $companyId, $id)['document'];
		return [
			'payments' => $this->payments->list($this->userId(), $companyId, $id),
			// Payments in the cash book are reversed, not deleted
			'cashBookIds' => $this->payments->cashBookIds($this->userId(), $companyId, $id),
			'cashBookStart' => $this->payments->cashBookStart($this->userId(), $companyId),
			'paidTotal' => $document->getPaidTotal(),
			'paymentStatus' => $document->getPaymentStatus(),
			'openAmount' => PaymentService::openAmount($document),
			'writtenOff' => $document->getWrittenOff(),
			'overpaid' => $this->payments->overpaid($document),
			'chargesChosen' => $document->getPaidCharges() !== null,
			'overpaidKept' => $document->getOverpaidKept(),
			'offsetTargets' => $this->payments->offsetTargets($document),
			'discountAmount' => CashDiscount::amount($document),
			'discountUntil' => CashDiscount::until($document),
		];
	}
}
