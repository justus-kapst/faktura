# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Fixed
- Austria, VAT return: if credit notes and discounts are higher than the turnover of a field without VAT, for example KZ 016 of a small business, the field was missing. It is now shown with 0, as the tax office asks for, with a note that names the amount.
- Restoring a backup of version 0.12 or earlier: the reports now also name the past periods whose figures are calculated in another way since 0.13. Until now they only did so after an update.
- Germany, company settings: when you enter the day on which the small business limit was exceeded, the note now says that drafts for earlier supplies are recalculated with VAT as well.
- Expenses paid in part are no longer called "not paid yet".
- List of expenses: the last column is no longer cut off in windows of medium width.

## [0.13.0] - 2026-12-26

**Please note when updating**
- **Germany, VAT payments:** if you have entered VAT payments to the tax office as expenses, please reverse those expenses and record the payments under "VAT return" instead. Otherwise they count twice.
- **VAT return, down payments:** some down payments without VAT are now reported in full with the final invoice: in Germany for supplies and services to businesses in other EU countries, for exports, and for services to businesses outside the EU, in Austria for supplies to other EU countries. If you have issued such down payment invoices, compare the VAT returns with what you filed.
- **Austria, cars in the asset register:** cars entered so far keep their depreciation, because Faktura does not know which assets are cars. Please open them and choose the kind of asset, so that the limits for cars apply.
- **Assets sold or scrapped:** their book value is no longer depreciation but has a line of its own, and it counts in full even if the asset was used privately in part. Summaries of years with such an asset can therefore change. Please open these assets and enter how they left the business and the sale price.
- **Credit notes on invoices with a cash discount:** the VAT return, the cash-basis summary and the accounting export can show other figures than before, also for past periods. Without cash-basis VAT these are turnover and VAT in the month of the credit note, if it covers the whole invoice (or nearly), or if the invoice has several VAT rates. With cash-basis VAT it is the month of the refund or of the credit note. The update names the invoices in the Nextcloud log, and the VAT return, the cash-basis summary and the accounting export show a note in every past period that changed. If there are any, please compare the periods with what you filed and tell your tax advisor. If you paid back the full amount of such a credit note, as Faktura asked for until now, the customer got the cash discount as well: 23.80 too much for an invoice of 1,190.00 paid with 1,166.20.
- **Germany, credit notes for invoices already paid:** without cash-basis VAT, turnover and VAT are now lowered in the month in which the money is paid back, no longer in the month of the credit note. Past periods can therefore change, and the VAT return names the invoices there. Please record every refund as a payment on the credit note, also if you set it off against another invoice, otherwise the credit note does not count. Nothing changes for Austria, for cash-basis VAT (except supplies and services to businesses in other EU countries) and for invoices that were still open.
- **Invoices that were paid too much:** the surplus is now turnover with VAT, in the period it was paid, until it is paid back. Past periods can therefore change, and the VAT return and the cash-basis summary name the invoices there. If you have paid a surplus back already, please record the refund on the invoice, with the day of the refund. Reminder fees and interest that a reminder of Faktura asked for stay without VAT. If a customer paid other fees or interest with an invoice, say so on the invoice.
- **Austria, cash-basis VAT (Ist-Besteuerung):** input tax now counts only once the supplier's invoice is paid (§ 12 Abs. 1 Z 1 lit. a UStG), no longer by receipt date. This applies to expenses booked from this version on; those booked before keep their month. If your turnover of the previous year was above EUR 2,000,000, you may deduct by receipt date all the same: enter these years in the company settings.
- **Small businesses:** if last year's turnover was above the limit (Austria EUR 55,000, Germany EUR 25,000), Faktura no longer finalizes invoices without VAT for supplies of this year, and recurring invoices stay drafts. If part of that turnover does not count, for example the sale of an asset, confirm it on the invoice.
- **Changed between VAT on invoices and VAT on payments, or stopped being a small business earlier?** The new setting still counts for all years, as before. Enter since when it counts in the company settings, so that earlier years are calculated with the setting of their time.
- **Austria, small businesses:** the advance VAT return now shows your turnover in KZ 016 and KZ 000. The VAT stays the same.
- **Germany, small businesses:** turnover now counts when it is paid. If you started your business this year, please enter the day under "Company settings", because EUR 25,000 is the limit in the first year.

### Added
- Germany, small businesses: payments received without VAT after the limit of the year was exceeded are named on the overview and in the VAT return, because they are taxed, also for supplies made before (UStAE 19.7 Abs. 1).
- VAT return: when you change between small business and VAT, the input tax of assets bought before is corrected, asset by asset (Austria KZ 063, § 12 Abs. 10 and 11 UStG; Germany Kz 64, in the annual return Kz 357 and 359, § 15a UStG). What Faktura cannot calculate is named: goods in stock, buildings, and in Austria a change within a year. For assets entered by hand there is a new field "VAT on the purchase invoice".
- Company settings: a change of "Small business" or of "VAT on payments received" has a first day. When "Small business" is turned off, Faktura suggests the day the limit was exceeded (Austria: the supply, Germany: the payment) and asks for it if it cannot know. Earlier periods stay as they were, and every amount is taxed once: invoices from before the change keep their method. In Austria, what is unpaid when you change to VAT on invoices counts in the first period after the change (§ 17 Abs. 4 UStG), and the VAT return lists these invoices; in Germany they still count when they are paid (§ 20 S. 3 UStG).
- Small businesses: a warning on the overview when the turnover comes close to or above a limit. Until now it was only in the list of invoices and the cash book.
- Germany, small businesses: "Start of the business" in the company settings, for the limit of EUR 25,000 in the first year (UStAE 19.1 Abs. 3).
- Cash-basis summary, year-end report and expenses: purchases of the category "Depreciation" that are not in the asset register are named, because they count in full at once. One click takes them over into the register.
- Cash-basis summary, year-end report and VAT return show how many expense drafts of the period are not booked yet and therefore missing.
- Asset register, Austria: cars have a useful life of at least 8 years, at most EUR 40,000 of the cost count, and declining balance is refused for cars with CO₂ emissions and for used assets. For used cars the first registration and, up to five years, the original new price are taken into account.
- Asset register: before a change alters the depreciation of past years, Faktura shows the years with the old and new amounts and asks.
- Asset register: enter whether an asset was sold, taken for private use, scrapped or destroyed, and the sale price. The book value and the proceeds then appear in the right fields of the tax form (Austria: KZ 9210 and 9060, Germany: "Restbuchwerte der ausgeschiedenen Anlagegüter" and "Veräußerung oder Entnahme von Anlagevermögen"). In its last year an asset still has its regular depreciation. Faktura warns if something is missing.
- Asset register: columns for additions and disposals of the year.
- Asset register: the private share can change from a later year on, for example 20 % in the first year and 35 % from the second. Earlier years keep their figures. In Austria, Faktura points out when an asset becomes private property because at least half of its use is private.
- Germany: electric vehicles bought from July 2025 to December 2027 can be written off with 75 % of the cost in the first year, then 10, 5, 5, 3 and 2 % (§ 7 Abs. 2a EStG).
- Austria: investment allowance (§ 11 EStG) in the asset register. The cash-basis summary and the year-end report show it with its form field, name new assets where it is still undecided, and add it back when an asset leaves within four years. Assets used privately for more than half get none.
- Austria: the cash-basis summary and the year-end report show the basic profit allowance (§ 10 EStG, KZ 9221) and the profit after allowances.
- VAT return: "Whole year" shows the figures for the annual return with the field numbers of the form (Austria U 1, Germany USt 2 A), and what is still to pay after the recorded payments to the tax office. Austria: reductions of what was taxed in earlier years go into KZ 090, as the guide to the form asks for. The MCP tool `get_vat_report` takes the period "year".
- VAT payments to the tax office and refunds can be recorded below the VAT return. In Germany they count in the cash-basis summary and the year-end report (Anlage EÜR, Kz 186 and 141), so the profit is complete. For the last return of a year paid in January, Faktura asks in which year it counts (ten-day rule, § 11 EStG). In Austria they only count for small businesses (KZ 9230 and 9090); with the net method they do not change the profit.
- Company data, reminder settings and invoice design: Faktura asks before unsaved input is lost, as in the other forms.
- VAT return: down payments are listed that are reported later with their final invoice. For exports from Austria (KZ 011) no official source names the month: they count when they are paid, and you can choose another month.
- Payments: a question appears before a payment is recorded whose date is in the future, more than a year ago or more than 90 days before the date of the document. Before, a payment on 24.12.2062 was simply stored. Booking an expense asks the same, also when the receipt date is more than a year ago.
- A cash payment or cash expense dated before the start of the cash book: Faktura now says before recording or booking that it gets no entry there, because the opening balance already takes it into account. Before, nothing pointed this out.
- API and MCP: the payments of a document and an expense contain `cashBookStart`, the first day of the cash book.
- VAT return, cash-basis summary and accounting export: a note names the invoices for which this update changed the figures of a past period, so they can be compared with what was filed. The API and MCP return them as `changed`.
- Invoices that were paid too much: the money paid back can be recorded on the invoice, also in cash with an entry in the cash book, and an outgoing transfer can be assigned to the invoice in the bank view. API and MCP: `refund` when recording a payment.
- Invoices: reminder fees and default interest paid with an invoice are shown apart from what was paid too much. Faktura takes what its reminders asked for, and the amount can be changed. MCP: `set_paid_charges`.
- Invoices that were paid too much: the surplus can be set off against another open invoice of the same customer with one click. Turnover, VAT, the cash-basis summary and the accounting export follow, and deleting the set-off undoes it on both invoices. MCP: `set_off_overpayment`.
- VAT return: what was paid too much is listed with its VAT.
- Invoices: "Write off as uncollectible" for an invoice the customer will never pay, for example after insolvency proceedings were opened, with the day and the reason. It is then closed and no longer reminded. With VAT by invoice date, turnover and VAT go down in that month (Austria § 16 (3), Germany § 17 (2) UStG, there also in field 50 of the UStVA and field 650 of the annual return); with cash-basis VAT and for small businesses nothing changes. If the customer pays after all, turnover and VAT come back in the month of the payment, also when the payment comes from the bank import. The accounting export uses accounts for bad debts, which can be changed in its settings. MCP: `write_off_invoice`.
- Invoices that were paid too much: "Keep and no longer show" for a few cents nobody will pay back. The surplus stays turnover, and the invoice is marked again if more is paid too much. MCP: `keep_overpayment`.
- Invoices that were paid too much are marked in the list of invoices, with the amount and a filter of their own, and listed on the overview.
- Cash-basis summary and year-end report: regular payments around the turn of the year, such as rent or insurance, are listed, and you choose the year they count in. In Austria that is the year in which they were due (up to 15 days, § 19 EStG), in Germany the year they are for, if they were due and paid from 22 December to 10 January (§ 11 EStG). Faktura changes nothing by itself: until you choose, the year of the payment counts. The year can also be chosen in the booked expense, and with the MCP tool `set_expense_year`.
- The same for income: payments received around the turn of the year from customers who pay regularly, for example for maintenance or hosting, are listed with the due date of the invoice and the service period, and you choose the year they count in. The VAT return and the accounting export do not change. MCP: `set_payment_year`.
- Fixed costs without an invoice per period, such as rent: the rental contract or a standing invoice can be stored once as receipt for all periods. Each period is then booked on its due date with this receipt, without asking. Faktura says what the document has to contain for the input tax, and asks for a new one when the amount changes.
- Supplier invoices can be booked before they are paid. The payment is added later, also in parts, with a cash discount (also in cash, and for fixed assets, whose cost it lowers) or by assigning the bank transaction, and "To pay" in the expenses and on the overview shows what is still open and when it is due. API and MCP: `unpaid` when booking, `list_unpaid_expenses`, `pay_expense`, `undo_expense_payment`.
- Before a credit note is finalized, Faktura says if the customer has taken a cash discount on the invoice, and how much is to be paid back.
- Expenses have a `revision` in the API, like documents. Sent back when saving, deleting or booking, it prevents overwriting a change somebody else made in the meantime (answer 409 `changed`). Without it everything works as before.
- MCP: `finalize_document` and `book_expense` take an optional `revision`, so only what was looked at before is issued or booked. So do `update_document_draft`, `update_expense`, `delete_draft` and `delete_expense`, so changes made by a person in the meantime are not overwritten or deleted.

