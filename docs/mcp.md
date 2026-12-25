# MCP server

Faktura contains a [Model Context Protocol](https://modelcontextprotocol.io) (MCP) server. MCP is an open protocol with which AI assistants (Claude, ChatGPT, IDE agents, …) call "tools" of an application: list the open invoices, prepare a quote, and so on. The server is part of the Nextcloud app; no extra service has to run.

**The server is off by default.** An admin enables it under **Administration settings → Faktura** ("Enable MCP server"). While it is off, every request to the endpoint is answered with HTTP 403 and the JSON-RPC error "The Faktura MCP server is disabled. An administrator can enable it under Administration settings → Faktura." Installations that had the server on before this change have it switched off by the update as well; the tool group selection is kept.

- Endpoint: `https://<nextcloud>/index.php/apps/faktura/mcp` (without `index.php` when pretty URLs are on). The exact address is shown under **Administration settings → Faktura**.
- Transport: Streamable HTTP, JSON responses only, stateless (no MCP session, no server-sent events). `GET` and `DELETE` answer 405.
- Protocol versions: `2024-11-05` to `2025-11-25` (with `initialize` handshake) and `2026-07-28` (version per request in `_meta`, `server/discover`).

## Authentication and permissions

The server uses Nextcloud's own login. Each user creates an **app password** (Personal settings → Security → Devices & sessions → "Create new app password") and the client sends it with every request:

```
Authorization: Bearer <app password>
```

HTTP Basic auth with user name and app password works as well. Nextcloud logs the user in before the request reaches Faktura, so every tool runs as that user and goes through the same services as the web interface: the user only sees companies they are a member of, viewers cannot change anything, finalized documents stay immutable, and every change lands in the audit log under the user's name. The app password can be revoked at any time in the same settings page.

A browser session cookie alone is not accepted (the endpoint has no CSRF token), and requests with a foreign `Origin` header are rejected, so websites cannot call the tools on behalf of a logged-in user.

OAuth is not offered yet: Nextcloud's OAuth 2.0 server has neither dynamic client registration nor the discovery documents MCP clients look for. Clients that only support OAuth (e.g. custom connectors on claude.ai) therefore cannot connect yet; see the roadmap.

## Tool groups

Admins choose under **Administration settings → Faktura** which groups are offered (the groups are greyed out while the server is off). Once the server is on, only reading and creating drafts is allowed by default. The other groups change data, issue documents or send e-mail on behalf of the user; switching one on applies to all users.

| Group | Default | Tools |
|---|---|---|
| Read data | on | companies, customers, articles, documents (with PDF), payments, open items, overdue invoices, reminders, revenue, cash-basis report, VAT report, small business status, expenses, vehicles, recurring invoices |
| Create drafts | on | create and update drafts of quotes and invoices, check a draft, invoice draft from a quote |
| Issue and cancel documents | off | finalize, credit note (cancellation) draft, quote status, delete drafts |
| Send e-mails | off | send documents and reminders |
| Payments and reminders | off | record/delete payments (`requestId` protects against recording twice), reverse cash payments, issue reminders, reminder PDF, dunning settings |
| Cash book | off | list entries and balance, cash income, purchases, private deposits/withdrawals, transfers from/to the bank, correct and reverse entries, cash count, PDF of a month, daily cash report, CSV; `requestId` protects against recording twice (docs/cash-book.md) |
| Customers and articles | off | create, change, delete customers, articles and vehicles, VIES check |
| Expenses | off | create, change, book, reverse, delete expenses, list unpaid ones, record and undo their payment, choose the year of a payment around the turn of the year, travel allowance, import receipts from Files |
| Receipt inbox | off | list, create, change, delete and run IMAP/folder sources, test an IMAP login, list imported items |
| Recurring invoices | off | create, change, delete schedules |
| Bank | off | bank accounts, statement import (CSV, CAMT), booking and ignoring transactions |
| SEPA direct debit | off | mandates, direct debit runs and pain.008 files |
| Exports | off | e-invoice XML (CII, ebInterface, UBL), DATEV/RZL export, cash-basis CSV |
| Backup | off | backup settings, back up now, list and check stored backups (docs/backup.md) |
| Company settings | off | company data, design, dunning and accounting settings, members |

The admin page lists the tool names of every group. A disabled tool is not listed and a call returns an error.

Conventions for the tools: money totals in results are integer cents; quantities, prices and percentages in inputs are decimal strings (JSON numbers are accepted and converted exactly); dates are `YYYY-MM-DD`; `companyId` may be left out when the user belongs to exactly one company. Files (PDF, XML, CSV, exports) are returned as embedded resources.

Arguments are checked against the schema of the tool, also inside lists such as `lines`: a missing required field, an unknown one, a value that is not among the allowed ones and an invalid date are refused with a validation error that names the field and lists what is allowed. Nothing is changed in that case. An empty filter of a tool that only reads counts as not given.

`list_documents` returns `{total, documents}` with at most `limit` (default 100) documents; when `total` is larger, the rest comes with `offset`.

`record_payment` (and `POST …/documents/{id}/payments` of the HTTP API) takes an optional `requestId`, any text that is unique for this payment (up to 64 characters). An automation that sends the same request again after a timeout then gets the payment of the first time. The same `requestId` with another document, amount, date or method is refused, so do not use the invoice number alone if an invoice can be paid in parts, and send the date of the first try when repeating. Once a payment has been deleted, its `requestId` is free again; after the reversal of a cash payment, use a new one. When more was paid than due, the result contains `overpaidAmount`.

## Connecting a client

Claude Code:

```sh
claude mcp add --transport http faktura https://cloud.example.com/index.php/apps/faktura/mcp \
  --header "Authorization: Bearer <app password>"
```

Claude Desktop and other clients that only start local (stdio) servers can use the `mcp-remote` bridge, e.g. in `claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "faktura": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "https://cloud.example.com/index.php/apps/faktura/mcp",
        "--header", "Authorization:Bearer ${FAKTURA_TOKEN}"],
      "env": { "FAKTURA_TOKEN": "<app password>" }
    }
  }
}
```

Test with curl:

```sh
curl -s https://cloud.example.com/index.php/apps/faktura/mcp \
  -H "Authorization: Bearer <app password>" -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

## Code

- `lib/Controller/McpController.php`: HTTP endpoint, authentication, origin check
- `lib/Mcp/McpServer.php`: JSON-RPC handling, both protocol eras, error mapping (domain errors become tool errors the model can correct)
- `lib/Mcp/Tools/*`: tool definitions per area, calling the existing services
- `lib/Mcp/McpSettings.php`, `lib/Settings/*`, `templates/admin.php`, `src/admin.js`: admin settings
