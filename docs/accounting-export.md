# Booking export for the tax advisor (DATEV, RZL)

Faktura writes the bookings of a period into a file that the tax advisor
imports into their accounting software. Menu: **Accounting export**.

| Country | Format | File |
|---|---|---|
| DE | DATEV Buchungsstapel, EXTF version 700, format version 13 | `EXTF_Buchungsstapel_<year>-<period>.csv` |
| AT | RZL "Datenimport Buchungen, Euro-Version mit Trennzeichen" | `RZL_Buchungen_<year>-<period>.txt` |
| AT | BMD | planned, needs the import specification |

Period: one month, one quarter or the whole year. Every download is written
to the audit log with its SHA-256.

## What is exported

| Source | Booking |
|---|---|
| Finalized invoice | debtors (Soll) to the revenue account of each VAT line (rate or VAT case) |
| Finalized credit note | the same, Haben on the debtor side |
| Booked expense | expense account of the category to bank or cash; net plus deductible input tax, non-deductible tax stays in the expense; private share to the private account; purchases taken into the asset register to the fixed assets account; reversals with the opposite sign |
| Surplus set off against another invoice | on both invoices debtors against the transit account, which ends at zero, so each open item is right |
| Payment received | bank or cash to debtors (credit-note refunds the other way round); payments with a bank account (bank import, chosen on a manual payment, or the account a direct debit file collects to) use the G/L account of that bank account if one is set (Bank → Bank accounts) |
| Cash income without an invoice (cash book) | cash to the revenue account, one booking per VAT rate; no debtor |
| Other cash book entry made by hand, cash difference | cash to private deposits, private withdrawals, cash in transit (from/to the bank) or cash surplus/shortage; only with a [cash book](cash-book.md) |

Cash payments and cash expenses are in the cash book too, but are exported
only once, as payment and expense. With a cash book, a cash expense paid on
another day than its receipt date (also its reversal) is booked against cash in transit on the
receipt date, and from there to cash on the payment date, so the cash account
matches the cash book. The bank side of a transfer has to be booked against
the same transit account.

Dates: invoices by issue date, expenses by receipt date (reversals by their
date, but never before the receipt date), payments by payment date, the same as the VAT return.

A credit note is booked and reported in full. A cash discount the customer
had taken on the invoice only counts up to what the credit notes leave of it:
if the whole invoice is credited, the discount is taken back on the date of the
credit note, under its number (DE § 17 Abs. 1 S. 8, AT § 16 Abs. 1 UStG). At
most the money received is to be paid back. Periods before the credit note keep
their figures.

Germany, VAT by invoice date: if the customer had already paid the invoice, the
VAT return counts the credit note only when the money is paid back (UStAE 17.1
Abs. 2 S. 3), and at once only as far as the invoice was still open. The file
has the credit note on its own date all the same, as its receivable arises
then. The export names such credit notes, both in the month of the credit note
and in that of the refund.

Lines of a document with a negative total (a discount at another VAT rate)
are booked on the other side. The VAT treatment is that of the day the
document was issued or the expense booked, also when the company became or
stopped being a small business since.

A payment is always booked in full against the customer. If it exceeds the
invoice, the excess stays open on the debtor account until it is paid back
(a negative payment) and is reported as a warning: `overpaid_vat` with the
amount and its VAT for what was paid by mistake, as the VAT return contains
that VAT and the file does not, and `overpaid` for reminder fees and interest,
which have no VAT.

An invoice written off as uncollectible is booked on its day against the
account for bad debts of its VAT rate ("Uncollectible invoices"), with its VAT,
and clears the open item. If the customer pays after all, the same entry is
booked the other way round on the day of the payment. Invoices without VAT use
the revenue account of their VAT case, so export and VAT return agree; small
businesses have an account of their own. Defaults: SKR03 2406 (19 %), 2401
(7 %), 2400; SKR04 6936, 6931, 6930; EKR 7804 (20 %), 7806 (13 %), 7805 (10 %),
7803 (4.9 %), 7807.

Reverse charge on purchases is not supported yet: the VAT the company owes
itself is neither in this file nor in the VAT return. Purchases without VAT
from a foreign supplier (country or VAT ID) or in the category
"Subcontractors" are therefore reported as a warning (`reverse_charge`), so
that the tax advisor can book it. If neither the country nor the VAT ID of the
supplier is entered, a purchase from abroad is not recognised.

Entries dated in a period but booked after the last export of that whole
period are listed in the export view and in the VAT return view. The time of
the export comes from the audit log. Payments that were in the export and
were deleted since are listed too: the tax advisor still has them.

Customers are booked on **one collective debtor account** by default. With
"Personal debtor account per customer" each customer is booked on their own
account (customer field "Debtor account"). Customers without one get the next
free number from "First debtor account" on the next real export; the
numbers are saved (and audited) so they never change, the preview only
announces them. DATEV expects personal accounts with one digit more than the
G/L account length (e.g. 10000–69999 for length 4); other lengths are
reported as a warning. The accounts are not created in DATEV or RZL by the
booking file: the tax advisor creates them or takes them from a customer list
(a master data export is not built yet, its DATEV format specification is not
publicly available).