### Fixed
- Germany, EÜR: income from the time as a small business is in the line "Betriebseinnahmen als umsatzsteuerlicher Kleinunternehmer", also after the change to VAT. Before, it was among the tax-free income.
- Austria, U 30: turnover of small businesses is in KZ 016. Before, it was listed as not included.
- Cash discount: if a customer has a SEPA mandate, the draft now says that the invoice is collected in full and the discount falls away, also with the payment "Automatic", and it is said again before the invoice is finalized. Before, the discount disappeared without a word.
- Phones: the list of invoices has its own button for a new invoice while the navigation is closed.
- After "Small business" was turned off, older drafts and recurring invoices still showed totals without VAT, although they were invoiced with VAT. They are now recalculated when the setting changes, with the rate of the article or the standard rate, and once with this update. Drafts for supplies made before the first day of the new setting keep the old one, and such supplies can still be invoiced that way later.
- Small businesses: an invoice without VAT could be finalized although the turnover of the year before was above the limit, and recurring invoices went out like that. Both are blocked now. Supplies made before 1 January stay without VAT, by their date of supply.
- Small businesses: Germany counts the turnover received in the year for the limits (§ 19 Abs. 2 UStG), Austria the turnover supplied in the year (UStR 2000 Rz 995). Before, the invoice date decided in both countries.
- Expenses: a click anywhere on the row opens the expense, as in the other lists. Before, only the number did.
- VAT return, down payments: for supplies from Austria to other EU countries (KZ 017) and for services from Germany to businesses outside the EU (field 45) the total is reported with the final invoice, as the EU VAT Directive and the guide to the UStVA 2026 ask for.
- Austria: declining-balance depreciation is reported in KZ 9134 instead of KZ 9130.
- Asset register: assets bought during the year showed their cost as book value on 1 January.
- Asset register and fixed costs: on a laptop screen the last columns were cut off.
- Phones: in the dialog for fixed assets, the lists "Depreciation" and "Kind of asset" no longer stick out.
- Austria: an asset that leaves exactly four years after the purchase still adds its investment allowance back (EStR 2000 Rz 3827).
- VAT return, Germany: the lines for input tax (Kz 66) and the amount payable (Kz 83) are also shown when they are 0.
- VAT return, Germany: down payments for supplies (field 41) and services (field 21) to businesses in other EU countries are reported in full with the final invoice, as the guide to the UStVA 2026 asks for. Before, they were reported with the down payment invoice, which was too early. The same now applies to exports (field 43), which counted when paid.
- RZL export: a cash discount comes before the payment and has the special code 99, as RZL needs it to clear the invoice. Before, the invoice stayed open in RZL.
- RZL export: credit notes and their refunds have an open item number of their own (16 digits, starting with 9). Before, the credit note RK-2026-0001 had the same number as the invoice RE-2026-0001. If a credit note was exported before the update and is refunded afterwards, the tax advisor has to match the two by hand.
- RZL export: when a down payment was paid back with a credit note, revenue and refund had different open item numbers, so both stayed open in RZL. Now they have the same one.
- Cash book: the daily cash report (PDF) no longer shows a difference when money is taken to the bank, or otherwise moved, after the cash count on the same day. Such entries are listed separately, down to the closing balance. An entry that was missing at the count, such as a forgotten receipt, still explains its difference.
- Direct debits: in the list of files, the invoices are shown below each other. After a returned collective debit, their texts covered the total and the status, and the "Download" button was cut off.
- Phones: long headings such as "Anschaffungskosten" wrap instead of covering the value next to them.
- Year-end report (PDF): lines of the tax form with 0.00 are left out. The income line stays if there was no income.
- Vehicles, customers and articles: if all entries are archived, the list says so instead of "No vehicles yet". The same applies to choosing a vehicle for an expense.
- Fixed costs: the reminder for receipts on paper asks to scan and add the receipt. Before, it said that an invoice was ready to be fetched.
- Fixed costs: the help text for the private share is no longer squeezed into a narrow column.
- E-invoices (ZUGFeRD, XRechnung): quantities and unit prices were rounded to two decimal places in the XML, so 0.125 hours were sent as 0.13 and a price of 0.004 as 0.00. Line amounts, totals, VAT and the PDF were right, but a recipient whose software recalculates the lines could refuse the invoice. Now they are sent as entered, and the price after a line discount with up to ten decimal places (UBL invoices had six).
- German interface: messages of the server with a number, a name or details in them, such as "At most 35 characters" or "The e-mail could not be delivered to: …", are translated when input or an action is refused, in the backup check and in the notes at reminders, recurring invoices and fixed costs. Before, they appeared in English. Technical details of a bank or mailbox connection stay in English.
- Dates with a year before 1900 or after 2100 are refused with a message at the field. Before, a mistyped year such as 0026 was accepted through the API and MCP, even in the number of an invoice. Dates that mean "no end", such as 31.12.9999, stay possible for the due date, the validity of a quote and the end of recurring invoices, fixed costs and contracts.
- If the server or the database stops while invoices are finalized or a backup is written, Faktura works again after about a minute, and an interrupted backup can be repeated after 15 minutes. Before, no PDF or e-invoice of the company could be stored and no backup could be made for an hour or longer. Files that were already stored before the interruption are used; in rare cases a second copy with "(2)" in its name remains. Only if the server stops at the very moment a new folder is created (such as the one for a new year), Nextcloud itself still keeps this folder locked for about an hour.
- When a file is in use or still locked, PDF view, downloads, sending, backup, API and MCP say so and that it can be tried again. Before, the browser showed the page "Internal Server Error".
- Many invoices finalized at the same moment wait longer for each other. Before, one of them could end up without its files until it was opened.
- Payment reminders: if the folder is locked when a reminder is issued, the reminder is shown as issued. Before, an error appeared, and trying again was refused because the invoice had already got a reminder that day.
- Invoices: if the files could not be stored when finalizing, the message appears in the language of the user, with a button to try again. Before, it was always in English.
- The first PDFs after a restart: when several are created at once, or the server stops meanwhile, the fonts are always copied completely. Before, a PDF could fail, and the warning "mkdir(): File exists" appeared in the log.
- An invoice credited after the customer had taken a cash discount: only the money received is to be paid back. Before, 1,190.00 were shown although only 1,166.20 had arrived, and with VAT by invoice date the VAT of the discount was deducted twice. Credit notes issued before are corrected with the update.
- VAT return, Germany: a credit note for an invoice that was already paid counted in the month of the credit note. The VAT Application Decree (UStAE 17.1 Abs. 2) asks for the month in which the money is paid back. Credit notes that do not count yet are listed below the VAT return's heading, and the accounting export names them, because the booking keeps the date of the credit note.
- What a customer pays too much by mistake counts as turnover with VAT until it is paid back, in Germany (UStAE 10.1 Abs. 3) and Austria (UStR 2000 Rz 651). Before, it was income without VAT. The accounting export names it with its VAT, because the amount stays open on the customer account.
- Paying back more than was received, or more than was due, no longer gives negative turnover and VAT with cash-basis VAT. Paying back 1,190.00 after receiving 1,166.20 left -20.00 and -3.80 VAT in the return. Now the 23.80 are shown as paid without VAT, and the accounting export names the invoice.
- The list of entries booked or deleted after an accounting export also names earlier payments and cash discounts that change the period because of a credit note.
- Credit notes can no longer exceed their invoice by up to one cent per line. An invoice with 40 lines that was credited in full accepted another credit note of 0.36.
- Cash-basis summary: the single entries (CSV and PDF) contain the input tax of a purchased asset, so they add up to the profit.
- A receipt whose VAT cancels out, e.g. goods for 119.00 and a return of office supplies for 119.00, no longer counts as a receipt without input tax deduction in the cash-basis summary, the accounting export and the asset register.
- Expense drafts: two windows or users no longer overwrite each other's changes without notice. The second one is told that the draft was changed and can load the current version, and only what is shown gets booked.
- Documents: when the connection broke while a draft was saved, Faktura no longer claims at the next save or when deleting the draft that somebody else changed it. Before, what was entered since then was lost.

