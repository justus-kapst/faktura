# Cash book

Under **Payments → Cash book** a company keeps its cash book (Kassenbuch):
every movement of cash with the balance after it, month by month.

It is a **book, not a cash register**. There is no point of sale, no receipt
printer and no TSE (DE) or RKSV signature (AT), and it does not replace a
register where one is required. The start page says so and names the rule of
the company's country:

- AT: a register with a signature (RKSV) is generally required from an annual
  turnover of EUR 15,000 if more than EUR 7,500 of it is paid in cash (net,
  § 131b BAO). Every cash sale needs a receipt (§ 132a BAO).
- DE: there is no general duty to have a register, but an electronic one needs
  a TSE (§ 146a AO).

Whether that applies to a business is a question for the tax advisor.

## Turning it on and off

"Use the cash book" is an option when a company is created (preselected) and
later under **Company settings → Company**. Companies that existed before the
cash book was added start with it off. The option decides whether the cash book
is shown and can be started. Turning it off deletes nothing: a cash book that
was started already keeps its entries, still takes in cash payments and cash
expenses, so that it has no gaps, and still counts in the VAT return, the
cash-basis summary and the export.

## Starting

An owner enters the first day and the opening balance (the counted cash box).
Both are final. Cash payments and cash expenses already recorded since that
day are taken over, earlier ones are part of the opening balance. Without a
cash book nothing changes for payments and expenses.

## What gets into the book

| Entry | How |
|---|---|
| Payment | cash payment of an invoice, or refund of a credit note, on the payment date |
| Expense | booked expense with the payment method "Cash", on the payment date |
| Cash income | by hand: a sale without an invoice, with its VAT rate or split over several |
| Purchase | by hand: booked as an expense with the payment method "Cash" in one step |
| Refund | by hand: money back for a purchase, from the shop or left over from an employee. Booked as a negative expense: it lowers the expenses and the input tax and is no income |
| Private deposit / withdrawal | by hand |
| From the bank / to the bank | by hand |
| Cash difference | by a cash count |

Payment, expense and entry are saved in one transaction: none exists without
the other. Entries hold number (`KB-YYYY-NNNN`, gapless), date, text, receipt
number, amount, and the VAT rates and amounts contained (a payment's share of
the VAT of its invoice). A photo or file can be uploaded or chosen from
Nextcloud Files as receipt of an entry by hand; a copy goes to
`Kassenbuch/<year>` in the archive. Uploads are kept in `Kassenbelege` of the
receipts folder. Where there is no receipt of somebody else (private
withdrawal, bank, sale), the row menu prints an own receipt (Eigenbeleg).

Below the entries, and in the PDF, the month is added up per category: expenses
by their category (an expense split over several counts in each), all others by
their kind. The CSV has a column with the category.

Cash income counts in the VAT return on its day (with both taxation methods),
in the cash-basis summary, in the turnover of the small business limit and in
the booking export. Allowed are the VAT rates of the country on that day and
0 %; small businesses record without VAT. In the VAT return, two cases of 0 %
have to be told apart in Germany, so the entry asks which one it is:

| Choice | `vatRate` | VAT return | Account (SKR03 / SKR04) |
|---|---|---|---|
| tax-exempt, without VAT (e.g. § 4 UStG) | `0` | DE field 48, AT KZ 020 | 8100 / 4100 |
| zero rate, only DE (§ 12 Abs. 3 UStG, e.g. photovoltaics) | `zero` | DE field 87 | 8290 / 4290 |

The Anlage EÜR has no field of its own for the zero rate: both count as income
without VAT there, not as income subject to VAT. The accounts can be changed
in the settings.

## Rules

- **Nothing is changed or deleted.** A mistake is corrected with a reversal:
  a second entry with the opposite amount and the reason. "Correct" makes
  the reversal and the right entry in one step, both or none. Reversing an entry of a payment or
  an expense reverses that payment or expense as well. Cash payments in the
  book can no longer be deleted, only reversed.
- **The balance is never negative**, not even in between: an entry that
  would make it so on its day or on any later day is refused. Entries of one
  day count in the order they were recorded.
- No entry is dated in the future or before the start of the book. Cash
  payments and cash expenses from before the start can be recorded, but get no
  entry: the opening balance was counted afterwards. The app says so first.
- Every entry is written to the audit log and carries a content hash.
- The hash of an attached receipt is part of the entry. A receipt that was
  changed in the archive later is not served any more, and the PDF of a closed
  month that was changed or deleted is made again from the book. PDF and CSV show when
  and by whom each entry was recorded.
- Reversing a cash expense from before the start of the book moves no cash.
  If the supplier did give money back, record a refund.
- An expense that belongs to a fixed asset can only be reversed after the
  asset was deleted from the register.

**Reversals in another period.** VAT return and yearly report count a
reversal on its own day. It is never dated before the original (an expense:
not before its receipt date either) and not in the future. As long as the
month is open, the first possible day is proposed. After closing it is dated today, and the dialog warns: if the entry
was wrong from the start, the VAT return of its period may have to be
corrected, and in another year the profit as well. This is a question for the
tax advisor.

**Several people at once.** Any number of members and automations (n8n, MCP)
can record entries at the same time: the server takes them one after the other,
so numbers stay without gaps and the balance is right. The open page shows
entries of others by itself after about half a minute. Give everybody, and
every automation, an account of its own: the book names who recorded an entry.

## Cash count

The counted amount (as a total or by notes and coins) is stored with the
balance of the book and the difference. The difference can be left open,
booked as cash difference, or booked as the takings of the day.

The list of counts shows the result of the count. If an entry is dated on or
before that day later on, it also shows the balance the book has for that day
now. This is no cash difference by itself: the money may have moved after the
count.

