# Architecture

## Principles

- **Multi-tenant from day one:** every business table has `company_id`. The UI
  shows a single company per user for now.
- **Country modules:** everything country-specific (VAT rates, small business
  notes, retention periods, later mileage, per diems, tax form codes, export
  formats) lives behind `OCA\Faktura\Country\CountryModule`. The core never
  contains country constants.
- **Immutability:** finalized invoices are changed only through cancellation /
  correction documents (BAO § 131, GoBD). Numbers are gapless, assigned at
  finalization. Every change is written to a hash-chained audit log.
- **Money:** amounts are `BIGINT` minor units (cents). Quantities, unit
  prices and percentages are `BIGINT` scaled by 10^6 (columns with suffix
  `_e6`, see `ScaledDecimal`), because SQLite stores `DECIMAL` as a float and
  silently loses precision. Calculations use brick/math. Never floats.
- **Rounding:** line nets are rounded to cents, then VAT is calculated once per
  category and rate on the sum (EN 16931, BR-CO-17). Rounding is commercial
  (half away from zero).

## Phase 1 data model

Migration: `lib/Migration/Version000100Date20261209190000.php`.

All tables are prefixed `faktura_`.

| Table | Purpose |
|---|---|
| `companies` | Company master data, country, VAT id, small business flag, bank details, receipts folder |
| `company_users` | Which Nextcloud user may access which company, with role |
| `customers` | Customer number, B2B/B2C/public sector, address, VAT id, buyer reference / Leitweg-ID, payment terms |
| `articles` | Name, unit (UN/ECE Rec 20), unit price (`_e6`), VAT rate key |
| `vehicles` | Licence plate (once per company), name; expense lines keep a copy of the plate |
| `number_ranges` | Per document type and year: pattern (e.g. `RE-{YYYY}-{NNNN}`), first and next value. The first value of invoices, corrections and expenses can be set only until a number was assigned |
| `documents` | Quotes, order confirmations, delivery notes, invoices and correction documents (`type`), `source_document_id` (made from), `prepayment` (down payment invoice), cash discount, `written_off` (uncollectible), status, number, customer and company snapshots (JSON) frozen at finalization, totals in cents, `referenced_document_id`, `content_hash`, file ids of PDF and XML |
| `document_lines` | Position, quantity, unit, unit price, discount, VAT category and rate (all `_e6`), net amount in cents |
| `document_taxes` | VAT breakdown per category and rate |
| `audit_log` | Who, when, what, payload, hash of the previous entry |

One `documents` table for all types keeps totals, rounding and rendering in a
single code path. Type-specific status transitions are enforced by a state
machine in the service layer.

All mappers of business tables extend `CompanyScopedMapper`, which only offers
lookups together with a `company_id`.

## Finalization, numbering and audit log

Before finalizing, the editor asks `GET …/documents/{id}/check`. It reports missing
data as an error, and in `dateNotes` what is unusual about the date: in the
future, in another year, or before an issued document of the same number range.
The dialog asks about it; finalizing itself does not refuse such dates, so
recurring invoices and automations are not held up. `hints` are facts shown in
the same dialog: a cash discount taken on the corrected invoice.

`DocumentFinalizer::finalize()` runs in a single transaction:

1. lock the company row, then re-read and re-validate (customer, lines, VAT
   category/rate, small business, credit note reference and total),
2. recalculate line nets and the VAT breakdown,
3. freeze company and customer data as JSON snapshots,
4. take the next number from `NumberRangeService`,
5. compute the SHA-256 content hash,
6. append an audit entry,
7. for a credit note: update the payment status of the corrected invoice.

Everything that checks a document before writing it (saving and deleting drafts,
quote status, payments, reminders, export, sending) takes the same lock first,
`AuditLogService::lock()`. It is not held while files are written or mail is sent.

Storing the files of a document and writing a backup happen one at a time with
`LockService` (table `faktura_locks`). Its locks end a minute after a crash (15
minutes for a backup) instead of an hour like those of Nextcloud's
`ILockingProvider`. A process that is stuck for longer loses its lock, so the
export checks under `AuditLogService::lock()` that no other request has stored
the files before it links its own. If it fails, it deletes the files it stored
only while it still has the lock, because another request may be using them.

Reading a document returns a `revision`, a short hash of its stored header and
lines. Update, delete and finalize accept it optionally and answer 409 with the
code `changed` if the stored document is no longer in that state. Repeating the
finalize request with the revision of the draft works (to retry a failed export).
Expenses have one as well, for update, delete and book. Saving over what the
receipt recognition filled in by itself is no conflict. Nor is saving the same
content once more, of a document or an expense: when the answer to a save got
lost, the editors send it again before anything new (`draftSaver` in `src/api.js`).

