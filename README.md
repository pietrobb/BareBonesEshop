# BareBones Shop

[![CI](https://github.com/pietrobb/BareBonesEshop/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/pietrobb/BareBonesEshop/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![PHP 8.1+](https://img.shields.io/badge/php-8.1%2B-777bb4.svg)

A dependency-free PHP e-commerce framework: server-side rendered storefront,
JSON API, and admin back-office. Runs on **SQLite** out of the box or **MySQL/
MariaDB** for production. Multi-language, multi-currency, extensible through
`extensions/` without editing core files.

No Composer dependencies, no build step — plain PHP 8.1+ and PDO.

**Status:** actively developed. Read the **Upgrade notes** in [CHANGELOG.md](CHANGELOG.md) before
updating an installation. Found a security problem? See [SECURITY.md](SECURITY.md) — please report
it privately, not as a public issue. Licensed under the [MIT License](LICENSE).

---

## Requirements

- **PHP 8.1+** (CLI + a web SAPI) with `pdo`, `pdo_sqlite` (or `pdo_mysql`),
  `mbstring`, `json`, `dom`, `libxml`; `sodium` is required for signed updates
- A web server (Apache with the bundled `.htaccess`, nginx, or the PHP built-in
  server for development)
- Optional: MySQL/MariaDB 10.4+ when `db_driver = 'mysql'`

---

## Quick start (development)

```bash
# 1. Checkout including the vendor/bbf (BareBonesForms) submodule
git clone --recurse-submodules <repository-url> shop && cd shop
#    (an existing checkout: git submodule update --init)

# 2. Install: creates config.php from config.example.php with a fresh
#    admin_identity_key, the private runtime directories next to the checkout
#    (../bareboneseshop-private: database, jobs, invoices, backups, logs,
#    and stores.json — the shop's own copy of the tracked stores.example.json),
#    the schema, admin forms and import templates, and the first owner account;
#    then prints the doctor checklist. Safe to re-run: config.php is never
#    rewritten and an existing owner account is left unchanged. New orders,
#    payments and incidents are e-mailed to --admin-email. The sample stores
#    (cz, pl, hu, de, us) come in hidden and the card method stays off until
#    Stripe keys are set. Doctor then reports one FAIL, stores.legal.default:
#    the seller is still the example company. Enter yours in Admin → Stores
#    and seller (company, address, e-mail, IBAN) before taking orders. The admin
#    opens in the main store's language (Slovak in the example stores.json).
#    Run it as the account that owns the checkout, not as root. As root (a
#    container, a fresh server) every step runs as the checkout's owner, and a
#    checkout root owns is refused while group or others can write a file in
#    it (a clone under umask 002 has 0664 files): run `chmod -R go-w .` first.
#    See "Root" under Admin identity, queues and operations.
BBE_ADMIN_PASSWORD='a-strong-password' php cli/setup.php install \
  --app-url=http://localhost:8080 --admin-email=you@your-shop.com --admin-username=admin

# 3. (optional) Seed demo data
php cli/seed.php --count=200

# 4. Serve — router.php applies the .htaccess deny/rewrite rules to PHP's
#    built-in server, which would otherwise serve config/, cli/ and releases/
php -S localhost:8080 router.php

# 5. Run the worker. Order confirmations and other e-mails, payment expiry,
#    webhooks, stock alerts and invoices are queued jobs: without a worker they
#    stay queued (the CLI install leaves operations.web_worker off). While
#    developing, run one pass by hand after an order, or keep it looping:
php cli/worker.php --once --verbose
while true; do php cli/worker.php --once; sleep 60; done
#    On a server, add the crontab entries to the web server user's crontab
#    (crontab -u www-data -e; never root's, see "Root" below) and record the worker line as operations.worker_cron in config.php so
#    doctor stops warning:
#      * * * * *  php /path/to/shop/cli/worker.php
#      17 3 * * * php /path/to/shop/cli/gdpr-gc.php --apply --quiet
#      40 2 * * * php /path/to/shop/cli/backup.php --gc
#      30 16 * * * php /path/to/shop/cli/eur-rates.php   (ECB EUR rates for the OSS threshold)
#      (a feed lacking a stored currency or moving a rate by over 50 % is refused and
#      the stored rates stay; check it with the ECB, then run eur-rates.php --force)
#    Hosting without cron: set 'operations' => ['web_worker' => true] instead
#    (page requests then run one worker pass at most every 60 seconds).
#    Either way the worker makes the daily backup and then applies the GDPR
#    retention itself (operations.scheduled_backup / scheduled_gdpr_retention);
#    the two cron lines above only choose the hour, a run that day is not repeated.
```

Open <http://localhost:8080> for the storefront and
<http://localhost:8080/admin.php> for the back-office. The owner signs in with
the password from step 2 plus the TOTP code from the secret that `install` prints
once (store the recovery codes). Further accounts: `php cli/admin-user.php create`
(see [Admin identity](#admin-identity-queues-and-operations)). `cli/hash-password.php`
only produces a legacy `admin_password` hash, which stops working as soon as any
database admin account exists.

### Upload and sell: the bookshop demo package (no shell needed)

The bookshop package is a complete demo shop for ordinary PHP hosting (Apache, PHP 8.1+ with
`pdo_sqlite` and `sodium`; no MySQL, no command line). It contains 321 public-domain books, each
as an EPUB download, a paperback and mostly a hardcover, the English `bookshop` theme, a ready SQLite
database and the eBook files.

1. Download `bareboneseshop-bookshop.zip` from the release and unpack it.
2. Upload the contents of its `bareboneseshop-bookshop/` folder to your web space, e.g. `public_html/`
   (the hidden `.htaccess` files too). Keep `AllowOverride All` / `mod_rewrite` on.
3. Open the shop's address. The first visit goes to `install.php` and writes `install-key.php` into the
   shop folder: open that file with your FTP client or the hosting file manager and copy the key into
   the form, so nobody else who finds the address can install the shop (over the web the file shows
   nothing). The form asks for the shop (name, address, time zone, shop language, currency), the seller
   (name, address, country, e-mail, VAT ID, company number and tax number), payments (cash on delivery,
   bank transfer with your IBAN and BIC, optionally Stripe test keys), sending e-mail (SMTP, optional), the
   private data folder and the administrator. Opened in Czech, Polish, Hungarian, German or Spanish it
   prefills that country's time zone and currency; the shop language also becomes the admin's language.
   The installer first requests `src/` and the starter data from its own
   server: if they are served (no `mod_rewrite` or `AllowOverride`), it refuses until the host is fixed.
4. The installer writes `config.php` with fresh secrets, creates `bareboneseshop-private/` in the
   private data folder (default: `bareboneseshop-data/<shop folder>` next to a recognised web root
   such as `public_html`, otherwise the folder that contains the shop folder; check it in the form),
   copies the database and the eBooks there, deletes `demo/bookshop/dist/` and `install-key.php` from
   the web space, and creates the owner account. Scan the TOTP QR code it
   shows into an authenticator app and keep the recovery codes; they are shown once. The page ends
   with the doctor checklist (warnings such as "mail provider: log" are expected for a demo).
   If PHP cannot write to the folder above the web root (e.g. `/var/www` in the `php:apache` Docker
   image), the form says so: create a folder outside the web root that the web server user can write
   to (e.g. `/srv/bookshop-data`) and enter it. A folder inside the web root is always refused.
5. Sign in at `/admin.php`. After the install `install.php` answers 404 and changes nothing.

**Upgrading.** The package of a release records that release and `install.php` writes it to the update
state in the private data folder and copies the shipped update key there (`update_public_key` in `config.php` points to
it; `php cli/update.php fingerprint` prints the fingerprint the release notes give), so the shop is upgraded like any
installation with the signed updater: unpack the next release's update package and run
`php cli/update.php apply --package=<folder>` in the shop folder (over SSH, or as a one-off cron job in
the hosting panel where there is no shell); it keeps `config.php` and the private data folder. Its folders
unpack as 0755 and files as 0644. A package built from a branch instead of a release tag records no
version: run `php cli/update.php baseline --version=<release it was built from>` once before the first update.

E-mails are only logged (to `logs/emails.log` in the private data folder, `bareboneseshop-private/logs/`
under the folder chosen in the form, with a copy of each of the newest 50 messages as an `.eml` file in
`bareboneseshop-private/logs/emails/`; never in the shop folder) until you enter an SMTP server: in the installer's *Sending e-mail* section or later in
Admin → E-mail delivery, which also sends a test e-mail. The password is stored encrypted in the private
data folder and never shown again. Environment variables (`SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASS`,
`SMTP_ENCRYPTION`, `MAIL_FROM`, `MAIL_ADAPTER`) win over the admin values, which win over the `smtp_*` keys
of `config.php`. To build the package yourself:
`php demo/bookshop/package.php --out=/tmp` (needs git and the `vendor/bbf` submodule). The same
`install.php` also installs a plain checkout without a shell; it then starts with an empty catalog.

### Production web server

- **Apache**: the bundled `.htaccess` (needs `AllowOverride All` and `mod_rewrite`).
- **nginx + PHP-FPM**: [`deploy/nginx.conf`](deploy/nginx.conf) mirrors the `.htaccess`
  deny and rewrite rules. Keep its `location ~ \.php$ { try_files $uri @redirect; ... }`:
  store-prefixed scripts such as `/cs/account.php` do not exist on disk and reach PHP only through
  that fallback (set `operations.nginx_config` and `php cli/setup.php doctor` checks it).
- **Docker**: [`deploy/docker-compose.yml`](deploy/docker-compose.yml) runs nginx and the
  PHP-FPM image from [`deploy/Dockerfile`](deploy/Dockerfile) with the private runtime data
  on a named volume and the production `php.ini` (no errors shown to visitors). PHP runs as
  `www-data` (uid 33) on a read-only root filesystem with the code mounted read-only; only
  `cache/`, `uploads/`, `import/` and `logs/` are writable. From a fresh clone
  (`git clone --recurse-submodules`), the opt-in installer writes `config.php` and hands those
  directories to uid 33:
  `docker compose -f deploy/docker-compose.yml run --rm -e BBE_ADMIN_PASSWORD=... setup php cli/setup.php install --app-url=http://localhost:8080 --admin-email=you@your-shop.com --admin-username=admin`,
  then `docker compose -f deploy/docker-compose.yml up -d`.
- **Subdirectory of a web root** (for example `public_html/shop`): `install` keeps the private
  data above the web root (`../bareboneseshop-data/shop/`), because the template's
  `../bareboneseshop-private` would be inside `public_html`. `doctor` fails a private path inside
  the web root it detects from the directory name (`public_html`, `httpdocs`, `htdocs`, `wwwroot`,
  `html`, `www`, `web`); set `operations.document_root` when the guess is wrong.

Never use `php -S` without `router.php`, and never for production.

### Configuration

All settings live in **`config.php`** (a single returned array, untracked; `install`
creates it from the tracked template `config.example.php`). Key entries:

| Key                | Purpose                                                        |
| ------------------ | ------------------------------------------------------------- |
| `db_driver`        | `'sqlite'` (default) or `'mysql'`                             |
| `db_sqlite_path`   | Absolute path to the SQLite file (no default; `config.example.php` uses `../bareboneseshop-private/db/shop.sqlite`, outside the web root) |
| `db_*`             | MySQL host/port/name/user/password (when `db_driver=mysql`)  |
| `admin_identity_key` | Encrypts admin TOTP seeds (generated by `install`; or `BBE_ADMIN_IDENTITY_KEY`) |
| `admin_user` / `admin_password` | Legacy Basic-Auth fallback (`password_hash()` output), ignored once a DB admin account exists; if the database cannot be read, admin sign-in fails closed (503) instead of falling back. Remove the hash after creating the first account |
| `adapters`         | Legacy single-default search / queue / payment / VAT / storage backends |
| `provider_defaults` | Default stable codes for payment, mail, tax, and optional ERP |
| `providers`        | Additive code→adapter registry for concurrent payment/shipping/mail/tax/ERP providers |
| `outbound_webhooks` | Config-only signed webhook endpoints, event filters, stores, and secrets |
| `extensions` | Extensions loaded from `extensions/<code>/` without editing core files ([docs/EXTENSIONS.md](docs/EXTENSIONS.md)) |

Never commit real secrets (Stripe keys, admin password hash for production) —
keep them in an untracked local override or environment-specific config. The
machine-readable deployment contract is `config/config.schema.json`; fields marked
`x-secret` must be injected from deployment secret storage.

E-books and other downloads are taxed where the buyer lives. Checkout weighs the
evidence: the billing address, goods sent to an address (not collection in the store),
and, when a store entry in `stores.json` sets `vat_ip_country_header` (for example
`"CF-IPCountry"`, only behind a proxy that sets and overwrites it), the IP address's
country. The header is read only from a request of one of the `trusted_proxies`. When two
pieces of evidence name the same country, that country is taxed; when they disagree, the
buyer (or the admin, for a manual order) states the country of residence; the order
records the evidence in its financial snapshot.
A store's own pick-up desk under any carrier code is set up as a shipping method of
type "Pick-up in store". OSS is the VAT payer's registration: switched on in one store, it
applies to every store with the same VAT ID (`legal.ic_dph`).

### Merchant setup and operations

```bash
php cli/setup.php install            # first install (see Quick start); idempotent
php cli/setup.php apply --json       # idempotently creates private runtime paths and private_runtime_dir/stores.json
php cli/setup.php doctor --json      # versioned checklist; does not print secrets; exit 1 until it is ready
php cli/staging-preflight.php        # GO / NO-GO; exit 1 on NO-GO
```

The doctor checks runtime/extensions, config schema, store and DB readiness, private
paths, payment/mail/webhook configuration, worker/cron, backup, and the shipping/ERP
integration boundaries. Warnings identify operator staging work; failures include a
concrete remediation. `apply` never edits merchant/legal data or credentials.

Load balancers may use `GET /healthz` for process liveness and `GET /readyz` for DB,
store-config, and writable runtime readiness. Both return bounded JSON with an
`X-Request-ID`; no secret or exception detail is exposed. Application and worker
operations write JSON Lines with correlation/store/channel context to
`structured_log_file`, recursively redacting secret-shaped fields.

The built-in `http-carrier` provider implements a versioned HTTPS rates → pickup
points → label → cancel → tracking lifecycle. The `http` ERP provider implements
product/customer/order export, status updates, stock pull, and health. Configure
them under `integrations.http_shipping` / `integrations.http_erp`; fixture contract
tests run without credentials, while a live sandbox smoke remains an explicit
operator step before production.

Checkout offers a pick-up point list for every rate whose carrier implements that
lifecycle (`ShippingLifecycleAdapter::pickupPoints`) and whose shipping method has
`supports_pickup` (a point is optional) or service type `pickup` (a point is
required). The chosen point is validated against the carrier's list, kept in the
order's shipping snapshot and passed to the label as `pickup_point_id`. Packeta
delivers only to its points (pick-up points and Z-BOX), so every Packeta rate requires one. It reads them from
the official v5 branch feed stored locally; refresh it 1–4× a day with the API key set, e.g.
`23 7,11,15,19 * * * php cli/packeta-pickup-points.php SK CZ`, or let the customer pick a point on Packeta's map
(checkout widget, checked on the server at order time). Without a synced feed or the widget Packeta orders are
refused ("no pick-up points") and `php cli/setup.php doctor` warns. With the API key and API password in Admin →
Shipping → Packeta (or `SHIP_PACKETA_API_KEY`, `SHIP_PACKETA_API_PASSWORD`, `SHIP_PACKETA_SENDER`), "Create label"
creates the packet through the Packeta Packet API and stores its PDF label, cancelling a parcel cancels the packet,
"Validate with Packeta" checks an order's packet data without creating it, and optional tracking polls the status of
shipped parcels. Packeta has no sandbox: see [docs/PACKETA.md](docs/PACKETA.md) for what was checked against the live
API and the first test with real credentials.

A label for an unpaid cash-on-delivery order passes `cod_amount` (the order total)
to the carrier adapter; the HTTP carrier sends it as `order.cod`
(`{"amount": <minor units>, "currency": "eur"}`, `null` when prepaid). A carrier
integration without `supports_cod` refuses such a label instead of shipping it as
prepaid. A label created after a cancelled one uses the idempotency key
`order-<id>-<n>`, so the carrier issues a new AWB. A delivered label delivers the
order only when none of its other parcels (labels or tracked admin shipments) is
still on the way.

A company buyer fills the optional `company`, `ico` (company ID), `dic` (tax ID)
and `vat_id` (EU VAT ID) fields of the checkout form or JSON body. Any ID requires
the company name; IDs of an invalid format are refused. They are stored on the
order address and printed on the invoice; a VIES-valid VAT ID from another EU
member state makes the order reverse charge. A B2B member's form starts with the
company's legal name, registration number and VAT ID.

The invoice can go to another address than the parcel. The checkout form's box
"Billing address differs from the delivery address" (`billing_different=1`) adds
`billing_name`, `billing_street`, `billing_city`, `billing_zip` and
`billing_country` (any country, not only the delivery zones); the JSON body may send
them or a `billing_address` object `{name, street, city, zip, country}`. The order
keeps the delivery address in `shipping_addr` and the billing address, with the
company and its IDs, in `billing_addr` (NULL: billed to the delivery address).
Invoices, credit notes and the bank-transfer payer go to the billing address;
shipping, pick-up points, carrier labels, delivery notes and the VAT place of supply
follow the delivery address. Both addresses are in the order e-mails, the customer
account, the admin order, API v1 (`billing_address`) and the orders CSV export;
a signed-in customer's billing address is saved as one and offered next time.

An unpaid bank-transfer order shows payment instructions on the order-done page, in
the customer's order detail and in the order confirmation e-mail, and returns them as
`bank_transfer` in the JSON checkout response: beneficiary, IBAN, BIC, exact amount,
variable symbol (the order ID, also shown in admin *Awaiting payment*), message and
due date. The account comes from `legal.name`, `legal.iban`, `legal.bic` and the
optional `legal.bank` of the store in `stores.json` (Admin → Stores and seller). A store
without a valid IBAN (missing, or wrong check digits as in the shipped sample stores) does
not offer bank transfer at checkout at all. The instructions carry a payment QR code in the
payer's standard, generated locally: the Czech SPAYD (QR Platba) for CZK, PAY by square for EUR
from a Slovak address, and the SEPA EPC code (GiroCode) for EUR from any other country (an order
without an address follows the store's `legal.country`). Other currencies get the text only. The
pages show it as an inline SVG, the order confirmation and the payment reminder attach it as a PNG,
and an invoice still to pay by transfer prints it beside the IBAN.

**Store addresses.** A store is reached by its host first, then by its URL prefix: a request for one of the
store's `domains` (Admin → Stores and seller → *Store domains*, owner only; `domains` in `stores.json`) is served
by that store, any other request by the store whose `url_prefix` (e.g. `/cz`) starts the path, and the rest by
the default store. Its absolute links (e-mails, feeds, payment returns) use its first domain on the scheme of
`app_url`. Point the domain's DNS and the web server's virtual host at the same shop folder and give it a TLS
certificate; a domain may belong to one store only.

---

## External API v1 and event webhooks

The machine API is served below `/api/v1`, next to the browser routes of the same
entrypoint (`/api/v1/storefront`, `/api/v1/options`, `/api/v1/webhooks`,
`/api/v1/csp-report`). It uses store-bound bearer credentials and scopes, opaque cursor
pagination, stable DTOs, and a required `Idempotency-Key` on every mutation. The
complete contract is [`docs/openapi.yaml`](docs/openapi.yaml).

```bash
php cli/migrate.php
php cli/api-client.php create --name=ERP --store=default \
  --scopes=products:read,products:write,orders:read
php cli/api-client.php list
php cli/api-client.php revoke --key=<12-hex-key-id>
```

Resources and scopes: products (`products:read`, `products:write`), orders
(`orders:read`, status changes and shipments `orders:write`; a move to `refunded`
also needs `refunds:write`), categories (`categories:read`), customers without
credentials (`customers:read`) and per-warehouse stock with ledger adjustments
(`inventory:read`, `inventory:write`). Every credential sees only its own store.
Personal data on orders (the buyer's phone, the delivery address, the note) is
returned only to a credential that also has `customers:read`. For an incremental
sync, pass the first page's `meta.next_updated_after` as the next run's
`updated_after`; a stock change counts as a product change.

The create command prints the token once; only its SHA-256 hash is stored. Never
put a token in a URL, log, repository, database export, or webhook payload.
Commerce mutations write CloudEvents-compatible records to `event_outbox` in the
same database transaction. `cli/worker.php` signs each configured delivery with
`X-BBE-Event-ID`, `X-BBE-Timestamp`, and `X-BBE-Signature`, retries non-2xx
responses with exponential backoff, and moves exhausted events to `dead` after
eight attempts. Endpoint URLs and secrets live only in deployment configuration;
endpoints must use `https://` (plain `http://` only with `'allow_insecure_http' => true`
for a receiver on a trusted local network) and a secret of at least 32 bytes.

---

## Catalog pricing, promotions, and B2B

Migration `20260801190000_catalog_pricing_b2b` preserves each legacy
`products.category_id` as the primary assignment and adds brands, additional
categories, GTIN/MPN, integer-cent cost, variant media, dimensions, availability,
store/currency/group price lists, and time-bounded promotions. Price-list and
promotion choices are copied into each cart/order item's `_pricing` snapshot; the
existing financial snapshot remains the authority for totals and tax.

DB price lists take precedence over the legacy `pricing.json` group fallback.
A store whose currency differs from its shared catalog's (the sample CZK store on
the EUR catalog) sells a product in its own currency once one of its price lists
in that currency prices the product (Admin → Price lists). A product without a price
in the store's currency is not for sale in that store (the cart refuses it and the
store's feeds leave it out); `cli/doctor.php` and saving the store in the admin
list such products. A cart holds one currency.
Promotion priority is deterministic; `exclusive` stops after the first applied
rule and `stack` continues in priority order. Supported cart actions include fixed
or basis-point discounts, free shipping, buy-X-get-Y, and explicit gift
entitlements. Gift rules never silently decrement stock: fulfillment must turn the
entitlement into a reviewed order line.

B2B invoice purchase is fail-closed. The `invoice` method is offered only to a
logged-in customer linked to an active, approved company with invoice purchase
enabled, positive payment terms, and enough remaining integer-cent credit. Company,
group, price-list, and customer resolution is always bound to the active store;
company VAT validation remains an input to the canonical VAT snapshot rather than
a substitute for legal review.

## Inventory ledger and split fulfillment

Migration `20260801200000_inventory_ledger_fulfillment` adds store-scoped immutable
`stock_movements`, supplier/PO receipts, explicit `deny`/`backorder`/`preorder`
policies, bundle component snapshots, personalization requirements, and warehouse-
split `shipments` with `shipment_items`. Every count, feed sync, reservation,
release, receipt, shipment, and return records its delta and resulting on-hand and
reserved balances. Exact guards reject oversell, double release, duplicate receipt,
and duplicate shipment consumption.

`Inventory::createPurchaseOrder()` enforces supplier minimum and pack size;
`Inventory::receivePurchaseOrder()` requires an idempotency key. `Fulfillment::planOrder()`
creates one shipment per frozen warehouse allocation, while `Fulfillment::ship()`
can dispatch them independently. A final whole-order shipment fails closed while
backordered units remain. Prices and taxes remain on the unchanged order-item and
financial snapshots; bundles affect only the auditable physical allocation layer.

### Supplier feeds: field mapping and prices

A feed (Admin → Feeds) maps the supplier's XML or CSV fields to product fields as JSON:
a plain `"ITEM_ID": "sku"`, or an object with `field`, an optional `transform`
(`price_to_cents`, `weight_to_grams`, `boolean_stock` with `default_qty`,
`category_path` with `separator`) and `append` for `image` and text fields. A price
with one separator before exactly three digits (`199.000`, `12.990`, `2.000`) is
refused as ambiguous, the product keeps its price and its stock still syncs. Declare
the feed's decimal mark on the price mapping to read such prices:

```json
"PRICE_VAT": {"field": "price", "transform": "price_to_cents", "decimal": ","}
```

With `"decimal": ","` the dot groups thousands (`12.990` is 12 990, `199,000` is
199,00); with `"decimal": "."` the comma does. Saving the feed refuses any other
value and a `decimal` on a mapping that is not `price_to_cents`. A CSV import has no
such setting: write its prices unambiguously (`199.00`, `199000`).

## Partial returns, exchanges and credit notes

Migration `20260801210000_returns_credit_notes` adds store-scoped return labels,
idempotent partial receipts, explicit `restock`/`discard`/`repair` decisions,
exchange reservations, item refund batches, and immutable credit-note lines. Multiple
RMAs may be open for one delivered order, but all non-rejected requests share an
exact ordered-quantity cap. Only received quantities can be exchanged or credited.

`InvoiceService::credit()` derives every integer-cent gross/net/VAT amount from the
original invoice financial snapshot by deterministic prefix allocation. Replays
return the original credit note, pending or completed refunds reserve their item
quantity, and the worker marks partial payment refunds without closing the whole
order. A restock follows the frozen shipment allocation and records a G7 ledger
movement; discard and repair never change on-hand stock.

## Admin identity, queues, and operations

Migration `20260801220000_admin_identity_queue_operations` adds database-backed
admin accounts, encrypted TOTP seeds, one-time recovery codes, store grants,
tracked devices, revocable server-side sessions, and a durable database queue.
Once any DB account exists, legacy config/JSON credentials no longer authenticate.
`php cli/setup.php install` generates `admin_identity_key` into a new `config.php` and
can create the first owner. Otherwise generate the deployment-only encryption key
and first owner from the CLI; password input is accepted only through the process
environment:

```bash
php cli/migrate.php
php cli/admin-user.php keygen
BBE_ADMIN_IDENTITY_KEY=<secret> BBE_ADMIN_PASSWORD=<secret> \
  php cli/admin-user.php create --username=ops --role=owner --store=default
```

An owner administers every store in `stores.json` (including stores added later);
`--store` only picks the store the admin opens first. Other roles see just the
stores they are granted (`--store=` / the admin users screen).

**Delegated admin management.** Owners can manage every account (except the owner
protections). A non-owner with `admins.manage` may only create or manage accounts
whose role permissions are a subset of its own, in every store the target account
is granted; the create form lists only those roles. It cannot change its own role,
status or store grants, but may reset its own password/MFA and revoke its own sessions.

Set `queue.backend` to `file`, `database`, or `redis`. File mode retains the
single-worker lock; database and Redis modes use opaque atomic claims and leases
so multiple workers may run concurrently. In every mode a job whose worker died
mid-run counts as a failed attempt once its lease expires (file mode: 300 s in
`processing/`) and is dead-lettered after three attempts. Jobs, mail, audit records, and outgoing
webhooks carry correlation IDs. The store-scoped admin dashboard shows bounded
failed-job, mail, payment, and webhook incidents without exposing secrets.

## Themes, content, marketing, and quality gates

Writing a theme (manifest, template syntax, blocks, layouts, assets, `cli/theme-check.php`):
[docs/THEMES.md](docs/THEMES.md).

Migration `20260801230000_theme_content_marketing` adds store-scoped menus, scheduled
banners, landing-page SEO fields, and exact-path redirects. Each store selects a
package with `theme` in `stores.json`; every package has a private `theme.json`,
optional block overrides under `blocks/`, public versioned assets under `assets/`,
and explicit CSS/JS/block byte budgets. `Template::document()` is the shared
accessible SSR shell; the fallback chain remains store → theme package → legacy
theme block → base block.

Page layouts come from several `layouts.json` files merged by `Template::loadLayouts()`, later
files winning: the root `layouts.json` (base layouts and pages for the legacy `blocks/`), then
each theme in the inheritance chain from the root ancestor down to the active theme
(`themes/default/layouts.json` first, a child theme's after it), then the store override
`blocks/stores/<store>/layouts.json`. Objects merge key by key, so a theme can redefine one page
(the default theme maps `homepage`, `product`, `cms`, `account` and `wishlist` to its
`storefront` layout) and keep the rest; arrays such as a page's `sections` or a layout's `slots`
are replaced as a whole, never appended.

The **Content & Marketing** admin page publishes menus, banners, landing pages, and
301/302/307/308 redirects with CSRF, store permissions, validation, sanitization,
and audit records. `/feeds/google.xml` and `/feeds/meta.csv` export the active store
catalog from integer-cent prices; set an absolute `app_url` before enabling them.

### Product structured data for merchant listings

Every product page carries a schema.org `Product` JSON-LD (name, SKU, offer price and availability, images,
brand, GTIN, MPN). Google Search Console reports the fields its *Merchant listings* also want, such as
`Missing field "shippingDetails" (in "offers")`. A store adds them with `seo.product` in its block of
`stores.json`; a store without it renders exactly the JSON-LD it did before:

```json
"seo": {
    "product": {
        "brand": "AEON",
        "gtin_attribute": "isbn",
        "item_condition": "NewCondition",
        "shipping": {"country": "SK", "rate_minor": 350, "handling_days": [0, 1], "transit_days": [1, 2]},
        "return_policy": {"days": 14, "method": "ReturnByMail", "fees": "ReturnFeesCustomerResponsibility"}
    }
}
```

| Key | Meaning |
|---|---|
| `brand` | Brand of the products without one of their own (1–150 characters). |
| `gtin_attribute` | Product attribute holding the GTIN of the products without one, e.g. `isbn`. Spaces and hyphens are dropped (`978-80-89285-15-0`); only an 8/12/13/14-digit GTIN with a valid GS1 check digit is published. |
| `item_condition` | `offers.itemCondition`: `NewCondition` (default), `UsedCondition`, `RefurbishedCondition` or `DamagedCondition`. |
| `shipping` | `offers.shippingDetails`. `country` (ISO 3166-1 alpha-2) and `rate_minor` (delivery of one item, minor units of the store's currency, `0` = free) are required; `handling_days` and `transit_days` are optional `[min, max]` whole days. |
| `return_policy` | `offers.hasMerchantReturnPolicy` with a finite return window: `days` (1–365) is required; `method` `ReturnByMail` (default), `ReturnInStore` or `ReturnAtKiosk`; `fees` `ReturnFeesCustomerResponsibility` (default), `FreeReturn` or `OriginalShippingFees`; `country` defaults to `shipping.country`, then the seller's country. |

Digital products (and a download variant offered on the page) ship at 0 with no transit time and carry no return
policy. The shipping rate is not derived from the shipping methods: their prices depend on the order's weight,
total (free shipping thresholds), cash on delivery and pick-up point, while the JSON-LD states one price per
product. Set `rate_minor` to what one item costs with your usual method, and change it together with that price.
`php cli/setup.php doctor` names any part of `seo.product` that is not valid; such a part is left out of the
product pages, never guessed.
Analytics integrations subscribe to the first-party `barebones:consent-ready` event,
which is not emitted until analytics or marketing opt-in exists.

Spanish (`es`) is included and every locale has exact key parity. Run the same gates
as CI before deployment:

```bash
php cli/i18n-parity.php
php cli/quality-gates.php
php cli/static-analysis.php
cli/phpstan.sh            # PHPStan level 5 exactly as CI: pinned phar, clean `git archive HEAD` copy
```

`cli/phpstan.sh` analyses the committed tree only (commit first) and must report no errors. The
baseline (`phpstan-baseline.neon`) can only shrink: an entry that no longer matches fails the run,
so a fix that removes a baselined finding deletes its entry in the same change.

The quality gate verifies package paths, declared byte budgets, WCAG 2.2 AA skip/focus/target-size/reduced-motion/forced-colors invariants, feed routes, consent defaults, and runs `php cli/theme-check.php`.
`php cli/update.php check|backup|apply` and `doctor --package` run the same theme gate automatically before anything changes: the **new core from the package with the installed themes, stores.json and store block overrides** (see [Production updates](#production-updates)). Testing the bundled default theme alone does not qualify a custom theme; do not update production first to run this check. For a manually assembled tree, run `php cli/theme-check.php` (nonzero exit on incompatibility) and `php cli/staging-preflight.php --strict` in it.
The theme probe uses the candidate's real checkout presenter and renderer with an in-memory fixture database: physical/digital/mixed carts, redisplay, required fields, country options, escaping, shipping/payment choices, consents and errors. It does not place orders, send mail or call payment gateways. `php cli/test-theme-contract.php` verifies the legacy Aeon regression and deliberately broken templates; `php cli/test-theme-upgrade-gate.php` proves an incompatible upgrade is refused with files and database unchanged. Both run in the canonical test suite.
This is a checkout contract gate, not a full theme certification: it does not prove browser JavaScript, visual/accessibility parity, other pages than checkout, store-specific configuration (currency, shipping zones, payment providers), actual payment/webhook delivery or migration/rollback safety. Browser, payment and assistive-technology checks still complement it. Deployments that copy files directly instead of using `cli/update.php` are not intercepted.

---

## Migrations

Schema changes are **forward-only**, file-based, and checksum-verified. There is
no `down()` — to revert, write a new migration.

```bash
php cli/migrate.php             # apply all pending migrations
php cli/migrate.php status      # show applied / pending / checksum state
php cli/migrate.php create add_foo_table   # generate a stub migration
php cli/migrate.php baseline    # mark current files as applied (no run)
```

By default a backup labelled `pre-migration` is taken before any pending
migration runs (configurable via the backup service). Migration files live in
`migrations/` and are named `YYYYMMDDHHMMSS_description.php`, each returning an
anonymous class with an `up(PDO $db, bool $isSqlite)` method that keeps
SQLite/MySQL parity.

### Backups and restore

```bash
php cli/backup.php --gc                       # cron: database copy + <backup>.files.tar, then retention GC
php cli/gdpr-gc.php --apply --quiet           # cron, daily: GDPR retention (pre-retention snapshot first; MySQL: --skip-backup after your dump)
# Without these cron lines the worker (cron or operations.web_worker) makes the day's backup, then applies the GDPR
# retention after it; doctor fails when the newest backup is older than 72 hours or the retention never ran.
php cli/restore.php --list
php cli/restore.php <backup.db>               # SQLite: verified swap under the maintenance gate
php cli/restore.php <backup.sql> --i-stopped-writers   # MySQL/MariaDB: scratch database first, then live
php cli/restore.php <backup> --files[-only] [--force]  # invoices, uploads, GDPR salt
```

`<backup>` is the path `--list` prints, relative to the backup storage
(`2026/10/16/eshop-20261016-020000.db`); an absolute path to a file inside a
local backup storage is accepted too, any other path is refused.
Restores verify the backup's SHA-256 and size and take a `pre-restore-snapshot`
first. The `.files.tar` archive holds the GDPR salt, the secret behind every
pseudonymised GDPR record: keep backups on encrypted, access-controlled storage.
Grants, the scratch database and the files-overwrite rules are in the
[operations runbook](docs/OPERATIONS_RUNBOOK.md#restoring-with-clirestorephp).

---

## Production updates

Updates are distributed as versioned delta directories. Every changed path has
both its expected old hash and new hash, so a customer-modified core file is
reported as a conflict and is never overwritten. `config.php`, `.env`, runtime
data, uploads, databases, logs, and per-deployment version state cannot be part
of a package.

```bash
# Release side: one-time key generation; keep the secret key offline
php cli/build-update.php keygen --public=/secure/update-public.key \
  --secret=/secure/update-secret.key

# Compare two clean release trees and sign the manifest
php cli/build-update.php --from=/releases/1.0.0 --to=/releases/1.1.0 \
  --base-version=1.0.0 --version=1.1.0 --output=/releases/update-1.1.0 \
  --secret-key=/secure/update-secret.key

# Shop side: verify server capabilities before changing anything
php cli/update.php doctor

# One-time adoption for a pre-updater install (only after identifying it)
php cli/update.php baseline --version=1.0.0

# Verify the signed package against the identified installation
php cli/update.php doctor --package=/releases/update-1.1.0

# Inspect first, then apply (apply always creates a snapshot)
php cli/update.php check --package=/releases/update-1.1.0
php cli/update.php apply --package=/releases/update-1.1.0
php cli/update.php list
php cli/update.php rollback --snapshot=20260801120000-abcdef123456
```

Set `update_public_key` and `update_storage_dir` in `config.php`; installed
version metadata and rollback snapshots stay in that private directory. Existing
pre-updater shops require one explicit `baseline` after their deployed release
has been identified. Run `doctor` on each deployment before its first update; it
checks PHP/sodium, the public key, private storage and locking, database health,
a real database backup/restore probe, and (when supplied) the signed package's
compatibility with installed files. `doctor --json` is suitable for deployment
automation. Packages are Ed25519-verified and unsigned packages are refused
unless the operator supplies `--allow-unsigned` explicitly. While `apply` or
`rollback` runs, the shop is in maintenance (the `.maintenance` file in the
application root): web requests get 503 and the worker and feed sync skip their run.
The updater holds a lock on that file for as long as it runs, so the window also
holds when the shop checks it from another container on the same volume (a lock
counts for 24 hours at most). The updater removes the file when it ends. One killed
before its first change leaves a marker that keeps blocking for an hour (longer, up to
24 hours, while the process it names still runs on that host); from the first changed
file on the window is marked failed, so one killed half-way keeps the shop closed and
names the rollback to run. `php cli/migrate.php apply` and `php cli/restore.php` use
the same window (and refuse while an update or migration holds it). These four steps
take one lock, `.maintenance.lock`, before they look at the window, so only one of
them runs at a time and none enters or lifts the window of another (the file is
created 0660 by the owner and group of the application root; a step started as root
runs as that owner (see Root below); a symbolic or hard link at that name
refuses every step until you check and remove it; a lock other accounts could use is
replaced, never chmodded; on a file system without file locks the steps exclude each
other by `.maintenance.lock.held` instead, which a step killed on another host leaves
for a day: remove it once no step runs); a migration that
fails or is killed, an update whose automatic rollback fails, or a rollback that stops
after it began restoring marks the window failed: it never expires and the file says
what to run. A worker run checks the window before every job and stops when it opens. A failed migration is lifted only by a
successful `migrate.php apply`, an update that runs the migrations or a rollback that
restores the database; an update or rollback of code only leaves that schema as it
was and keeps the shop closed (it warns). A failed update or rollback is lifted only
by the rollback the file names (`--snapshot=...`); any other update or rollback keeps
the shop closed and warns, and `update_snapshots_keep` never deletes the snapshot the
file names. A restore killed or failed half-way is lifted only by a restore that
replaces at least as much (database, files or both); a restore that fails before
it replaces anything leaves the window as it found it, and one that leaves pending
migrations keeps the shop closed until `migrate.php apply`. A step that starts over a
failed window carries that failure on in the file, so completing the step does not
lift the earlier one. Updates are rolled back newest first: a rollback is refused while an
update applied after its snapshot (or one half-applied, whose automatic rollback
failed) is still installed, and it names the rollback to run first. A rollback puts
back last what the updater runs (all of `src/`, `cli/cli-only.php`, `cli/update.php`
last of all), then removes the files the older release lacks and writes the version
state, so one that stops half-way is finished by the updater that started it. Locks
need a file system with file locks: on one without (some NFS/SMB mounts) a step
says so instead of reporting another step as running.

**Root.** Root must never run PHP of a tree another account can write. Two accounts run
the shop's steps (one account may be both):

1. **The web server user** (PHP-FPM, e.g. `www-data`) owns the private runtime directory
   (`private_runtime_dir`: the SQLite database, jobs, invoices, backups, logs) and the
   uploads. It runs everything that changes only that data: the cron jobs and restores.
   Put the cron lines in its crontab (`crontab -u www-data -e`), not in root's:

   ```
   * * * * *  php /var/www/shop/cli/worker.php
   17 3 * * * php /var/www/shop/cli/gdpr-gc.php --apply --quiet
   40 2 * * * php /var/www/shop/cli/backup.php --gc
   ```

   and restore with `sudo -u www-data php cli/restore.php …`.
2. **The owner of the application root** (the account that deploys the code) runs
   `setup.php install`, `update.php` and `migrate.php`:
   `sudo -u <owner> php cli/update.php apply --package=…`, with `Defaults use_pty` in
   sudoers (the default from sudo 1.9.14), or the step can type commands into root's terminal.
   `setup.php install` creates the private runtime directory as this account: where it is
   not the web server user, hand that directory over afterwards
   (`chown -R www-data: /var/www/bareboneseshop-private`), as the Docker `setup` service does.
   `update.php` and `migrate.php` still write the database (and its `-wal`/`-journal`
   files) in that directory, so when the owner is not the web server user both write it
   through a shared group, not by being its owner: put the owner in the web server user's
   group (`usermod -aG www-data deploy`), make the directory group-writable with setgid on
   every directory so new files inherit the group
   (`chgrp -R www-data /var/www/bareboneseshop-private && chmod -R g+rwX /var/www/bareboneseshop-private && find /var/www/bareboneseshop-private -type d -exec chmod g+s {} +`),
   and run both accounts' steps with `umask 002` (PHP-FPM's `UMask = 0002` in its systemd
   unit, `umask 002` before the cron lines and the update), so a file one creates stays
   writable by the other. Backups and restores stay with the web server user (step 1;
   docs/OPERATIONS_RUNBOOK.md describes the same layout).
3. **From a root shell**, use the wrapper instead of `sudo php`: install `deploy/bbe-step.sh` root-owned outside the tree,
from a release you verified (the signed package's `payload/deploy/bbe-step.sh` or the release
tag), not from the shop's copy, which an account that can write the tree may have changed
(`install -o root -g root -m 0755 <release>/deploy/bbe-step.sh /usr/local/sbin/bbe-step`), and run
`bbe-step /var/www/shop update.php apply …`: it switches to the owner (never group
root, and the tree's group only if the owner is in it) before any PHP of the shop runs.
So `bbe-step` suits the steps of 2; use it for a restore only where the owner of the
application root is the web server user too, else `sudo -u www-data` (step 1).
The step gets no descriptor of root's terminal (stdin is `/dev/null`, so pass `--yes` to
`restore.php`; its output is copied through pipes), none of root's other open files, and
of root's environment only `BBE_*`, `BAREBONES_*`, `SMTP_*`, `MAIL_*`, `PAY_*`, `LANG`,
`LC_*` and `TZ`; it runs in a pid namespace that ends with it, so nothing it starts outlives
it, and Ctrl-C, a dropped ssh connection or a SIGTERM to `bbe-step` stops it at once (an
update stopped so keeps the shop closed with the command that finishes it in `.maintenance`).
It runs in the application root, so a relative path in an argument is taken from there. It
ignores root's PATH and takes its tools and php from `/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin`
only (link a php installed elsewhere into `/usr/local/bin`). As a second line
of defence, any `php cli/….php` started as root switches to the owner and group of the
application root before it loads code of `src/`. That switch is `cli/cli-only.php`, code
in the tree: an account that can write the tree (often the web user) can change it, and
root would run its copy, so it is no substitute for the rule above. A step changes only
what its account can write: run backups and restores as the web server user (step 1).

**A tree root owns** is supported when root owns it alone: every file and directory in
it and every directory above it belongs to root without group or other write (a POSIX
ACL shows as group write and counts too), links stay inside the tree, and the update
directory (`update_storage_dir`) is root's alone as well, outside the private runtime
directory, which stays the web server user's (step 1). Then root runs the owner's steps
there, `update.php apply` included (its theme check runs the new release's checkout
probe as root on root's copy), and `bbe-step` checks all that before any PHP runs.
Root never works in the private directory as root: a step started as root switches to
the owner of the private directories first (one account, the web server user), and
`update.php`, `migrate.php` and `restore.php`, which write the tree, keep root for it
and open the database, write backups, locks and restored files there with that owner's
user and groups (`src/PrivateOwner.php`); private directories of two accounts are refused.
Otherwise every step started as root is refused and names the path. A release
extracted as root keeps the archive's modes (0664/0775): extract it with
`tar --no-same-permissions -xf …` or run `chmod -R go-w /var/www/shop` afterwards.
The web user then writes nothing in the tree, so `uploads/`, the database and the
other runtime directories must live outside it (`private_runtime_dir`, `uploads_dir`).

**Signing key rotation.** A shop trusts exactly one key (`update_public_key`), and a
package never changes it, so every rotation is an explicit step on each shop. The
anchor is the old key itself, not the repository or the release notes (whoever
controls the publishing account could change those together with the key):

1. Generate the new pair offline (`php cli/build-update.php keygen ...`) and store
   the secret key offline in two places (losing it means another rotation).
2. Endorse the new public key with the current secret key:
   `php cli/build-update.php endorse --secret-key=CURRENT_SECRET --new-public=NEW_PUBLIC`.
   Commit the new key to `releases/update-public.key` and publish the printed key,
   fingerprint and endorsement in the release notes of the first release signed with it.
   `php cli/build-update.php fingerprint --public=releases/update-public.key` prints the
   same fingerprint as `php cli/update.php fingerprint` on a shop (not `sha256sum` of the file).
3. On each shop, before applying that release:
   `php cli/update.php rotate-key --new-key=KEY --endorsement=SIG`. It refuses a key the
   shop's configured key did not endorse (there is no `--public-key` override), writes the new key into the file
   `update_public_key` points to (or prints the value to put into `config.php`), and
   revokes the old key in `update_storage_dir/revoked-update-keys.json`: a package
   signed with it is refused from then on. `php cli/update.php fingerprint` shows the
   trusted key's fingerprint; `doctor` fails on a revoked key.

If the old secret key was lost there is no endorsement: verify the signed tag
(`git -c gpg.ssh.allowedSignersFile=releases/allowed_signers verify-tag vX.Y.Z`, tags from
v2.1.1 on), compare `php cli/update.php fingerprint --public-key=<key file
from that tag>` with the release notes and replace the key by hand. A lost or possibly compromised key is also revoked in the code
(`UpdateKeyRotation::SHIPPED_REVOKED`, e.g. the v1.9.0 key); say so in the release
notes and do not apply packages signed with it that were not already verified.

Rollback refuses to
overwrite files changed after an update unless `--force` is supplied after
manual review. Rolling back an update that ran migrations restores the
pre-update database and loses every order and other write made since then, so
it is refused with a warning unless `--accept-data-loss` is supplied.

Before any file, snapshot or migration changes, the updater assembles a private
candidate in `update_storage_dir` (installed code, themes, `blocks/`,
`stores.json`, overlaid with the package; never `config.php`, databases, uploads
or storage) and renders checkout with the new core for every installed theme and
store. An incompatible theme or store block override is a `[BLOCK]` naming the
theme/store, block, scenario and the field to fix, e.g.
`aeon / store default / storefront/checkout / physical [countries]: ... Render
country_options ...`. There is no bypass flag: fix the installed template (or
ship the fix) and rerun `check`. An updater older than this gate cannot run it, so
for that first hop run the gate from the trusted new release tree:
`php /releases/X.Y.Z/cli/theme-check.php --installed=/var/www/shop --package=/releases/update-X.Y.Z`.

Code-only packages support SQLite, MySQL, and MariaDB. Migration packages use a
verified SQLite snapshot or, on MySQL/MariaDB, a transactional dump that must
successfully restore into a guarded disposable `*_update_probe` database before
any files change. See the standalone [AI update runbook](docs/AI_UPDATE_RUNBOOK.md)
for the v1.8.0 bootstrap, production state machine, MySQL privileges, maintenance
window, evidence, and rollback procedure.

---

## Tests

A zero-dependency test runner (no PHPUnit) covering services, the JSON API,
migrations, and an optional HTTP smoke pass.

```bash
git clone --recurse-submodules https://github.com/pietrobb/BareBonesEshop.git
cd BareBonesEshop
cp config.example.php config.php    # the suite reads the shop's config like CI does
php cli/test.php
```

In an existing clone without the `vendor/bbf` submodule run `git submodule update --init` first;
`cli/test.php` stops with that hint when `config.php` or `vendor/bbf` is missing. Contributing
(branches, the checks a PR must pass, browser tests): see `CONTRIBUTING.md`.

The runner creates its SQLite database and fixtures in the system temp directory
(`sys_get_temp_dir()`), not in the checkout, and deletes the database when it finishes.
The processes it starts use that database and a private directory of their own too, not the
database, jobs, invoices and logs named in your `config.php`.

- Exit code is **0** when all tests pass, **1** on any failure.
- The **HTTP smoke** block self-skips when no server is reachable at
  `SMOKE_URL` (default `http://localhost:8080`) — so the suite runs fully
  headless in CI. To include it locally, start `php -S localhost:8080 router.php` first.
- To test against MySQL, set `TEST_MYSQL_DSN` (and `TEST_MYSQL_USER` /
  `TEST_MYSQL_PASS`).

---

## Features

**Storefront** — catalog with categories, parametric/full-text search, product
detail with variants, cart, single-page checkout (sign-in and saved addresses for
customers), back-in-stock alerts, guest order-status lookup, multi-language &
multi-currency, immutable quote→order→payment→invoice→OSS VAT snapshots, coupons, SEO pack (dynamic `sitemap.xml`,
`robots.txt`, JSON-LD: Organization / WebSite searchbox / BreadcrumbList /
Product / AggregateRating). Absolute SEO URLs come from `app_url` only, never from
the request `Host` header; without `app_url`, `sitemap.xml` answers 503 and
`robots.txt` omits its `Sitemap:` line.

**Customer accounts** — registration, login, password reset, addresses, order
history, invoices, GDPR self-service (data export + erase), product reviews,
**wishlist**, **returns/RMA** requests, a pay-again link for unpaid orders, and an
account offer after a guest order.

**Admin back-office** — dashboard with a setup checklist and fix links; products
(variants, attributes, categories, brands, rich-text descriptions, duplicate),
CSV import/export and feeds; orders & fulfilment (manual orders, item editing,
shipments/tracking, payment links, awaiting-payment and abandoned-cart lists);
invoices; warehouses & stock with low-stock alerts; suppliers & purchase orders;
promotions, coupons and price lists; B2B companies and customer groups;
shipping/payment pricing engines; CMS pages and e-mail template editor; stores,
seller data and legal texts; reports with sales charts; GDPR tools, review
moderation, returns (RMA) and complaints, audit log; and **customer management**
(search, status toggle, per-customer orders/addresses/RMA). Admin accounts with
TOTP and role-based access control; statuses are shown translated, and the admin
works on phones.

**JSON API** (`/api/v1`) — 36 actions in the browser router (28 storefront, webhook and CSP
actions and 8 BBF option lists; extensions add their own `<code>.<name>` actions) with rate
limiting, CSRF on mutating requests and registry-routed payment/shipping webhooks, plus the
external machine API:

| Route | Use | Authentication |
|---|---|---|
| `/api/v1/storefront/<action>` | storefront JS (cart, checkout, shipping/payment, search, reviews, wishlist, consent) and extension actions `<code>.<name>` | session, CSRF on writes |
| `/api/v1/options/<name>` | option lists of BBF forms (`options_from`) | public |
| `/api/v1/webhooks/payment/<provider>` | payment notifications (Stripe, Comgate, GoPay, ThePay, PayU, ...); the Stripe events to select are in [docs/OPERATIONS_RUNBOOK.md](docs/OPERATIONS_RUNBOOK.md#stripe-webhook) | provider signature / status API |
| `/api/v1/webhooks/shipping/<carrier>` | carrier tracking notifications | carrier signature |
| `/api/v1/csp-report` | browser CSP violation reports | none (rate limited) |
| `/api/v1/products`, `/orders`, ... | external machine API ([`docs/openapi.yaml`](docs/openapi.yaml)) | API key, scopes |

PayU signs notifications with MD5 or SHA-256, whichever the POS is set to. Once the POS signs with SHA-256 (PayU
panel), set `payu_signature_algorithm = 'sha256'` (or `PAY_PAYU_SIGNATURE_ALGORITHM=sha256`): MD5-signed
notifications are then refused. Until then `cli/doctor.php` warns that MD5 is still accepted.

**Operations** — store-scoped provider registry for concurrent payment, shipping,
ERP, mail, and tax adapters; legacy single-adapter config remains supported. The
file queue freezes provider codes in order snapshots so retries use the original
provider. Merchant doctor/apply, config schema, liveness/readiness, structured JSON
logs, and complete generic HTTPS shipping/ERP contracts provide an AI-first
production path. Backups, migrations, and CLI tools live under `cli/`.

---

## Project layout

```
.
├── index.php              Storefront router
├── api/v1/index.php       JSON API (routes in src/ApiRoute.php)
├── admin.php              Admin back-office
├── account.php            Customer account portal
├── product.php · wishlist.php · page.php · sitemap.php · robots.php
├── router.php             Deny/rewrite router for `php -S` (development only)
├── config.example.php     Template for the untracked config.php (secrets, paths, providers)
├── stores.example.json    Sample stores; the shop's stores.json lives in private_runtime_dir (untracked)
├── catalog.json · shipping.json · pricing.json · layouts.json
├── config/                Config schema, backup, data retention, processors, VAT rates
├── src/                   Domain and infrastructure classes (Db, Security, Products, Orders, Rma, …)
├── adapters/              Provider interfaces; adapters/contrib/ holds the bundled implementations
├── migrations/            Forward-only schema migrations
├── lang/                  UI translations (sk, en, cs, de, hu, pl, …)
├── cli/                   CLI tools (setup, migrate, schema-build, seed, test, …)
├── deploy/                Sample nginx server block, Dockerfile and docker compose stack
└── .github/workflows/     CI (lint + test matrix on push/PR)
```

---

## Continuous integration

`.github/workflows/ci.yml` runs on every push and pull request:

- `php -l` on every tracked PHP file and the full `cli/test.php` suite on PHP **8.1 / 8.2 / 8.3 / 8.4 / 8.5**
  against a Redis service (live Redis queue tests), plus the static-analysis, i18n-parity and quality gates;
- PHPStan level 5 against `phpstan-baseline.neon` (run it locally exactly like CI with `cli/phpstan.sh`);
- the application, parity and updater suite on **MySQL 8.4 LTS** and **MariaDB 11.4 LTS** with a least-privilege user;
- Playwright e2e (Chromium, WebKit iPhone, Firefox) with axe WCAG 2.2 AA checks and Lighthouse budgets;
- a Docker image build smoke test.

Third-party actions are pinned to commit SHAs and container images (CI services, `deploy/Dockerfile`,
`deploy/docker-compose.yml`) to digests. `.github/dependabot.yml` proposes weekly updates for actions,
the deploy images and npm; Dependabot does not read workflow `services:` images, so refresh the
redis/mysql/mariadb digests in `ci.yml` by hand (`docker buildx imagetools inspect mysql:8.4`).

`.github/workflows/payment-gateway.yml` runs the real Stripe test-mode checkout when test keys are configured.

---

## License

Released under the [MIT License](LICENSE). The bundled `vendor/bbf` submodule
([BareBonesForms](https://github.com/pietrobb/BareBonesForms)) is MIT-licensed as well.
