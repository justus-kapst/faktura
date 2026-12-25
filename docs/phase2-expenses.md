# Phase 2: expenses, cash-basis accounting, travel expenses

Tax points marked **review** are not verified with a tax advisor.

## Goal

Small businesses that keep a cash-basis profit calculation
(AT: Einnahmen-Ausgaben-Rechnung, § 4 Abs. 3 EStG; DE: EÜR, § 4 Abs. 3 EStG)
record their expenses in Faktura and get a yearly summary that can be typed
into the tax forms (AT: Beilage E 1a, DE: Anlage EÜR).

## Data model

`faktura_expenses` (one receipt)

| column | notes |
| --- | --- |
| company_id | tenant |
| number | internal receipt number, gapless per year (`AB-{YYYY}-{NNNN}`), assigned when booked |
| status | `draft` → `booked`; booked expenses are immutable |
| supplier_name, supplier_vat_id, supplier_country | from the receipt |
| receipt_number, receipt_date | supplier's invoice number and date |
| paid_on, payment_method | cash basis: the year of `paid_on` counts; empty while a booked expense is unpaid |
| due_on | last day to pay, for the list of what is still to pay |
| paid_at | when the payment was recorded after booking; null if it was booked as paid |
| discount_of_id | this entry is the cash discount taken when paying that expense |
| input_tax_rule | null: booked before the payment mattered for input tax, the receipt date stays |
| currency, net_total, tax_total, gross_total, deductible_tax | cents |
| file_id | receipt in the user's Nextcloud files (picked, not uploaded twice) |
| reverses_id | a correction reverses a booked expense (negative amounts) |
| note, content_hash, booked_at, booked_by, created_by, created_at, updated_at | |

`faktura_expense_lines` (split by category and VAT rate)

| column | notes |
| --- | --- |
| expense_id, company_id, position | |
| category | key, see below |
| description | |
| net, vat_rate_e6, tax | cents / rate ×10^6 |
| deductible | input tax deductible (false for small businesses, receipts without VAT etc.) |
| private_percent_e6 | private share that is not a business expense (e.g. phone 30 %) |

Booking works like finalizing an invoice: one transaction assigns the number,
freezes totals and hash, and writes the audit entry.

### Supplier invoices that are not paid yet

An expense can be booked without a payment date (`unpaid: true` when booking;
without it a missing payment date is still an error, so nothing is booked as
unpaid by accident). It then has its number and content hash like any other,
but does not count in the cash-basis summary. *Expenses → To pay* and the
overview list these expenses by due date.

The payment is recorded later with date and method. It is not part of the
frozen content: the receipt stays as it was booked, the payment has its own
audit entry and can be taken back. An expense booked as paid is only corrected
by a reversal.

If less is paid because of a cash discount, the difference is booked as an
entry of its own with negative amounts, split over the lines, on the day of the
payment. This has to be confirmed (`discount: true`), an amount that differs
is otherwise refused. Paid in cash, the cash book gets one entry with the
amount paid. If a line is a fixed asset, the discount lowers the cost in the
asset register (AT § 203 (2) UGB, DE § 255 (1) sentence 3 HGB, H 6.2 EStH), and
its line does not count as an expense either; an asset taken over later starts
with the lower cost. Taking the payment back raises the cost again. If the
payment is in a later year than the purchase, the discount is refused: the cost
would change from that year on, which the register cannot show.

Less without a cash discount is a part payment (`faktura_expense_parts`: day,
method, amount, bank transaction). What is left stays in the list; the last
payment is the one on the expense itself (`paid_on`) and cannot be before a
part. `ExpenseParts` splits such an expense into one share per payment, line
by line and rounded so that the shares add up. The cash-basis summary counts
each share on its day, and so does the input tax where it depends on the
payment. Payments are taken back one by one, the last one first; an expense
paid only in part cannot be reversed before that. Parts cannot be paid in cash.
The year chosen for a payment around the turn of the year is that of the last
payment.

Reversing an unpaid expense sets both entries off against each other on the
day of the reversal; no money moves. Reversing an expense with a cash discount
reverses the discount as well.

### When the input tax counts

`InputTax` decides, for the VAT return and the booking export alike:

- With service and invoice, so by receipt date: Germany, whether VAT is owed
  by invoice date or when paid (§ 15 Abs. 1 S. 1 Nr. 1 UStG, UStAE 15.2), and
  Austria with VAT by invoice date.