Expenses are booked **directly against bank or cash** by default. Those that
were booked before they were paid are the exception: they go to the collective
creditor account (default 70000 for DATEV, 33000 for RZL) on the receipt date,
and the payment clears it on its own date, each part payment for its amount. A cash discount taken when paying is
a booking of its own with the number of the expense, so the open item is zero.
Austrian companies with cash-basis VAT deduct input tax only when they have
paid; for expenses booked before they were paid, the export follows the VAT
return (see `docs/phase2-expenses.md`). With
"Personal creditor account per supplier" each supplier gets a creditor
account. Expenses have no supplier master data, so a supplier is recognised
by its VAT ID, otherwise by its name (case and spacing ignored); the accounts
are listed in the settings, where their numbers can be changed. New
suppliers get the next free number from "First creditor account" (default
70001 for DATEV, 33001 for RZL) on the next real export, the preview only
announces them. The expense is then booked against the creditor on the
receipt date, and its payment as creditor against bank or cash on the
payment date (RZL: open item number of the expense, special code 99). A
reversal takes back the payment on its date and the expense on the same day,
or on the receipt date if that is later.

The open item of a
payment is linked through the document number (DATEV Belegfeld 1, RZL OP
number = digits of the invoice number; for credit notes 16 digits starting
with 9, because invoices and credit notes often have the same digits).

## Accounts

The settings hold the chart (SKR03 or SKR04 in Germany, EKR in Austria) and
one account per key: money accounts, revenue per rate and per VAT case
(intra-community supply, export, EU services, domestic reverse charge, small
business, exempt, German zero rate, not taxable), bad debts per rate, and one expense account per category.
"Fixed assets" (default SKR03 0490, SKR04 0690, EKR 0600) takes purchases that are in
the asset register; their depreciation is not exported, the tax advisor books
it from the register. Low-value assets written off at once stay on the
account of their category. A purchase that is not in the register yet goes to
the account of its category, so enter it before the export.

Reverse charge services go to "EU services" for customers in the
EU, to "not taxable" (SKR03 8338, SKR04 4338, EKR 4195) for customers outside (Northern Ireland
counts as outside, it belongs to the EU for goods only).

Switching the chart resets the accounts to its defaults. Only owners can
change the settings.

**The defaults are a suggestion and have to be agreed with the tax advisor.**

## DATEV

- Header with consultant number, client number, start of the fiscal year,
  G/L account length, period and chart (SKR 03/04). Consultant and client
  number are required; the period must lie within one fiscal year.
- Windows-1252, `;`, texts in quotes, 125 columns, Belegdatum as TTMM.
- Revenue accounts are expected to be automatic accounts, so revenue lines
  carry no BU-Schlüssel. Expense lines with input tax get the configured key
  (default 9 for 19 %, 8 for 7 %). Input tax at another rate has no key and is
  reported as a warning (`no_tax_key`).
- EU VAT ID of the buyer in column "EU-Mitgliedstaat u. UStID" for
  intra-community supplies and EU services.
- Batches are not locked (Festschreibung 0).

## RZL

- 41 fields, Windows-1252, `;`, no quotes, dates TTMMJJJJ, decimal comma.
- One line per account side (Buchungsart 1); invoices with several VAT lines
  are split bookings (4 on the debtor, 3 on each revenue account).
- VAT keys: rate with USt-Code 2 (output) or 1 (input); 01 export, 02
  intra-community supply, 03 EU services; special codes 14 (domestic reverse
  charge), 22 (small business), 13 (exempt); 99 clears the open item on
  payments, cash discounts and bad debts (a discount keeps the special code of its invoice
  if there is one). The discount comes before the payment of the same day. Belegkreise AR (invoices), ER (expenses), BA (payments).
- Services to businesses outside the EU have no VAT key: which one RZL expects
  is open.
- Input tax at a rate that does not exist in Austria is reported as a warning
  (`foreign_vat_rate`): VAT of another country cannot be deducted here. 19 %
  is right in Jungholz and Mittelberg.

## Open questions

See ROADMAP.md, "Open tax / legal questions": accounts and keys to be agreed
with the tax advisor; both formats have not been verified with a real import yet.

## Receipt images (DATEV)

"Download with receipt images" returns a ZIP with two files:

- `EXTF_Buchungsstapel_<period>.csv`: the booking file as usual, with the
  column "Beleglink" (`BEDI "<GUID>"`) on every invoice and expense booking
  that has a receipt
- `Belegbilder_<period>.zip`: the receipt archive in the format of the
  "DATEV XML-Schnittstelle online" (`document.xml`, version 5.0, namespace
  `http://xml.datev.de/bedi/tps/document/v05.0`) with the invoice PDFs
  (Belegkreis 2, rendered now if they never were) and the archived expense
  receipts (Belegkreis 1)

The tax advisor (or the client) uploads `Belegbilder_<period>.zip`
**unchanged** with DATEV Belegtransfer to DATEV Unternehmen online and
imports the booking file; DATEV keeps the GUIDs, so the bookings show their
receipts. The GUID is derived from the company, the document and the file
content, so a repeated export uses the same GUIDs. Expenses without a
receipt file are reported as a warning (`receipt_missing`). One archive
holds at most 4999 receipts. `document.xml` was checked against DATEV's
`Document_v050.xsd`; an import into DATEV itself has not been tested yet.