Numbers are gapless because the counter increment happens inside that
transaction: the UPDATE locks the range row (PostgreSQL, MariaDB) or the
database (SQLite) until commit, and a rollback also undoes the increment.
Tested with 8 parallel processes. SQLite cannot write concurrently; parallel
requests there fail with "database is locked" but never create gaps.

Default patterns: invoices `RE-{YYYY}-{NNNN}`, credit notes
`RK-{YYYY}-{NNNN}`, quotes `AN-{YYYY}-{NNNN}`. A year token means one counter
per year.

The audit log is a hash chain per company
(`hash = sha256(prev_hash + "\n" + canonical JSON)`); `AuditLogService::verify()`
reports the first entry whose hash or predecessor does not match.

## Audit anchoring

The hash chain shows changed or deleted entries, but not a chain that was
rewritten completely by someone with database access. `AuditAnchorJob` (daily)
therefore writes the id and hash of the latest entry to
`<archive>/Audit/<year>/audit-<date>-<id>.json`. These files live outside the
database, are synced to the clients and versioned by Nextcloud.
`occ faktura:audit:verify` checks the chain and compares every anchor file
with the database. If the archive cannot be reached, for example because its
user was deleted, the chain is still checked and the command reports the
missing comparison as an error.

## PDF and e-invoice export

```
Document (final) --InvoiceDataFactory--> InvoiceData (plain values)
  InvoiceData --CiiXmlBuilder-->      CII XML (ZUGFeRD EN 16931 / XRechnung 3)
  InvoiceData --InvoicePdfRenderer--> HTML (Twig) --> PDF (dompdf)
  PDF + XML   --EInvoiceRenderer-->   PDF/A-3 with factur-x.xml (horstoeko)
  DocumentExportService --> files in Nextcloud + pdf_file_id/xml_file_id + audit "export"
```

- Only frozen data is used: snapshots, stored lines and VAT groups. The VAT
  exemption text is stored per VAT group at finalization.
- Everything under `lib/EInvoice` is free of Nextcloud dependencies and unit
  tested; generated samples land in `build/samples/` for manual validation:
  `docker run --rm -v ~/tools:/m:ro -v $PWD:/in:ro eclipse-temurin:21-jre sh /in/build-tools/validate-samples.sh /m/Mustang-CLI.jar`
  (CI does the same after the unit tests).
- The XML is XSD-checked before anything is stored. Nextcloud disables
  libxml's external entity loader; during horstoeko calls we allow only files
  inside the bundled horstoeko package.
- The PDF/A-3 is deterministic (same data, same bytes), so a re-export can be
  compared with the SHA-256 recorded in the audit log.
- XRechnung is produced in addition for customers of kind `public` (Leitweg-ID
  as buyer reference). Templates receive pre-formatted strings only.
- Files go to `<company receipts folder or "Faktura">/Rechnungen/<year>/` in
  the exporting user's files; existing files are never overwritten.

## Third-party libraries

Nextcloud core and other apps ship their own copies of popular libraries
(Nextcloud 34 bundles brick/math 0.12). To avoid version clashes, all runtime
dependencies are prefixed with `OCA\Faktura\Vendor\` by php-scoper and written
to `vendor-scoped/` with their original layout plus a classmap autoloader
(`composer scope`, runs automatically after install/update). App code always
imports the prefixed names. `vendor/` is development-only and never loaded at
runtime.

php-scoper cannot see class names built from strings. `scoper.inc.php`
contains patchers for the known cases (Twig's generated code, dompdf frame
decorators, php-font-lib, horstoeko entity names and its jms/serializer YAML
mappings). The end-to-end check is generating a ZUGFeRD PDF/A-3 with the
scoped libraries and validating it with Mustang.

## Nextcloud concepts used

- `appinfo/info.xml`: app manifest read by Nextcloud and the App Store.
- `lib/AppInfo/Application.php` (`IBootstrap`): registers services in the
  dependency injection container.
- Controllers declare routes with PHP attributes (`#[FrontpageRoute]`,
  `#[ApiRoute]`).
- Only the public `OCP\` API is used, never internal `OC\` classes.

## Invoice design and e-mail

- Layouts are Twig templates in `templates/pdf/` (`invoice-<layout>.html.twig`)
  extending `_base.html.twig`. Values arrive pre-formatted; templates contain
  layout only. Design values are validated twice (DesignService on input,
  InvoicePdfRenderer before rendering): colours must be `#rrggbb`, the logo
  a PNG/JPEG data URI, unknown layouts fall back to `classic`.
