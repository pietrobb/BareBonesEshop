# Packeta (Zasilkovna)

Delivery to Packeta pick-up points and Z-BOX: point choice in the checkout, labels, cancellation and tracking through
the Packeta Packet API. Written against docs.packeta.com (read 2026-11-30). Packeta has no sandbox; the API client was
checked against production on 2026-11-30, see [Checked with live credentials](#checked-with-live-credentials) (what the
documentation does not state exactly, each kept in one place in the code). The checkout widget in a browser and the
admin flow with a real order are still to be run, see [First test with real credentials](#first-test-with-real-credentials).

Nothing changes until Packeta is configured: without an API key and API password labels stay unavailable ("book the
parcel in the Packeta portal", or mock labels with `SHIP_MOCK_LABELS=1` for development), the checkout widget, its
Content-Security-Policy hosts and the tracking job stay off.

## What is implemented

| Part | Where | What it does |
| --- | --- | --- |
| Packet API client | `src/PacketaApi.php`, `src/PacketaApiException.php` | REST/XML over HTTPS POST to `https://www.zasilkovna.cz/api/rest`, no library. `createPacket`, `packetAttributesValid`, `packetLabelPdf`, `packetsLabelsPdf`, `packetStatus`, `cancelPacket`. Values escaped by DOM, control characters dropped; answers parsed with `LIBXML_NONET`, no entity substitution, any DOCTYPE refused (no XXE). Faults (`PacketAttributesFault` with its per-attribute faults, `IncorrectApiPasswordFault`, `CancelNotAllowedFault` …) become one readable admin message. 20 s timeout, no redirects, HTTPS only, 16 MiB answer limit. The API password is only in the request body: never logged, never in an exception. Tests inject a transport (`PacketaApi::setFixtureTransport()`). |
| Settings | `src/PacketaSettings.php`, Admin → Shipping → Packeta (`src/Entrypoints/Admin/PacketaAdmin.php`) | API key, API password, sender indication ("eshop"), label format (default `A6 on A4`), default parcel weight (1 kg), checkout widget on/off, tracking on/off. Stored in `packeta.json` in the private data directory (mode 0600); the password is encrypted like the SMTP password of `mail.json` (key derived from `admin_identity_key`) and never shown again. Environment variables win. Saving needs `shipping.manage` in every store (the settings apply to all stores), a CSRF token, and is audited without the key or password (only "set"). |
| Labels | `PacketaShipping::generateLabel()`, Admin → Orders → order → Shipments | "Create label" creates the packet (`createPacket`) and fetches its PDF (`packetLabelPdf`, configured format). The packet barcode (`Z…`) is the AWB and the tracking number of the order and parcel. The PDF is stored with the label and downloaded with "Download label" (`admin.php?p=shipping_label`), also once the parcel has shipped; a PDF that failed the first time is fetched again on download (the kind of label it was created as, `label_kind`). The label of an order whose customer was erased (GDPR) is fetched and printed but not stored again. Packeta's refusal reasons are shown in the admin. |
| Validate with Packeta | button next to "Create label" (Packeta order, API connected) | `packetAttributesValid` with exactly the data the label would send: a dry run, nothing is created. |
| Cancel | cancelling a planned parcel or the order (existing flows) | `cancelPacket`; a packet already handed in stays active (`CancelNotAllowedFault`) and is reported as a label still active, as for other carriers. |
| Tracking | `src/PacketaTracking.php`, `cli/worker.php` | Off by default. When on (and the API connected), the worker queues one `packeta_tracking` job at most every 3 hours. It asks `packetStatus` for up to 100 shipped Packeta parcels per store that are not final (least recently checked first) and records the status like a tracking webhook: 7 delivered → the label is delivered and the order once its last parcel is; 9 posted back, 10 returned, 11 cancelled, 17/18 rejected, 20 storage time expired → the label is `failed`, the admin is told once per status (dashboard incident `shipping.packeta_parcel_<returning|returned|cancelled|rejected|expired>` and an audit row); only 7, 10 and 11 are final, so a parcel posted back (9) or turning back (`isReturning`) is polled until it is returned (10). A run stops after 5 consecutive failed calls (incident `shipping.packeta_tracking_unavailable`) or after 120 s, and renews the job lease between calls. The order is not moved: receive a return with the existing "returned" transition once the goods are back. |
| Checkout widget | `PacketaShipping::pickupWidget()`, `CheckoutService::pickupView()`, `themes/default/blocks/storefront/checkout.html`, `themes/default/assets/storefront.js` | Off by default; needs the API key. For the Packeta shipping methods the checkout shows "Choose a pick-up point on the map": `Packeta.Widget.pick(apiKey, callback, {appIdentity, country, language, vendors: Packeta points + Z-BOX of the delivery country, weight, webUrl})`. The library loads on the first click only. The chosen point fills the existing `pickup_point` field (id) and `pickup_point_label` (shown text); a point with an `error` (vacation, full …) or of an external carrier is not taken. Without JS, or when the library cannot load, the stored point list (if any) is used. Both shipped themes (bookshop inherits the checkout). CSP gets `https://widget.packeta.com` in `script-src`, `frame-src` and `connect-src`, and `Permissions-Policy` allows `geolocation` for that origin ("find my location" on the map), only while the widget is on. Choosing a Z-BOX refreshes the payment methods (no cash on delivery there unless allowed). Without JavaScript only the stored point list works: with the widget on and no list the checkout says so, and the doctor warns (`shipping.pickup_points`). |
| Point check at order time | `ShippingService::choosePickupPoint()`, `PacketaShipping::verifyPickupPoint()` | A point of the stored feed is accepted from the feed. Any other point (a Z-BOX, or no feed stored) is checked with the widget validate endpoint (`POST https://widget.packeta.com/v6/pps/api/widget/v1/validate`) with the same options the widget used; not valid, reported with an error, in another country than the delivery address, with another id, or the endpoint unreachable → refused ("the chosen pick-up point is no longer available"). Cash on delivery is refused to a Z-BOX (unless allowed) and to a point the answer names no `group` for. The name is Packeta's (the label the browser posts is never used). The order keeps the point: id, name, address, street, city, zip, country, group. An admin edit of the order's lines keeps the point as it was checked (no call inside the stock transaction). |
| Point feed | `cli/packeta-pickup-points.php`, the worker (`OperationsTasks::refreshPickupPoints()`) | Takes the API key from `SHIP_PACKETA_API_KEY`, Admin → Shipping → Packeta, or Admin → Alerts & integrations (one key for everything, in that order). The worker refreshes it 4 times a day; Alerts & integrations also refreshes it at once. Without the widget the feed is required, as before. |
| Home delivery | `adapters/contrib/PacketaHomeShipping.php` (method and carrier `packeta_home`), migration `20261201090000_packeta_home_delivery` | The parcel goes to the customer's address. Each destination country has one Packeta carrier (`addressId` = carrier id), chosen in Admin → Shipping → Packeta → "Home delivery: carrier per country"; defaults SK Packeta Home (131), CZ `Zásilkovna domů` (106), AT Austrian Post (80), HU 4159, PL 4162, RO 4161, DE 13613 (Packeta's own "address delivery" there). The migration adds the method **inactive** to every price list that has Packeta, rates copied from Packeta's (the EUR list also AT/HU/PL/DE; `20261202090100_packeta_home_near_eu_currency` removes those four countries' untouched rows again where the default store's currency is not EUR) and COD linked as for Packeta: review the prices, then turn it on in Admin → Shipping. Offered only where the country has a carrier and, once the carrier list is stored, within its maximum weight, COD only with a carrier that takes it (`disallowsCod`), never a carrier needing customs data or dimensions. Checkout requires the phone (6 to 15 digits; every home carrier requires it, `requiresPhone`) and, to HU, a Hungarian one when written internationally, and checks the address against Packeta's limits: street at most 32 characters without the house number, house number 16, town 32, name and surname 32 each, and a house number in every street line (refused without one, whatever the carrier's `separateHouseNumber`). The packet carries `street`, `houseNumber` (parsed off the street: the number right after the street name; a flat, door or floor after it goes to `note`), `city`, `zip`; an address beyond the limits is refused on the label with what to correct, never cut. The label is the carrier's own (`packetCourierNumberV2`, falling back to `packetCourierNumber` → `packetCourierLabelPdf`, A6); a carrier without API labels gets Packeta's label. The kind, the courier number and the carrier's tracking number are stored with the label (migration `20261202090000_packeta_label_kind`). Tracking, validation and cancellation as for pick-up points. |
| Carrier list | `PacketaShipping::syncCarriers()`, the worker, `cli/packeta-pickup-points.php … carriers` | `GET /v5/{key}/carrier/json`: the available carriers without pick-up points, with max weight, COD, label, customs and size flags, stored as `carriers-home.json` next to the point feeds. Refreshed with the point feeds while a home-delivery method is active. |
| Doctor | `Setup::packetaChecks()`, `Setup::pickupFeedCheck()` | `provider.packeta` (connected / key only / not configured / password unreadable), `provider.packeta_sender` (connected without a sender), `provider.packeta_widget` (widget on without a valid key), `shipping.pickup_points` (a Packeta country without a stored point feed, also while the widget is on). |

Pick-up delivery offers Packeta's own points and Z-BOX (`addressId` = the point id); home delivery is the separate
method `packeta_home` (`addressId` = the country's carrier). External carriers' pick-up points are not offered.

### Packet data sent with a label

| Attribute | Value |
| --- | --- |
| `number` | The order number in letters and digits (`ORD-20261130-ABC123` → `ORD20261130ABC123`); with several parcels `S<shipment id>` is appended. |
| `name`, `surname` | The delivery name (the order's customer name when empty), cleaned to the allowed characters, last word = surname, max 32 each. |
| `company` | The delivery company, when any. |
| `email`, `phone` | The order's e-mail; the delivery or order phone as digits (a leading `+`/`00` kept as `+`). |
| `addressId` | The order's pick-up point id (an order without one is refused); for home delivery the destination country's carrier. |
| `street`, `houseNumber`, `city`, `zip`, `note` | Home delivery only: the delivery address, the house number parsed off the street (`Českomoravská 2408/1a` → `Českomoravská` + `2408/1a`, `Bratislavská 1, byt 4` → `Bratislavská` + `1`, note `byt 4`, `Lhota č.p. 12` → `Lhota` + `12`, `Hlavná 12-14` → `Hlavná` + `12-14`, `Fő u. 12. II. 4.` → `Fő u.` + `12`, note `II. 4.`, `ul. Długa 5 lok 3` → `ul. Długa` + `5`, note `lok 3`, a village without streets `Č.p. 45 Dolná Lehota` → `Dolná Lehota` + `45`; only `Č.p. 45` takes the town as the street), a numeric postal code without spaces. Street, house number and town within 32/16/32 characters (else the label is refused). |
| `currency` | The order currency. |
| `cod` | Only for an unpaid cash-on-delivery parcel (the amount the existing COD rules give the parcel): CZK in whole crowns, HUF in multiples of 5 forints, other currencies with two decimals, rounded half up. |
| `value` | Goods value of the parcel (the order subtotal for a single parcel). |
| `weight` | The parcel's goods weight in kg (order weight for a single parcel), else the default weight. |
| `eshop` | The sender indication, when set. |

## Configuration

| Setting | Admin → Shipping → Packeta | Environment (wins) | Default |
| --- | --- | --- | --- |
| API key (16 characters, client section → User support) | API key | `SHIP_PACKETA_API_KEY` | none |
| API password (server calls only; never put it in the widget) | API password (encrypted, never shown) | `SHIP_PACKETA_API_PASSWORD` | none |
| Sender indication ("eshop", client section → Senders) | Sender indication | `SHIP_PACKETA_SENDER` | none (required when the account has more than one sender) |
| Label format | Label format | — | `A6 on A4` |
| Default parcel weight | Default parcel weight (kg) | — | 1 kg |
| Checkout widget | checkbox | — | off |
| Tracking | checkbox | — | off |
| COD to Z-BOX | checkbox | — | off |
| Home-delivery carrier per country | select per country (text before the carrier list is stored); "none" = no home delivery | — | see "Home delivery" above |

A field set by the environment is shown read-only with the variable's name. The settings file is `packeta.json` in
`private_runtime_dir`; the password needs `admin_identity_key` (or `BBE_ADMIN_IDENTITY_KEY`) to be encrypted and
decrypted — a regenerated key makes it unreadable (the admin and the doctor say so; enter it again).
A staging clone (`cli/staging-clone.php`) does not copy `packeta.json` and reads the `SHIP_PACKETA_*` variables as
unset, so a staging shop never creates, cancels or tracks real packets. The tracking job needs the worker cron (`* * * * * php cli/worker.php`).

## First test with real credentials

Packeta has no sandbox: every call goes to production. A packet costs nothing until it is physically handed in, and
the account must be approved by Packeta before `createPacket` works.

1. In the Packeta client section (client.packeta.com) create a **dedicated test sender** under Senders (e.g.
   `bbe-test`) so test packets are easy to find and never mixed with real ones. Copy the API key and API password from
   User support.
2. In Admin → Shipping → Packeta enter the API key, the API password and the test sender's indication; keep the
   label format `A6 on A4`; leave widget and tracking off for now. Save. `php cli/setup.php doctor` should show
   `provider.packeta` as pass.
3. Store the point feed: `php cli/packeta-pickup-points.php SK` (and `CZ` …), or "Refresh pick-up points" in Admin →
   Alerts & integrations; it reports how many points were stored. The worker then refreshes them 4 times a day.
4. Place a test order in the storefront with a Packeta method and a real pick-up point (use your own name, e-mail and
   phone). A cash-on-delivery order also checks the COD rounding.
5. In the admin order, plan a shipment (Shipments), then press **Validate with Packeta** on the planned parcel. Expect
   "Packeta accepted the packet data. Nothing was created." A refusal lists every attribute Packeta refused
   (e.g. `eshop: …` = wrong sender indication, `IncorrectApiPasswordFault`, `addressId: …`). Fix and validate again.
6. Press **Create label**. The parcel shows `Packeta Z…`; **Download label** opens the PDF — print it once to check
   the format on your printer. The packet now appears under the test sender in the client section.
7. **Cancel it before anything is handed in**: cancel the planned parcel (or the order) in the admin. This calls
   `cancelPacket`; check in the client section that the packet is cancelled. If the admin reports the label as still
   active, cancel it in the client section.
8. Tracking: check one status by hand, e.g.
   `php -r 'require "src/autoload.php"; Bootstrap::initStoreContext("/", "", "default"); print_r(ShippingService::trackShipment("packeta", "Z1234567890"));'`
   (the cancelled test packet should answer status code 11). Then switch tracking on; `php cli/worker.php --once --verbose`
   prints "Packeta tracking job queued" at most every 3 hours and processes it on the next run. Real progress (in
   transit → delivered) is seen on the first real shipped parcel.
9. Widget: switch it on, open the checkout, choose the Packeta method and press "Choose a pick-up point on the map".
   Watch the browser console for Content-Security-Policy errors (hosts other than `widget.packeta.com`, see below).
   Pick a Z-BOX (not in the stored branch feed) and place the order: this exercises the widget validate endpoint. If a
   valid point is refused, the structured log has `packeta.widget_validate_failed` or `packeta.widget_point_refused`
   with Packeta's error codes, and the request/answer shape below needs adjusting.
10. Home delivery: review the "Packeta — home delivery" prices in Admin → Shipping and turn the method on; run
    `php cli/packeta-pickup-points.php SK carriers` (or Refresh in Alerts & integrations) and check the carrier per
    country. Order to your own address with your phone, Validate, Create label (the carrier's label), cancel it.
11. Hand the results (and any log lines, never the password) back to development; then replace the test sender with the
    real one in the settings.

## Checked with live credentials

On 2026-11-30 the API client of this branch was run against production with the merchant's account (sender
indication `<sender>`): the SK branch feed (981 points) and Z-BOX feed (2930), `packetAttributesValid` (valid, wrong
sender, wrong point, wrong password), one real packet (`createPacket` → label PDF → `packetStatus` 1 →
`cancelPacket` → `packetStatus` 11; the client section shows it `Stornovaná`), `packetsLabelsPdf`, and the widget
validate endpoint for a branch, a Z-BOX, an unknown point and a Z-BOX without the `zbox` vendor.

| # | Detail | Result | Code |
| --- | --- | --- | --- |
| 1 | The REST/XML endpoint takes `Content-Type: text/xml; charset=utf-8`. | confirmed | `PacketaApi::REQUEST_CONTENT_TYPE` |
| 2 | `createPacket` answer: `<result>` holds `id`, `barcode` (`Z` + id), `barcodeText` (`Z 442 9694 873`). | confirmed | `PacketaApi::parsePacketDetail()` |
| 3 | `cancelPacket` takes `<packetId>`. | confirmed | `PacketaApi::cancelPacket()` |
| 4 | `packetsLabelsPdf` takes its ids as `<packetIds><id>…</id>…</packetIds>`. | confirmed | `PacketaApi::packetIdsArgument()` |
| 5 | `PacketAttributes` children in the documented order. | accepted | `PacketaShipping::packetAttributes()` |
| 6 | The stored AWB is the barcode `Z…`; the packet id is the barcode without `Z`. | confirmed (label, status, cancel by barcode) | `PacketaApi::packetId()` |
| 7 | `packetLabelPdf` answers the PDF as base64 text in `<result>`. | confirmed (A6 on A4, 130 kB) | `PacketaApi::pdf()` |
| 8 | Widget validate request `{"apiKey", "options": {…widget options…}, "point": {"id"}}`. | confirmed | `PacketaApi::widgetValidateRequest()` |
| 9 | Widget validate answer `{"isValid", "point": {"name", "address": {"street", "city", "zip", "country"}, "country", "group"}, "errors": [{"code", "description"}]}` (codes seen: `NotFound`, `InvalidVendor`); the point has no `id`. | **the address is nested** — fixed, the order now keeps it | `PacketaApi::parseWidgetValidate()`, `PacketaShipping::verifyPickupPoint()` |
| 10 | The widget needs only `https://widget.packeta.com` in our CSP (map tiles load inside its own frame). | confirmed in Chrome: checkout → map → point chosen → order, no CSP error | `PacketaSettings::WIDGET_ORIGIN`, `PacketaSettings::cspSources()` |
| 11 | Widget options: `country` and `vendors` are both sent; `language` falls back to `en`. | confirmed (widget opened in the checkout, SK points and Z-BOX listed) | `PacketaShipping::widgetOptions()` |
| 12 | Status code mapping: 1 received data, 11 cancelled seen; a cancelled packet answers `isReturning` = `"1"` (the flag is chosen by the code, so it is reported as "cancelled"). Codes 2–10, 12–20 not seen yet. | partly | `PacketaShipping::trackingStatus()`, `PacketaTracking::FLAGGED` |
| 13 | `number` in letters and digits (`BBETEST20261130191313`). | accepted | `PacketaShipping::packetNumber()` |
| 14 | A national phone number without a country code (`0900123456` to an SK point). | accepted by `packetAttributesValid` | `PacketaShipping::phone()` |

Home delivery, also 2026-11-30, one real packet each (validate → create → courier number → carrier label → status →
cancel → status 11): SK Packeta Home (131), CZ `Zásilkovna domů` (106), AT Austrian Post (80), HU (4159, routed to
Express One). `packetCourierNumber` answers a bare `<result>number</result>`; `packetCourierLabelPdf` the PDF as base64.
HU refused a Slovak phone: "This carrier requires a valid phone number of the destination country" (hence the checkout
rule). The carrier list (`/v5/{key}/carrier/json`, 131 carriers, 48 kB) gives flags as the strings `"true"`/`"false"`
and `maxWeight` in kg.

Faults read as expected: a wrong sender is `PacketAttributesFault` `eshop_id: … Sender is not given`, a wrong point
`addressId: … Final pick up point is not valid`, a wrong password `IncorrectApiPasswordFault`, an unknown packet
`PacketIdFault`.

## Known gaps and next steps

- **Home delivery**: one carrier per country (no choice between two carriers in the checkout); the admin table lists
  the default countries and those saved; carriers needing customs data or parcel dimensions are not used; per-carrier
  prices are the store's rates of `packeta_home` per country, not Packeta's price list.
- **External carriers' pick-up points** (`carrierPickupPoint`, widget vendors with `carrierId`). Not offered; the
  widget only lists Packeta points and Z-BOX, and the checkout refuses an external point.
- **Z-BOX feed**: only the branch feed is synced; Z-BOX points come from the widget (checked with the validate
  endpoint). Syncing `/v5/{key}/box/json` would let them be checked without the endpoint.
- **ZPL labels** (`packetLabelZpl`) and **bulk label printing** (`packetsLabelsPdf` exists in the client, no admin UI).
- **CSV import** for the client section: skipped (format not verified).
- **Backups**: `packeta.json` is not in the backup set (`BackupService`); after a restore enter the settings again.
- Packet extras not sent: `note`, `adultContent`, `deliverOn`, `size`, customs `attributes`/`items`.
- Tracking is a poll (Packeta pushes nothing): at most every 3 hours, 100 parcels per store and run; the API's rate
  limits are not documented.
- `packetCourierNumberV2` (home-delivery labels) is not checked live yet: its answer is read as `courierNumber` and
  `courierTrackingNumber`; a fault falls back to `packetCourierNumber` (checked live).
- The widget validate request carries no cash-on-delivery option (the docs name only the `NoCashOnDelivery` error): the
  shop's own rule decides (Z-BOX setting, unknown point kind refused).
- Home delivery has no separate house-number field in the checkout: the house number is parsed off the street line.