- Austria with cash-basis VAT: only once the invoice is paid as well (§ 12
  Abs. 1 Z 1 lit. a UStG 1994, UStR 2000 Rz 1819), so on the later of receipt
  date and payment. The VAT return names the invoices whose input tax is still
  missing for this reason. Of an invoice paid in parts, each payment has its
  share (Rz 1819, example of the minibus).
- Austria, change of the method (UStR 2000 Rz 2481): the method on the receipt
  date decides. Input tax deducted by receipt date does not count again when
  the invoice is paid later; invoices unpaid on a change to VAT by invoice date
  count on the day of the change.

Expenses booked before this rule existed (`input_tax_rule` null) keep the
receipt date, because their VAT returns are filed.

- Austria, turnover above EUR 2,000,000 in the previous year or utilities under
  § 17 Abs. 1 second sentence: by receipt date in spite of cash-basis VAT. The
  years are entered in the company settings (`inputTaxYears`), because Faktura
  may not know the whole turnover; the VAT return points it out when the
  recorded turnover is above the limit. The year of the receipt decides. No
  source says when input tax counts that was unpaid before such a year began;
  Faktura waits for the payment.

Not modelled: the transfer of the VAT credit to the supplier under § 215 Abs. 4
BAO, after which it is deductible without payment.

### Reversal

A booked expense is only taken back by a reversal. It is not dated before the
receipt date or the payment (the later one counts) and not in the future;
`reversibleFrom` in the API is the first possible day. A receipt date or payment
in the future is no limit, so a mistyped date can be reversed at once. The input
tax of the reversal counts on its own day, but never before the receipt date
(`Expense::taxDate()`): original and reversal of a receipt dated in the future
cancel each other out in the same period. `reversedBy` names the reversal.

## Categories

Stable keys in Faktura; each country module maps a key to its form field.
AT codes are taken from the BMF Ausfüllhilfe E 2 for 2025.
DE lines of the Anlage EÜR change every year, so only the label is mapped
for now (**review**: line numbers per year).

| key | AT E 1a | DE Anlage EÜR |
| --- | --- | --- |
| goods | 9100 Waren, Rohstoffe, Hilfsstoffe | Waren, Rohstoffe und Hilfsstoffe |
| subcontractors | 9110 Beigestelltes Personal (Fremdpersonal) und Fremdleistungen | Bezogene Fremdleistungen |
| staff | 9120 Personalaufwand | Ausgaben für eigenes Personal |
| depreciation | 9130 Abschreibungen auf das Anlagevermögen | AfA auf bewegliche Wirtschaftsgüter |
| low_value_assets | 9130 (GWG) | Aufwendungen für geringwertige Wirtschaftsgüter |
| maintenance | 9150 Instandhaltungen für Gebäude | Instandhaltung / Erhaltungsaufwand |
| travel | 9160 Reise- und Fahrtspesen inkl. Kilometergeld und Diäten | Reisekosten / Fahrtkosten |
| vehicle | 9170 Kfz-Kosten | Kfz-Kosten |
| rent | 9180 Miet- und Pachtaufwand, Leasing | Miete / Pacht / Leasing |
| commissions_licences | 9190 Provisionen an Dritte, Lizenzgebühren | Übrige Betriebsausgaben |
| advertising | 9200 Werbe- und Repräsentationsaufwendungen | Werbekosten |
| entertainment | 9200 (the summary counts 50 %, § 20 Abs. 1 Z 3 EStG; DE 70 %, § 4 Abs. 5 Satz 1 Nr. 2 EStG; input tax in full) | Bewirtungsaufwendungen (nicht abziehbarer Teil gesondert) |
| interest | 9220 Zinsen und ähnliche Aufwendungen | Schuldzinsen |
| social_insurance | 9225 Eigene Pflichtversicherungsbeiträge | (not a business expense in DE, Sonderausgaben) |
| office | 9230 Übrige Betriebsausgaben | Laufende EDV-Kosten / Arbeitsmittel |
| telecom | 9230 | Telekommunikation |
| insurance | 9230 | Versicherungen, Beiträge |
| fees | 9230 | Gebühren, Beiträge |
| other | 9230 Übrige Betriebsausgaben | Übrige unbeschränkt abziehbare Betriebsausgaben |

