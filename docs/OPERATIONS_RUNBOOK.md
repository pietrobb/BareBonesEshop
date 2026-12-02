# Production operations runbook

This runbook defines the minimum operated-production contract for BareBonesEshop. It does not claim that repository tests validate live DNS, TLS, mail, payment, carrier, ERP, PIM, WMS, mount durability, or operator paging.

## Objectives and signals

| Objective | Target | Signal | Alert |
|---|---:|---|---|
| Store availability | 99.9% successful readiness probes over a rolling 30 days | external `GET /readyz` every minute and `service_ready` | critical when readiness fails |
| Backup RPO | no more than 24 hours of data loss | `backup_age_seconds` | critical when no backup exists, storage cannot be listed, or age exceeds 86,400 seconds |
| Restore RTO | restore service within 60 minutes of the restore decision | incident timeline plus disposable restore drill duration | critical when the operator cannot complete the restore procedure within 60 minutes |
| Queue health | fewer than 100 pending jobs and no unresolved failed jobs | `queue_pending`, `failed_jobs` | warning at configured thresholds |
| Commerce integrations | no unresolved payment, mail, or webhook incidents | `payment_incidents`, `failed_mail`, `webhook_incidents` | payment is critical; mail and webhook failures are warnings |
| Payment funnel | customers who choose online payment reach the gateway and pay | `payment_online_started`, `payment_online_redirected`, `payment_online_paid` (real orders older than 30 minutes, last 24 hours; synthetic smoke orders excluded) | critical `payment_session_failing` when ≥ 3 online orders got no gateway session; critical `payment_funnel_stalled` when ≥ 3 got a session and none was paid |
| Browser policy | the browser blocks nothing the shop needs | `csp_violations`, `csp_form_action_violations` from `report-uri`/`report-to` (`/api/v1/csp-report`, last 24 hours) | critical `csp_form_action_violation` on a blocked form target (a dropped gateway redirect) reported by ≥ 2 distinct clients (`csp_form_action_critical`) or in ≥ 5 reports in total (`csp_form_action_reports_critical`; behind a proxy/CDN without `trusted_proxies` all reports share one client IP); warning `csp_violations_high` at 20 |

The availability SLO is calculated by the external probe system; the application emits the current bounded signal and never invents historical availability. Tune thresholds in `monitoring` only after measuring normal traffic. A threshold change is an operational policy change and must be reviewed.

## Enable monitoring

Monitoring is optional and does not affect storefront, checkout, stock, tax, or order correctness.

1. Keep `adapters.metrics` as `null` to print a snapshot only, or set it to `JsonlMetricAlert` to publish JSON lines.
2. Set `metrics_log_file` to an absolute private path outside the application/document root.
3. Run `php cli/monitor.php` from the application root every five minutes, in the application user's crontab like the worker and the backups (step 1 of "Root" in the README). Exit `0` means no critical alert; exit `2` means a critical signal or collection failure.
4. Configure the host log shipper or scheduler to page on critical JSON records or exit `2`. The repository deliberately does not require an observability vendor.
5. Restrict the log to the application user and the monitoring shipper. Rotate it with the host's normal log policy.

Example deployment configuration:

```php
'adapters' => [
    // existing adapters...
    'metrics' => 'JsonlMetricAlert',
],
'metrics_log_file' => '/srv/private/bareboneseshop/logs/metrics.jsonl',
'monitoring' => [
    'backup_rpo_seconds' => 86400,
    'queue_pending_warning' => 100,
    'failed_jobs_warning' => 1,
    'failed_mail_warning' => 1,
    'payment_incidents_critical' => 1,
    'webhook_incidents_warning' => 1,
    'payment_funnel_window_seconds' => 86400,
    'payment_funnel_grace_seconds' => 1800,
    'payment_funnel_min_started' => 3,
    'csp_window_seconds' => 86400,
    'csp_form_action_critical' => 2,
    'csp_form_action_reports_critical' => 5,
    'csp_violations_warning' => 20,
    'synthetic_token' => '<at least 32 random characters from the deployment secret store>',
],
```

Do not expose the JSONL file over HTTP. Public `/healthz` and `/readyz` remain deliberately non-sensitive.

CSP reports need a valid absolute `app_url`; the endpoint stores only directive, blocked origin (no path or query), document path and time, keeps 7 days, and is rate limited. A violation repeated within one report batch is stored once, and at most 100 reports per reporting IP and 2000 per store are stored an hour, so a report flood cannot grow the table without bound. Browser-extension noise is dropped. Each report also keeps a salted hash of the reporting IP: `csp_form_action_violations` counts distinct reporters (`csp_form_action_critical`, default 2), so that signal cannot be raised by one client posting forged reports. The endpoint is unauthenticated, though, and a second signal exists for shops behind a proxy/CDN that is not listed in `trusted_proxies` (every report then carries the proxy IP and counts as one reporter): while `trusted_proxies` is empty, `csp_form_action_violation` also fires when the raw number of blocked form-action reports reaches `csp_form_action_reports_critical` (default 5) and they arrived in at least two separate requests (`csp_form_action_report_requests`). **One client can raise that fallback** by posting a few forged reports, so treat the alert as "verify checkout now", not proof of a broken CSP. Configure `trusted_proxies` when a proxy sits in front of the shop: the raw-count fallback is then disabled and only distinct reporters alarm; setting `csp_form_action_reports_critical` to `0` disables the fallback too. The daily `cleanup` worker job also purges reports older than 7 days, so retention holds on sites that stop receiving reports.

## Merchant alerts: e-mail and Telegram

