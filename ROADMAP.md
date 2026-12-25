# Roadmap

## Phase 0 – Foundation
- [x] App skeleton (Nextcloud 34–35, PHP 8.2+, Vue 3, Vite)
- [x] Docker dev environment (PHP tooling, Nextcloud 34)
- [x] Money type and EN 16931 VAT breakdown with tests
- [x] Country module interface with AT and DE (VAT rates, small business note, retention)
- [x] CI on GitHub Actions (PHPUnit on SQLite/MySQL/PostgreSQL, lint, Vitest, Mustang, KoSIT)
- [x] Spike: PDF/A-3 from Twig/HTML without mPDF: dompdf + horstoeko, valid in Mustang/veraPDF
- [ ] Spike: horstoeko/zugferd vs. horstoeko/invoicesuite (UBL support)
- [x] Scope PHP dependencies (php-scoper) to avoid conflicts with other apps

## Phase 1 – Invoices
- [x] Migrations, entities and company-scoped mappers for the Phase 1 data model, tested on SQLite, PostgreSQL and MariaDB
- [x] Integration tests on all three databases in CI (official Nextcloud image, `build-tools/ci-integration.sh`)
- [x] Company master data, customers, articles (REST API + UI)
- [x] Company members: add Nextcloud users as owner or member, leave, Nextcloud notification; one archive user per company
- [x] Read-only role (e.g. tax advisor)
- [x] Edit buttons are hidden for read-only users
- [x] Team folder (Group folders app) as archive location: receipts folder path inside a team folder of the archive user (documented; not yet verified with the Group folders app installed)
- [x] VIES check of VAT IDs on request (with the company's VAT ID as requester for a consultation number; result stored on the customer and in the audit log)
- [x] DE: qualified confirmation via BZSt (eVatR REST API) for foreign EU VAT IDs; name, street, postal code and city are compared
- [x] Gapless number ranges, assigned at finalization (tested with parallel requests)
- [x] Finalization service: totals, snapshots, content hash, audit entry in one transaction
- [x] Immutability guard: reject updates to finalized documents outside allowed status changes
- [x] Mandatory field check before finalization (seller address, tax ID, buyer; XRechnung extras)
- [x] Country-specific extra checks (AT: buyer VAT ID above EUR 10,000 gross for domestic B2B supplies)
- [x] Quotes, invoices, correction documents (editor, preview, finalize, quote -> invoice, invoice -> credit note)
- [x] Reverse charge / intra-EU supplies / exports (VAT categories AE, K, G) with the required notes
- [x] Hash-chained audit log with verification
- [x] Anchor latest audit hash outside the database (daily file in `Audit/<year>/`, `occ faktura:audit:verify`)
- [x] Separate archive folders when one user holds the archive of several companies (new companies get `Faktura/<company name>`; existing ones keep their folder)
- [x] PDF with mandatory fields AT/DE, ZUGFeRD (EN 16931), XRechnung 3 (CII); validated with Mustang (veraPDF + Schematron)
- [x] REST endpoint and UI button for export/download
- [x] Mustang validation (veraPDF, EN 16931 and XRechnung Schematron) of the generated samples in CI
- [x] KoSIT validator in CI in addition (official XRechnung validator configuration, all XML samples accepted)
- [x] Small business schemes AT (§ 6 Abs. 1 Z 27 UStG) and DE (§ 19 UStG): note on the invoice, turnover display, finalization blocked when an invoice would cross the limit or last year's turnover was above it
- [x] Sending by e-mail (archived files, editable text, audit entry)
- [x] Recurring invoices (template + schedule, background job, draft / finalize / send, text placeholders)
- [x] Payments per invoice (manual entry; credit notes settle the corrected invoice), payment status
- [x] Dunning: overdue list, configurable levels (waiting days, fee, deadline, text), optional interest, archived PDF letter, e-mail with invoice attached
- [x] Automatic dunning (docs/dunning.md): per company off / propose for approval / send automatically, up to a chosen level, daily from a chosen hour; never for direct debit, blocked invoices or customers without e-mail; held back without mail server or with stale bank sync
- [x] Invoice design settings: 3 layouts, accent colour, logo, footer line, live preview
- [x] New default layout "Klar" and option "Akzent": DIN 5008 letterhead with name or logo, payment box with EPC QR code, four footer columns, embedded Lato font, page numbers, draft watermark; settings for font, tagline, QR code, fold marks
- [x] Settings "Numbers and texts": pattern and start of the number ranges, default payment terms, validity of quotes, default texts for documents and e-mails
- [x] Copy invoices and quotes, new customers directly in the document, quotes with "Valid until"
- [x] Order confirmations and delivery notes, from a quote or on their own, invoice from both
- [x] Down payment and final invoices (type code 386, ebInterface `InvoiceForAdvancePayment`), VAT on payment, deduction per VAT rate
- [x] Cash discount: default per company, PDF, e-invoices (XRechnung `#SKONTO#`), payments, bank matching, VAT return and booking export
- [x] CSV import of customers and articles with column mapping and dry run
- [ ] Several invoices for one order (partial deliveries): remaining quantities
- [x] Custom Twig templates (sandboxed) for advanced users: extend the base template, checked on save and in the preview

## Phase 2 – Expenses, cash-basis accounting, travel expenses
- [x] Expense receipts: draft, receipt file from Nextcloud Files, booking (number `AB-YYYY-NNNN`, archived copy under `Belege/<year>`, content hash, audit entry), reversal
- [x] Categories mapped to Beilage E 1a Kennzahlen (AT) and Anlage EÜR labels (DE); private share and non-deductible input tax per line
- [x] Yearly cash-basis summary: income from payments (split by the invoice's VAT ratio), expenses by payment date, CSV export
- [x] Business trips: Kilometergeld / Tagesgeld (AT) and mileage / Verpflegungsmehraufwand (DE) from the country module, added as travel lines to an expense (own receipt)
- [x] Advance VAT return figures: AT U 30 (UVA) and DE UStVA per month or quarter, accrual or cash basis (company setting), with the day since when the method counts
- [x] VAT for the whole year as help for the annual return (AT U 1, DE USt 2 A), less the recorded payments to the tax office
- [x] Incoming e-invoices: ZUGFeRD/Factur-X PDF, XRechnung CII and UBL are read when the receipt file is chosen; the editor fills empty fields and takes the lines from the VAT breakdown
- [x] Suggestions from the PDF text layer and OCR (Nextcloud task processing, needs an OCR provider app); receipt import from a folder, upload and drag and drop, duplicate hint
- [x] Receipt inbox (docs/expense-inbox.md): IMAP mailboxes and folders in Nextcloud Files are checked in the background; rules (sender, recipient, subject, file name, exclusions, regular expressions), file types, intervals, mark read / flag / move mails, move imported files; password encrypted with ICrypto; no duplicates (per mail attachment and by content); history, notifications, `occ faktura:inbox:check`
- [ ] Receipt inbox follow-ups: OAuth login for Gmail / Microsoft 365 (only app passwords now), invoices sent as download links instead of attachments, one draft per mail when a mail carries PDF and XML of the same invoice, default category per rule, IMAP IDLE (push) instead of polling
- [x] Fixed costs (docs/fixed-costs.md): recurring expense templates, drafts on each due date, receipts from the inbox attached and booked at once when the amount fits, bank debits assigned, portal reminders from info mails, contract end / notice period reminders, suggestions from recurring payments, missing-receipt reminder before the VAT return
- [ ] Fixed-cost follow-ups: assign an open bank debit to a fixed-cost expense by hand, MCP tools for fixed costs
- [x] Entertainment counts only with its deductible share (AT 50 %, DE 70 %) in the cash-basis summary, hint in the expense editor
- [ ] OCR during bulk import (background job)
- [x] Better reading of plain PDFs (supplier from the footer, values before labels), learning per supplier, optional AI reading (Nextcloud Assistant or Claude API)
- [ ] AI reading (experimental): verify the direct Claude API connection with a real API key, try more local models (llm2) and extend the test receipts
- [x] Fixed costs without an invoice per period: the contract or a standing invoice is the receipt of every period (docs/fixed-costs.md)
- [x] Supplier invoices booked before they are paid: payment recorded later, cash discount, list of what is still to pay; AT with cash-basis VAT: input tax only once paid (§ 12 Abs. 1 Z 1 lit. a UStG)
- [x] Regular payments around the turn of the year: the cash-basis summary asks in which year they count (AT § 19 EStG: year in which it was due, DE § 11 EStG: year it is for)
- [x] Asset register (Bookkeeping → Fixed assets): linear, declining balance and immediate write-off by the country rules, taken over from booked receipts; depreciation replaces the receipt in the cash-basis summary
- [x] Warnings before figures are wrong: purchases missing in the asset register, expense drafts of the period, changes of past years' depreciation; Austrian limits for cars (8 years, EUR 40,000, no declining balance with CO₂ emissions)
- [x] Private share of an asset by year; AT warning when it becomes private property
- [x] Disposal of assets: sold, taken for private use, scrapped or destroyed, with proceeds and book value in their own form fields; AT KZ 9134 for declining balance; additions and disposals in the register
- [x] Austria: investment allowance (§ 11 EStG) and basic profit allowance (§ 10 EStG) below the profit of the summary and the year-end report
- [x] Germany: depreciation of electric vehicles with 75 % in the first year (§ 7 Abs. 2a EStG)
- [x] Year-end report as PDF: values per field of the Beilage E 1a / Anlage EÜR, expenses by category, asset register, small-business turnover, single entries
- [x] Cash book (docs/cash-book.md): automatic entries from cash payments and expenses, cash income with VAT, purchases, private and bank transfers, corrections and reversals with reason, cash count, daily cash report, own receipts, CSV, monthly closing with carry-over and PDF, DATEV/RZL export, MCP tools
- [ ] Cash book follow-ups: several cash boxes
- [x] VAT payments to and refunds from the tax office: counted in the Anlage EÜR (DE), for information with the net method (AT)
- [ ] VAT payments: take them over from the bank import, include them in the DATEV/RZL booking export
- [ ] Manual income entries (e.g. interest), depreciation in the DATEV/RZL booking export
## Phase 3 – Payments (CSV, CAMT.053, PayPal, SEPA pain.008)
- [x] CAMT.052/053/054 parser
- [x] Generic CSV import with column mapping, PayPal CSV import
- [x] Matching engine with confidence score and manual confirmation
- [x] SEPA mandates (migration) and pain.008 generator, XSD-validated
- [x] Persist imported transactions and payments (duplicate check via fingerprint), update document status
- [x] UI: upload, column mapping editor, review/confirm screen
- [x] Mapping presets for common AT/DE banks with automatic detection (George, ELBA, BAWAG, Sparkasse, VR, Deutsche Bank, Postbank, Commerzbank, DKB, ING, N26, comdirect)
- [ ] Presets for Bank Austria and Volksbank AT: need a CSV or CAMT sample file (contributions welcome; PDF statements are out of scope); old Fiducia/VR layout with S/H column
- [x] Several bank accounts per company: assigned by the IBAN in CAMT files or chosen on upload, one CSV mapping and an optional G/L account (booking export) per account
- [x] Bank account per manual payment and per direct debit run (creditor account of the pain.008 file; default: the account with the IBAN on the invoices)
- [x] Translate import warnings
- [x] UI for SEPA mandates and creating a direct debit file (view "Direct debits": mandates, collection of open invoices, file history with download, cancel and "book as paid")
- [x] Collection date checked against the TARGET2 calendar (weekends, 1 Jan, Good Friday, Easter Monday, 1 May, 25/26 Dec), at least one business day ahead
- [x] Pre-notification on the invoice for customers with a usable mandate: PDF text, ZUGFeRD/XRechnung payment means 59 (BT-89/90/91), ebInterface SEPADirectDebit; the announced date is never undercut by a direct debit file
- [x] Per-invoice choice between direct debit and transfer (default: direct debit when a usable mandate exists)
- [x] Return debits (R-transactions) from the bank statement: recognised by EndToEndId (or in the text for CSV), booked as a negative payment so the invoice is open and can be collected again; undo restores it
- [x] Mandate amendments for a new debtor IBAN (AmdmntInd with original IBAN for the same bank, SMNDA for another bank), reported once with the next collection
- [x] Return debits: reason codes (MD06, AM04, …) shown in the bank view and the file history, the return fee becomes a draft expense
- [x] Import preview (new / already imported / possibly imported in another format) before anything is booked
- [x] Amendments of mandate reference or creditor ID (pain.008 OrgnlMndtId / OrgnlCdtrSchmeId)
- [x] Revoke suggestion for final return reasons (MD01, AC04, AC06, AG01, MD07)
- [ ] Amendment of the creditor name (OrgnlCdtrSchmeId/Nm)
- [x] ZIP archives with several CAMT files (common in AT online banking); overlapping statements are taken once
- [x] Automatic bank sync via PSD2 (Enable Banking, provider interface `BankSyncProvider` for more): daily background fetch, "Fetch now", account assignment, consent expiry reminders, strict automatic booking (AutoBookPolicy) with a daily summary notification (docs/bank-sync.md)
- [ ] Bank sync: more providers (e.g. GoCardless Bank Account Data, FinTS directly), occ command, verification with N26 and Austrian banks (needs an Enable Banking production application)
## Phase 4 – Exports (BMD, RZL, DATEV), ebInterface, Peppol
- [x] Booking export for the tax advisor: DATEV Buchungsstapel (EXTF 7.0, DE) and RZL booking import (AT), per month, quarter or year, with editable SKR03/SKR04/EKR default accounts (see docs/accounting-export.md)
- [ ] BMD booking import (AT): needs the BMD import specification
- [x] Personal debtor accounts per customer (optional, numbers assigned on the first export)
- [ ] Customer master data export (DATEV Debitoren/Kreditoren, RZL Personenkonten); needs the format specifications
- [x] Creditor accounts for suppliers (optional, recognised by VAT ID or name, numbers assigned on the first export and editable)
- [x] Receipt images in the DATEV export: ZIP with booking file (Beleglink) and receipt archive (document.xml 5.0) for DATEV Belegtransfer
- [ ] DATEV receipt images: verify the import with Belegtransfer / DATEV Unternehmen online
- [x] ebInterface 6.1 export (AT) for finalized invoices and credit notes, validated against the official XSD (see docs/ebinterface.md)
- [x] ebInterface: supplier number (Lieferantennummer) and order position numbers for e-rechnung.gv.at
- [ ] ebInterface: test upload to e-rechnung.gv.at (CreditMemo with positive amounts), check with an official validator
- [ ] ebInterface 7.0 (EN 16931 syntax binding) once published
- [x] Peppol evaluation: no own access point; UBL export first, sending through a third-party access point once there is demand (see docs/peppol.md)
- [x] UBL export: Peppol BIS Billing 3.0 and XRechnung UBL, Peppol ID for company and customers, KoSIT validation in CI
- [ ] Sending through a Peppol access point provider (pluggable transport, delivery status on the document); once there is demand
- [ ] Receiving Peppol invoices through the same provider into the expense import
- [ ] UBL: order reference (BT-13) and order line references (BT-132) from the ebInterface fields

## Backup
- [x] Backup export per company (docs/backup.md): ZIP with all tables as JSON and CSV, all referenced files, manifest with SHA-256; by hand, as download or on a schedule (daily/weekly/monthly) into a Files folder with retention; check of stored backups; `occ faktura:backup:run|verify`; MCP group "backup"
- [x] Restore a backup as a new company (UI and `occ faktura:backup:restore`): new ids, files re-uploaded, finalized documents keep number and content hash, audit chain verifies (original ids kept for restored entries), recurring invoices paused and inbox sources off
- [ ] Backup target outside Nextcloud (e.g. WebDAV/S3/SFTP) or encrypted ZIP, if needed

## AI assistants (MCP)
- [x] MCP server in the app (Streamable HTTP, protocol 2024-11-05 to 2026-07-28) with tools for all areas, Nextcloud app password as login, off until an admin enables it, tool groups switchable by admins (default: read and drafts only), see docs/mcp.md
- [ ] OAuth login for clients that do not support static headers (claude.ai custom connectors): needs protected resource metadata, authorization server metadata and dynamic client registration or client ID metadata documents; Nextcloud's oauth2 app offers none of these (and no PKCE), so either an OIDC provider app or a small authorization layer in Faktura
- [ ] Tool groups per user or per company (today only instance-wide)
- [ ] Resources/prompts (e.g. "monthly closing" prompt) if clients make use of them

## Release
- [x] Release tarball with install and update test (Nextcloud 34/35), GitHub releases from version tags (0.3.0 first beta)
- [ ] Nextcloud App Store: register the app, signing certificate, signed releases uploaded by the workflow
- [ ] Nextcloud 36 once available

## Open tax / legal questions
- Down payments: VAT is due when the payment arrives (AT § 19 Abs. 2 Z 1 lit. a UStG, DE § 13 Abs. 1 Nr. 1 lit. a S. 4 UStG), also with accrual taxation. Domestic reverse charge counts when paid, too (AT KZ 021: guide U 1a no. 3; DE field 60: § 13b Abs. 4 S. 2 UStG). DE fields 41, 21, 43 and 45 show the total with the final invoice (§ 18b UStG, guide to the UStVA 2026, lines 19, 22 and 35; field 45: its general part asks for down payments only for taxable turnover), with cash-basis VAT the rest as well. So does AT KZ 017 (Art. 67 of the VAT Directive, Art. 21 Abs. 7 and 11 UStG). Open: AT exports (KZ 011) count when they are paid, unless the user chooses another month; the guide U 1a no. 1 has received down payments in KZ 000 together with exempt turnover, but does not name exports. Also open: with cash-basis VAT, invoices without a down payment still count in DE field 43 when they are paid. DE field 48 and AT KZ 020 have no down payments: Faktura writes no exempt invoices apart from those of small businesses. The booking export books all down payments when they are paid, so a VAT return made by the accounting program from it can show other months. The hint about records added after the accounting export does not look at late payments of down payments.
- Down payments in the booking export are booked as revenue when they are paid. There is no account for payments received on account (e.g. SKR03 1718, SKR04 3272), which matters for double-entry bookkeeping but not for the cash basis.
- Down payment invoices state no service date; e-invoice formats that need one get the issue date.
- Cash discount in the booking export is booked against the revenue account of the rate, not on an account of its own (e.g. SKR03 8736, SKR04 4736).
- Bank sync (Enable Banking): without a contract an application runs in "restricted mode" (only own linked accounts). Enable Banking describes that mode as for evaluation and "individual non-commercial use"; whether a business account of a sole trader / small business may be used that way is unclear. Check the terms ("Restriction of Use") or ask Enable Banking; a paid contract is available on request.
- Incoming reverse charge / intra-community acquisitions (VAT category AE or K on a received e-invoice): the expense is taken over with 0 % and a warning. The buyer's own VAT liability and the matching input tax (AT KZ 057/066 or 070/065, DE Kz 46/47, 89/93, 61/67) are not booked yet; needs a decision how to record them.
- Small businesses: the advance VAT return (UVA / UStVA) is hidden from the navigation unless "Show advance VAT return for small businesses" is turned on. Assumption: a small business only has to file when VAT is owed anyway, e.g. as recipient of EU services (reverse charge, AT § 19 Abs. 1 UStG, DE § 13b UStG), domestic reverse charge (construction) or intra-Community acquisitions above the acquisition threshold (AT EUR 11,000, DE EUR 12,500). Whether the tax office can still request returns from an AT small business, and whether a zero return is ever needed, is not confirmed. Showing the entry automatically needs reverse-charge purchases to be recorded first (see above).
- AT/ebInterface: does e-rechnung.gv.at accept `CreditMemo` with positive amounts for corrections; when to use `CancelledOriginalDocument` (see docs/ebinterface.md).
- AT: invoices without service date: may the date of supply be implied as the invoice date (§ 11 Abs. 1 Z 4 UStG)? Currently no `Delivery` element is exported.
- AT: 0 % rate for photovoltaic systems (2024/2025) not modelled; verify whether still relevant for invoices issued now.
- DE: retention for invoices was shortened to 8 years by BEG IV; Faktura keeps 10 years as the safe default. To be confirmed.
- Change of the VAT method: the day of the supply decides, or of the invoice if that is earlier. AT to accrual: unpaid amounts in the first period (§ 17 Abs. 4 UStG); to cash basis: earlier invoices are not taxed again (UStR 2000 Rz 2480). DE: earlier invoices keep their method (§ 20 S. 3 UStG, UStAE 13.6 Abs. 3). The hint about records added after an accounting export does not see payments from before the change that are entered later. Corrections of input tax when a small business starts to charge VAT (AT § 12 Abs. 10, 11, DE § 15a UStG) are not calculated.
- Small business limits: AT EUR 55,000 gross with 10 % tolerance (EUR 60,500) until the end of the year (UStR 2000 Rz 996), counted by the date of supply (Rz 995). DE previous year EUR 25,000 / current year EUR 100,000, in the founding year EUR 25,000, counted when received (UStAE 19.1, 19.2). Faktura does not know turnover from elsewhere and does not recognize what does not count (sale of assets, services taxable abroad, some exempt turnover), so the user can overrule a block. DE: an open invoice that is paid after the limit of EUR 100,000 was crossed becomes taxable as well (UStAE 19.7 Abs. 1); Faktura does not point that out yet.
- Wording of the small business notes (AT/DE) is common practice, not verbatim law; to be reviewed.
- E-invoice for small businesses without VAT ID: EN 16931 (BR-CO-26) needs a seller identifier, so the tax number is also written as BT-29. Accepted by the validators; confirm that recipients handle it.
- Buyer VAT ID is printed whenever stored. AT requires it on invoices above EUR 10,000 gross (§ 11 Abs. 1 Z 2 UStG); checked before finalization when Austrian VAT is charged to a business customer. Not checked: invoices in other currencies; whether "business" customers without UID (e.g. associations) are exempt.
- Reverse charge, intra-Community supply and export notes (AT/DE) are short standard wordings, not verbatim law; to be reviewed. The same "reverse_charge" rate covers EU services (B2B) and domestic reverse charge (e.g. construction); a separate note per case may be needed.
- Not yet checked: that the customer is in another EU country for K/AE, that the customer is outside the EU for G, the recapitulative statement (ZM). A VIES check exists but is not required before finalizing K/AE invoices; whether it should be (or warn when older than a period) is open. Proof of export / transport documents are the user's responsibility.
- Dunning fees ("Mahnspesen") and interest are not subject to VAT (damages, not consideration). Whether they may be charged and how much depends on the contract and the law: AT § 1333 ABGB (costs must be reasonable; B2B flat EUR 40 under § 458 UGB), interest § 1000 ABGB (4 %) / § 456 UGB (B2B, 9.2 points above base rate); DE § 288 BGB (5 / 9 points above base rate, B2B flat EUR 40). Fees default to 0 and no interest; the user enters the rate. To be reviewed; base rates change every six months.
- Interest is calculated on the open amount from the due date to the reminder date (simple interest, 365 days). Whether interest should start later (e.g. 30 days after receipt, § 286 Abs. 3 BGB for consumers) is left to the user.
- Automatic dunning (docs/dunning.md) sends the configured fees and interest to every customer alike. Open: AT consumers – reminder fees only if agreed and in reasonable proportion (§ 1333 Abs. 2 ABGB), the EUR 40 flat fee (§ 458 UGB) and 9.2 % interest only towards businesses; DE consumers – default starts with the first reminder or 30 days after receipt only if the invoice says so (§ 286 Abs. 3 BGB), so the cost of the first reminder is usually not recoverable; EUR 40 flat fee only B2B (§ 288 Abs. 5 BGB). Therefore automatic reminders (and approved proposals) charge fees and interest only to business customers; manual reminders use the settings as they are. Open: whether consumers may be charged at all when the contract allows it.
- Automatic dunning sends by e-mail only. An e-mail is no proof of receipt; before court action or debt collection a final reminder by registered letter may be advisable. Whether the last level should always stay manual (setting "Automatically up to") is left to the user.
- Automatic dunning runs on every day incl. weekends and public holidays and does not know about agreed payment plans other than "Do not remind automatically". Whether to skip weekends/holidays (AT/DE calendars) is open. Reminders do not interrupt the limitation period (AT § 1486 ABGB, DE § 195 BGB: three years).
- Cash-basis summary (Phase 2): AT uses the net method, DE the gross method of the Anlage EÜR (VAT received as income, input tax as expense). VAT payments to and refunds from the tax office are recorded by hand and count when paid; for the last returns of a year paid in January the user chooses the year (§ 11 EStG, guide to the Anlage EÜR 2026, line 59), because Faktura does not know the due date. No official source was found on the special prepayment (Sondervorauszahlung); it counts when paid. AT small businesses: KZ 9230 for VAT owed as recipient follows from the gross method in the guide E 2, no source names this case; that a payment due and paid in January counts in the new year follows from EStR 2000 Rz 4632, which does not mention VAT. Income is booked when the payment is recorded; payments are split into net and VAT in the ratio of the invoice. Credit-note refunds reduce income.
- Travel allowances (Phase 2): AT Tagesgeld EUR 30 per 24 h (EUR 26.40 before 2025), above 3 h 1/12 per started hour, Kilometergeld EUR 0.50 (0.42 before 2025); DE EUR 14 (> 8 h, arrival/departure day) / EUR 28 (full day), EUR 0.30/km. Not modelled: AT minimum distance/duration rules for self-employed, Nächtigungsgeld, foreign rates, DE meal deductions and three-month limit. Rates to be reviewed every year.
- VAT return (Phase 2): output VAT by issue date (accrual; AT strictly by the month of supply / invoice, § 19 Abs. 2 UStG) or by payment (cash basis; DE 41 and 21 always by issue date, § 18b UStG; AT 017 always by issue date, Art. 21 Abs. 11 UStG, UStR 2000 Rz 4226), input tax by receipt date; AT with cash-basis VAT only once the invoice is paid as well (§ 12 Abs. 1 Z 1 lit. a UStG 1994, UStR 2000 Rz 1819; change of the method: Rz 2481), for expenses booked since this was built. Not modelled: AT companies that deduct by receipt date all the same (turnover above EUR 2 m in the previous year, utilities under § 17 Abs. 1 second sentence, § 215 Abs. 4 BAO); DE from 2028 on invoices of suppliers with cash-basis VAT, whose input tax then counts only when paid (JStG 2024). Field mapping: AT 022/029/006/124, 017 (K), 011 (G), 021 only for domestic reverse charge, EU services not in the U 30; DE 81/86, 41 (K), 43 (G), 60 (domestic § 13b), 21 (EU services), 45 (reverse charge outside the EU). § 18b UStG assigns field 21 to the period in which the service was performed; Faktura uses the invoice date. Not covered: acquisitions (igE), § 13b as recipient, Eigenverbrauch, corrections of earlier periods, ZM. To be reviewed.
- Unpaid supplier invoices: no part payments, and no cash discount on cash payments and assets (the cost of the asset would have to change).
- Payments around the turn of the year: only expenses. Regularly recurring income (e.g. rent received, maintenance contracts) follows the same rules but still counts when it is paid. The booking export keeps the payment date, so the year chosen has to be told to whoever imports it. AT: the 15 days follow the tax office's guidelines (EStR 2000 Rz 4631), court decisions speak of about 10.
- Entertainment ("Bewirtung"): the cash-basis summary counts AT 50 % (§ 20 Abs. 1 Z 3 EStG, business partners, mainly advertising purpose) and DE 70 % (§ 4 Abs. 5 Satz 1 Nr. 2 EStG) of the business share as expense; the input tax stays fully deductible. DE: established (§ 15 Abs. 1a UStG, BFH). AT: sources differ on whether the input tax of a 50 % meal is fully deductible (WKO: yes; others tie it to the 50 %); Faktura deducts it in full; open. Not modelled: AT pure representation (0 %) and entertainment as part of the service (100 %), DE entertaining only employees (100 %); users choose another category or a private share for those. The DATEV/RZL booking export still books the full amount to the entertainment account (the non-deductible part is usually a separate account, e.g. SKR03 4654); to be added if needed.
- Asset register: AT low-value limit EUR 1,000 (§ 13 EStG, since 2023), half-year rule (§ 7 Abs. 2 EStG), declining balance max 30 % for assets acquired since 1 July 2020 (§ 7 Abs. 1a EStG); DE EUR 800 net (§ 6 Abs. 2 EStG), first year by months, declining balance only for movable assets acquired in 2020–2022 (25 %), April–December 2024 (20 %) and July 2025 – December 2027 (30 %, "Investitionssofortprogramm"). Used assets and cars with CO₂ emissions are refused for AT declining balance; the other exclusions (buildings, most intangible assets, fossil energy) are only named in a hint. AT cars: minimum life 8 years (used cars: the rest, by half years, rounded up to whole years), recognized cost EUR 40,000 incl. VAT and NoVA, or EUR 33,333.33 net when the VAT of an electric car was deducted; used cars up to five years old in the ratio of the original new price. The reduction of interest and comprehensive insurance of expensive cars is left to the user; sale proceeds are reduced. Year of the disposal: AT full year when used more than six months in it, else half; DE by months including the month of the disposal; the book value left counts in full, also with a private share. VAT on assets taken for private use is not calculated. Not checked: AT buildings and the like, DE pool (Sammelposten EUR 250–1,000, § 6 Abs. 2a EStG), DE optional immediate write-off of digital assets (BMF 2021/2022, 1 year useful life: possible with life 1). Whether the rounding (whole cents per year, rest in the last year) matches what the tax office expects is not verified. Rates and periods to be reviewed when the law changes.
- Expense category mapping to E 1a Kennzahlen and Anlage EÜR lines (which change every year) to be reviewed by a tax advisor; low-value assets (GWG) are mapped to depreciation.
- Invoices with a service period produce an empty delivery element in the XML (warning PEPPOL-EN16931-R008, not an error).
- Peppol UBL: without a buyer reference from the customer, BT-10 is filled with the contact person, the customer number or the customer name, because Peppol requires BT-10 or an order reference (PEPPOL-EN16931-R003). Check that recipients accept this.
- Peppol UBL: when no Peppol ID is stored, the endpoint is derived from the VAT ID (AT 9915, DE 9930, BE 9925, NL 9944, FR 9957, LU 9938). Whether the recipient is registered under that ID can only be checked in the Peppol directory; sending is not implemented yet.
- EU ViDA (e-invoicing and digital reporting for intra-Community supplies, expected from July 2030): timeline and the Austrian implementation are not yet confirmed; track the final rules.
- Booking export: default first creditor accounts (DATEV 70001, RZL 33001) follow common practice; check against the numbering the client's books already use. With creditor accounts, expenses are booked by receipt date and payments by payment date, while the EÜR / E/A summary in Faktura stays on cash basis; whether DATEV/RZL treat the open items as intended for cash-basis clients is not verified.
- Cash book: default accounts for private deposits, cash in transit, cash surplus and shortage (SKR03 1890/1360/2709/2309, SKR04 2180/1460/4839/6969, EKR 9600/2880/4880/7890) are a suggestion, to be agreed with the tax advisor; the use for § 146 AO / GoBD and § 131 BAO to be reviewed.
- Booking export (Phase 4): the default accounts of SKR03, SKR04 and EKR are a suggestion and have to be agreed with the tax advisor. DATEV BU-Schlüssel are only set for input tax on expense lines (default 9 for 19 %, 8 for 7 %); revenue accounts are expected to be automatic accounts. The DATEV specification shows the BU field as four digits, common usage is one digit: to be confirmed with a DATEV import. RZL VAT codes (USt-Code 1/2, special codes 14/22/13, open item clearing 99) follow the RZL import manual; private shares are written without VAT key. Services to businesses outside the EU (EKR 4195) are written without VAT key too: the right RZL key is open. The EKR account 0600 for fixed assets is a suggestion; charts differ (e.g. 0620 for office machines and IT). Both formats have not been verified with a real import yet.

- SEPA: verify against the current EPC SDD rulebook: pre-notification 14 days default, D-1 for all sequence types, start of the 36-month expiry for never-used mandates (Faktura counts from signature).
- SEPA: which return reasons suggest revoking the mandate (MD01, AC04, AC06, AG01, MD07) is a choice made in Faktura; MS02/MS03/SL01 may also mean the debtor blocked direct debits. A new creditor identifier is reported for all active mandates already presented; check with the bank whether a change of the legal entity needs new mandates instead.
- SEPA mandate amendment to another bank (SMNDA): the next collection keeps the sequence type of the mandate (RCUR). Since the EPC rulebook 2016 FRST is no longer required after SMNDA; confirm with the creditor bank. Same bank is detected by BIC or the national bank code (AT/DE only).
- SEPA: whether AT banks (STUZZA) still accept pain.008.001.02; .08 is the default, .02 can be chosen per file.
- SEPA: invoices of a new (FRST) or one-off mandate are combined into one collection per file; check whether banks accept several FRST transactions of one mandate instead.
- SEPA: "today" for lead times uses the Europe/Vienna calendar day for both AT and DE. The pre-notification text (amount, date, masked IBAN, mandate reference, creditor ID) follows common practice; to be checked against the bank's or EPC wording. Structured debtor address/BIC requirements for non-EEA debtors.
- Backup export and tax audits: DE data access by data carrier (GoBD Z3) usually expects the GDPdU "Beschreibungsstandard" (CSV plus index.xml describing tables and columns); the backup's CSV/JSON are documented in docs/backup.md but have no index.xml. AT (BAO § 131 Abs. 3, § 132) asks for data to be readable and provided on request, without a fixed format. Whether an index.xml export is worth adding is open.
- PayPal: column names of the activity export change without notice; only German and English exports are recognised.

## Design notes
- ebInterface credit notes use DocumentType `CreditMemo` with positive amounts and reference the corrected invoice via `RelatedDocument`, not `CancelledOriginalDocument` (open: separate storno flow). Missing VAT ids are written as `ATU00000000`, reduced rates as TaxCategoryCode `AA`.
- Corrections/cancellations are credit notes exported as UNTDID 1001 type 381 with positive amounts and a BG-3 reference to the original invoice; the PDF is titled "Stornorechnung" / "Rechnungskorrektur", never "Gutschrift" (self-billing in AT/DE VAT law). Negative totals are rejected at finalization. Open: whether XRechnung recipients need type 384.
- Credit notes show amounts with a minus sign on the PDF (unit price, line amount, totals, VAT); the XML stays type 381 with positive amounts.