Fixed assets above the low-value threshold go into the asset register
(below); their depreciation replaces the receipt in the summary.

## Vehicles (Master data → Vehicles)

A cost can name the vehicle it belongs to: on the lines of expenses and fixed
costs and on purchases in the cash book. The licence plate is chosen from the
list of vehicles, a new one is added by typing it. It is offered for vehicle
costs, travel, leasing and insurance.

It is optional. No German invoice rule asks for a licence plate on a receipt
(§ 14 Abs. 4 UStG, § 33 UStDV). But with a driver's logbook (Fahrtenbuch) the
costs have to be proven for each vehicle, so Faktura shows a hint when vehicle
costs have none.

- The expense line keeps a copy of the plate, which is part of the content
  hash. A plate in use can therefore neither be changed nor deleted, only
  archived.
- "b ab123" finds "B-AB 123"; "BA-B 123" is another vehicle.
- The plate is part of the text in the cash book, of the booking text in the
  accounting export and a column in the CSV of the yearly summary. The yearly
  summary (also as PDF) adds up the costs per vehicle; depreciation is not
  included.

## Asset register (Bookkeeping → Fixed assets)

Table `faktura_assets`: name, category (`depreciation` or `low_value_assets`),
acquisition and in-service date, cost (cents), useful life, method
(`immediate`, `linear`, `declining`, `electric`), declining rate, private share,
disposal date, optional link to the receipt line it was bought with
(`expense_id`, `expense_line_id`, unique per company).

"Take over from a booked receipt" lists booked, not reversed receipt lines of
the two categories that are not linked yet. The cost is net plus the VAT that
is not deductible (gross without input tax deduction).

The rules come from the country module (`getDepreciationRules()`):

| | AT | DE |
|---|---|---|
| Low-value limit (immediate write-off) | EUR 1,000 (§ 13 EStG) | EUR 800 net (§ 6 Abs. 2 EStG) |
| First year | half-year rule: in service after 30 June = half (§ 7 Abs. 2 EStG) | by months, month of acquisition included (§ 7 Abs. 1 Satz 4 EStG) |
| Declining balance | acquired since 1 July 2020, max 30 % (§ 7 Abs. 1a EStG) | acquired 2020–2022 (max 25 %, 2.5 × linear), April–December 2024 (20 %, 2 ×), July 2025 – 2027 (30 %, 3 ×) (§ 7 Abs. 2 EStG) |

`OCA\Faktura\Asset\Depreciation::schedule()` computes the yearly amounts:
linear is cost / life (first year pro rata), the last year takes the rest;
declining balance switches to linear on the remaining value as soon as that
is higher. 
In the year of disposal the asset still has its depreciation: AT the full year
when it was used more than six months of it, else half (§ 7 Abs. 2 EStG); DE by
months, the month of the disposal included. The book value left (`residual`)
is written off in the same year, in full even with a private share.
The private share reduces the amount that counts as expense. It can change from
a later year on (`private_by_year`, JSON year → share ×10^6); a year without its
own value takes the one of the year before, and earlier years stay as they were.
The investment allowance uses the share of the year of the purchase.

Austria: used for half or less in the business, an asset is private property as a
rule (EStR 2000 Rz 479, 2477). When a later share gets there, the summary, the
year-end report and the dialog ask to enter it as taken for private use, at its
current value; an investment allowance claimed less than four years ago is added
back then (Rz 3823, 3827). Whether a single year of more private use is enough is
not said there, so Faktura does not do it by itself. If the share was that high
from the start, book value and proceeds do not count for tax; Faktura warns in
the year of the disposal. Germany: less business use alone is no withdrawal (BFH
21.8.2012, VIII R 11/11), so nothing is asked.

German companies can write off purely electric vehicles bought from 1 July 2025
to 31 December 2027, new or used, with fixed shares of the cost (method
`electric`, § 7 Abs. 2a EStG): 75, 10, 5, 5, 3 and 2 %, the first in full
whatever the month. The year of the purchase counts, not of the first use. In
the year of the disposal the share counts by months (R 7.4 Abs. 8 EStR).

