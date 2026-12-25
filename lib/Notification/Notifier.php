<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Faktura\Notification;

use OCA\Faktura\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Nextcloud concept: apps store notifications with a subject key and
 * parameters; a notifier turns them into text in the recipient's language
 * when the notification is displayed.
 */
class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urls,
		private IUserManager $users,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Faktura');
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$params = $notification->getSubjectParameters();
		$page = $this->urls->linkToRouteAbsolute('faktura.page.index');
		switch ($notification->getSubject()) {
			case 'member_added':
				$by = (string)($params['by'] ?? '');
				$notification->setParsedSubject($l->t('%1$s added you to the company "%2$s" in Faktura', [
					$this->users->getDisplayName($by) ?? $by,
					(string)($params['company'] ?? ''),
				]));
				$notification->setLink($page);
				break;
			case 'inbox_imported':
				$count = (int)($params['count'] ?? 0);
				$notification->setParsedSubject($l->n('%n new receipt from "%s" is waiting as a draft', '%n new receipts from "%s" are waiting as drafts', $count, [(string)($params['source'] ?? '')]));
				$notification->setLink($page . '#/expenses');
				break;
			case 'inbox_item_failed':
				$count = (int)($params['count'] ?? 0);
				$notification->setParsedSubject($l->n('%n receipt from "%s" could not be imported', '%n receipts from "%s" could not be imported', $count, [(string)($params['source'] ?? '')]));
				$notification->setParsedMessage($l->t('The history under Company settings > Receipt inbox says why. Please add the receipt by hand or start the check again there.'));
				$notification->setLink($page . '#/settings/inbox');
				break;
			case 'inbox_failed':
				$notification->setParsedSubject($l->t('The receipt inbox "%s" cannot be checked', [(string)($params['source'] ?? '')]));
				$notification->setParsedMessage($l->t('See Company settings > Receipt inbox for details.'));
				$notification->setLink($page . '#/settings/inbox');
				break;
			case 'backup_failed':
				$notification->setParsedSubject($l->t('The backup of "%s" failed', [(string)($params['company'] ?? '')]));
				$notification->setParsedMessage($l->t('See Company settings > Backup for details.'));
				$notification->setLink($page . '#/settings/backup');
				break;
			case 'bank_sync_summary':
				$booked = (int)($params['booked'] ?? 0);
				$review = (int)($params['review'] ?? 0);
				$notification->setParsedSubject($l->n('%n payment assigned automatically', '%n payments assigned automatically', $booked)
					. ', ' . $l->n('%n to review', '%n to review', $review));
				$notification->setParsedMessage($l->t('Bank sync of "%s". Automatic bookings can be undone in the bank view.', [(string)($params['company'] ?? '')]));
				$notification->setLink($page . '#/bank');
				break;
			case 'bank_sync_expiring':
				$notification->setParsedSubject($l->n('The bank access to "%s" expires in %n day', 'The bank access to "%s" expires in %n days', (int)($params['days'] ?? 0), [(string)($params['bank'] ?? '')]));
				$notification->setParsedMessage($l->t('Connect the bank again under Company settings > Bank sync, so that payments keep arriving.'));
				$notification->setLink($page . '#/settings/banksync');
				break;
			case 'bank_sync_expired':
				$notification->setParsedSubject($l->t('The bank access to "%s" has expired', [(string)($params['bank'] ?? '')]));
				$notification->setParsedMessage($l->t('Connect the bank again under Company settings > Bank sync, so that payments keep arriving.'));
				$notification->setLink($page . '#/settings/banksync');
				break;
			case 'bank_sync_failed':
				$notification->setParsedSubject($l->t('The bank sync of "%s" failed', [(string)($params['bank'] ?? '')]));
				$notification->setParsedMessage($l->t('See Company settings > Bank sync for details.'));
				$notification->setLink($page . '#/settings/banksync');
				break;
			case 'recurring_failed':
				$document = (int)($params['document'] ?? 0);
				$notification->setParsedSubject(match (true) {
					(bool)($params['paused'] ?? false) => $l->t('A recurring invoice was paused'),
					$document > 0 => $l->t('The recurring invoice "%s" was not completed', [(string)($params['title'] ?? '')]),
					default => $l->t('A recurring invoice could not be created'),
				});
				$notification->setParsedMessage($document > 0
					? $l->t('It was created but not finalized or not sent. The reason is under Recurring invoices; please finish it by hand.')
					: $l->t('See Recurring invoices for details.'));
				$notification->setLink($page . ($document > 0 ? '#/invoices/' . $document : '#/recurring'));
				break;
			case 'fixed_cost_review':
				$reason = (string)($params['reason'] ?? '');
				$notification->setParsedSubject($l->t('Fixed cost "%s": please check the receipt', [(string)($params['name'] ?? '')]));
				$notification->setParsedMessage(match ($reason) {
					'amount_differs' => $l->t('The receipt says %1$s, the fixed cost %2$s. The expense stays a draft; if the price has changed, change the fixed cost too.', [
						self::money($params['amount'] ?? null), self::money($params['expected'] ?? null),
					]),
					'amount_unknown' => $l->t('The amount could not be read from the receipt. The expense stays a draft.'),
					'date_unknown' => $l->t('The invoice date could not be read from the receipt. The expense stays a draft.'),
					'duplicate' => $l->t('This receipt may have been booked before. The expense stays a draft.'),
					'own_invoice' => $l->t('This looks like an invoice of your own company. The expense stays a draft.'),
					'ambiguous_total' => $l->t('The receipt names several totals. The expense stays a draft.'),
					'credit_note' => $l->t('This looks like a credit note or cancellation. The expense stays a draft.'),
					'currency' => $l->t('The receipt is not in euros. The expense stays a draft.'),
					'number_unknown' => $l->t('The receipt number could not be read, so a second copy would not be noticed. The expense stays a draft.'),
					'period_taken' => $l->t('This period already has a receipt. Is this a corrected invoice? The expense stays a draft.'),
					'reverse_charge' => $l->t('The receipt shows no VAT because the buyer owes it (reverse charge). The expense stays a draft.'),
					'several_rates', 'vat_differs' => $l->t('The VAT on the receipt does not fit the fixed cost. The expense stays a draft.'),
					'total_mismatch' => $l->t('The total of the receipt does not match its VAT breakdown. The expense stays a draft.'),
					default => $l->t('The expense could not be booked automatically and stays a draft.'),
				});
				$notification->setLink($page . '#/expenses/' . (int)($params['expense'] ?? 0));
				break;
			case 'fixed_cost_failed':
				$notification->setParsedSubject($params['paused'] ?? false
					? $l->t('Fixed cost "%s" was paused', [(string)($params['name'] ?? '')])
					: $l->t('Fixed cost "%s": the due draft could not be created', [(string)($params['name'] ?? '')]));
				$notification->setParsedMessage($l->t('See Fixed costs for details.'));
				$notification->setLink($page . '#/fixed-costs');
				break;
			case 'fixed_cost_price':
				$notification->setParsedSubject($l->t('Fixed cost "%1$s": the amount changed from %2$s to %3$s', [
					(string)($params['name'] ?? ''), self::money($params['previous'] ?? null), self::money($params['amount'] ?? null),
				]));
				$notification->setLink($page . '#/expenses/' . (int)($params['expense'] ?? 0));
				break;
			case 'fixed_cost_fetch':
				if (isset($params['expense'])) {
					// Paper or other: sent on the due date, together with the draft
					$notification->setParsedSubject($l->t('Fixed cost "%s" is due: please add the receipt', [(string)($params['name'] ?? '')]));
					$notification->setParsedMessage($l->t('Scan or photograph a paper receipt and drop it on the expenses (or into the receipt inbox folder); it is attached to the waiting draft.'));
					$notification->setLink($page . '#/expenses');
					break;
				}
				$url = (string)($params['url'] ?? '');
				$notification->setParsedSubject($l->t('Fixed cost "%s": a new invoice is ready to be fetched', [(string)($params['name'] ?? '')]));
				$notification->setParsedMessage($url !== ''
					? $l->t('Download it from the portal and drop it on the expenses (or into the receipt inbox folder); it is attached to the waiting draft.')
					: $l->t('Add the receipt to the waiting draft (drop it on the expenses or into the receipt inbox folder).'));
				$notification->setLink($url !== '' ? $url : $page . '#/expenses');
				break;
			case 'fixed_cost_missing':
				$count = (int)($params['count'] ?? 0);
				$notification->setParsedSubject($l->n('%n fixed-cost receipt of past months is missing', '%n fixed-cost receipts of past months are missing', $count));
				$notification->setParsedMessage(($params['smallBusiness'] ?? false)
					? $l->t('Company "%s". Add the receipts so that the expenses can be booked.', [(string)($params['companyName'] ?? '')])
					: $l->t('Company "%1$s". Add them before the VAT return is due on the %2$s.', [
						(string)($params['companyName'] ?? ''), ($params['country'] ?? '') === 'DE' ? '10.' : '15.',
					]));
				$notification->setLink($page . '#/fixed-costs');
				break;
			case 'fixed_cost_notice':
				$notification->setParsedSubject($l->t('Contract "%1$s": the last day to cancel is %2$s', [
					(string)($params['name'] ?? ''), self::date($params['cancelBy'] ?? null),
				]));
				$notification->setParsedMessage($l->t('The current term ends on %s. Without cancellation it is extended automatically.', [self::date($params['end'] ?? null)]));
				$notification->setLink($page . '#/fixed-costs');
				break;
			case 'dunning_auto_pending':
				$notification->setParsedSubject($l->n('%n payment reminder is waiting for your approval', '%n payment reminders are waiting for your approval', (int)($params['count'] ?? 0)));
				$notification->setParsedMessage($l->t('Automatic dunning of "%s". Check them under Overdue and approve them there.', [(string)($params['company'] ?? '')]));
				$notification->setLink($page . '#/dunning');
				break;
			case 'dunning_auto_sent':
				$failed = (int)($params['failed'] ?? 0);
				$attention = (int)($params['attention'] ?? 0);
				$notification->setParsedSubject($l->n('%n payment reminder sent automatically', '%n payment reminders sent automatically', (int)($params['sent'] ?? 0))
					. ($failed > 0 ? ', ' . $l->n('%n could not be sent', '%n could not be sent', $failed) : ''));
				$notification->setParsedMessage($attention > 0
					? $l->n('Company "%s". %n invoice needs a look (no e-mail address, last reminder not sent or a payment to assign).', 'Company "%s". %n invoices need a look (no e-mail address, last reminder not sent or a payment to assign).', $attention, [(string)($params['company'] ?? '')])
					: $l->t('Company "%s". The letters are in your files under Mahnungen.', [(string)($params['company'] ?? '')]));
				$notification->setLink($page . '#/dunning');
				break;
			case 'dunning_auto_payment':
				$notification->setParsedSubject($l->n('%n overdue invoice is not reminded: a bank payment may belong to it', '%n overdue invoices are not reminded: bank payments may belong to them', (int)($params['count'] ?? 0)));
				$notification->setParsedMessage($l->t('Company "%s". Overdue shows the payment. Please assign it in the bank view, or ignore it there if it has nothing to do with an invoice.', [(string)($params['company'] ?? '')]));
				$notification->setLink($page . '#/dunning');
				break;
			case 'dunning_auto_held':
				$notification->setParsedSubject($l->t('Automatic dunning of "%s" is on hold', [(string)($params['company'] ?? '')]));
				$notification->setParsedMessage(match ((string)($params['reason'] ?? '')) {
					'mail_server' => $l->t('No mail server is set up, so no reminder can be sent. Set one up or switch the automatic dunning to approval.'),
					'bank_stale' => $l->t('The bank sync has not fetched transactions for more than two days, so a payment may be missing. Reminders are sent again once the bank sync works.'),
					'run_as' => $l->t('The owner who switched it on is no longer a member of the company. Save the reminder settings again to continue.'),
					default => $l->t('See Overdue for details.'),
				});
				$notification->setLink($page . (($params['reason'] ?? '') === 'bank_stale' ? '#/settings/banksync' : '#/dunning'));
				break;
			default:
				throw new UnknownNotificationException();
		}
		$notification->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app.svg')));
		return $notification;
	}

	/** 2990 → "29,90 €" (notifications are only in German and English; both read this fine) */
	private static function money(mixed $cents): string {
		if (!is_int($cents)) {
			return '?';
		}
		$sign = $cents < 0 ? '-' : '';
		$cents = abs($cents);
		return $sign . number_format(intdiv($cents, 100), 0, ',', '.') . ',' . str_pad((string)($cents % 100), 2, '0', STR_PAD_LEFT) . ' €';
	}

	/** "2027-03-31" → "31.03.2027" */
	private static function date(mixed $value): string {
		return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) === 1 ? "$m[3].$m[2].$m[1]" : '?';
	}
}
