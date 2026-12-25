# Fixed costs

Fixed costs are expenses that come back on a schedule: a phone contract, a
mailbox service, rent, software subscriptions, insurance. Instead of
entering them every month, a fixed cost is set up once under
**Bookkeeping → Fixed costs**; Faktura then creates, completes and books
the expense of each period.

## What a fixed cost holds

- **Supplier** (name, VAT ID, IBAN) and a name for the contract.
- **Texts to recognise it by**, one per line: the sender address of its
  mails, the name on its invoices, a word from the debit text. Matching works
  like the receipt inbox rules (case-insensitive "contains", `/…/` is a
  regular expression). Without texts the supplier name is used.
- **Lines** like an expense: category, description, amount, VAT rate,
  private share (e.g. 20 % for a phone that is also used privately),
  input tax deductible. `{month}`, `{quarter}`, `{year}` and `{period}` in a
  description are filled in with the period.
- **Amount varies** (one line only): the invoice's amount is taken as it is,
  e.g. for phone bills with extra usage.
- **Schedule**: monthly, quarterly, half-yearly or yearly from the first due
  date (the day the amount is debited), optionally a last due date.
- **How the receipt comes**: by mail (receipt inbox), from a portal (an info
  mail announces it), on paper / otherwise, or not at all: then one document,
  the contract or a standing invoice, is the receipt of every period (see
  [below](#one-document-for-all-periods)).
- **Contract**: end of the current term, notice period, automatic renewal.

## What happens

1. **Due date** – the background job (`FixedCostJob`, hourly) creates an
   expense draft for the period, with the template's lines and the due date
   as payment date, marked **"Receipt missing"**. It is never booked without
   a receipt. For "paper" fixed costs a notification reminds of the receipt.
2. **Receipt arrives** – through the receipt inbox (mail or watched folder),
   an upload or drag and drop. Before an ordinary draft is created, Faktura
   checks whether the receipt belongs to a fixed cost (VAT ID, then the texts
   in supplier name, file name, mail sender and subject and the PDF text;
   when two fixed costs fit, the amount decides, and when that does not
   settle it, none is taken). It is attached to the waiting draft of the
   period closest to the invoice date, at most 25 days from its due date;
   if there is none yet, the draft of the coming period is created early. A
   receipt further away, a credit note and a second copy of the same receipt
   become ordinary drafts.
   - **Amount fits** (and the invoice date could be read): the expense is
     booked at once – or on its due date, if that is still ahead.
   - **Any doubt** (amount differs; amount, date or receipt number
     unreadable; several totals; another VAT rate, unless the fixed cost has
     none; foreign currency; reverse charge; possible duplicate): it stays a draft marked "Please check", and a
     notification says why. If the price has changed for good, change the
     fixed cost too.
   - **Amount varies**: the invoice's amount is taken; a notification
     reports when it differs from the previous period.
3. **Bank debit** – a new debit from the bank sync or a bank import is
   linked to the expense of its fixed cost: by IBAN (when both sides have
   one), otherwise by the texts in name and purpose, with the same amount
   (any amount for "amount varies"), within 25 days of the due date. A draft
   takes the debit's booking day as payment date. The link is shown in the
   bank view under "Booked" and undone with "Reopen".
4. **Portal receipts** – the supplier's info mail ("a new invoice is
   ready") in a receipt inbox mailbox becomes a notification with a link to
   the portal, also when no inbox rule takes the mail. The downloaded PDF is
   then dropped on the expenses or into a watched folder (step 2).
5. **Reminders**
   - Once a month, a few days before the VAT return is due (AT: 8th for the
     15th, DE: 3rd for the 10th), the users hear how many fixed-cost receipts
     of past months are still missing.
   - 30 and 7 days before the last day to cancel a contract. A term that
     ends without cancellation is extended by the renewal period, counted
     from the end that was entered.
6. **Pause and changes** – a resumed fixed cost or one with a later end goes
   on with the first due date from today on; the time of the pause is not made
   up for. With a new start or frequency it goes on with the first day that is
   not covered yet. If the new frequency would leave a gap (monthly, paid
   until the end of January, then quarterly from 1 January: next would be 1
   April), the start date moves to that day (1 February). Paused because its
   user has left the company: the periods due since then are made up for when
   somebody resumes it. Whenever days are left out, a message says which ones.
   Recurring invoices do the same.

The overview shows each contract with its amount, cost per year, next due
date, last day to cancel, missing receipts and drafts to check, and the
total per year and month.

## Suggestions

Payments of the last 13 months that look like a contract – the same
supplier (VAT ID, IBAN or name) at least twice in different months, amounts
within 10 % and a regular gap of about a month, quarter, half year or year –
are suggested as fixed costs: from expenses not created by a fixed cost and
from bank debits not assigned to anything. "Set up" opens the dialog
prefilled; "Hide" removes a suggestion for good. In the expense editor,
"Set up as fixed cost" takes over an existing expense.

## One document for all periods

For rent there is often no invoice per month. With "No invoice per period" the
rental contract or a standing invoice (Dauerrechnung) is chosen once. Faktura
copies it into the archive (`Verträge/<year>`) and books each period on its
due day with this file, without asking. The receipt number is the number of the
contract and the month ("M-17 01/2027"), the receipt date the due day, or the
day of the debit if that is later and the expense is not booked yet.

- The document has to contain everything an invoice needs, with the VAT
  amount per period; together with the proof of payment it is then the invoice
  (AT: UFS RV/0152-G/09; DE: § 31 Abs. 1 UStDV, UStAE 14.1 and 14.5, BFH V R
  11/08). Faktura says so but cannot check it.
- "Amount varies" is not possible: the document has to show the amount. If the
  amount is changed without a new document, the dialog warns.
- DE: a supplier who has to issue e-invoices issues one for the first period;
  standing invoices from before 2027 stay valid until something changes (BMF
  letter of 15 October 2024, no. 45 and 46).
- Receipts that arrive from this supplier, such as a yearly statement of
  running costs, become ordinary drafts.

## Tax notes

- The payment date of a booked expense is the due date from the template,
  or the debit's booking day when the debit arrived before the receipt. A
  debit that comes a few days after the expense was booked does not change
  it any more (booked expenses are immutable). Around the turn of the year
  the cash-basis summary asks in which year it counts, see
  [Payments around the turn of the year](phase2-expenses.md#payments-around-the-turn-of-the-year).
- Input tax needs an invoice with the required details; Faktura books only
  with a receipt.

## Technical notes

- Table `faktura_fixed_costs`; expenses carry `fixed_cost_id`,
  `fixed_cost_due` (the period) and `fixed_cost_state` (`missing` | `ready` |
  `review`); bank entries carry `expense_id`.
- Fixed costs are part of backups; a restore pauses them like recurring
  invoices.
- The user who last saved a fixed cost creates and books its expenses; if
  they leave the company, the fixed cost is paused.
- REST: `/api/companies/{id}/fixed-costs` (CRUD), `…/missing-receipts`,
  `…/suggestions`, `…/suggestions/dismiss`.