Austrian cars (`Asset\CarRules`, chosen as "Kind of asset"): a useful life of at
least 8 years (§ 8 Abs. 6 EStG; used cars keep the rest, counted in half years
since the first registration and rounded up), and at most EUR 40,000 including
VAT and NoVA of the cost count (EUR 33,333.33 when the VAT of an electric car
was deducted). For used cars up to five years old the original new price
decides: with EUR 50,000 when new, 80 % of the purchase price count. The
register shows the depreciation of the full cost; the recognized part
(`recognized_cost`, fixed when the asset is saved) counts as expense. Taxis and
driving school cars have no limits and are entered as "Other".

A change that alters the deductible depreciation of a year that is over is
refused with the error `past_years` and the old and new amounts, unless
`confirmPastYears` is sent. The app asks the user.

In the cash-basis summary a linked receipt line no longer counts as expense
(its deductible input tax still does); each asset adds its business share of
the year's depreciation to its category, dated 31 December
(reference `AfA <name>`). Assets are part of the backup and the restore.

How an asset left the business (`disposal_kind`) decides the form fields:

| | Book value left | Proceeds |
|---|---|---|
| sold | AT 9210, DE "Restbuchwerte …" | AT 9060, DE "Veräußerung oder Entnahme …"; moved there from the ordinary income |
| taken for private use | same | its current value, added to the income |
| scrapped | same | – |
| destroyed or stolen | AT 9130 (extraordinary depreciation), DE same | – |

A sale has to be recorded as invoice or cash income as well. If the income of
the year is lower than the price, the summary warns and moves nothing. The
proceeds count in the year they were paid (`proceeds_on`). For Austrian cars
above the limit only the recognized share of the proceeds counts. Declining
balance goes to AT 9134 as long as it is calculated by the rate, and to 9130
after the switch to linear.

Austria, below the profit (`Asset\ProfitAllowances`); the profit itself does not
change:

- Investment allowance (§ 11 EStG), chosen per asset (`allowance`: `standard`,
  `eco`, `none`, empty = not decided, then the summary points it out): 10 % / 15 %
  of the cost in the year of the purchase (KZ 9276 / 9277), 20 % / 22 % for assets
  acquired from November 2025 to December 2026 (KZ 9344 / 9345), for at most EUR 1
  million per year. Refused for used assets, cars with CO₂ emissions, a useful
  life below 4 years, low-value assets, purchases before 2023 and assets used
  privately for more than half, which belong to the private assets (EStR 2000 Rz
  479 to 481 and 3811). An asset that
  leaves within 4 years adds it back (KZ 9337), except when it was destroyed or
  stolen. With a smaller private share only the business share counts;
  probably the full cost would be right (EStR 2000 Rz 3716 says so for the
  investment-based profit allowance), but no source says it for this one.
- Basic profit allowance (Grundfreibetrag, § 10 EStG, KZ 9221): 15 % of the
  profit after the investment allowance, up to a profit of EUR 33,000 (EUR 30,000
  before 2024). Not for corporations, recognized by the legal form or name.

The user has to know what else excludes the investment allowance (buildings,
fossil energy, most intangible assets). The investment-based part of the profit
allowance is not calculated.

Receipt lines of the category `depreciation`, and of `low_value_assets` above
the limit, that no asset uses still count in full; the summary, the year-end
report and the expense name them. The summary and the VAT return also count the
expense drafts of the period (by payment or receipt date, else by the due day of
the fixed cost, else by the day they were entered).

Not modelled: DE pool for EUR 250–1,000 (Sammelposten), AT exclusions from
declining balance for buildings, most intangible assets and fossil energy (the
user chooses), VAT on assets taken for private use, the booking export of depreciation.

## Income

Income is not entered twice: it comes from the payments on invoices
(`faktura_payments.paid_on` in the year). A payment is split into net and VAT
in the ratio of the invoice. Credit notes reduce income when refunded.
Other income (e.g. interest, sale of assets) can be added as a manual entry
later.

## Gross and net method (AT)

VAT-registered businesses use the net method (VAT is not income/expense).
Small businesses have no VAT, all amounts are gross. The AT gross method
(9093 vereinnahmte USt / USt-Zahllast as expense) is not offered at first.

## VAT payments to the tax office

Table `faktura_vat_payments`: date, amount (cents, negative = refund), year
and period of the VAT return (`01`–`12`, `Q1`–`Q4`, `special` for the
Sondervorauszahlung, `year` for the annual return), the year it counts in and
a note. Recorded below the VAT return (`VatPaymentService`), part of the
backup, changes are in the audit log.

