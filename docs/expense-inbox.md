# Receipt inbox

Incoming invoices become expense drafts without manual upload. Two kinds of
sources are configured per company under *Company settings > Receipt inbox*
(owners only):

- **Mailbox (IMAP)**: the app logs in to the mailbox itself, looks at new
  mails and stores the matching attachments.
- **Folder**: a folder in the files of the user who set it up, e.g. the target
  folder of a scanner, a desktop sync folder or a shared upload link.

Nothing is booked automatically: every receipt is a draft that is checked and
booked in the expense editor. E-invoices (ZUGFeRD, XRechnung, Peppol UBL) and
PDF text are read as with a manual upload, so supplier, number, date and
amounts are usually prefilled.

## How a mailbox is checked

1. `UID SEARCH` for mails since the last check (UID above the last one seen),
   not older than *maxAgeDays*, optionally only unread ones.
2. Only the headers (From, To, Cc, Delivered-To, Subject, Message-ID, Date)
   are fetched and matched against the rules.
3. Matching mails are downloaded with `BODY.PEEK[]` (checking never marks a
   mail as read by itself); attachments of the chosen kinds are stored in the
   target folder (default `<receipts folder>/Eingang`) and become drafts with a
   note "imported from the e-mail of …".
4. The mail is marked as read, flagged and/or moved, as configured. A mail
   whose import failed is left alone.

Rules: a mail is taken when any rule matches; a rule matches when all its
filled fields (sender, recipient, subject, file name) contain the text
(case-insensitive), and its "not if" text appears neither in the sender nor in
the subject. `/…/` is a regular expression. Without rules every mail with a
suitable attachment is taken.

File kinds are detected from the content, not from the declared type: PDF,
images (minimum size against signature logos) and XML only if it is a CII or
UBL invoice. Forwarded mails (inline or as attachment) are searched as well.

The IMAP client (`lib/Inbox/Imap`) and the MIME parser (`lib/Inbox/Mime`) are
small own implementations: PHP's imap extension is gone since PHP 8.4, and the
mail libraries are large (Horde) or pull in Laravel components. Supported:
SSL/TLS, STARTTLS, LOGIN with literals, MOVE (fallback COPY + UID EXPUNGE),
folder names in modified UTF-7, missing target folders are created
(TRYCREATE).

Not supported (ROADMAP): OAuth (Gmail and Microsoft 365 need an app password;
Microsoft has switched off basic authentication for most tenants), invoices
sent as download links, IMAP IDLE.

Nextcloud Mail accounts are not reused: the Mail app has no public API to
read other apps' accounts, its stored credentials are its own, and the inbox
should work without Mail installed.

## Reading the receipts

Each file goes through the same reader as an upload in the expense editor
(`ReceiptScanService`): an e-invoice (ZUGFeRD/Factur-X, XRechnung) is read
exactly; a plain PDF with a text layer is guessed by `ReceiptTextParser`
(supplier = company name with a legal form nearest to its VAT ID, never the
recipient block; labels before or after their value; labelled dates).

Then the supplier's last checked expense (booked, or a draft saved again
after its creation; same VAT ID, or the same name without one) fills in what
a guess cannot know (`SupplierMemory`): the name as entered, country, payment
method, categories, VAT rates, private shares and deductibility, and the
split of the total over several lines in the same proportion. So the second
receipt of a supplier is usually right once the first one was corrected.

### Reading with AI (optional, off by default)

Administration settings → Faktura → "Read receipts with AI" (`ReceiptAiSettings`):

- **Nextcloud Assistant**: the PDF text goes to Nextcloud's task processing
  (`core:text2text`, "Free text to text prompt") with the instruction and the
  JSON schema of `ReceiptAiPrompt`; whichever provider the admin set up
  answers: a local model (llm2) or OpenAI and compatible services through
  `integration_openai`. Asynchronous: the editor polls the task like OCR and
  shows the rule-based reading if the answer takes longer than two minutes;
  for an inbox draft, `ReceiptAiListener` fills in the answer when the task
  is done, but only while nobody has saved the draft.
- **Claude (Anthropic API)**: `AnthropicReceiptReader` sends the file itself
  (PDF as a document block, images as image blocks, up to 10 MB) to the
  Messages API with structured output (`output_config.format` json_schema,
  effort low), synchronously, through Nextcloud's HTTP client (proxy and
  certificate settings apply). Default model `claude-opus-5-5`, changeable
  (e.g. `claude-haiku-5-5`). The API key is a sensitive app config value and
  is never sent back to the browser or logged. The receipt leaves the server;
  the admin page says so.

E-invoices are never sent to an AI (they are exact). Every answer is checked
(`ReceiptAiPrompt::normalize`: dates, amounts, VAT IDs, rates of the
company's country; anything else is dropped) and compared with the
rule-based reading of the same text (`ReceiptAiPrompt::checked`): a receipt
number that looks like a date, and lines that do not add up to the total
(e.g. net, VAT and gross as three lines, as small local models do), are
replaced by the rule-based values, or by one line of the total. Then the
supplier memory and
the duplicate check run as for any other reading. Without a usable answer
(error, refusal, no JSON) the rule-based reading is used. The document is
fenced as data in the prompt, and the result is always a draft a person
checks, so text on a receipt cannot do more than fill in wrong values.

## Duplicates

Every taken attachment or file is a row in `faktura_inbox_items`, inserted
before the draft is created (unique per source and key), so two runs at the
same time cannot import twice. Keys: Message-ID (or UIDVALIDITY:UID) plus the
SHA-256 of the attachment; `file:<id>` for folders. With "skip files that were
already imported" (default) the SHA-256 is also compared across all sources of
the company. Files that are already the receipt of an expense are skipped.

A row is `running` until its draft exists. If a run dies (out of memory, server
restart), a later run finds such rows: with a draft they are done, otherwise
the file is taken once more; if that run dies too, the file is listed as
failed, the user is notified, and the source goes on with the others. Until
then the source waits (a run counts as dead after 10 minutes). A mail with a
failed attachment is not marked or moved.

If the mail server refuses to deliver a single mail, the check stops before it
and the next one tries again. Refused a second time, the mail is listed as
failed and the others go on. A mail that was moved or deleted in the meantime
is skipped.

"Check all mails again" forgets the position in the mailbox and failed items;
imported items stay, so nothing is imported twice.

## Security

- The IMAP password is encrypted with `OCP\Security\ICrypto` (instance secret)
  and never sent back to the browser.
- Hosts in local networks are refused unless the admin sets
  `allow_local_remote_servers` (Nextcloud's `IRemoteHostValidator`), so the
  feature cannot be used to probe the internal network.
- A source belongs to the user who created it: receipts are stored in their
  files and drafts are created in their name. Other owners can pause, check or
  delete it, but not change its settings (which could point into someone
  else's files). The source stops working when its user loses write access
  and is deleted with the user.

## Background job

`ExpenseInboxJob` runs every 5 minutes and checks the sources whose interval
(5–1440 minutes) has passed. A source is claimed with `running_since`, a run
older than 30 minutes counts as crashed. With AJAX background jobs the check
only runs while someone uses Nextcloud; system cron is recommended.

`occ faktura:inbox:check [source-id]` checks all (or one) sources at once,
including paused ones.

## Tests

Unit tests replay IMAP transcripts (`tests/Unit/Inbox`). The integration test
`InboxServiceTest` runs against GreenMail, which `build-tools/ci-integration.sh`
starts next to Nextcloud.