`incident_alerts` (enabled, recipients) e-mails technical incidents to the merchant; `php cli/monitor.php` sends them every five minutes. Set `incident_alerts.telegram` (`bot_token` from @BotFather, `chat_id` of the chat, group or `@channel`) to get the same alerts in Telegram too, for a failure on the live shop that needs a fast reaction. Keep the token in deployment secrets; it is never logged. Each channel is delivered on its own: a Telegram outage does not hold back the e-mail and the other way round, and the retry sends only to the channel that failed. The message carries the shop host, severity, code, store, count, time and correlation ID, no customer data. Run `php cli/monitor.php --probe-alerts` after setting it up: a critical test incident must arrive on every channel.

What is reported besides the server-side incidents:

- **A storefront page that dies** (uncaught exception or fatal error): critical `storefront.crashed` with the exception type and file:line (not its message); the customer gets a plain 500 page. A failing API call (cart, shipping rates, checkout, webhooks) is critical `api.failed`.
- **JavaScript errors in customers' browsers** in the shop's own scripts (a theme that no longer fits the core after an upgrade breaks the cart without any server error): `storefront.js_error` with the script name and line only, at most three per page view, rate limited per IP and per shop. Browser add-ons and foreign scripts are dropped. An alert is sent when `incident_alerts.browser_errors` (default 5) arrive within `window_seconds`. The endpoint is public, so a report is only a hint: the script must be served from a configured host of the store (`app_url` or the store's `domains`, never the request's `Host` header), each client (IPv4 address or IPv6 /64) counts once per window, a store records at most 120 reports an hour, and the browser-error alert repeats at most once per `browser_cooldown_seconds` (6 h). Incidents and idle alert states are deleted after `retention_days` (90) by the daily cleanup job.

## Post-deploy checkout smoke

Run after **every** deploy and update, before announcing the release, and after any rollback:

```sh
BAREBONES_SYNTHETIC_TOKEN=... php cli/smoke-checkout.php --base-url=https://shop.example --product=<in-stock product id> \
    --checkout-path=/pokladna --expect-gateway=https://checkout.stripe.com
```

The script adds the product to a cart, opens the checkout page, submits the HTML form with an online payment method and requires a `302` to the gateway origin **allowed by the checkout page's own CSP `form-action`** — the check a browser applies silently. It also requires `/?page=checkout-cancel` and `/checkout/cancel` to exist and opens the gateway URL (`--no-fetch-gateway` skips that). Exit `0` = pass, `1` = a check failed (deploy is not done: roll back or fix forward), `2` = usage/configuration error.

The request carries `X-BareBones-Synthetic` with `monitoring.synthetic_token`. The shop then flags the order `is_synthetic`, sends no customer or merchant mail, emits no ERP/webhook events, refuses offline payment methods, and cancels the order with its stock reservation released as soon as the gateway session exists. Without a configured token (≥ 32 characters) every checkout is a normal order, so never run the smoke against production without it.

Whatever later touches a synthetic order (a late gateway webhook, an admin action) cannot make it leave the shop: it records no domain event (no webhook, ERP or stock event), the worker drops its mail, merchant notice, invoice, download, ERP and payment-link jobs, the ERP API neither lists nor finds it, and the CSV order export, dashboard and sales reports skip it. The gateway session itself is real but unpaid; it expires at the gateway.

Synthetic orders are deleted by the daily cleanup job once they are a day old. `php cli/synthetic-orders.php` lists the synthetic orders older than an hour (`--older-than=MINUTES`) with what would happen to each; `--delete` deletes them now. A synthetic order still pending (the smoke died before closing it) is closed first, its stock released. Only an order flagged `is_synthetic`, cancelled, that took no money and has no invoice, refund, shipment, return, withdrawal or complaint is deleted, with its items, payment attempts, checkout sessions, consents and mail log; the audit log keeps an entry, and the stock ledger keeps its reservation and release (they net to zero). Any other synthetic order is listed with the reason and kept (exit `1`): one that took money was paid at the gateway by someone — refund it there, then cancel it.

## Staging copy and the upgrade path

An upgrade is tried on a staging copy of the live shop first: the same server, the same code, theme, extensions, store settings and uploads, the live data — in **its own database** (a SQLite copy, or a second MySQL database on the same server) and its own private directory. Nothing the staging writes reaches the live shop; experiment there freely.

```sh
# in the LIVE shop's root, as the shop's owner; --dry-run prints the plan and writes nothing
STAGING_PASSWORD='at-least-12-chars' php cli/staging-clone.php --target=/srv/www/shop/test --url=https://shop.example/test \
    [--private-dir=/srv/shop-private-staging] [--mysql-database=shop_staging] [--retention-days=30] [--refresh]
```