- DE: an expense (Anlage EÜR Kz 186), a refund is income (Kz 141). Small
  businesses too: they may owe VAT as recipients (§ 13b UStG).
- AT: the net method leaves the profit alone (guide E 2, no. 18.4); the
  payments are listed only. Small businesses always use the gross method: for
  them the balance of the year counts, payments in KZ 9230, a surplus of
  refunds in KZ 9090 (E 2, no. 18.3). It counts in the year of the payment, also
  in January for the year before (EStR 2000 Rz 760). The sources do not name
  VAT owed as the customer, but do not exclude it either.
- The special prepayment (Sondervorauszahlung, 1/11) is an advance payment on
  the VAT of the year (BFH VII R 17/08): it counts when it is paid (guide to the
  Anlage EÜR 2026, line 59). When it is set off in the last return of the year
  (§ 48 Abs. 4 UStDV), only the rest that is paid counts.
- Ten-day rule in Germany (§ 11 EStG): an advance payment for the previous year counts
  there if it was both due and paid by 10 January. The due date depends on the
  permanent extension, and with a direct debit it counts instead of the day the
  money is taken. Therefore the user chooses the year of a payment made in
  January for November, December or the fourth quarter.
- Interest and late charges on VAT belong into other lines of the Anlage EÜR
  and are entered as expenses.
- VAT a small business owes for a fixed asset is part of its cost.

## VAT for the whole year

`GET /companies/{id}/vat-return/{year}/year`: the figures of the VAT return
for the whole year with the fields of the annual form
(`CountryModule::getVatAnnualForm()`, **review** every year):

- AT: U 1. The KZ are those of the U 30. Small business turnover goes into
  KZ 016. Credit notes, cash discounts and refunds that lower what was taxed
  in an earlier year go into KZ 090 with their VAT and are listed; so the U 1
  is not simply the sum of twelve U 30. What counts is the sum per invoice
  and rate: if the year took back more than it taxed, the rest belongs to
  earlier years.
- DE: USt 2 A with its own Kz; form lines for 2025 to 2027. Exempt turnover
  without input tax deduction has several Kz (286, 287, 240), the user picks
  the right one. Small business turnover goes into Kz 236. Negative amounts
  stay in the turnover of the year.

Below it: VAT of the year less the recorded payments to the tax office for
that year. The USt 2 A asks for the declared advance payments, which Faktura
does not know, so a hint asks to compare them.

Not included: VAT owed as the customer (reverse charge, intra-Community
acquisitions). A negative tax base in the U 1 becomes 0 and its VAT goes into
KZ 090, as the guide U 30a asks for in the U 30. KZ 000 is lowered or raised with
it, because the BMF checks that it fits the single fields and never lets it be
negative (checks and XSD for the annual returns 2026).

## Payments around the turn of the year

Regularly recurring expenses and income paid shortly before or after 1 January
may count in the other year. The rules differ, and Faktura does not know the facts they
depend on. So it asks and changes nothing by itself.

| | AT | DE |
|---|---|---|
| Law | § 19 Abs. 1 and 2 EStG, EStR 2000 Rz 4629–4632 | § 11 Abs. 1 S. 2, Abs. 2 S. 2 EStG, H 11 EStH |
| Window | up to 15 days (Rz 4631; courts: about 10) | 22 December to 10 January |
| Condition | due at the beginning or end of a year | due and paid in the window (BFH 16.2.2022, X R 2/21) |
| Year | in which it was **due** (Rz 4632) | it is **for** |
| Rent for December, due and paid on 5 January | new year | old year |

`TurnOfYearService` lists in `turnOfYear` of the summary the payments of fixed
costs due in the window (AT: only if they were due in the other year), rent,
insurance, wages and interest, and other regular payments of about the same amount (`SuggestionFinder`). The answer is
stored in `faktura_expenses.count_year` (`PUT
/companies/{id}/expenses/{id}/count-year`), with an entry in the audit log. It
is not part of the content hash, because neither the receipt nor the payment
changes. A reversal in the year of the payment counts in the same year as its
original. Without an answer the year of the payment counts.

For invoices booked before they were paid, "To pay by" is the due date.