## [0.12.0] - 2026-12-25

**Please note when updating**
- **Reversed expenses:** a reversal dated before the receipt date of its expense now counts on the receipt date. The VAT return and the accounting export of both months can show other figures than before. If you have such a reversal, compare them with what you filed.
- **Automations and AI assistants (MCP):** `list_documents` returns `{total, documents}` instead of a plain list. Unknown or misspelled fields are refused, `create_customer` needs a `countryCode`, and amounts of expenses, fixed costs and bank assignments with more than two decimal places, such as "1.200", are refused.
- **Automatic reminders:** open rests below 5.00 are no longer reminded if the customer has paid more than that. The limit can be changed under "More settings" in the reminder settings.
- **Recurring invoices and fixed costs:** periods missed during a pause are left out and no longer billed afterwards.

### Added
- API and MCP: recording a payment takes an optional `requestId`. A request that is sent again after a timeout returns the first payment instead of recording it twice.
- MCP: the payments of a document show which ones are in the cash book (to be reversed, not deleted) and whether more was paid than due.
- Notifications when a recurring invoice could not be created, finalized or sent (for example because the customer's address is missing), when a fixed cost could not be processed, and when a receipt could not be imported.
- Bank: if a payment names an invoice that is already paid or corrected, the bank view says so: the payment is recorded already, or the customer has paid twice. This also works for short numbers like "Rechnung 12" of the same customer.
- Payments: a question appears before more than the open amount is recorded, and an invoice shows how much was paid too much. Before, 1,190.00 instead of 119.00 simply counted as paid.
- Direct debits: the day the bank collects each invoice is shown before the file is created and in the list of files. It is later than the chosen day if the invoice announced a later one. Before, only the chosen day was shown.
- Finalizing an invoice or credit note asks if its date is in the future, in another year, or before the date of a document already issued in the same number range. Booking an expense in the app asks if the receipt or payment date is in the future. Nothing is refused, and recurring invoices are not affected.
- Faktura asks before input is lost: when an expense, "Numbers and texts" or a dialog with unsaved input is left by the back button of the browser, a link, a switch of the company, or closing the tab. While it is being saved, Faktura waits for the result first.
- Questions before a draft in the list, a customer, an article, a vehicle or a fixed asset is deleted.

### Changed
- MCP: missing or unknown fields, values that are not allowed and invalid dates are refused with a message that names the field and lists what is allowed. Before, a misspelled field was ignored, so an invoice could get the wrong VAT rate, and a misspelled filter returned all documents or none.
- MCP: `list_documents` returns `{total, documents}` instead of a plain list and can be read in parts with `offset`. Automations that read the list need to be adapted. Before, the list ended after 100 documents without saying so.
- MCP: `update_expense` keeps the lines when none are given.
- Fixed costs: a receipt is booked automatically only if nothing about it is unclear. A foreign currency, another VAT rate, reverse charge, contradicting totals or an unreadable receipt number now leave a draft to check.
- Fixed costs: a credit note and a second copy of a receipt become ordinary drafts and no longer take the place of the next period's invoice.
- Fixed costs: a receipt whose own period already has one, e.g. a corrected invoice, is not booked for the next period without a check.
- Fixed costs: a receipt is attached to a period only if its date is within 25 days of the due date. Before, an invoice from March could be booked for December.
- Recurring invoices and fixed costs: after a pause or a later end, they go on with the first due date from today on; before, the whole pause was billed afterwards. After a change of the frequency or start, they go on with the first day that is not billed yet; before, past periods could be billed twice or left out. If the new frequency would leave a gap, the start date moves to that day. Whenever days are left out, a message says which ones.
- Recurring invoices and fixed costs that were paused because their user had left the company make up for the due periods when somebody else resumes them.
- Recurring invoices: an error stays visible until the invoice is finalized and sent. Before, the next successful period removed it. An invoice that was not completed because the server stopped in between is reported, too.
- Expenses and fixed costs: the list of categories shows every name in full, with the field of the tax form below; before, long names were cut off.
- The year-end report (PDF) opens in a new tab, like the other PDFs, instead of being downloaded.
- Company settings: switching "Small business" or cash-basis VAT shows that this also changes the reports and exports of earlier periods.
- Accounting export: purchases without VAT from abroad or from subcontractors are listed as a warning, because the company may owe the VAT itself (reverse charge). "From abroad" means the country or the VAT ID entered for the supplier; without either Faktura cannot tell. Neither the file nor the VAT return shows this VAT. Before, nothing pointed it out.
- Accounting export and VAT return: a payment that was deleted after the last export of the period is listed. Before, the tax advisor kept a payment that no longer existed in Faktura, and nobody was told.
- Automatic reminders: a rest below 5.00 (cash discount taken too late, rounding, bank fees) is no longer reminded if the customer has paid more than that, except for down payment invoices, which have to be paid in full to be deducted. Before, reminders were sent even for 0.01. The limit can be changed under **More settings** in the reminder settings; 0 reminds every rest.
- Direct debits: "Book as paid" books the invoices the bank has collected by then. Those collected later stay open until the file is booked again. Before, all were booked at once, also with a date in the future. A file that is partly booked this way can no longer be cancelled.
- Reversals dated before the receipt date of the expense count on the receipt date now, in the VAT return and in the accounting export. **If you have such a reversal**, both months show other figures than before: please compare them with the returns you filed and tell your tax advisor.
- A reversed expense says "Reversed" when it is opened, with a link to its reversal, and no longer offers "Reverse". The reversal links back.
- Setting up a company: Germany is preselected when the device is set to the German time zone, otherwise Austria.
- API and MCP: amounts of expenses, fixed costs, fixed assets, reminder fees and bank assignments with more than two decimal places are refused, also "1.200", which was taken as 1.20.

### Fixed
- `occ faktura:audit:verify` checks all companies, also when the Nextcloud user who holds a company's archive was deleted. Before, it stopped there. The hash chain of such a company is checked as well; the command says that its anchor files could not be compared and exits with an error code.
- API: changing a draft invoice or a draft expense without sending its lines no longer deletes the lines. An empty list still does.
- API and MCP: a payment can only be deleted through the invoice it belongs to. Before, the payment of another invoice was deleted when the numbers did not match.
- MCP: `correct_cash_entry` takes the `requestId` that the documentation already described.
- MCP: changing the service date of a draft no longer turns a single day into a period.
- Dates that Faktura sets itself (invoice date, year of a number, reminders, fixed costs and recurring invoices) use the local day. Between midnight and 1 or 2 a.m. the day before was used, on New Year's Day the year before.
- One broken recurring invoice, fixed cost or reminder no longer stops all others.
- Recurring invoices and fixed costs: a later end date continues a schedule that has already ended. Before, nothing happened.
- Two people or programs acting at the same moment no longer create two reminders, invoices or drafts for the same case.
- Fixed costs: the end of a renewed contract no longer moves from the 31st to the 28th, and changing the renewal keeps the end shown.
- If only the PDF or only the e-invoice was deleted from the archive, both were created again. Now only the missing file is.
- An archived PDF, e-invoice or reminder letter that was changed afterwards is no longer sent by e-mail; a message says what to do. Automatic and approved reminders check this before the reminder is issued.
- After the archive was handed to another owner, opening an older invoice created a new PDF instead of showing the archived one, and backups lacked the older files. The original files are found now, also receipts that are still in the files of another member, and the audit log anchors stored before the handover are checked too.
- Two companies using the same invoice folder no longer report each other's audit log anchors as manipulated.
- Invoice editor: on medium-wide screens, the buttons of the customer card were cut off.
- Lists, VAT return, cash-basis summary, accounting export and direct debits: a late answer no longer shows the figures of another year, period or filter, and old error messages disappear.
- Many messages that appeared in English are now in German.
- Accounting export with personal debtor accounts: after restoring a backup, older invoices and payments were booked on the collective account or on the account of another customer. If you have restored a backup, please export the periods since then again and compare them.
- Accounting export: the download buttons led to an error page while the consultant or client number was missing. Now they are disabled and it says that the numbers have to be saved. The backup download is disabled as well while a backup is running.
- Accounting export: the text says whether customers have debtor accounts of their own.
- Bank: a second payment of an invoice that was already paid could be booked automatically on another invoice of the same customer with the same amount. Now it waits for review. The same goes for "Rechnung 12" if only invoice 13 has the amount.
- Bank: importing a statement without anything new is no longer offered as "Import 0 transactions".
- Return debits in the list of payments and the message for settings only owners may change are in German.
- An expense could be reversed on a day before its receipt or payment date, or in the future, which changed the VAT return of a month without that expense. Such dates are refused now, and the dialog only offers possible days.
- An expense with a mistyped receipt date in the future can be reversed today; its reversal counts on that receipt date, too. Before, the input tax of the current month was reduced although it had never been claimed there.
- Cash book: a cash count kept saying "matches the cash book" after a later entry had changed the balance of that day. Now the list shows the current balance next to the result of the count, and closing the month points it out.
- Invoice PDF: the payment box ends at the right margin. Before, it stuck out almost to the edge of the page. As with all changes to the PDF, files that are already archived stay as they are.
- Invoice PDF: the totals always stay in one piece, together with the last item unless that one is very long itself. Before, the total could stand alone on the next page.
- Invoice PDF: the IBAN in the footer is never split over two lines, and a very long word in an item wraps instead of pushing the prices off the page.
- Invoice PDF, reminders and yearly report of German companies say "USt-IdNr." instead of "UID". Austrian ones keep "UID".
- Invoice PDF, layouts "Modern" and "Accent": from the second page on, the table header is no longer hidden under the coloured band or at the edge of the page. In "Accent" long web and e-mail addresses and tax numbers stay inside the header and the margins, and so do long titles such as "Auftragsbestätigung" in the font DejaVu Sans; the page number on the first page is visible, and the phone number is now also shown beside a logo on the right.
- Invoice PDF: a footer text, a long company name or long contact data no longer run into the text above the footer or off the page.
- Drafts: the word "ENTWURF" lies below the text of the preview and no longer covers amounts.
- Reminders: the standard German letters go on in lower case after "Sehr geehrte Damen und Herren,".
- Switching the company: the open draft is saved in its own company first, and every page is loaded anew. A new expense stays with what was typed. Before, settings of one company could be saved in the other, and an expense could end up in the wrong company.
- Expenses: a line with a text or category but without an amount is no longer dropped when saving; the amount is asked for.
- Reminder fee: "1,500" (with German settings) was taken as 1.50. An amount that may mean two things is asked for, as in the other fields.
- Numbers with spaces are only accepted where the spaces separate thousands: "12 50" was taken as 1250.
- Import of articles: prices that all have three decimals, such as "1,125", were taken as thousands with German settings.
- Business trips: kilometres that are no whole number are refused; before, they counted as 0. Fixed costs: a notice period that is no number is refused; before, it was dropped.
- Payments: if the connection breaks while a payment is recorded, Faktura says that it may have been recorded already and loads the list.
- Overview: when a part could not be loaded, it says so instead of "Nothing overdue" or "All assigned".
- Invoice lines: the first click on "+ Line", "+ Discount column" and everything else below the line being edited was lost, because the empty details closed and the button moved away.
- Error messages are scrolled into view when saving, booking or finalizing fails, on invoices, expenses, in the company data and in dialogs. Before, it seemed as if nothing happened, above all on a phone. An invoice line now also says what is wrong with it.
- Fixed assets: a cost of 0 is refused with a message at the field. Before, it ended in a database error.
- Members with read-only access see customers, articles and vehicles without a "Save" button.

## [0.11.0] - 2026-12-24

### Added
- Reminders: before a reminder is created, Faktura asks and offers a preview of the letter. A reminder cannot be deleted; before, a click on "Create reminder" already issued it, even if the e-mail was cancelled.
- Company settings, "Numbers and texts": pattern and next number of invoices, corrections, quotes, expenses and customers, for example when switching from another program. Numbers of invoices, corrections and expenses can only be set until the first one was assigned, so they stay gapless.
- Default payment terms, default validity of quotes, and default texts for invoices, quotes and their e-mails. New documents start with them; an invoice made from a quote gets the texts of invoices.
- Quotes have a date "Valid until", in the PDF, the list and the e-mail. Sent quotes past that date are shown as expired.
- "Copy to a new draft" for invoices and quotes, in the lists and in the document. Dates are not copied.
- New customers can be created directly in an invoice or quote.
- Order confirmations and delivery notes, in the new view "Orders" and from a quote. An invoice can be made from both. Delivery notes show no prices.
- Down payment invoices from a quote or an order confirmation. The final invoice deducts paid down payments per VAT rate and names their VAT, and Faktura says which ones are not deducted and why. The VAT of a down payment is due when it is paid, also with accrual taxation.
- Cash discount (Skonto): percentage and days per invoice, with a default in the company settings. It is printed on the PDF and part of the e-invoices. A payment with the discount deducted closes the invoice, by hand or in the bank matching; turnover, VAT and the booking export are reduced by it.
- Bank: a debit can be recorded as an expense, either a new draft with the data of the bank or one that is already there. Without an earlier receipt of the supplier the draft has 0 % VAT, so no input tax is claimed by accident.
- Import of customers and articles from a CSV file, with column mapping and a check before anything is saved. What is already there is not created twice.
- Expenses: search, and filters for drafts, booked ones and those without a receipt.
- Overview: expenses of the month, profit of the year so far, and expenses next to the turnover in the chart.
- MCP tools: drafts of order confirmations and delivery notes, cash discount on invoices.

### Changed
- Austrian companies: input tax on vehicle costs is no longer preselected as deductible, with a hint on the exceptions (§ 12 Abs. 2 Z 2 lit. b UStG). This applies to expenses, fixed costs and purchases in the cash book, and in the API and MCP tools when `deductible` is not given. Please check vehicle costs that are already recorded.
- "Customers" and "Articles" are in the "Sales" section of the navigation, "Vehicles" under "Bookkeeping".
- Invoice lines: more room for the description.

### Fixed
- VAT ID of the company and of customers: the error message names the expected format, for example 9 digits after DE, instead of only "Invalid VAT ID". Numbers pasted with invisible characters, such as no-break spaces from a PDF, are accepted. German and Austrian numbers with a wrong check digit show a hint, but can be saved (#105).
- Prices and amounts are read as they are typed. "1.250" as unit price of an invoice line or article became EUR 1.25 without a warning, and "1.200,50" was refused. Amounts that may mean two things are asked for.
- Invoices to public authorities outside of Germany could only be finalized with a Leitweg-ID and a phone number of the company. Only German authorities need the XRechnung.
- Quotes no longer show a service date if none was entered.
- Company settings: after saving with missing fields, the view moves to the first of them.
- The counters in the navigation are shown right away, not only after a click on the entry.
- Customers, articles and vehicles: the edit dialog no longer moves the cursor to the first field when you are already typing in another one.
- Austria, advance VAT return: if discounts and credit notes exceed the turnover of a tax rate, the field shows 0 and the VAT goes to KZ 090, as the form requires. Before, Faktura showed a negative tax base.
- Expenses: wrong fields are named in plain words, and the right line is marked if there is one without an amount above it.
- Payments: the suggested amount uses the decimal separator of the language.
- Long customer names no longer push the amounts out of view; the tax column of the advance VAT return is visible again.
- The bars of past months in the overview are easier to see.

## [0.10.0] - 2026-12-24

Thanks to @justus-kapst for most of the work in this release.

### Added
- Documents have a `revision` in the API. Sent back when saving, deleting or finalizing, it prevents overwriting a change somebody else made in the meantime (answer 409 `changed`). Without it everything works as before.
- German companies: invoices above EUR 250 gross are only finalized with name and address of the customer, as the VAT act requires. A PO box goes into the street field; outside of the EU and Switzerland the postal code may be missing. Before, such an invoice could be issued without the address. This also applies to recurring invoices: they stay drafts until the address is complete.
- Austrian companies: the same applies above EUR 400 gross, except for small businesses and for invoices to consumers.
- Drafts: if someone else, or another window, has changed a draft in the meantime, Faktura no longer overwrites those changes. It says so and offers to load the current version.
- Expenses and fixed costs: a hint appears when the VAT rate is not usual in the country of the company, for example 20 % in Germany.
- Expenses: a draft shows a warning if another expense with the same supplier and receipt number exists. Before, a receipt that arrived twice by e-mail gave two drafts without any hint.
- Expenses: receipts that arrive by themselves carry a note in the draft if they are in a foreign currency, a credit note, reverse charge, or name several totals. Before, these warnings were lost.
- Invoices, credit notes and quotes: "Download PDF" next to "Send by e-mail", in the "…" menu of the lists, and "Finalize and download" when finalizing. For documents that are not sent by e-mail from Faktura.

### Changed
- A credit note is only finalized if it has the customer of the invoice and all corrections together do not exceed the total of the invoice. Several partial corrections may differ from it by rounding, at most one cent per line.
- Invoices to public buyers (XRechnung) need the IBAN of the company, unless they are paid by direct debit. Before, a file was created that the receiver rejects.
- An invoice with a total of 0.00 counts as paid at once and never becomes overdue.
- Reminders: an invoice gets at most one reminder a day, and none before it is due. Before, repeating a request issued the next level with its fee.
- Automatic reminders: an invoice is skipped while a bank payment that may belong to it is not assigned yet. The overdue list shows the payment and links to it in the bank view, and a notification says when an invoice is held for this reason.
- Bank: the list "To assign" now shows up to 5000 transactions, before it was 500.

### Fixed
- Finalizing the same draft twice at the same moment (double click, two windows) could use up two invoice numbers. Now it is finalized once.
- A draft from before a change of the "Small business" setting could be finalized with the wrong VAT. Now it has to be saved again first.
- A credit note uses the VAT of the corrected invoice, even if the small business setting or the VAT rate has changed since.
- A credit note for an unpaid invoice stayed open although nothing had to be paid back. Now only the amount to pay back is open. Credit notes issued before this version are updated with the next payment or correction of their invoice.
- When a direct debit file is marked as paid, an invoice that was corrected in the meantime is booked with the full amount that was collected, so the amount to pay back is open on the credit note. If it is returned, only what was really paid is taken back, and a correction that was already paid out is owed again.
- An invoice without a date that is finalized shortly after midnight gets the date of that day, not of the day before.
- Setting a quote dated in another year to sent failed if there was no number range for that year yet.
- Invoice drafts: the line that is wrong is marked, also with an empty line above it. When a draft cannot be saved, it is said why, and the page can be left without saving.
- An invoice without items is reported before finalizing, in plain words.
- A document that cannot be loaded shows a message instead of loading forever.
- New expenses and fixed costs start with the usual VAT rate of the country of the company. German companies got 20 % instead of 19 %. Fixed costs that are already saved keep their rate: please check them once.
- Asset register, Germany: the limit for low-value assets is compared with the price without VAT for small businesses too.
- Expenses: an expense could be reversed twice when two users did it at the same moment. A draft that is changed while it is being booked is no longer booked without a new check.
- Dunning: the day of the last check is shown in local time.
- Receipts: credit notes read by AI now get negative amounts.
- Automatic reminders: a bank connection that fails every day now stops them after two days. Before, only the last attempt counted, so customers who had paid could be reminded.
- Receipt inbox: if the server stops during an import, the receipt is imported at a later check. Before, it was lost and the e-mail was marked as read.
- Receipt inbox: an unreadable e-mail no longer keeps the others waiting, and an e-mail whose attachment failed is not marked or moved. If the mail server refuses an e-mail, it is tried once more at the next check.
- Receipt inbox: files that failed are reported even if the check itself ends with an error.

## [0.9.0] - 2026-12-24

Thanks to @justus-kapst for most of the work in this release.

Note for companies with cash-basis VAT: supplies to other EU countries (and in Germany also services to businesses there) now count in the VAT return by invoice date instead of payment date. Check those that were invoiced before this update and paid after it: they are only listed in the period of the invoice, whose return may already have been filed without them.

### Added
- Cash book: a purchase can name the vehicle it belongs to; the plate appears in the cash book, its CSV and the yearly summary.
- Bank: a returned direct debit that the import did not recognise for certain can be booked with "Book as return debit"; it names the invoice and can be undone. Before, such a debit could only be ignored.
- Bank: booked receipts show the part that is not assigned to any invoice.
- Small business: a warning as soon as the turnover exceeds the limit for the previous year, since VAT is due from the next year on. In Germany this is 25,000 EUR, long before the limit for the current year (100,000 EUR).
- Accounting export and VAT return list entries that are dated in a finished period but were booked after the last accounting export of that period, with number, date and amount.
- Accounting export: own account "Fixed assets" for purchases that are in the asset register (default SKR03 0490, SKR04 0690, EKR 0600). They were booked on the depreciation account before.
- Accounting export: warnings for input tax at a rate without a DATEV tax key, and for invoices that were paid in excess. RZL (Austria): a warning for input tax at a rate that does not exist in Austria.

### Changed
- Questions before deleting, revoking or cancelling something are asked in a dialog of the app instead of a message of the browser. It names what is affected and what happens afterwards; the button is red if something is deleted, revoked or cancelled.
- Bank: a debit that only mentions the number of a collected invoice is booked as a return by itself only if the text says so (word or reason code) and the fee is at most 50 EUR. Before, refunds and supplier payments could reopen a paid invoice.
- Deleting a payment that comes from a bank transaction puts the transaction back to "To assign". Before, it stayed marked as booked and the money was nowhere. A transaction split over several invoices, or a return debit, is undone as a whole in the bank view.
- API and MCP: a statement import without a "skip" list leaves out possible duplicates and reports them.
- A customer with a direct debit mandate is archived instead of deleted, so that the mandate keeps its debtor.
- VAT return: the note that VAT you owe yourself as the customer (reverse charge, goods from other EU countries) is not included is now shown to every company, not only to small businesses.
- Partial payments: the VAT is now calculated so that all payments of an invoice add up exactly to its VAT. A single payment can differ by a cent from what earlier versions showed, also in past periods.

### Fixed
- Overdue invoices: in windows of about 1300 px, the buttons on the right were cut off. "…" menus with a single entry were invisible, there and in the bank view.
- Bank: in statements listed newest first, a direct debit and its return left the invoice marked as paid. Transactions are now processed from the oldest to the newest.
- Bank: if the return of a direct debit is imported before its credit, the credit stays open instead of marking the invoice as paid.
- Bank: two people or programs booking the same transaction at the same moment no longer book it twice.
- Bank: the import preview no longer stores receipt files of fixed costs.
- SEPA mandate: when another customer is chosen, name and account of the first customer no longer stay in the form.
- VAT return with cash-basis VAT and yearly summary: a credit note that was set off against an invoice with several VAT rates left the wrong mix of VAT. The payment now counts with the rates that remain after the credit note.
- Paid more than invoiced: the excess no longer counts as taxable turnover. In the yearly summary it is income without VAT.
- VAT return, Germany: reverse charge services to customers outside the EU are reported in Kz 45 instead of Kz 21, and go to account 8338 / 4338 in the DATEV export. EU services and supplies (Kz 21 and 41) follow the invoice date, also with cash-basis VAT.
- VAT return, Austria: supplies to other EU countries (KZ 017) follow the invoice date, also with cash-basis VAT.
- Accounting export, Austria: reverse charge services to businesses outside the EU go to the account for turnover that is not taxable (EKR 4195) instead of the one for EU services. They have no VAT key in the RZL file, since the right one is still open.
- Accounting export: a discount at another VAT rate than the rest of the invoice was added instead of deducted.
- Accounting export: expenses and invoices keep the VAT treatment they were booked with when the company becomes or stops being a small business.

## [0.8.0] - 2026-12-23

Thanks to @justus-kapst for the cash book, the vehicles and most of the fixes in this release.

Note: the cash book has not been reviewed by a tax advisor, and it does not replace a cash register where one is required. Income without VAT now has its own field in the VAT return and the Anlage EÜR for every company, with or without a cash book: compare the figures if you have already used them for a tax return.

### Added
- Cash book (Payments → Cash book, docs/cash-book.md): opening balance, entries with running balance, months closed one after the other with carry-over and an archived PDF. Cash payments of invoices and expenses paid in cash are entered automatically; cash income without an invoice (with VAT, also split over several rates), purchases, private deposits and withdrawals and transfers from and to the bank by hand, with a photo or file as receipt. The balance can never become negative, entries are only corrected by reversal with a reason, or by "Correct" in one step. Cash count by total or by notes and coins, with the difference left open, booked as difference or as takings of the day. PDFs for the month, the daily cash report (Kassenbericht) and own receipts (Eigenbeleg), CSV of a month or year. Money back for a purchase is recorded as a refund, and each month is added up per category. Entries of other users and automations appear by themselves. Cash income counts in the VAT return, the cash-basis summary and the small business turnover. Entries made by hand are part of the DATEV and RZL export (new accounts: private deposits, cash in transit, cash surplus and shortage), and an MCP tool group "Cash book" (off by default) lists, records, corrects and reverses entries. docs/verfahrensdokumentation-kasse.md is a German template for the process documentation. It is a book, not a cash register (no TSE / RKSV); the start page says so and names the rule of the country.
- "Use the cash book" in the company settings and when creating a company, where it is preselected. For existing companies it is off until an owner turns it on. Turning it off hides the cash book but keeps its entries and their effect on the reports.
- Vehicles (Master data → Vehicles): a list of licence plates. Expenses and fixed costs can name the vehicle a cost belongs to, chosen from the list or added by typing it. The plate appears in the accounting export and in the CSV of the cash-basis summary, and the summary adds up the costs per vehicle, on the screen and in the PDF. New MCP tools for the list.

### Changed
- With a cash book, cash payments can no longer be deleted, only reversed.
- A payment amount such as "1.200" is refused instead of taken as 1.20, since a cash payment in the book cannot be deleted.
- Refunds of a credit note can be recorded at the credit note.
- Income without VAT is shown separately: field 48 (DE) or KZ 020 (AT) in the VAT return, income at the German zero rate (§ 12 Abs. 3 UStG, e.g. photovoltaics) in field 87, and in the Anlage EÜR in the field for tax-free income instead of the one for income subject to VAT. For this, the VAT of a payment is split per rate in the cash-basis summary, rounded as in the VAT return.
- Invoice list: "Open", "Of which overdue" and the filters of the same name count the invoices of all years. The chosen year applies to the rest of the list.
- Bank sync: a partial payment is booked by a number without letters (such as 1001) only if the payer fits too. Before, a customer number could be taken for an invoice.

### Fixed
- Requests that store files at the same moment (e.g. several receipts recorded by an automation) no longer fail with "locked", and two companies with the same archive folder and the same file name can no longer overwrite each other's file.
- An invalid date in a payment or expense gives a message instead of a server error.
- Booking export: return debits (negative payments) and refunds from suppliers (negative expense lines) were exported on the wrong side, as if the money had moved in the usual direction.
- Accounting export to EKR: revenue with 4.9 % VAT has an account of its own.
- Negative lines (discounts) had two minus signs on credit notes, and a negative price in e-invoices, which is not allowed there. The e-invoice now has a negative quantity instead.
- Invoice list: a late answer no longer shows the entries of another year or filter.
- SEPA: "Book as paid" leaves out returned direct debits, and a file with a return can no longer be cancelled.
- SEPA: invoices to be paid by transfer are now refused on the server as well when a direct debit file is created.
- Bank: equal transactions on two own accounts (such as the same monthly fee), or with a placeholder like NONREF as bank reference, were skipped as duplicates. They are now imported.
- CSV import: amounts that do not fit the chosen separators are refused instead of being read 100 times too high; amounts with a currency sign no longer lead to the wrong separators, and two-digit years are refused in a four-digit format.
- Bank sync: if the bank has more transactions than can be fetched, the sync reports an error instead of leaving some out silently.
- Receipts: dates such as "payable by 31.12.2026" are no longer read as amounts, amounts such as 1,234.56 are read correctly, and "total incl. 19 % VAT" is recognised. Foreign currencies, credit notes and several contradicting totals are pointed out.

## [0.7.2] - 2026-12-23

Thanks to @justus-kapst for the fixes in this release.

### Fixed
- Lists, sums and selections are complete: only the latest 200 documents, the first 200 customers and articles and the latest 500 expenses were used, so with more of them the overview showed sums that were too low and customers were missing when writing an invoice.
- An expense that belongs to a fixed asset can only be reversed after the asset was deleted from the register. Before, the depreciation stayed and the full purchase price was taken back on top, so the profit was too high.
- Fixed assets: an invalid date gives a message instead of a server error.
- Cash-basis summary (DE): own social insurance contributions no longer reduce the profit. They are no business expense (Sonderausgaben, § 10 EStG). This also changes the reports of earlier years, where the profit is now higher: compare them if you have already used the figures for a tax return.

## [0.7.1] - 2026-12-23

### Security
- Downloading the e-invoice XML of a document did not check that the user is a member of the company. Any user of the same Nextcloud who may use Faktura could download the XML of finalized invoices and credit notes of other companies (customer, amounts, IBAN). Affects all versions up to 0.7.0.
- Restoring a manipulated backup could set up a receipt inbox folder that reads PDF, XML and image files of another user of the same Nextcloud. Restored receipt inbox sources now always belong to the user who restores the backup. Affects 0.6.0 to 0.7.0.

## [0.7.0] - 2026-12-21

Note: reading receipts with AI is experimental. It was verified with a small local model through the Nextcloud Assistant; the direct connection to the Claude API has not been verified with a real API key yet.

### Added
- Automatic dunning (Company settings → Payment reminders, off by default): once a day Faktura checks which overdue invoices are due for their next reminder. "Propose" lists them under Overdue for approval ("Approve and send", "Approve and send all") with a notification; "Send automatically" issues and e-mails them with the invoice attached and a copy to the company address, followed by a summary notification. Settings: up to which level it runs (e.g. the final reminder stays manual) and from which hour. A reminder is only automatic after the waiting days of its level and the payment deadline of the previous reminder, never for direct-debit invoices, for invoices marked "Do not remind automatically" (new, per invoice under Overdue) or for customers without e-mail address, and the highest level is not repeated. Automatic reminders charge fees and interest only to business customers. Nothing is sent without a mail server or while the bank sync has not fetched for two days. `occ faktura:dunning:run` runs it at once. See docs/dunning.md.
- Fixed costs (Bookkeeping → Fixed costs): recurring expenses such as a phone contract, a mailbox service, rent or software subscriptions, with lines (category, VAT, private share), monthly, quarterly, half-yearly or yearly. A background job creates the expense draft of each period on its due date, marked "Receipt missing". A receipt that arrives through the receipt inbox, a watched folder or an upload is recognised (VAT ID, sender, texts on the invoice) and attached to the waiting draft instead of creating a new one; when the amount fits, the expense is booked at once (on the due date if that is still ahead). A different amount keeps it a draft and sends a notification; with "The amount varies" the invoice's amount is taken and a price change is reported. A debit from the bank sync or bank import is assigned to its expense and sets the payment day. For suppliers whose invoices are in a portal, their info mail in the receipt inbox becomes a reminder with a link to the portal. Contract end, notice period and automatic renewal give reminders 30 and 7 days before the last day to cancel; the overview shows the cost per year. Payments that recur with a similar amount are suggested as fixed costs, and "Set up as fixed cost" in the expense editor takes over an existing expense. Once a month, before the VAT return is due, a notification lists the receipts of past months that are still missing. See docs/fixed-costs.md.
- Reading receipts with AI (Administration settings → Faktura, off by default): plain PDFs, and with Claude also scans and photos, are read by an AI instead of by rules, in the expense editor, for uploads and in the receipt inbox. Either through the Nextcloud Assistant (a local model or e.g. OpenAI through Nextcloud's integration app; in the background) or directly through the Claude API with an own API key (the admin page warns that receipts then leave the server). E-invoices are never sent. Every answer is checked and stays a draft; without a usable answer the rules are used as before. A receipt number that is a date, or lines that do not add up to the total, are taken from the rule-based reading instead (in a test with a small local model, qwen2.5:3b, the AI gave the invoice date as the number and net, VAT and gross as three lines). See docs/expense-inbox.md.
- Learning per supplier: a receipt from a supplier that was entered before (same VAT ID, or the same name without one) gets the name, country, payment method, categories, VAT rates, private shares and deductibility of the supplier's last checked expense (booked, or a draft saved again). With several lines last time, the new total is split in the same proportion, e.g. a phone bill split into phone and internet. E-invoices keep their own name and amounts and only get the category and shares. The editor says where the values come from.

### Changed
- App Store description: reading plain PDFs, learning per supplier and the optional AI reading.

### Fixed
- Receipt inbox on the phone: the "Check now" button of a mailbox or folder card no longer shrinks to one letter per line; the buttons move to their own row below the text when the card is narrow.
- Receipt inbox on the phone: the rule fields of a mailbox ("Sender contains", "Subject contains", …) were squeezed to a few letters; on a narrow screen each field now takes the full width, one below the other, so its label is readable. The field "Not if sender or subject contains" is now called "Exclude", with the explanation below it.
- Reading plain PDF receipts (no e-invoice inside): the supplier is now the company name with a legal form (GmbH, AG, e.U., …) nearest to the supplier's VAT ID, e.g. in the footer, and never the recipient's address block ("Herr …", "Firma …") or the own company. Labels printed after their value ("81654058Rechnungsnummer:", as JasperReports writes them) are understood, a receipt number never takes the date from the next line, the date beside "Rechnungsdatum"/"Datum" wins over other dates, and VAT IDs on recipient lines ("UID des Leistungsempfängers") are skipped. With the right receipt number, the duplicate warning works for such receipts too.

## [0.6.2] - 2026-12-13

### Fixed
- The App Store description listed "Works on the phone" twice.

## [0.6.1] - 2026-12-13

### Added
- Phone layout: on a smartphone (e.g. Safari on an iPhone, also with a larger text size) every list is shown as cards with a label per value, tab bars and buttons wrap instead of cutting their labels with "…", the views use the whole width and nothing scrolls sideways any more. The document editor puts its line fields two per row and the labels above the dates; payments, the overview lists and the expense editor got phone rules of their own. A new browser test project (`mobile`, 390 px) checks every view for horizontal overflow.
- Bank sync: a step-by-step guide for setting up Enable Banking under Company settings → Bank sync (open while nothing is set up yet), with a link to docs/bank-sync.md. The "Connect a bank" dialog explains how to pick the country (by the IBAN, e.g. a German N26 account under Germany) and the kind of account.

## [0.6.0] - 2026-12-13

### Added
- Restore from a backup: Company settings → Backup → "Restore from a backup" (also offered when setting up the first company) (or `occ faktura:backup:restore <zip> <user>`) checks a backup ZIP, shows what will happen and restores it as a new company with all records and files. Finalized invoices keep number, content and content hash, numbering continues, and the audit log keeps its hash chain. Recurring invoices are paused and receipt inbox sources switched off after the restore. See docs/backup.md.
- Asset register (Bookkeeping → Fixed assets): equipment, vehicles and other fixed assets with linear or declining-balance depreciation or immediate write-off of low-value assets, by the rules of Austria (EUR 1,000 limit, half-year rule, declining balance up to 30 %) and Germany (EUR 800 limit, first year by months, declining balance in the periods the law allows). Assets can be taken over from a booked receipt; their depreciation then counts in the cash-basis summary instead of the receipt. Private share and disposal are supported. See docs/phase2-expenses.md.
- Year-end report as PDF (Bookkeeping → Cash-basis accounts → "Year-end report (PDF)"): profit, the values per field of the Beilage E 1a (Austria) or the Anlage EÜR (Germany), expenses by category, the asset register of the year, for small businesses the turnover against the limit, and all single entries, in the company's PDF design.
- Automatic bank sync (Company settings → Bank sync, off by default): Faktura fetches the booked transactions of your bank accounts once a day through Enable Banking (PSD2 account information, your own free application in "restricted mode"), imports them like a statement and books payments that clearly belong to an open invoice: invoice number and exact amount, a partial payment with the full invoice number, several invoice numbers adding up exactly, or the only open invoice of the payer with exactly that amount. Everything else waits under Bank for review; automatic bookings are marked and can be undone. One notification per day summarises "X payments assigned automatically, Y to review". "Fetch now" on the bank page, account assignment per bank account, reminder 14 days before the bank consent expires and "Connect again". The private key is stored encrypted and left out of backups. See docs/bank-sync.md

### Changed
- Browser tests (Playwright) of the main flows run in CI.
- Business entertainment ("Bewirtung") counts only with its deductible share in the cash-basis summary: 50 % in Austria (§ 20 Abs. 1 Z 3 EStG), 70 % in Germany (§ 4 Abs. 5 Satz 1 Nr. 2 EStG); the input tax stays deductible. The summary names the non-deductible amount and the expense editor explains it on lines of that category.

### Fixed
- "Book" on a new, not yet saved expense only saved the draft; it now asks for the confirmation and books it.

## [0.5.0] - 2026-12-11

### Added
- Backup export (Company settings → Backup): one ZIP per company with all records as JSON and CSV and all invoices (PDF/A-3 with ZUGFeRD XML), e-invoice XML, reminders and receipts, plus a manifest with SHA-256 checksums. Readable without Faktura, e.g. for a tax audit or to move to another program. "Back up now" stores it in a folder of your Nextcloud files (default `Faktura/Sicherungen`), "Download a backup" downloads it directly. Optional automatic backups daily, weekly or monthly as a background job, keeping the last N backups (default 12); failures are shown and notified. "Check" verifies a stored backup. Admins: `occ faktura:backup:run` and `occ faktura:backup:verify`. New MCP tool group "Backup" (off by default). See docs/backup.md
- Own sender account per company (Company settings → E-mail): invoices, quotes and reminders go out through the company's SMTP server, e.g. from invoice@your-company.com, instead of the address of the Nextcloud instance. Optional copy in the "Sent" folder of the mailbox (IMAP), connection test with test e-mail, server and password can be taken over from the receipt inbox (docs/mail.md).
- Releases are signed and published in the Nextcloud App Store automatically
  (code signature in `appinfo/signature.json`).
- App Store page: detailed description in English and German, screenshots
  (fictional demo data, `build-tools/demo-data.py`).
- "Show advance VAT return for small businesses" in the company settings (Tax): small businesses no longer see the advance VAT return (UVA / UStVA) in the navigation unless this is turned on, e.g. because they owe VAT for services from other EU countries (reverse charge). The report explains when a small business still has to file.

### Fixed
- The PDF preview of an invoice draft now shows the payment box and QR code: drafts get their due date only when issued, so the preview now uses the date they would get today.
- Sending by e-mail failed without any message when Nextcloud has no mail server (the dialog swallowed every error that was not about a single field). The send dialogs now warn as soon as they open when no mail server is set up, disable "Send" in that case and link admins to the mail server settings; the same silent error is fixed when booking payments, saving bank accounts and dunning settings, and in the design preview.
- Error messages from the server are shown translated everywhere; requests that fail without a message (network, proxy, PHP error page) show a readable text instead of "Request failed with status code …", and a failed request nobody handles still shows a notification.
- Dialog buttons no longer get cut off with "…" (e.g. "Finalize document?" showed "Abbre…", "Nur festsc…"). Buttons keep their full label and wrap to a new row when space runs out; the finalize dialog is wider.
- Invoices of a company without an IBAN no longer ask to pay "to the account below" when no account is shown. The design settings now warn that payment box and QR code need an IBAN and link to the company settings.

### Changed
- **The MCP server is now off by default and is switched off by this update**, also where it was on before: only admins whose users really want to work with Faktura through an AI assistant should enable it again (Administration settings → Faktura → "Enable MCP server"). The switch sits prominently above the tool groups, which are greyed out while the server is off; the tool group selection is kept (read and drafts once enabled). While off, the endpoint answers HTTP 403 with "The Faktura MCP server is disabled".
- Buttons that do more than their main step say so: "Finalize and send by e-mail", "Accept and create invoice" (marks the quote as accepted), "Mark as rejected", "Book payment" instead of "Confirm" in the bank import.
- Confirmation dialogs (finalize document, book/reverse/delete expense) have more room: left-aligned title, the consequences as a short list, "Cancel" as a quiet button.
- All dialogs share one layout (`AppDialog`): left-aligned title, more padding, buttons in their own row, "Cancel"/"Close" as quiet buttons, intro texts muted. The bank accounts dialog shows each account as a card, an empty state and a "Close" button; the receipt inbox dialog has its buttons on the right.
- Buttons no longer end with "…" ("Assign manually", "Adjust suggestion", "Book as paid", "Edit").

## [0.4.4] - 2026-12-11

### Fixed
- After updating from an earlier 0.4 release, lists of invoices, quotes and other pages could fail with "Request failed with status code 500" ("bankAccounts is not a valid attribute") until the web server was restarted. All release archives gave their files the same date, so PHP kept running the previous version's code. Files in the archive now carry the release's date

### Changed
- The main buttons of the document and expense editors read "Finalize", "Book" and "Reverse" without trailing dots

## [0.4.3] - 2026-12-11

### Added
- Receipt inbox (Company settings > Receipt inbox): incoming invoices become expense drafts automatically, from an IMAP mailbox (rules on sender, recipient, subject and file name, with exclusions and regular expressions; PDF, XML e-invoices and images; afterwards mark as read, flag and/or move the mail) or from a folder in Nextcloud Files (optionally with subfolders; imported files can be moved to a subfolder). Interval, limits and notifications per source; "Test connection" lists the mail folders; history of taken files with links to the drafts; nothing is imported twice. The IMAP password is stored encrypted. Admins can run `occ faktura:inbox:check`
- MCP server for AI assistants such as Claude at `/apps/faktura/mcp`: 100 tools covering companies, customers, articles, quotes, invoices, credit notes, payments, reminders, expenses, receipt inbox, recurring invoices, bank, SEPA, exports and settings. Login with a Nextcloud app password; every tool runs with the user's own permissions (see docs/mcp.md)
- MCP tools for the receipt inbox (own group, off by default)
- Admin settings page "Faktura": switch the MCP server on or off and choose the tool groups it offers. By default only reading data and creating drafts are allowed

## [0.4.2] - 2026-12-11

### Added
- Customers can have several bank accounts (holder, IBAN, BIC), edited in the new "Bank accounts" section of the customer dialog. A new SEPA mandate offers the customer's accounts and fills holder, IBAN and BIC; an account typed in the mandate dialog can be saved at the customer. The mandate keeps its own copy of the account

### Changed
- Customer and article dialogs are larger and laid out like the new editors: a header that previews the entry while it is typed (name, customer number and place, or net and gross price per unit), every section as a card with a section list on the side that shows filled fields and errors, and fields sized to their content (postal code narrow, street wide). The archive switch moved into the header. Replaces the tabs of 0.4.1

### Fixed
- The customer and article dialogs closed after a save the server rejected, so its error messages were never shown
- The mandate type "Recurring" was shown as "Abo-Rechnungen" in German

## [0.4.1] - 2026-12-11

### Changed
- "Wiederkehrend" (recurring invoices) is called "Abo-Rechnungen" in the German interface
- New document editor for invoices, quotes, corrections and recurring templates: the document as a sheet with a customer card, dates in words instead of "dd.mm.yyyy" (e.g. "day of finalizing", "+14 days · 25.12.2026"), a line grid with aligned columns and running amounts, and a side panel with totals, a live finalize check and further details
- Drafts are saved automatically a moment after a change; the head bar stays visible and shows the save state
- Line items: Enter goes to the next line or adds one, Alt+↑/↓ or dragging reorders, article search fills the empty line, discount and VAT columns only show when they apply, quantities and prices use the local decimal separator, one card per line on narrow screens
- Quick choices for the service period (last month, this month, today); corrections link to the original invoice
- Expense editor: the receipt (PDF or image) is shown large beside the form, values read from the receipt are marked until saved, lines are laid out as cards, totals in their own panel; booking, reversing and deleting ask in a dialog instead of a browser prompt
- Customer dialogs are split into tabs (address, contact, tax and e-invoice, payment); a tab with an error is marked and opened after a failed save. Help texts of all master data forms appear while the field has the focus instead of permanently
- Templates of recurring invoices show their schedule (frequency, next invoice, status) beside the template, with "Edit schedule" and "Pause"/"Resume"

### Fixed
- An empty scrollbar appeared next to the "New invoice" button in the navigation on systems with always visible scrollbars (Windows)

## [0.4.0] - 2026-12-10

### Added
- Invoice layout "Klar" (new default) and "Akzent": letterhead with company name or logo, address field after DIN 5008 form B, payment box with IBAN, due date, reference and an EPC QR code for banking apps ("GiroCode"), four footer columns (address, contact, bank, tax and register details)
- Design settings for font (Lato embedded, or DejaVu Sans), tagline under the company name, QR code and fold/punch marks
- Page numbers on documents with more than one page
- Draft previews show "ENTWURF" as a watermark instead of a number
- Navigation grouped into Sales, Payments, Bookkeeping and Master data, with icons, "New invoice" as main action at the top and badges for overdue invoices and bank transactions to assign
- Invoice list with due date, open amount, one combined status ("Open · due in 14 days", "Overdue · 3 days", "Paid"), search, status chips, year filter, totals (open, overdue, invoiced) and a menu per row (open PDF, mark as paid today, delete draft)
- Empty lists show an icon, a short explanation and a button for the first document
- Document editor: customer address under the customer selection, with a dialog to edit the customer in place; Ctrl+S saves
- Finalized invoices and sent quotes open as a document view: the PDF on the left, on the right the open amount and status, send button, a timeline (created, finalized, sent, paid), the files (PDF, XML, ebInterface, Peppol) and payments with reminders
- Overview as start page: open and overdue amounts, turnover of the month and year, bank transactions to assign, net turnover of the last six months, overdue invoices, drafts, quotes awaiting an answer and recently issued invoices
- Company settings split into tabs (Company, Invoice design, Payment reminders, Members), each with its own save button, linkable as #/settings/design etc.
- "Finalize and send" in the finalize confirmation opens the e-mail right after finalizing
- Before the "Finalize?" confirmation, the document is checked; missing company or customer data is shown with buttons that lead to the fix (and back to the document)

### Changed
- The navigation is hidden during the first setup until a company has been created, so only the setup form is shown
- Street, postal code and city of the own company are required, because every invoice needs them
- New documents start with one empty line and the cursor in the customer field; title, buyer reference, payment and document language are under "More details"
- The setup form now says it is about the user's own company (the one issuing the invoices), not a customer
- Credit notes show their amounts with a minus sign on the PDF; the e-invoice XML keeps positive amounts with type 381
- Units are printed in the singular for a quantity of 1 ("1 Monat" instead of "1 Monate")
- Companies without a saved design get the "Klar" layout; saved designs keep their layout

### Fixed
- Unsaved changes in a draft were lost when leaving it with "Back" or the navigation; they are now saved, and a failed save keeps the editor open
- "New invoice" followed by "Back" left an empty draft in the list
- After creating the own company, the app now opens the customer list as intended
- The label of the first field in dialogs (e.g. "Name" in "New customer") was cut off at the top

## [0.3.0] - 2026-12-10

First beta, installable from the release tarball.

### Added
- Release tarball (`build-tools/release.sh`), published by GitHub Actions for every version tag after an install test on Nextcloud 35 and 34 and an update test from the previous release
- App skeleton for Nextcloud 34–35 with Vue 3 frontend
- Docker based development environment
- `Money` value object (integer cents, commercial rounding) and EN 16931 VAT breakdown
- Country modules for Austria and Germany (VAT rates with validity dates, small business note, retention period)
- Database schema for Phase 1: companies, company users, customers, articles, number ranges, documents, document lines, VAT breakdown, audit log
- Entities and company-scoped mappers
- `ScaledDecimal` for exact storage of quantities, prices and rates as integers
- Runtime dependencies are prefixed via php-scoper to avoid clashes with Nextcloud core
- Docker profile with PostgreSQL and MariaDB Nextcloud instances, integration tests
- Gapless number ranges with configurable patterns and yearly reset
- Finalization of invoices and credit notes in one transaction (totals, snapshots, number, content hash)
- Hash-chained audit log with verification
- Credit notes are stored with positive amounts (type 381); negative totals are rejected
- E-invoice export of finalized documents: CII XML (ZUGFeRD / Factur-X EN 16931, XRechnung 3 for public sector buyers), schema-checked at runtime
- PDF layout with AT/DE mandatory fields (German and English), rendered with Twig and dompdf, merged into a deterministic PDF/A-3 with embedded XML
- Generated PDF and XML are stored in the user's Nextcloud files (`<receipts folder>/Rechnungen/<year>/`), never overwritten, linked to the document and recorded with their SHA-256 in the audit log
- The VAT exemption text (small business) is frozen at finalization
- REST API for companies, customers and articles with per-company access checks, input validation (VAT ID format, IBAN checksum, BIC) and audited changes
- Customers are numbered automatically (`K-00001`) and archived instead of deleted when they appear on documents
- UI: company setup and settings, customer and article lists with search and edit dialogs
- German translation (interim, until Transifex)
- Expenses: drafts with receipt file from Nextcloud Files, lines with category, VAT rate, private share and input tax deduction; booking with receipt number, archived receipt copy and audit entry; reversal
- Yearly cash-basis summary (Einnahmen-Ausgaben-Rechnung / EÜR) with E 1a Kennzahlen and Anlage EÜR labels, CSV export
- Edit, send and delete actions are hidden for read-only members
- Advance VAT return figures (AT U 30 / DE UStVA) per month or quarter; new company setting for VAT on payments received (Ist-Besteuerung)
- Incoming e-invoices (ZUGFeRD/Factur-X PDF, XRechnung CII or UBL) prefill the expense draft when chosen as receipt file; reverse charge, credit notes, foreign currency and total mismatches are pointed out
- Receipt suggestions from the text of PDFs and, with an OCR provider app, from scans and photos; bulk import of receipts by upload, drag and drop or from a folder (one draft per file, already imported files are skipped, duplicates are pointed out)
- Booking export for the tax advisor: DATEV Buchungsstapel (EXTF, Germany) and RZL booking import (Austria) of invoices, credit notes, booked expenses and payments, per month, quarter or year, with a preview of the number of bookings, warnings and editable default accounts (SKR03, SKR04, EKR)
- Bank import accepts ZIP archives with several CAMT statements; transactions that occur in overlapping statements are imported once
- Several bank accounts per company: statements are assigned by their IBAN or the account chosen on upload, each account keeps its own CSV mapping and can have its own G/L account for the booking export; existing companies get their first account from the company's bank data
- Payment means per invoice: automatic, bank transfer or SEPA direct debit; direct debit invoices without a usable mandate cannot be finalized, transfer invoices are not offered for direct debit runs
- SEPA mandate amendments also cover a new mandate reference (OrgnlMndtId) and a new creditor identifier of the company (OrgnlCdtrSchmeId), each reported once with the next direct debit
- Return debits with a final reason (MD01, AC04, AC06, AG01, MD07) offer to revoke the mandate
- SEPA mandate amendments: a new IBAN of a used mandate is reported to the banks with the next direct debit (original IBAN or SMNDA); cancelling the file keeps the amendment pending
- ebInterface for e-rechnung.gv.at: supplier number per customer (`Biller/InvoiceRecipientsBillerID`) and optional order position per line (`InvoiceRecipientsOrderReference/OrderPositionNumber`)
- Bank account for manual payments and direct debit files; the file collects to the chosen account and the booked payments keep it
- Return debits show their reason code (MD06, AM04, …); the return fee is saved as a draft expense
- Bank import preview before booking: new, already imported, or possibly imported in another format (e.g. the same period as CAMT and CSV); possible duplicates are left out unless ticked
- Booking export: optional personal debtor account per customer (assigned automatically on the first export, DATEV length check)
- Booking export: optional personal creditor account per supplier; expenses are booked against it on the receipt date and the payment on the payment date
- DATEV export with receipt images: ZIP with the booking file, whose bookings link to their receipts (Beleglink), and the receipt archive for DATEV Belegtransfer (invoice PDFs and expense receipts)
- UBL export of finalized invoices and corrections: Peppol BIS Billing 3.0 (download button in the editor) and XRechnung in UBL syntax, checked with the KoSIT validator in CI; Peppol ID for the company and customers (derived from the VAT ID for AT, DE, BE, NL, FR, LU when empty)
- German companies confirm foreign EU VAT IDs with the BZSt (eVatR, qualified confirmation with name and address); result kept as evidence in the audit log
- Own invoice template (Twig, sandboxed: limited tags, filters and functions, no includes or object access), also used for reminders
- CI validates the XML samples with the KoSIT validator (XRechnung configuration)
- Business trips: per diem and mileage allowance (AT/DE) calculated from departure, return and kilometres and added to an expense
- Quote and invoice editor: customers and articles, line items with discount and VAT rate, live totals calculated exactly like the server, PDF preview of drafts
- Finalization from the editor with a pre-check of all data the e-invoice needs; finalized documents are read-only, PDF and XML can be opened or downloaded
- Quotes get their number when marked as sent and can be turned into invoices; finalized invoices can be corrected with a credit note ("Rechnungskorrektur")
- Due date from the customer's payment terms (default 14 days)
- Reverse charge, intra-Community supplies and exports as 0 % VAT choices: the required note is printed and frozen at finalization, the e-invoice carries the VATEX code, and finalization requires both VAT IDs for reverse charge and intra-Community supplies
- Recurring invoices: any invoice or quote can be repeated weekly to yearly; a background job creates a draft, a finalized invoice or a finalized and e-mailed invoice for each period, with the service period set and placeholders such as {month} filled in
- Invoice design per company: three layouts (classic, modern, compact), accent colour, logo from the Nextcloud files, extra footer line, live preview of a sample invoice in the settings
- VIES check of a customer's VAT ID from the customer list; the answer (with consultation number when the company's own VAT ID is accepted) is stored on the customer and in the audit log. Only on request, as the check sends both VAT IDs to the European Commission; respects `has_internet_connection`
- Audit log anchoring: a daily background job writes the latest audit hash of each company into its archive (`Audit/<year>/`); `occ faktura:audit:verify [company-id] [--anchor]` checks the hash chain and all anchor files
- CI validates the generated sample PDFs and XML with Mustang (PDF/A-3, EN 16931, XRechnung)
- CI runs the integration tests in the official Nextcloud image against SQLite, PostgreSQL and MariaDB
- Austria: invoices above EUR 10,000 gross with Austrian VAT to a business customer cannot be finalized without the customer's VAT ID (§ 11 Abs. 1 Z 2 UStG)
- Small businesses see their turnover of the year against the limit of the scheme (AT EUR 55,000 + 10 % tolerance, DE EUR 25,000 / 100,000) above the invoice list; an invoice that would cross the limit cannot be finalized without VAT
- A user's second and further companies get their own archive folder (`Faktura/<company name>`)
- Read-only role for company members (e.g. the tax advisor): sees lists, documents, PDFs, payments and reminders, cannot change anything
- Company members: owners add other Nextcloud users as owner or member (they get a Nextcloud notification), change roles and remove members; members can leave. A company always keeps an owner. Archived files of all members go to one archive user's files, which owners can hand over; memberships of deleted Nextcloud users are removed
- Payments: record payments on an invoice (amount, date, method, reference); the invoice shows paid, partly paid or open, and a finalized correction counts as settlement of the invoice it corrects
- Dunning: list of overdue invoices with the next reminder level; up to five levels with waiting days, fee, payment deadline and letter text, optional interest rate; each reminder is stored with a snapshot, archived as PDF in the user's files (`Mahnungen/<year>/`), recorded in the audit log and can be e-mailed together with the invoice
- Sending invoices, credit notes and quotes by e-mail through Nextcloud's mail server: suggested text in the document's language, the archived PDF (plus the XRechnung file for public sector buyers) as attachment, company address as Reply-To, optional copy to the company; every sending is recorded in the audit log with recipients and attachment hashes
- ebInterface 6.1 export (Austria) for finalized invoices and credit notes, including small business scheme, line discounts and XSD validation; download button in the document view
- Bank statement import: CAMT.052/053/054 (versions .02 to .13, batch bookings split), generic CSV with stored column mapping, PayPal activity CSV (German/English)
- SEPA direct debits: mandate management per customer (automatic mandate reference, B2B only for businesses, used mandates can only be revoked), SEPA creditor ID in the company settings, direct debit files (pain.008.001.08 or .02) from open invoices with a usable mandate, FRST/RCUR handled automatically, files can be downloaded again, cancelled (resets the mandates) or booked as paid
- Invoices of customers with a usable SEPA mandate announce the direct debit (pre-notification with amount, collection date on the due date, masked IBAN, mandate reference and creditor ID) in the PDF, in ZUGFeRD/XRechnung (payment means 59) and in ebInterface; direct debit files never collect before the announced date, and collection dates must be TARGET2 business days
- Return debits in imported bank statements are recognised and booked automatically: the invoice is open again (negative payment) and can be collected in a new file
- Payment matching with confidence score (document number, amount, IBAN, name, combined payments); automatic only when unambiguous
- SEPA direct debit mandates (table `faktura_sepa_mandates`, 36-month expiry, FRST/RCUR/OOFF) and pain.008.001.08 generator (.02 optional), validated against the ISO 20022 XSD
- IBAN, BIC and creditor identifier validation; SEPA character set transliteration (adapted from Vereinsbuchhaltung, AGPL-3.0)
- Bank view: import CAMT, bank CSV and PayPal files in the app; unknown CSV layouts are assigned once in a dialog (header row, columns, date and number format are guessed) and remembered per company
- Imported transactions are stored once (duplicate check by fingerprint); certain matches are booked as payments automatically, the rest is listed with ranked suggestions to confirm, assign by hand (also to several documents), ignore or undo
- Payer IBANs of booked transactions and active SEPA mandates improve later suggestions
- Bank CSV presets ("Vorlage" in the column dialog) for George (Erste Bank / Sparkassen AT), Raiffeisen ELBA, BAWAG / easybank, Sparkasse DE (CSV-CAMT, CSV-MT940), Volksbank / Raiffeisenbank DE, Deutsche Bank, Postbank, Commerzbank, DKB (current and before 2023), ING, N26 (current and before 2023) and comdirect; such exports are recognised from their column titles (or row shape) and import without the dialog, a company's own stored mapping still takes precedence when it fits the file
- CSV import: separate payer / payee name columns chosen by direction, statuses to skip (pending bookings, balance lines), UTF-16 files, zero-amount information lines are ignored
- Import warnings and errors are shown in the user's language (German translation added); stored warnings keep template and parameters