- **Isolation:** the private directory defaults to `<private_runtime_dir>-staging` and may not overlap the live one or the web root; the target must be empty or an earlier copy of the same shop (`.bbe-staging.json`, refreshed only with `--refresh`), never a code directory of live. `config.php` and `.env` are never copied; the staging `config.php` is written fresh. Live's backups, updates, jobs, logs and cache stay behind. The SQLite database is copied with `VACUUM INTO` (one consistent snapshot while live keeps selling); MySQL with a single-transaction dump imported into `--mysql-database`, which must not be the live database (an existing one is replaced only with `--refresh`).
- **What the copy does not do:** every page asks for the staging password (HTTP Basic, user `staging`, the password kept only as a hash) and is `noindex`; `robots.txt` disallows everything. Mail goes to the log sink; outbound webhooks, ERP, carrier and mail providers, merchant alerts and stock/cart e-mails are reset to the defaults of `config.example.php`; supplier feeds are disabled; live's queued jobs, undelivered events, webhook deliveries, admin sessions and incidents are cleared. Live payment credentials are dropped. Test-mode ones are kept: `sk_test_…`, an explicit `gopay_env = 'sandbox'`, `thepay_env = 'demo'`, `payu_env = 'sandbox'` or `comgate_test = true` that no `PAY_*` variable overrides. Test credentials put into the staging `config.php` survive a refresh. On the copy, the `PAY_*`, `STRIPE_*`, `SHIP_*`, `SMTP_*`, `SES_*`, `MAIL_*`, `ERP_*` and `TELEGRAM_*` environment variables read as unset (`SHIP_MOCK_LABELS`, `MAIL_FROM` and `MAIL_REPLY_TO` stay; `SHIP_PACKETA_POINTS_DIR` is live's directory, so the copy keeps its Packeta points in its own private cache). Live's Alerts & integrations settings (`operations.json`: Telegram chat and token, alert and notification addresses, Packeta key), `mail.json` and `packeta.json` are not copied. Of live's root files only the shop's own scripts and data are copied (`index.php`, `admin.php`, …, `stores.json`, `catalog.json`, …): a local `auth.json`, `api_keys.php` or `adminer.php` and `robots.txt` stay behind. The copy keeps live's `admin_identity_key`: its admins' TOTP secrets are encrypted with it. Each store's own alerts (`incident_alerts` with Telegram), `merchant_notifications` and gateway keys are removed from the copy's `stores.json`. No ERP, PIM or WMS provider runs on the copy. It has its own session cookie (`BBESTAGINGSID`, scoped to its path) and session files (`<private>/sessions`). A directory live keeps outside its root and private directory (`uploads_dir`, `cache_dir`, …) moves into the copy. Prefer a subdomain to a path on live's host: pages of a theme or extension under test run with the host's origin. The copy's worker needs no cron: test with `php <copy>/cli/worker.php --once`.
- **nginx:** live's rules in `deploy/nginx.conf` match the root only. A copy under `/test` gets the same rules for its path in `<private>/nginx-staging.conf`; add `include <private>/nginx-staging.conf;` as the **first** line of live's `server { }` block and reload nginx. Without it, `/test/vendor/`, `/test/cli/`, `/test/src/` and `/test/stores.json` are served and PHP in `/test/uploads/` runs. Apache reads the copied `.htaccess`. The worker's daily cleanup asks for `<url>/vendor/bbf/README.md` (a file of the copy): until that is refused (401, 403 or 404), Admin → Alerts & integrations (on nginx) and `php cli/setup.php doctor` warn.
- **Personal data and retention:** the copy holds live's customers. It serves no page and runs no job `--retention-days` (default and at most 30) after its clone or refresh. The live shop records every copy it makes in `<private_runtime_dir>/staging-copies/` (paths, database, expiry, the copy's config as live wrote it) and maintains it daily by that record alone — never by the copy's own `.bbe-staging.json` or `config.php`, which the staging site can change. Live's worker does it in its daily cleanup job; without a worker add it to **live's** daily cron, run as the account that made the copy:

  ```bash
  15 3 * * * php /srv/www/shop/cli/staging-clone.php --maintain
  ```

  It applies the erasures made on live since the last run to the copy (`gdpr_events`: the account by id, a guest by the salted hash of the e-mail): **live's own** `cli/staging-erasures.php` runs on the copy's database with the copy's recorded config and an empty environment (it never runs the copy's code). Once the copy has expired, it deletes the copy's database and its invoices, logs, jobs and sessions — only at the recorded paths, and never where one of them is live's root, private directory, database, backups or another path in live's config. A clone that did not finish is maintained too, and a copy left behind when the admin's target or database changed stays recorded until it has expired. A warning that the copy has another GDPR salt means live created its salt after the clone, so erased guests cannot be found on the copy: refresh it. State this retention in the records of processing. A copy made before R68 is recorded at its first maintenance when its private directory is the default `<private_runtime_dir>-staging`; one made with another `--private-dir` must be refreshed once (`--refresh --private-dir=…`). One clone or maintenance runs at a time (`staging-copies/.lock`).