Income follows the same rules (AT § 19 Abs. 1 Z 2, DE § 11 Abs. 1 S. 2 EStG).
`IncomeTurnOfYearService` lists in `turnOfYear.income` the payments received
for invoices in the window. `asked` are those of customers who pay about the
same amount regularly and whose invoice was due in the window; the others are
shown on request. Suggested is in Austria the year of the due date, in Germany
that of the service period. The answer is stored in
`faktura_payments.count_year` (`PUT
/companies/{id}/documents/{id}/payments/{id}/count-year`); the VAT in the
payment moves along, which only matters for the gross method (DE). If the bank
returns the money in the same year, both count in the year chosen. Not covered:
income entered in the cash book without an invoice.

The VAT return, the turnover for the small business limits and the booking
export keep the date of the payment.

## Yearly summary

`GET /companies/{id}/cash-basis/{year}`: income (net, VAT), expenses per
category with the country's form field, profit. CSV export of the single
entries.

`GET /companies/{id}/cash-basis/{year}/pdf` ("Year-end report (PDF)" in the
summary, `AnnualReportService`, template `templates/pdf/annual-report.html.twig`
in the company's colours, font and logo): result, the values per form field
(AT Kennzahlen of the Beilage E 1a, merged by number; DE line labels of the
Anlage EÜR, plus received VAT and paid input tax with the gross method),
expenses by category, non-deductible entertainment, the asset register of the
year, for small businesses the turnover of the year and the year before
against the limits, and the single entries. German only, like the forms.

## Travel expenses (second step)

Trips with date, route, purpose, kilometres and duration. Rates come from
the country module with validity dates (**review** every year):
AT Kilometergeld EUR 0.50/km (since 2025), Tagesgeld EUR 30 per 24 h (since
2025, 1/12 per started hour above 3 h); DE EUR 0.30/km (0.38 from the 21st km
for commuting only), Verpflegungsmehraufwand EUR 14 / 28. A trip creates a
booked expense in category `travel`.

Implementation: no separate trip table. The editor's "Add business
trip" dialog sends departure, return, route, purpose and kilometres to
`POST /companies/{id}/travel-allowance`; the country module computes the
allowance and the lines (category `travel`, 0 % VAT, no input tax) are added
to the expense, which serves as the own receipt ("Eigenbeleg").

## Out of scope for Phase 2

Double-entry bookkeeping, balance sheets, VAT returns (UVA/UStVA, Phase 4
with the exports).

## Reading receipts (e-invoices, PDF text, OCR) and bulk import

When a receipt file is chosen, `ReceiptScanService` looks for data, best source first:

1. **E-invoice** (`InboundInvoiceReader`): CII XML (ZUGFeRD/Factur-X, XRechnung CII), also when it is
   embedded in a PDF/A-3, and UBL 2.1 Invoice/CreditNote (XRechnung UBL, Peppol BIS). The lines come
   from the VAT breakdown (BG-23, net per rate), which already contains document-level allowances
   and charges. Reverse charge (AE) and intra-community acquisitions (K) are taken over at 0 % with
   a warning; the buyer's own VAT liability is not booked (open tax question, see ROADMAP). XML
   with a DOCTYPE is rejected.
2. **Text layer of a PDF** (`ReceiptTextParser`, a heuristic): gross total, VAT rate (only rates of
   the company's country), date, receipt number, VAT ID. One gross line, marked "guessed".
3. **OCR** of scans and photos through Nextcloud's task processing (`core:image2text:ocr`,
   Nextcloud 33+). This only works when an OCR provider app is installed, for example
   [ocr_paddle](https://docs.nextcloud.com/server/stable/admin_manual/ai/app_ocr_paddle.html)
   (runs locally, needs AppAPI). The task runs in the background; the editor polls for up to two
   minutes. Without a provider the receipt is simply attached without suggestions.

Nothing is booked automatically: the editor fills only empty fields, the user checks and saves.

**Bulk import** (`ExpenseImportService`): "Upload receipts" and drag and drop store the files in the
user's `<receipts folder>/Eingang` and create one draft per file; "Import folder" creates drafts for
the files directly inside a chosen folder. `expenses.source_file_id` remembers the original file, so
a second import of the same folder skips files that already became an expense (booking replaces
`file_id` with the archived copy). Drafts with the same supplier and receipt number as an existing
expense are flagged as possible duplicates. Folder imports and uploads do not run OCR; open the
draft and choose the file again to start it.