- The name of the VAT ID ("UID", "USt-IdNr.") comes from the country module of
  the company (`getVatIdLabel()`, `InvoicePdfRenderer::texts()`).
- `tests/Unit/EInvoice/PdfLayoutTest.php` reads the finished PDF of every
  layout back: margins, page breaks, wrapping. Run it after layout changes.
- Settings are stored as JSON in `faktura_companies.pdf_design`; the logo is
  copied into the app data folder (`IAppData`, `logos/company-<id>`) so all
  members can render with it. Changing the design never touches issued
  invoices: their archived PDF is kept.
- E-mails go through Nextcloud's `IMailer`. Finalized documents are sent with
  the archived files; recipients, subject and attachment hashes are written to
  the audit log, `sent_at`/`sent_to` on the document show the last sending.

## Recurring invoices

- A schedule (`faktura_recurring`) points to a template: a document with
  status `template`, edited in the normal editor but never finalized and not
  shown in the document lists.
- `RecurringInvoiceJob` (hourly `TimedJob`) calls `RecurringService::runDue()`.
  Creating the draft and advancing `next_date` happen in one transaction, so a
  period is never billed twice; missed periods are caught up (at most 12 per run).
- Month based schedules keep the start day where possible (31 Jan → 28 Feb →
  31 Mar). The invoice is issued on the day it is created; the service period
  is the schedule period. `{month}`, `{quarter}`, `{year}` and `{period}` in
  title, texts and items are filled in.
- Mode `finalize`/`send` finalizes, archives and e-mails as the user who last
  saved the schedule. Errors leave the invoice as it is and are shown on the
  schedule until the invoice is issued and sent. The draft is stored together
  with a mark, so an invoice that was cut off (server restart) is reported by
  the next run instead of being sent a second time. If that user is no longer a member, the schedule is paused.

## Payments and dunning

- `faktura_payments` holds payments in cents, with an optional
  `transaction_fingerprint` for imported bank transactions (Phase 3).
  `PaymentService::record()` is the single entry point for manual and imported
  payments; it recalculates `documents.paid_total` and `payment_status`
  (`open`, `partial`, `paid`) in the same transaction. Finalized credit notes
  that reference an invoice count as paid on that invoice; the credit note
  itself stays open only for the part the customer has paid too much.
- Payments are mutable bookkeeping data, not part of the immutable invoice:
  adding or deleting one is recorded in the audit log, the invoice itself is
  never touched.
- Cash discount: a payment that leaves at most the agreed discount open can be
  recorded "with discount". The rest is stored as a second payment with the
  method `discount`, so the invoice is paid without a change to it. It is no
  income: the VAT return and the booking export reduce turnover and VAT in the
  ratio of the invoice's VAT rates on the day of the payment.
- Paid beyond the invoice: what was paid by mistake is turnover at the rates of
  the invoice until it is paid back (DE UStAE 10.1 Abs. 3 S. 6, AT UStR Rz 651),
  with both VAT methods. Reminder fees and default interest are damages without
  VAT: what the reminders had asked for on the day of the payment, or
  `documents.paid_charges` if the user has entered it. `PaidTaxes` calculates
  both (`surplusRows()` where the VAT goes by the invoice, `rows()` where it
  goes by the payment). `documents.overpaid` stores the surplus for lists and
  the bank matching. A refund is a negative payment on the invoice.
  `documents.overpaid_kept` is what the user keeps: up to it, lists and overview
  no longer mark the invoice. The figures do not change.
- Uncollectible invoices (`PaymentService::writeOff()`): what is still open is
  written off with a payment entry of the method `write_off`, with day and
  reason. Like a cash discount it is no money: where the VAT goes by the
  invoice, turnover and VAT go down on that day (AT § 16 Abs. 3 Z 1, DE § 17
  Abs. 2 Nr. 1 UStG); with cash-basis VAT and for small businesses nothing
  changes. If the customer pays after all, a negative entry linked by
  `discount_of` to the payment brings turnover and VAT back on the day of the
  payment, and a returned payment takes them off again. The invoice counts as
  paid, so it is neither reminded nor collected, but the bank view still
  matches payments with it (`OpenItems::claim()`). `documents.written_off`
  stores what is left of the loss. Down payment invoices cannot be written
  off: their VAT is only due when they are paid. German forms have a field for
  the reduced tax base in addition (`writeOffField`: Kz 50, yearly Kz 650).
- Set-off (`PaymentService::offset()`): a surplus settles another open invoice
  of the same customer with two payments of the method `offset` on the same day,
  negative on the overpaid invoice and positive on the other one, linked by
  `offset_of`. All reports treat them as money paid back and paid again, so they
  cancel out except for different VAT rates. The day is that of the declaration
  to the customer (DE UStAE 13.6). Deleting one deletes both.