- **MySQL:** a refresh replaces only the copy's own database: the one live recorded for it (before R68: the one in its `config.php`), holding the `bbe_staging_copy` table. A copy made before R66 has no such table; drop its database yourself, then refresh.
- **Refresh** before every upgrade (`--refresh`): the code and data are taken from live again; files live no longer has are dropped; the password and the staging's test credentials stay.
- **Without a command line** (R66): Admin → Alerts & integrations takes the same target, URL, MySQL database, retention and password, checks them as the command does and queues the clone (the password's hash waits in `staging-copies/`, not in the job); it needs the e-mail settings permission in every store and the admin's current password, as do the Telegram and Packeta sections. One request at a time: a clone whose job stopped (the web worker's time limit) shows as failed. The worker — cron or `operations.web_worker` — makes or refreshes the copy and the page shows its outcome, its log and every recorded copy. The daily cleanup job maintains them, so no cron line is needed. A pass of the web worker may run at most 5 minutes: a large shop still needs the command line. Applying live's erasures on the copy needs `proc_open` and the PHP command-line binary; without them the maintenance is reported as failed (an incident), and the copy is still deleted when it expires.

The upgrade path (no rollback on staging — only an alert, a fix and a new try):

1. `php cli/staging-clone.php … --refresh` — staging is live as it is now.
2. On the staging copy: `php cli/update.php check --package=<release>` and `php cli/update.php apply --package=<release>`.
3. `LIVE_BASIC_AUTH=staging:<password> BAREBONES_SYNTHETIC_TOKEN=… php cli/live-scenarios.php --url=https://shop.example/test --alert-shop=<live root>` (the scenarios below). A failure alerts and stops here: fix, build a new package, start again at 1.
4. When everything passes: `php cli/update.php apply --package=<the same release>` on **live** — the package verified on staging, never the staging tree or its database. Live's own database runs the migrations (the updater backs it up first and swaps atomically).
5. The short check on live right away: `php cli/smoke-checkout.php` and `php cli/live-scenarios.php --url=https://shop.example --alert-shop=<live root>` with the synthetic token. The synthetic order stays inside the shop (no e-mail, event, export or stock effect) and is deleted by the daily cleanup (`php cli/synthetic-orders.php --delete --older-than=0` removes them now). A failure on live alerts by e-mail and Telegram at once; it is **not** rolled back automatically — decide (fix forward or `php cli/update.php rollback --snapshot=…`).

## Post-upgrade browser scenarios

The checkout smoke speaks HTTP; a theme that no longer fits the core scripts (a cart count that refreshes only after a reload, a checkout button the script does not find) answers every request with `200`. After every upgrade, first on the staging copy and then on the live shop, run the customer paths in real browsers against the shop **with its own theme and data**:

```sh
npm ci && npx playwright install chromium webkit          # once, on the machine that runs the scenarios
BAREBONES_SYNTHETIC_TOKEN=... php cli/live-scenarios.php --url=https://shop.example/test \
    --alert-shop=/srv/shop --alert-ssh=deploy@shop.example
```

Desktop Chromium and WebKit on an iPhone go through: home page and the product's category, the product page, add-to-cart (no reload, and **every** cart link of the theme shows the new count), the cart and its link to the checkout, the checkout form, the checkout up to the payment gateway (only with the synthetic token — see the smoke above: the order stays inside the shop and is deleted the next day; without the token this step is skipped, never submitted), search, the account sign-in page (`LIVE_ACCOUNT_EMAIL` / `LIVE_ACCOUNT_PASSWORD` also sign in), every language version, the sitemap and robots. A JavaScript error, a console error, a CSP violation or a `5xx` on the shop fails the scenario. The theme contract — the `data-` attributes and classes the core `storefront.js` and checkout need — is checked on the way: a missing required one fails, a missing optional one is listed as a warning. The product is found by the core's Product JSON-LD on a page linked from the home page; `--product=/kniha/slug`, `--category=` and `--search=` override. A password-protected staging takes `LIVE_BASIC_AUTH=user:password`.

The report (`<private_runtime_dir>/live-reports/<time>-<random>/report.md`, 0700, with screenshots of each failure next to it; without a readable shop config a per-user directory in the temp directory; `--report-dir` must lie outside the shop and its document root) names what failed. `LIVE_TRACE=1` also keeps a Playwright trace of each failure: it holds the staging password, the synthetic token, the account password and cookies, so delete it when done. Exit `0` = pass, `1` = a scenario failed, `2` = usage/configuration error. Nothing is rolled back: on a failure `--alert-shop` runs `php <shop>/cli/monitor.php --scenarios-failed=N` there (over `ssh` with `--alert-ssh`). The shop records a critical `deploy.scenarios_failed` incident and sends it at once on its own channels (see the merchant alerts above), without waiting for the worker, and prints `deploy.scenarios_failed delivered=mail,telegram` (or `none`). The runner trusts only that line, not the monitor's exit code: an upgrade may have broken exactly the database, the queue or the mail the shop alerts with. Unless the shop confirmed Telegram, `BBE_ALERT_TELEGRAM_BOT_TOKEN` and `BBE_ALERT_TELEGRAM_CHAT_ID` send the failed scenarios to Telegram directly; when no channel took the alert the runner prints `NO ALERT WAS DELIVERED` on stderr. Fix, deploy again, run again.


## Stripe webhook

In the Stripe Dashboard (Developers → Webhooks) add the endpoint `<app_url>/api/v1/webhooks/payment/stripe` and put its signing secret (`whsec_…`) into `stripe_webhook_secret`. Without a secret of at least 16 characters the endpoint answers `503` and books nothing. `charge.refunded` also needs `stripe_secret_key`: when the event does not embed the charge's refunds, the shop lists them through the Stripe API. Select these events; the shop answers any other event `200` and ignores it:

| Event | What the shop does |
| --- | --- |
| `checkout.session.completed` | marks the order paid when the session's amount and currency match the order (a mismatch is refused with `500` and an incident) |
| `checkout.session.async_payment_succeeded` | the same for a delayed payment method (SEPA Direct Debit) |
| `checkout.session.async_payment_failed` | marks the payment failed; the unpaid order expires and releases its stock |
| `charge.refunded` | books each succeeded refund of the charge once, by its Stripe refund id (a refund the shop requested carries `bbe_refund_key` in its metadata and is booked as that refund) |
| `refund.created` | books a refund created as succeeded (a card refund made in the Stripe Dashboard) by its id, without waiting for the charge's refund list; a pending one is booked by its `refund.updated` |
| `refund.updated` | books a refund once it succeeds; a refund that fails or is canceled releases the shop's refund in flight and raises a critical `payment.refund_failed` incident |
| `charge.refund.updated` | the same as `refund.updated` (older API versions send this name) |
| `charge.dispute.created` | marks the payment disputed and logs the dispute in the order's audit log |

Without `refund.updated` a refund Stripe answers `pending` (SEPA, bank transfers) is booked only when the next `charge.refunded` lists it as succeeded, and a refund that fails later is never released. Answers Stripe retries (with backoff, for up to three days): `503` when the order is not known yet (the event is parked, `202` once it gives up) and when a `charge.refunded` lists no refunds and the Stripe API cannot list them either (`payment.webhook_deferred` warning naming the order). A deferred event is counted in the webhook inbox of the order's store; after 5 deliveries it is `dead` and raises a critical `payment.webhook_deferred_dead` incident with the order number — book the refund by hand if no later delivery does (a later one that can still closes it). A redelivered event is answered `already_processed`.

A refund in Stripe's own state while the shop has the payment `disputed` (partial refund) or `failed` (a capture the shop missed) is booked too; the second raises a critical `payment.refund_after_failed` incident, because the shop thought the payment had failed.

## Refunds at GoPay, ThePay and Comgate

These providers take no idempotency key, so the shop never sends the same refund twice. When the answer to a refund call is lost (a timeout after the provider may have executed it), the retried job asks the provider for the payment: a payment it reports refunded in full settles a refund of the whole remaining balance. Anything else (a partial refund, Comgate, a payment still paid) ends the job with a critical `payment.refund_outcome_unknown` incident naming the order. Check the refund in the provider's portal, then on the order click **Confirm refund paid** (it was executed) or **Not paid out** (it was not: the request is released and the money can be refunded again). Setting the payment to "paid" by hand also releases a refund in flight; refunds booked before it stay booked.

## Refunds paid back by hand (bank transfer, cash on delivery)

A return of an order without a payment id is paid out by the merchant: "Refunded" issues the credit note and the payout waits on the order page (**Refunds awaiting payout**) until **Payout sent** (or **Don't send**, which reverses the credit note with a document titled *Credit note reversal* that moves no money). The list names where the IBAN came from. One typed on the public withdrawal form (anyone who knows the order number and e-mail can use it) is paid to only after the customer confirmed it through the link e-mailed to the order's address; until then the row says so and offers no **Payout sent**. A return opened without an IBAN (cash on delivery withdrawn from while the parcel was on its way) e-mails the same link to give it. An IBAN the customer gives by phone or letter is entered with **Set IBAN**.

A withdrawal from all of the order's goods refunds the delivery with the return of the last goods (Act 102/2014 § 10, Directive 2011/83/EU art. 13): what the order paid for delivery, at most the cheapest standard delivery offered with the order (recorded at checkout; for orders placed before this was recorded, the offer at the time of the refund, with the free-shipping threshold met by the goods' price after discounts; in-store pickup does not count). Returns of all goods opened through the account within the withdrawal period count as a withdrawal without a separate statement. A purchase with a company, company ID or VAT ID in the billing details is a business purchase: no delivery is refunded automatically. The extra cost of a faster delivery or of cash on delivery the customer chose is not refunded (§ 10(3), art. 13(2)). A partial withdrawal refunds no delivery. Refund more by hand on the order page when your terms promise it.

**Open legal question — the cash-on-delivery fee.** The shop does not refund the cash-on-delivery payment fee on withdrawal: it treats it as the extra cost of a payment option the customer chose. § 10(1) of Act 102/2014 obliges the seller to refund "all payments received … including the costs of delivery and other costs and fees", which may be read to include it. Have your lawyer confirm the reading; if the fee is owed, refund it by hand on the order page.

## Backup and restore

### Daily backup

1. Provision an off-site SFTP/NFS/SMB/encrypted object-storage mount outside the application root.
2. Create `.bbe-offsite-backup-target` on the mounted target, which the application user (the web server user PHP-FPM runs as, e.g. `www-data`, step 1 of "Root" in the README) must be able to write: it runs the backups.
3. Configure `backup_storage_adapter` as `MountedBackupStorage` and `backup_storage_dir` as the mount path. Credentials remain in the host mount, never in application config or Git.
4. Schedule `php cli/backup.php --gc` at least daily in the application user's crontab (`crontab -u www-data -e`, never root's) and monitor `backup_age_seconds`. Without that line the worker (cron or `operations.web_worker`) makes the day's backup itself and then applies the GDPR retention (`operations.scheduled_backup`, `operations.scheduled_gdpr_retention`); a backup the web worker's time limit stops is reported as `backup.scheduled_time_limit` (the alert says what to do: make the backup in the admin, Settings → Backups, which also downloads a whole backup as one `.tar` (database, files archive and their metadata), stores such a file uploaded on another server, and restores a listed backup without a command line, or run `cli/backup.php` from cron, or ask for a longer `max_execution_time`), and doctor's `operations.backup` warns after 26 hours without a backup and fails after 72. Where another account owns the application root and runs updates and migrations, it writes the private directory through the web server user's group (setgid directories, `umask 002` for both; "Root", step 2, in the README), never by owning it.
5. Treat `backup_probe_failed`, `backup_missing`, and `backup_rpo_breached` as critical. `MountedBackupStorage` fails closed if the sentinel disappears, preventing silent local fallback.
6. A restore from the admin (Settings → Backups) that is killed or fails half-way keeps the shop closed (503) except for Settings → Backups, where it is run again. The admin who started it signs in there with a copy of their sign-in (username, password hash, encrypted TOTP secret) written before the restore to `<backup_recovery_dir>/admin-sign-in.json` (0600), not from the database the restore was replacing: on MySQL/MariaDB a failed import can leave that database empty. Only that admin signs in until a restore completes, which removes the file; a restore started with `cli/restore.php` removes it too.

Each backup is a database copy (`.db` VACUUM INTO for SQLite, `.sql` single-transaction dump for MySQL/MariaDB) plus a companion `<backup>.files.tar` with issued invoice PDFs, uploads, the GDPR salt file, `stores.json` (stores and sellers), the merchant's legal texts, the sold digital files, `config.php` (database, payment gateway and API secrets), the jobs not done yet (`pending/`, `processing/` and `failed/` of the file queue) and `themes/`. The files come from `invoice_storage_dir`, `uploads_dir` (default `<shop>/uploads`), `gdpr_salt_file`, `private_runtime_dir` (its `stores.json` — else the one in the shop root — `legal/` and the e-mail settings), `digital_assets_base_dir` and `jobs_dir` in `config.php`, plus the shop's `config.php` and `themes/`; set `"include_files": false` in `config/backup.json` to back up the database only (default `true`; a restore then has no files archive to apply). **The files archive is sensitive:** the GDPR salt is the secret behind every pseudonymised GDPR record, so anyone holding it can re-link erased customers to their hashes. It also holds `config.php` (the database password, `admin_identity_key`, payment gateway and API keys: whoever reads it can sign in as staff and move money) and `themes/`, which is PHP the shop executes: a theme file changed in a backup runs on the shop after a restore. Store backups only on encrypted, access-reviewed targets and never attach them to tickets or chat. Encrypt them before they leave the server (an encrypted bucket or volume, or `age`/`gpg` on the copies), keep the storage write-protected from the shop's other accounts, and keep the SHA-256 list `cli/restore.php --list` prints (the database backup's and, on its `files=` line, the files archive's) somewhere the backup storage cannot change it: the restore verifies each backup against the metadata stored next to it, which someone who can replace the backup can replace too, so compare both SHA-256 values with your own list before you restore (`sha256sum <backup> <backup>.files.tar` on a local copy prints the same values). After a restore, review `<backup_recovery_dir>/from-backup/<time>-<random>/themes/` (the restore prints the directory) before you move a theme file into place.

### Retention

`php cli/backup.php --gc` (and `auto_gc_on_backup`) rotates backups by `retention` in `config/backup.json`: `daily`/`weekly`/`monthly` (newest per day/week/month), `minimum_kept` newest always, the newest `pre_migration` (default 5) `pre-migration` backups, and the newest `manual` (default 10; 0 = no limit) `manual` backups for `manual_max_age_days` (default 180; 0 keeps them forever). `cli/update.php apply` and `cli/update.php backup` keep the newest `update_snapshots_keep` (default 3) update snapshots with a database copy in `update_storage_dir`, as many of updates of code only, plus the installed release's. **Personal data erased or scrubbed for GDPR stays in older backups and update snapshots until they rotate out**; state that retention period in the records of processing, and do not restore a backup to resurrect erased data (re-run the erasure after a restore).

### Restoring with `cli/restore.php`

```bash
php cli/restore.php --list                                            # restore points, newest first: full SHA-256, and a files= line with the files archive's size and SHA-256
php cli/restore.php 2026/10/16/eshop-20261016-020000.db               # SQLite database
php cli/restore.php 2026/10/16/eshop-20261016-020000.sql --i-stopped-writers   # MySQL/MariaDB database
php cli/restore.php <backup> --files                                  # database, then the files archive
php cli/restore.php <backup> --files-only                             # only the files archive
php cli/restore.php <backup> --files-only --force                     # also overwrite differing live files
```

Every restore first downloads the backup and verifies its metadata identity, size and SHA-256, and takes a `pre-restore-snapshot` backup of the current database (`--skip-snapshot` skips it for SQLite only; a MySQL/MariaDB restore refuses it). `--latest` picks the newest uncompressed backup, never its `.gz` copy and never a `pre-restore-snapshot` (restore a snapshot by its path). A refused or rolled-back restore leaves no snapshot behind, and retention GC rotates scheduled backups only: snapshots, `pre-migration` and `manual` backups never take their slots.

**Run `cli/restore.php` as the application user** (the web server user PHP-FPM runs as, which owns the private runtime directory and whose crontab runs the worker and the backups: step 1 of "Root" in the README), e.g. `sudo -u www-data php cli/restore.php ...`. Restored files keep the mode, owner and group of the file they replace, or take them from the directory they land in (new files without execute bits); only root can give a file another owner, and a user only a group it is in. Never start it as root: root must never run PHP of a tree another account can write (use `sudo -u` with `Defaults use_pty` in sudoers, the default from sudo 1.9.14, so the step cannot type into root's terminal, or `bbe-step <shop root> restore.php …` with `deploy/bbe-step.sh` installed root-owned outside the tree, which switches to the owner of the application root before any PHP runs). A restore started as root anyway runs as the owner of the application root (every CLI step does, through `cli/cli-only.php`, code in the tree and so only a second line of defence), unless root owns a tree in which no other account can change any file or directory. A restore (and an update rollback of the SQLite database) that cannot give the replacement the owner and group of the file it replaces is refused before anything changes, naming the file and its owner: run it as that owner, or hand the files to the step's user for the restore and back afterwards, as `deploy/docker-setup.sh` does for the Docker sample (`chown` the database, uploads and private directories to the app root's owner, restore, `chown` them back to `www-data`).

- **SQLite:** `PRAGMA integrity_check` on the copy, then an atomic swap under the exclusive `<db>.maintenance` gate, which refuses while any other process holds the database.
- **MySQL/MariaDB:** MySQL has no lock that proves nobody else is writing, so the restore is refused unless you stop web traffic (maintenance page), workers and cron and pass `--i-stopped-writers`. The dump is imported into the scratch database `backup_mysql_restore_scratch_database` (default `<db_name>_restore_scratch`; it must not exist) and each table must hold exactly the rows the dump carries. Only then is `db_name` dropped, recreated with the dumped character set/collation, re-imported and proven identical (schema, row counts, extended content checksums) to the scratch copy; if that fails, the dump of the current database taken just before is re-imported automatically and verified (same schema, exactly the rows that dump carries). Once `db_name` has been dropped, a failed restore keeps that dump (mode 0600) in the private recovery directory `backup_recovery_dir` (default `<private_runtime_dir>/restore-recovery`) and prints its path; if the automatic re-import failed too, recreate `db_name` with its character set and import that file with the `mysql`/`mariadb` client, then delete it. Dumps containing a top-level `USE`, `CREATE`/`ALTER`/`DROP DATABASE`, or a mysql client command (`SOURCE`, `SYSTEM`, `\!`, ...) are refused before anything is imported. Sessions still connected to `db_name` are refused when the server shows them (other users' sessions are visible only with the `PROCESS` privilege). The scratch database is dropped afterwards; one a killed restore left behind (its `scratch-<name>.marker` is in the recovery directory) is dropped by the next restore, any other existing one is refused. A killed backup or restore also leaves its `bbe-backup-*` staging directory in the system temp directory; the next backup or restore removes it. A database cannot be renamed and `RENAME TABLE` cannot move triggers, views or routines across schemas, so the live database is replaced, not swapped.
  Required grants for `db_user`, scoped to the two schema names: `ALL PRIVILEGES` on `db_name` and on the scratch database (create/drop the schema, create tables, triggers, routines, events, insert). For example: `GRANT ALL PRIVILEGES ON shop.* TO 'shop'@'%'; GRANT ALL PRIVILEGES ON shop_restore_scratch.* TO 'shop'@'%';`. With binary logging on, importing triggers/routines as a non-SUPER user also needs `log_bin_trust_function_creators=1`.
- **Files (`--files`, `--files-only`):** the archive's SHA-256, size and entry count are verified, then it is extracted into a private staging directory by a strict reader that accepts only regular files and directories with relative paths (absolute paths, `..`, links and devices refuse the whole archive). Each file goes to the directory configured *now* (`invoice_storage_dir`, `uploads_dir`, `gdpr_salt_file`, `private_runtime_dir`, `digital_assets_base_dir`); a symlinked or non-directory path component below that directory, a non-regular target or an unwritable directory refuses the restore before anything is written (if a write still fails, the error lists the files already written). Identical files are skipped; if any live file differs from the backup nothing is written unless `--force`. Files that are not in the backup are kept. These sources are never written over the live files, even with `--force`: a differing `config.php` (it would point the shop at the old server's database), a differing theme file (the release may have changed it), the e-mail settings `mail.json`, `stores.json` (stores, sellers and the bank account of every bank-transfer instruction), the shipping settings `shipping-methods.json`, the GDPR salt, a differing legal text (shown unescaped) and every job of the queue go to a private directory of that restore, `<backup_recovery_dir>/from-backup/<time>-<random>/` (`config.php`, `mail.json`, `stores.json`, `shipping-methods.json`, `legal/…`, `themes/…`, `jobs/…`; `backup_recovery_dir` defaults to `<private_runtime_dir>/restore-recovery`), never into the web root; the restore warns and lists each copy with the path the shop reads it from, compare them and move what you need by hand. `written:` counts the files written into the shop, `set aside:` the copies. The copies of a restore stay at least 30 days and until five newer restores have set copies aside. The restore creates that directory itself, exclusively and 0700, and refuses when `from-backup` is a symlink or the directory does not resolve inside `backup_recovery_dir`. Scripts (`.php`, `.phtml`, `.phar`, `.cgi`, …) and dotfiles (`.htaccess`, `.user.ini`) of `themes/` and `uploads/` that the live tree does not hold identically are never restored into those web-served directories, not even missing ones: they go to `<backup_recovery_dir>/from-backup/<time>-<random>/themes/…` and `…/uploads/…` (the restore lists them as quarantined). Everything set aside is created 0600 in 0700 directories. Whether a source is one file or a directory comes from this shop's configuration, not from the backup's metadata. Theme files the live `themes/` lack are set aside too (a forged backup could add a child theme template, such as a `checkout.html` with its own script); so are a legal text, `mail.json`, `stores.json`, `shipping-methods.json` or GDPR salt the live shop lacks (a forged one would send the SMTP login of `config.php` and every password-reset link to another server) and the jobs even on a new server whose queue is empty (a forged `payment_refund` or `email_send` would run as soon as the worker starts). After a restore onto a new server, move into the queue only the pending jobs you recognise (`cli/worker.php` runs every job in `jobs/pending`), and move the GDPR salt and `stores.json` into place by hand (`mv <copy> <live path>`; `php cli/setup.php doctor` fails `backup.set_aside` and lists each copy the shop still lacks, the legal texts and jobs included, with what it stops; `setup.php apply` would start the shop on the example stores instead). Until the salt is moved in, the shop does not start a new salt that would not match the restored records: cookie and checkout consents and the GDPR audit trail are recorded without their hash, and erasures are refused with the reason. The restore names the salt's copy in `<gdpr_salt_file>.pending` (readable, next to where the salt belongs) for a shop that runs as another user than the restore and cannot list its 0700 directories; a recovery directory the shop cannot list is not taken as empty either. Move the salt in readable by the web server user; the `.pending` note goes once the shop reads the salt. The doctor also reports what a killed restore left (`backup.restore_leftovers`): a MySQL rollback dump, the SQLite live database moved aside (`<db>.pre-restore-<hex>.rollback`) and a MySQL scratch database (its `scratch-<name>.marker`). Replacing the GDPR salt with an older one changes every pseudonym computed after that backup, so restore it only together with the matching database.
- **Invoice numbers after restoring an older backup:** the invoice and credit-note counters continue after the highest number issued before the restore (the replaced database's), so no number is issued twice; the restore prints a `WARNING: Number series …` line per series naming the numbers whose documents the restored database does not have (their PDFs stay in `invoice_storage_dir`). A newly numbered document never overwrites a PDF already at its path: the existing file is kept as `<number>.superseded-<time>-<id>.pdf`. **On a new server, or after the database was lost,** there is no replaced database to continue from: the counters continue after the backup's numbers, so invoices and credit notes issued after the backup get their numbers again (the warning cannot name them). Before reopening, find the last numbers really issued (your accounting, the PDFs in the old `invoice_storage_dir`, the sent invoice e-mails) and raise `last_number` of each series in `invoice_number_counters` (or `invoice_counters` on an older schema) to them (`last_number` is the running number without prefix and year: 123 for the 123rd invoice of the year), e.g. `UPDATE invoice_number_counters SET last_number = 123 WHERE store_id = 'default' AND type = 'invoice' AND year = 2026 AND last_number < 123;`.
- **New MySQL/MariaDB server (disaster recovery):** write `config.php` for the new server, then run the restore as above; when `db_name` does not exist yet, `cli/restore.php` creates it empty (`db_user` needs the `CREATE` privilege on it) and imports the backup into it. It is created only after `--i-stopped-writers` and your `yes` (or `--yes`; `--quiet` only shortens the output and still asks); a refused or declined run leaves the server without it.

### Monthly disposable restore drill

Never run the drill against a production database.

1. Record the newest off-site backup identity, checksum metadata, start time, code SHA, and operator.
2. Create a disposable host/runtime with the same PHP and database family. Stop all disposable workers.
3. Download and restore through `BackupService`; do not manually bypass metadata, SHA-256, size, or SQLite integrity checks.
4. Run migrations only if the restore output reports an older schema, then run `php cli/test.php` and the critical browser checkout smoke against the disposable service.
5. Verify order/customer counts appropriate to the selected snapshot, invoice readability, stock-ledger consistency, and that no outbound provider credentials are enabled.
6. Record finish time, measured RTO, integrity result, pending migrations, test result, and destroy the disposable environment through the platform's normal approved lifecycle.
7. Escalate if the drill exceeds 60 minutes or any integrity/business invariant fails.

## Incident response

1. Acknowledge critical alerts within 15 minutes. Record UTC start time, alert code, store, release SHA, correlation ID, and incident commander.
2. Freeze deploys. Do not delete queue rows, logs, backups, uploads, invoices, or database files.
3. Check `/healthz`, `/readyz`, `php cli/monitor.php`, the admin operational dashboard, structured logs, mount sentinel, disk space, database connectivity, queue worker status, and the current provider status pages.
4. For a payment incident, stop automated fulfillment for affected orders but do not mark orders paid manually without provider evidence. For queue/webhook failures, preserve payloads and retry only through idempotent application mechanisms.
   A critical `tax.oss_threshold_failed` means the 10 000 EUR OSS threshold of a store with OSS off could not be counted: until the database answers again, its checkout and manual orders refuse distance sales (the buyer is told the VAT cannot be determined now) instead of charging the seller's VAT. The exception in the incident names the failing query; then run `php cli/setup.php doctor` (`database.oss_threshold_cache`, `stores.oss_threshold.<store>`).
5. If data integrity is uncertain, stop writers and take a fresh backup before repair. Choose restore only when the recovery point is understood and approved.
6. Communicate impact, affected interval, mitigation, and next update time. Use correlation IDs rather than customer secrets in tickets or chat.
7. After recovery, verify readiness, monitoring status, checkout smoke, queue drain, payment reconciliation, stock ledger, tax snapshot, and invoice totals. Record a post-incident timeline and corrective action.

## Restore and rollback decision

- **Configuration rollback:** restore the last reviewed deployment configuration through the deployment system; never copy secrets into Git.
- **Code rollback:** deploy the last known-good immutable release SHA using a normal fast-forward/release process. Do not use force-push or destructive Git cleanup on the server.
- **Database migration rollback:** follow the migration's explicit compatible path. If no safe down migration exists, deploy forward-compatible code or restore the approved pre-migration backup in a stopped-writer window.
- **Data restore:** requires incident commander approval, confirmed recovery point, stopped writers/workers, checksum/integrity verification, and a documented reconciliation plan for transactions after the recovery point.

Rollback is complete only when readiness is green, the critical browser smoke passes, queues are controlled, provider callbacks reconcile, and metrics contain no unexplained critical alert.

## Release evidence checklist

### Automatically reproducible in repository/CI

- PHP lint and `php cli/static-analysis.php`.
- `php cli/test.php`, including backup integrity, storage-neutral off-site restore drill, metric thresholds, adapter path safety, VAT snapshots, invoice and stock invariants.
- `php cli/quality-gates.php` and Playwright customer/admin/updater smoke with axe and Lighthouse.
- SQLite, MySQL 8.4, MariaDB 11.4, PHP 8.1-8.5 CI jobs.
- Checkout critical path: cross-origin browser checkout in Chromium, WebKit (iPhone) and Firefox; for releases touching the critical-path files listed in `docs/PRODUCTION_QUALIFICATION.md`, also the *Payment gateway (Stripe test mode)* workflow.
- Reproducible benchmark/load/failure profiles and clean Git diff checks.

### Required live operator checks

- `php cli/smoke-checkout.php` against the deployed shop passes, and the first `php cli/monitor.php` after deploy shows no `payment_*` or `csp_*` critical alert.
- DNS/TLS, CDN/proxy headers, production filesystem permissions and disk alerts.
- Real off-site mount durability, retention, encryption, access review, and a timed restore from the deployed target.
- External readiness SLO calculation and paging delivery to the on-call destination.
- Payment authorization/capture/refund and signed webhook with live-provider test facilities.
- Mail delivery, bounce handling, carrier label/tracking, and configured ERP/PIM/WMS contracts.
- Manual keyboard-only browser pass at 200% zoom, visible focus, landmarks, form errors, checkout, account, invoice download, and admin critical flows.
- Merchant legal identity, production tax registrations/rates, invoice numbering, rounding, reverse-charge/OSS/export wording, and accounting reconciliation.

### Tagging and publishing a release

The update runbooks start from "an LF export of the signed tag", so every release tag is signed and verified
before anything is built from it. Tags from v2.1.1 on are signed with the SSH key listed in
`releases/allowed_signers` (fingerprint `SHA256:+6NmgAQLsyy8akzFUqhZuzHqgHZ7cR/Yrz1VbRpyEik`); its private part
is kept offline with the update signing key, never on a server:

```bash
git -c gpg.format=ssh -c user.signingkey=<tag-signing-ed25519 private key> tag -s vX.Y.Z -m "BareBonesEshop X.Y.Z"
git -c gpg.ssh.allowedSignersFile=releases/allowed_signers verify-tag vX.Y.Z   # must print "Good \"git\" signature"
git push origin vX.Y.Z
git archive vX.Y.Z | tar -x -C /trusted/bareboneseshop-X.Y.Z
php cli/build-update.php fingerprint --public=/trusted/bareboneseshop-X.Y.Z/releases/update-public.key
```

Give in the release notes the tag key fingerprint above and the update key fingerprint exactly as
`build-update.php fingerprint` prints it: it is what `php cli/update.php fingerprint` shows on every shop. Verify
with an `allowed_signers` copy you already trust (an earlier release or these notes), not only with the one inside
the tag being checked. Tags up to v2.1.0 are annotated but not signed.

Record the release SHA, CI run URL, all six job results, browser/WCAG evidence, benchmark profile, restore-drill evidence, operator, timestamp, remote SHA, and clean `main`. A repository-green result is not a substitute for the live-provider checks above.
