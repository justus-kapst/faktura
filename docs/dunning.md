# Dunning (payment reminders)

Overdue invoices are listed under **Overdue**. Levels (name, waiting days,
fee, days to pay, letter text) and an optional interest rate are set under
**Company settings → Payment reminders**. Every reminder is
stored with a snapshot of its content, archived as PDF in the files
(`Mahnungen/<year>`) and recorded in the audit log. Fees and interest carry
no VAT.

Waiting days count from the due date for the first level and from the
previous reminder for later levels.

## Automatic dunning

Off by default, per company. Three modes:

| Mode | What happens |
| --- | --- |
| Off | Reminders only by hand (as before). |
| Propose (approval) | Once a day Faktura checks which invoices are due for their next reminder and lists them under **Overdue** ("Waiting for approval"). Nothing is issued or sent until someone clicks **Approve and send** (one invoice) or **Approve and send all**. A notification comes when the list changes. |
| Send automatically | Once a day the due reminders are issued and sent by e-mail with the invoice attached, a copy goes to the company address. A notification summarises what was sent. |

Further settings: **Automatically up to** a level (e.g. only the payment
reminder and the first reminder; the final reminder stays manual), and the
**hour** from which the daily run starts (time zone of the owner who saved
the settings, otherwise the server's default time zone).

The run is the background job `DunningJob` (checked hourly, acts once a
day per company). `occ faktura:dunning:run [company-id]` runs it at once.
Reminders are issued in the name of the owner who switched the automatic
dunning on or last saved its settings; if that person leaves the company,
the run stops and the owners get a notification.

An invoice that will never be paid can be written off on its page ("Write off as
uncollectible"). It is then no longer reminded.

### When an invoice is reminded automatically

All of these must hold (`lib/Dunning/AutoPolicy.php`):

1. The invoice is not marked **Do not remind automatically** (menu of the
   invoice under Overdue; e.g. disputed or paid by instalments). Manual
   reminders stay possible.
2. The customer does not pay by **SEPA direct debit** (the invoice is
   collected; after a returned debit the reminder is sent by hand).
3. The open amount is not just a small rest: less than 5.00 (**More settings** in the
   reminder settings, 0 reminds every rest), and less than
   the customer has paid already (cash discount taken too late, rounding, bank fees). Such a
   rest is not worth a reminder; it stays in the overdue list and can be
   reminded by hand.
4. The next level is not above **Automatically up to**; the highest level is
   never repeated automatically.
5. The last reminder has been **sent** (an issued but unsent reminder needs a
   look first).
6. The **waiting days** of the next level are over **and** the payment
   deadline of the last reminder has passed.
7. No incoming bank transaction that may pay the invoice waits **to be
   assigned** in the bank view: one the bank view would suggest for it
   (number, amount, IBAN or name of the customer) and that was booked on or
   after the invoice date, or earlier if it names the invoice. The overdue list shows the payment and links to it.
   A notification is sent when another invoice is held for this reason, not at
   every run. The rest of a payment that is already booked does not count.
8. The customer has an **e-mail address** (otherwise the invoice is listed in
   the summary to be sent by hand).

### Fees and interest

Reminders issued by the automatic run or by approving its proposals carry
the configured fee and interest only for **business customers** (customer
type "Business"). Private customers, and customers without a type, get the
same reminder without fees and interest (AT § 1333 Abs. 2 ABGB, DE § 286
Abs. 3 BGB; the EUR 40 flat fee and the higher B2B interest only apply
between businesses anyway). A reminder created by hand uses the settings as
they are.

### When nothing is sent

In "Send automatically" mode the whole company is held back, with one
notification, when

- no mail server is set up (Nextcloud mail server or the company's own
  sender account), or
- a connected bank has not been fetched successfully for more than two days
  (a payment might already be on the account). Every connection counts; an
  expired one does not if another connection fetches the same accounts.

Whether automatic or by hand, an invoice gets at most one reminder a day and
none before it is due.

At most 20 reminders are sent per company and day; the rest follow the next
day.

## Legal notes (AT / DE)

See ROADMAP.md, "Open questions": fees, interest, the start of default and
the proof of delivery are the user's responsibility.