- Credit notes for paid invoices, where the VAT goes by the invoice: in Germany
  they lower turnover and VAT when the money is paid back
  (`CountryModule::correctsVatWhenRefunded()`, `PaidTaxes::correctionRows()`),
  in Austria on the date of the credit note, as no official source says
  otherwise. What was still open is lowered with the credit note in both.
  Exception: final invoices that report their down payments with them
  (`DownPaymentPeriods::countsWhenRefunded()`).
- `ChangedFigures` compares the calculation of release 0.12.0
  (`PaidTaxesUntil012`) with the current one for periods that were over before
  the update, whose time a migration stored for each company (after a restore: the time of an older backup), and names the invoices in the
  reports. Both can go once nobody updates from 0.12.0 any more.
- Down payments (`DownPayments`): a down payment invoice is an invoice with
  `prepayment`, whose lines are a share of the order per VAT rate. Its VAT
  belongs to the period of the payment. Exceptions (`DownPaymentPeriods`,
  `CountryModule::getDownPaymentTiming()`): reported in full with the final
  invoice (DE fields 41, 21, 43 and 45; AT KZ 017 and services to other EU
  countries, which are only listed). For AT KZ 011 no official source names the
  month: the payment counts, unless the user chooses another month in the VAT
  return (`documents.vat_month`). The final invoice takes off paid down
  payments with negative lines (`deducts_document_id`), one per VAT rate, and
  can only be finalized if each is deducted in full and only once. Order
  confirmations, delivery notes and quotes are "papers": no tax, no archive
  duty of their own, status draft/sent instead of finalized.
- Dunning settings live in `companies.dunning_settings` (JSON: up to five
  levels, an optional interest rate, the limit for small rests and the
  automatic run). Level 1 is due a number of days after
  the due date, later levels a number of days after the previous reminder; the
  last level can be repeated.
- A reminder (`faktura_dunnings`) stores level, open amount, fee, interest and
  a snapshot of everything printed. The PDF is rendered from that snapshot with
  the company's layout (`dunning.html.twig` extends the invoice layout) and
  archived once; fees and interest are damages and carry no VAT.

## Members and the file archive

- `faktura_company_users` links Nextcloud users to companies with the role
  `owner` (settings, design, dunning settings, members), `member` (customers,
  articles, documents, payments, reminders) or `viewer` (read only).
  `CompanyAccess` checks every call: `requireMember` for reads,
  `requireEditor` for changes, `requireOwner` for settings.
- Archived PDFs and XML are written to the files of one user per company,
  `companies.archive_user_id` (the creator, changeable by owners). This keeps
  the archive in one place no matter who finalizes; owners can share the folder
  with members or the tax advisor in Nextcloud. The archive user must stay an
  owner and cannot leave until the archive is handed over.
- Team folders (Group folders app): the receipts folder is a path in the
  archive user's files, so it can point into a team folder mounted there
  (e.g. `Buchhaltung/Faktura`). All members of the team folder's group then
  see the archive; Nextcloud's permissions/ACL of the team folder decide who
  may change or delete files, so give members read-only access there.
  This setup has not been verified with the Group folders app installed yet.
- When a Nextcloud user is deleted (`UserDeletedEvent`), their memberships are
  removed. Nextcloud deletes their files too, so before deleting the archive
  user, hand the archive over and move the files
  (`occ files:transfer-ownership`). Nextcloud puts them into a folder
  "Transferred from …": move the invoice folder out of it to its usual place,
  otherwise `occ faktura:audit:verify` does not find the older anchor files.
- New members get a Nextcloud notification (`Notification\Notifier`).
## Payments (Phase 3 building blocks)

Pure services without database access; persistence and UI follow later.

**Import** (`lib/Payment/Import`) turns every source into a list of
`BankTransaction` (positive amount = money in, negative = money out):

- `CamtParser`: ISO 20022 camt.052/053/054, versions .001.02 to .001.13.
  Only booked entries; batch bookings with per-transaction amounts are split
  so each part can be matched. DOCTYPEs are rejected (XXE).
- `CsvStatementParser` + `CsvColumnMapping`: any bank CSV. The mapping
  (columns by header name or index, separators, date format, encoding, lines
  to skip) is stored per bank account as JSON. Unreadable rows are skipped
  with a warning that names the line.
- `PayPalCsvParser`: PayPal activity export in German or English. Gross is
  the transaction amount, the fee is kept separately.