Takings of a day in one sum are only allowed when goods are sold to many
unknown customers who pay in cash (§ 146 Abs. 1 Satz 3 AO). Every other sale
has to be recorded on its own. For such an open cash box (offene Ladenkasse)
each count offers the daily cash report (Kassenbericht) as PDF: counted cash
plus expenses and withdrawals, minus the balance of the day before and
deposits, is the takings of the day; with the notes and coins counted.

**Entries made after the count.** The report uses the last count of the day.
Money that moved after it, e.g. the takings taken to the bank, was still in the
box when it was counted. Such entries are left out of the calculation and shown
below it, from the counted cash to the closing balance of the book. An entry
recorded after the count can also be one that was missing at the count, e.g. a
forgotten receipt. Faktura decides like this, for entries dated on the day of
the count:

1. If all of them together are exactly the difference left open by the count,
   or all except bank and private transfers are, these were missing. Nothing is
   open if the count matched or its difference was booked; so a corrected entry
   (reversal and new entry with the same amount) stays in the calculation.
2. Otherwise each entry that brings the book nearer to the counted cash was
   missing, except transfers. These then count as moved after the count.
3. All others moved after the count, e.g. a sale in the evening when the count
   had matched.

An entry dated on an earlier day was missing in any case. Reversing the booked
difference opens it again. "Recorded after the count" goes by the order of
recording: a receipt added days later for that day is treated the same way. The
amounts alone cannot always tell what happened. If a difference was left open
and several things were recorded afterwards, check the report, or count again.

## Closing a month

Owners and editors can close a month. Months are closed one after the other, once they are over. A closed month
takes no more entries; its closing balance is the opening balance of the next
month. Its PDF is archived under `Kassenbuch/<year>`. A reversal of an entry
in a closed month is dated in an open month. There is no reopening.

The closing holds a hash over all entries of the month and over the closing
before it. The page shows a warning when entries and closing no longer match,
e.g. after a change directly in the database. As with the audit log, this
makes changes evident; it cannot prevent them by someone with full access to
the database. Numbers without an entry (deleted rows) are noticed as well, in
open months too.

## Data for a tax audit

"Export" gives the month as PDF and a month or year as CSV with every field
(a month with many entries makes a PDF of many pages, which takes some seconds):
number, date, type, text, receipt, in, out, balance, VAT per rate, reversal
and its reason, time and person of the recording, content hash. The rest is
in the [backup](backup.md). A template for the process documentation is in
[verfahrensdokumentation-kasse.md](verfahrensdokumentation-kasse.md) (German).

## Booking export

See [accounting-export.md](accounting-export.md). Payments and expenses are
exported as before and not a second time. Added are cash income (cash against
the revenue account, one booking per VAT rate), the other entries made by hand
and cash differences. The cash account then moves by the same amounts per day
as the cash book. The opening balance is not exported.

## MCP

The tool group "Cash book" (off by default): list entries and balance, record
entries, correct, reverse (entries of payments and expenses only if the group
"Payments and reminders" or "Expenses" is enabled too), record a cash count, get PDF, daily cash report and
CSV. Starting the book and
closing months is left to a person in the app.

## API

| Request | |
|---|---|
| `GET /companies/{id}/cash-book?month=YYYY-MM` | state and month |
| `GET /companies/{id}/cash-book/income?from=YYYY-MM-DD` | cash income without an invoice, net and gross per month |
| `POST /companies/{id}/cash-book` | start: `startDate`, `openingBalance` |
| `POST /companies/{id}/cash-book/entries` | `type` (`income`, `expense`, `refund`, `private_deposit`, `private_withdrawal`, `from_bank`, `to_bank`), `amount`, `date`, `text`, `receiptNumber`, `filePath`; income: `vatRate`; expense and refund: `supplierName`, `category`, `vatRate`, `vehicle` (licence plate from the list of vehicles); several rates: `lines` (`amount`, `vatRate`) instead of `amount` |
| `POST /companies/{id}/cash-book/entries/{entry}/correct` | as above and `reason` |
| `GET /companies/{id}/cash-book/entries/{entry}/voucher` | own receipt as PDF |
| `POST /companies/{id}/cash-book/receipts` | `file` (multipart), gives the `path` for `filePath` |
| `POST /companies/{id}/cash-book/entries/{entry}/reverse` | `reason`, `date` (optional) |
| `POST /companies/{id}/cash-book/counts` | `counted` or `denominations`, `date`, `bookAs` (`none`, `difference`, `income`), `vatRate` (income), `note`, `expected` (balance the difference was worked out with; refused if it has changed) |
| `GET /companies/{id}/cash-book/days/{date}/pdf` | daily cash report |
| `GET /companies/{id}/cash-book/export?from=&until=` | CSV |
| `POST /companies/{id}/cash-book/{month}/close` | |
| `GET /companies/{id}/cash-book/{month}/pdf` | |

Amounts are decimal numbers with at most two decimal places and without a
separator of the thousands (`1234.50`).

`requestId` (optional, up to 64 characters) for entries, corrections and
counts makes repeating safe: if a request is sent again with the same id, e.g.
by an n8n workflow after a timeout, the entry of the first time is returned
and nothing is recorded twice. Use an id that belongs to the case, such as
the number of the order.

## Limits

- One cash book per company, in the currency of the company.
- Money given back without a credit note is recorded by reversing or
  correcting the sale.
- Whether the book meets the requirements of § 146 AO / GoBD (DE) or § 131 BAO
  (AT) also depends on how it is used (daily entries, receipts kept, process
  documentation). To be reviewed by a tax advisor.
