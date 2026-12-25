# Faktura

Invoicing and simple bookkeeping for freelancers and small businesses in
Austria and Germany, as a Nextcloud app. Licensed under AGPL-3.0-or-later.

> **Status:** beta. Test it with your own data and keep backups;
> check the generated invoices before you send them.

AI assistants such as Claude can work with Faktura through its built-in
MCP server, see [docs/mcp.md](docs/mcp.md). It is off until an admin
enables it under Administration settings → Faktura.

Bank transactions can be fetched automatically once a day through
Enable Banking (PSD2), with clear payments booked on their invoices; off by
default, see [docs/bank-sync.md](docs/bank-sync.md).

![Overview with open and overdue invoices](screenshots/overview.png)

More screenshots in [screenshots/](screenshots/) (made with fictional demo
data from `build-tools/demo-data.py`).

## Installation

Requirements: Nextcloud 34 or 35, PHP 8.2 or newer with the extensions
Nextcloud needs anyway (including `zip`, `gd`, `intl`), SQLite, PostgreSQL or
MySQL/MariaDB. Background jobs should run via cron (recurring invoices,
fixed costs, reminders, receipt inbox, bank sync, backups, audit anchors).

**From the App Store:** open Apps in your Nextcloud as an admin, search for
"Faktura" and install it, or run `sudo -u www-data php occ app:install faktura`.
See [Faktura in the App Store](https://apps.nextcloud.com/apps/faktura).

**By hand:**

1. Download `faktura-<version>.tar.gz` from the
   [releases](https://github.com/k-fischer/faktura/releases) (the source code
   archives there are not installable: the frontend and libraries are built
   into the tarball).
2. Unpack it into the `custom_apps` (or `apps`) folder of your Nextcloud, so
   that you get `custom_apps/faktura/appinfo/info.xml`, and give the web
   server user the files:

   ```sh
   tar -xzf faktura-<version>.tar.gz -C /var/www/nextcloud/custom_apps
   chown -R www-data:www-data /var/www/nextcloud/custom_apps/faktura
   ```

3. Enable it: `sudo -u www-data php occ app:enable faktura`, or in the web
   interface under Apps → Disabled apps. Without shell access the tarball
   can be uploaded with any tool that can write into `custom_apps`.

**Update:** make a backup of the database first and read the notes in the
[changelog](CHANGELOG.md). An app from the App Store is updated under Apps →
Updates or with `sudo -u www-data php occ app:update faktura`. By hand,
replace the `faktura` folder with the new one, then run
`sudo -u www-data php occ upgrade` (or open Nextcloud in the browser and
confirm the update). Faktura's migrations only add
tables and columns; issued invoices and the audit log stay unchanged.

**Uninstall:** disabling the app keeps all data. Issued invoices and their
PDF/XML files in the archive folder must be kept for the legal retention
period (AT 7 years, DE 8 or 10 years) even if you stop using Faktura.

## Development

Requirements: Docker, Node.js 22+ and npm.

```sh
# PHP dependencies and tests run in a container (PHP 8.2)
docker compose -f docker-compose.dev.yml run --rm php composer install
docker compose -f docker-compose.dev.yml run --rm php composer test:unit
docker compose -f docker-compose.dev.yml run --rm php composer cs:check

# Frontend
npm ci
npm run build      # or: npm run watch
npm test
npm run lint

# Nextcloud 34 with the app mounted, http://localhost:8088 (admin / admin)
# Outgoing e-mail is caught by Mailpit: http://localhost:8025 (MAILPIT_PORT)
docker compose -f docker-compose.dev.yml up -d nextcloud mailpit
docker compose -f docker-compose.dev.yml exec -u www-data nextcloud php occ app:enable faktura

# Integration tests inside Nextcloud. With --profile multidb there are
# additional instances on PostgreSQL (nextcloud-pgsql) and MariaDB (nextcloud-mysql).
docker compose -f docker-compose.dev.yml --profile multidb up -d
docker compose -f docker-compose.dev.yml exec -u www-data nextcloud-pgsql php occ app:enable faktura
docker compose -f docker-compose.dev.yml exec -u www-data nextcloud-pgsql \
  php custom_apps/faktura/vendor/bin/phpunit -c custom_apps/faktura/tests/phpunit.integration.xml

# Browser tests (Playwright, tests/e2e) of the main flows: company, customer,
# invoice, payment, expense, asset, cash-basis summary and its PDF. Starts a
# fresh Nextcloud on http://localhost:8099 (E2E_PORT) with the built app.
npm run build
npx playwright install chromium   # or E2E_DOCKER=1: Playwright's Docker image
npm run test:e2e                  # E2E_KEEP=1 keeps Nextcloud running
```

Runtime libraries are scoped into `vendor-scoped/` (see docs/architecture.md);
import them as `OCA\Faktura\Vendor\...`.

## Contributing and releases

Work happens on `develop`; `main` holds released code only. Releases are
merged from `develop` into `main` and tagged `vx.y.z`, which publishes the
release on GitHub and in the Nextcloud App Store. See [CONTRIBUTING.md](CONTRIBUTING.md).

## Architecture

See [docs/architecture.md](docs/architecture.md).

Nextcloud caches the routes of an app in APCu. After adding or changing
controller routes, restart the container (`docker compose -f docker-compose.dev.yml restart nextcloud`).