`BankTransaction::fingerprint()` is meant for duplicate detection when
overlapping periods are imported.

**Matching** (`lib/Payment/Matching/PaymentMatcher`) scores each open item
(invoice for incoming, correction document for outgoing money) by document
number in the remittance text (tolerant to separators), exact or partial
amount, known IBAN and name similarity, and also proposes one transfer for
several invoices when their numbers appear and the amounts add up. The best
proposal is booked automatically only at >= 80 points, without partial or
over-payment and with a clear lead over the next proposal; everything else
needs confirmation by the user.

**Persistence and UI** (`BankImportService`, `BankController`, view "Bank"):
every imported transaction is stored once per company in
`faktura_bank_entries` (unique fingerprint; identical transactions within one
file get a running number). Certain matches are booked immediately through
`PaymentService::record()` with the fingerprint, so payments from imports and
manual payments share one code path and audit trail. Open entries get fresh
proposals on every read, because open amounts change. Undoing a booked entry
deletes its payments through `PaymentService::delete()`. Payer IBANs of booked
entries and active SEPA mandates are fed back into matching. CSV mappings are
stored per company (`companies.bank_csv_mapping`); an unknown CSV answers
409 `mapping_required` with the first rows so the UI can show the mapping
dialog.

**Direct debits** (`SepaMandateService`, `DirectDebitService`, `SepaController`,
view "Direct debits"): mandates live in `faktura_sepa_mandates`; a used
mandate keeps reference, IBAN and signature date. A run picks open EUR
invoices whose customer has a usable mandate, builds a pain.008 file with
`Pain008Generator` and stores it in `faktura_sepa_runs` (XML included) with
one `faktura_sepa_run_items` row per invoice. Creating the file advances the
mandates (sequence state, last use); each item keeps the previous state so a
file that never reached the bank can be cancelled. Invoices of a FRST or
one-off mandate are combined into one collection, recurring ones get one
collection each (EndToEndId = invoice number). Payments are booked by the
statement import (the remittance text carries the invoice number) or with
"book as paid" for banks that only show the file total. It books the invoices
whose collection day has come; the run stays open until all are booked
(`booked_on` of the item).

At finalization, `DirectDebitTerms` freezes the mandate, creditor ID and
collection date (due date moved to the next TARGET2 business day) into the
customer snapshot as `sepa_direct_debit`; PDF, CII (payment means 59) and
ebInterface (`SEPADirectDebit`) read it from there. A run collects each
transaction on the later of the file date and that announced date, so one
file can contain several dates (`faktura_sepa_run_items.collection_date`).

Import preview: every upload first runs as a dry run (`BankImportService::preview()`,
the whole import inside a transaction that is rolled back), so the user sees
per transaction whether it is new, already imported (same bank reference or
fingerprint, with a running number for identical transactions in one file)
or possibly imported before in another format: same bank account, booking
day and amount and the same counterparty IBAN (or name), each stored entry
explaining at most one transaction. Possible duplicates are left out unless
the user ticks them (`skip` on the real import; without `skip`, as from the
API, they are left out and reported).

Return debits: an outgoing statement entry whose EndToEndId (or text) names
a collected item and covers its amount is booked on import as a negative
`direct_debit` payment with the entry's fingerprint, and the item gets
`returned_on`, which releases the invoice for a new file. Undoing the entry
deletes the payment and clears `returned_on`. By the text alone it is booked
only with a return keyword or reason code and a fee up to 50 EUR; otherwise the
open entry offers it (`returnOf`, `bookReturnDebit()`). Statements are processed
oldest first, so that the credit comes before its return.

The ISO reason code (`RtrInf/Rsn/Cd` in CAMT, otherwise a known code such as
MD06 in the text) is stored on the entry and the returned item. The return
fee (entry amount above the collected amount, or the CAMT `Chrgs`) becomes a
draft expense in category "fees" with 0 % VAT (bank charges are exempt
financial services), linked by `faktura_bank_entries.fee_expense_id`; the
user checks and books it. Undoing the entry deletes the draft; once the
expense is booked, the undo is refused until the expense is reversed. For final reasons (MD01, AC04, AC06, AG01, MD07) the
booked list offers to revoke the still active mandate.

Mandate amendments: when the IBAN, the reference of a used mandate or the
company's creditor identifier changes, the values the banks know are kept in
`amended_from_iban/_bic`, `amended_from_reference` and
`amended_from_creditor_id` (mandate and run item). The next file reports them
in `AmdmntInfDtls` (OrgnlDbtrAcct or SMNDA, OrgnlMndtId, OrgnlCdtrSchmeId)
and clears them; cancelling the file restores them.
