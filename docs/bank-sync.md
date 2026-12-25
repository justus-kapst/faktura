# Automatic bank sync (Enable Banking)

Faktura can fetch the booked transactions of your bank accounts once a day
and book payments that clearly belong to an open invoice, so you do not have
to import statements by hand. It is **off by default** and set up per
company under *Company settings → Bank sync*. The CSV / CAMT import keeps
working alongside, e.g. for accounts or periods the sync does not cover.

The bank access goes through [Enable Banking](https://enablebanking.com),
an account information service provider licensed under PSD2. Faktura talks
to the Enable Banking API directly from your Nextcloud; no data passes
through any other service.

## Restricted mode – please read

Without a contract with Enable Banking, a production application runs in
*restricted mode*: it can only read the accounts that you linked to it
yourself in the Enable Banking control panel. Enable Banking describes this
mode as meant for evaluation "as well as individual non-commercial use"
([docs](https://enablebanking.com/docs/api/linked-accounts/), see also the
"Restriction of Use" section of their [terms](https://enablebanking.com/terms/)).
**Whether using it for a business account is allowed is not clear.** Check
the terms or ask Enable Banking (info@enablebanking.com); a contract for full
production use is available on request.

## 1. Create an Enable Banking application

Faktura shows a short version of these steps under *Company settings →
Bank sync → Guide: connect Enable Banking step by step*.

1. Sign up at <https://enablebanking.com> and open the control panel:
   *API applications* (<https://enablebanking.com/cp/applications>).
2. *Register new application* → environment **Production**, not Sandbox
   (sandbox apps only see test banks).
3. Choose *Generate in the browser (using SubtleCrypto) and export private
   key*. After registering, the browser downloads the private key as
   `<application-id>.pem`. Keep it safe; it is the password of the
   application. Best do this on a computer: on a phone the file ends up in
   the downloads folder and has to be uploaded to Faktura from there.
4. Under *Redirect URLs* enter the address Faktura shows under
   *Company settings → Bank sync → Redirect URL*, e.g.
   `https://cloud.example.com/apps/faktura/bank-sync/callback`
   (or `…/index.php/apps/faktura/…` without pretty URLs). It must match
   exactly. Your Nextcloud has to be reachable in your browser under that
   address; it does not have to be reachable from the internet.
5. Fill in the remaining fields (name, privacy and terms URL, e-mail) as
   the form asks.

## 2. Link your accounts (activates restricted mode)

A new production application is *inactive*. In the control panel use
*Activate by linking accounts* and log in at your bank. Only these linked
accounts can be read later. This step does not give Faktura access yet;
that happens in step 4.

- **Country**: choose it by the first two letters of the IBAN (`DE…` →
  Germany, `AT…` → Austria). Some banks are listed in several countries,
  e.g. N26 under Germany and Austria; a German N26 account (DE IBAN) is
  only found under Germany.
- **Usage type**: *business* for a business account, *personal* for a
  private one. Use the same country and type in step 4.
- Confirm the access in your banking app if the bank asks for it.

## 3. Enter the application in Faktura

*Company settings → Bank sync* (owners only):

- **Application ID**: shown in the control panel (also the name of the
  `.pem` file).
- **Private key**: upload the `.pem` file. It is stored encrypted with the
  secret of your Nextcloud (`config.php`) and never sent back to the
  browser. Backups leave it out; upload it again after a restore.
- Turn on **Fetch bank transactions automatically** and save.
- **Check access to Enable Banking** shows whether the key works, whether
  the application is active and whether the redirect URL is registered.

## 4. Connect the bank

*Connect a bank* → country → bank → kind of account (business or
personal) → *Continue to the bank*. Choose the same country (by the IBAN)
and kind of account as when linking the account in step 2. You log in at your bank and confirm
the accounts; the bank sends you back to Faktura. Then choose for each
account which Faktura bank account it books into (accounts with a known
IBAN are assigned automatically; *Do not fetch* skips an account). The
first fetch runs right away and reads the last 90 days (setting *First
fetch: days back*; many banks give older transactions only right after the
login).

The consent lasts as long as the bank allows, at most 180 days. Faktura
sends a Nextcloud notification 14 days before it expires and when it has
expired or was revoked; *Connect again* renews it and keeps the account
assignment.

## What happens every day

The background job (`OCA\Faktura\BackgroundJob\BankSyncJob`, hourly; each
connection is fetched once a day) needs Nextcloud's background jobs set to
*Cron* (Administration settings → Basic settings).

- Only **booked** transactions are taken (pending ones come once booked).
  Duplicates are recognised by the bank's `entry_reference` (stable across
  consents), otherwise by date, amount and text. Each fetch reads 7 days
  before the last one again, for late bookings. Transactions that look like
  ones imported from a file before (same account, day, amount and payer)
  are skipped.
- With **Book clear payments on invoices automatically** (default on),
  incoming payments are booked when the match is unambiguous:
  1. the number of exactly one open invoice is in the payment reference and
     the amount equals its open amount – or is lower and the full number
     (with prefix) is there: partial payment (for numbers without letters
     only if the payer fits too);
  2. several invoice numbers whose open amounts add up to the amount
     exactly: booked on all of them;
  3. no number, but exactly one open invoice with exactly this amount whose
     customer is the payer (IBAN known for the customer, or the same name).

  If the text names an invoice or credit note that is paid or corrected already
  (in full, or in short like "Rechnung 12" if the payer fits), the customer may
  have paid twice. Then only the exact amounts of 1 and 2 are booked, and the
  bank view names the document. The same goes for a payment that names another
  open invoice of the payer in short.

  Everything else (overpayments, several candidates, only a similar name, …)
  waits under *Bank → To assign*. Automatic bookings are shown as
  "automatically" and can be undone with *Undo booking*. Return debits of
  your SEPA direct debits are recognised as with the file import. With
  automatic booking off, or when the text does not clearly say so, use
  *Book as return debit* under *Bank → To assign*.
- An outgoing payment can be assigned to an expense that is booked but not
  paid yet; this records its payment. Expenses with an amount up to 5 %
  higher are offered too; the difference is shown and booked as cash discount.
  If still more is open, expenses whose supplier or invoice number the
  transaction names are offered as part payment. *Undo* takes the payment back as well.
- After the daily run you get one notification per company, e.g.
  "3 payments assigned automatically, 1 to review".

*Fetch now* (Bank view or settings) fetches with you present: your IP
address and browser are forwarded to the bank (PSU headers), so the request
does not count against the few requests per day banks allow without the
user.

## Notes

- Without a contract, Enable Banking only serves the accounts linked in
  step 2. Accounts the bank offers in the consent screen but which are not
  linked cannot be read.
- Disconnecting deletes the session at Enable Banking (and, where the bank
  supports it, the consent). Imported transactions and payments stay.
- Restoring a backup as a new company keeps the settings and connections
  but switches the sync off and marks the connections as expired: upload
  the key again and connect the banks again.
- Data stored per connection: bank name, session id (not in backups),
  consent end, the shared accounts (IBAN, name) and the result of the last
  fetch.
