# Delivery by Bolt

Every Sokoni delivery is carried out by a Bolt driver, booked by Sokoni through the **Bolt Ride Booker API** and paid from Sokoni's Bolt Business account. The Sokoni Driver app and own-driver dispatch are retired (git tag `pre-bolt-sokoni-drivers` keeps them). Returns are in [RETURNS.md](RETURNS.md); the production deploy is [RELEASE.md](RELEASE.md) (dark release), then [RELEASE-live-tracking.md](RELEASE-live-tracking.md) (live tracking, flat fee, Android sign-in).

Everything here is **dark**: off by default, and invisible to everyone outside the test until you switch it on.

## 1. How a delivery goes

```
buyer checks out with "Delivery" (Bolt)         the fixed delivery fee, the ETA
                                                and the shop's return policy
shop accepts (existing button)                  job priced: Bolt's cheapest category with an ETA,
                                                fixed fee = the estimate's upper bound    pending_quote -> pending_payment
buyer pays the delivery fee in the app          Pay now (mobile money)                    -> awaiting_ready
shop marks the order ready (existing button)    Bolt ride booked at once, fresh fare_id   -> pending_driver (SEARCHING)
Bolt                                            DRIVER_ON_ROUTE_TO_CLIENT                 -> driver_assigned
                                                ARRIVED_AT_CLIENT (at the shop)           -> arrived_at_shop
                                                DRIVING_WITH_CLIENT (parcel in the car)   -> on_the_way
                                                COMPLETED                                 -> delivered, order completed, receipt fetched
```

- **Goods money** goes from the buyer to the shop directly, as before. Only the delivery fee goes through Sokoni.
- **Payment and readiness can come in either order.** The ride is booked when the second one happens.
- **Bolt's "client" is the shop.** Sokoni books the ride with the shop as the rider (shop name + phone) and the customer as the destination. Bolt books only for a **mobile number in E.164**, so the shop needs one before it can accept a Bolt delivery order: the owner's phone, else the shop's WhatsApp number (`+2556…`/`+2557…`; `0754 123 456` is tidied to `+255754123456`). Without one, Accept answers 422 `shop_phone_invalid` with a message in the owner's language saying where to add it (Settings → Phone number, or Edit profile → WhatsApp number), the same message lands in their inbox (once an hour at most), and the buyer is never asked to pay. The note to the driver says: `Sokoni order SK…. Collect parcel from shop, hand to customer: <name> <phone>. Chukua mzigo dukani, mkabidhi mteja.` The phone is the one the buyer gave at checkout (or their account phone).
- **What the buyer sees:** the Bolt driver's name, car, plate and photo, a call button while the driver is on the job, **Track on Bolt** (Bolt's tracking page) while the ride runs, and, from driver assigned until Bolt completes the ride, **Track live on the map**: Sokoni's own map with the shop, the drop-off and the driver moving, the ETA, the timeline, the call button and Track on Bolt (§ 4, "Live tracking").
- **What the shop sees:** whether the fee is paid ("pack it and tap Mark as Ready"), then the Bolt driver and the tracking link until pickup. Never the fee, the drop-off or the buyer's phone.

### Money

- **The buyer pays a fixed delivery fee.** It is the **upper bound** of Bolt's estimate when the shop accepted, rounded up to a whole shilling. Checkout shows the fee as it stands and says it is fixed; the shop's acceptance confirms it, the buyer sees it before paying, and it never changes after that, whatever Bolt's trip finally costs. Sokoni keeps any difference and covers any shortfall.
- **Bolt's own prices are admin-only.** The estimate range, Bolt's receipt, `final_cost` and `cost_difference` are never in a buyer's or a shop's API response, and the app never shows them. (`payment.receipt` in the buyer view is the buyer's own payment of the fixed fee.)
- After COMPLETED, Bolt's receipt is fetched (retried for 3 days; Bolt says usually minutes, sometimes 24 h+). `final_cost` and `cost_difference = fee − final_cost` are stored for admins. A negative difference means Sokoni paid more than it collected. Admin → **Commerce → Bolt deliveries** has a "Bolt charged more than the customer paid" filter. The live tracking map, Pay now and the order screen follow the same rule: the fixed fee, never Bolt's range, receipt or a "can be lower" note.
- **Refunds are recorded, not paid automatically.** A paid fee is marked `refund_status = pending` when the buyer switches to pickup, when the delivery is cancelled before the parcel leaves the shop (including after Bolt couldn't deliver), or when a payment arrives after the delivery was already cancelled. An admin pays it and taps **Mark refund paid**.
- **Buyer cancels after Bolt assigned a driver:** Sokoni keeps `SOKONI_DELIVERY_BUYER_CANCEL_FEE` (default TSh 1,000) to cover Bolt's own cancellation charge, and refunds the rest. A shop or admin cancel refunds in full.
- **Unpaid fee:** a delivery still unpaid 20 minutes after the price was set (`SOKONI_DELIVERY_UNPAID_TIMEOUT_MINUTES`) is cancelled with its order. Nothing is ever booked on Bolt before payment, so there is nothing to cancel there.

### When Bolt can't do it

| What happened | Buyer sees | Buyer can |
|---|---|---|
| No category with an ETA, or Bolt `NO_DRIVER_FOUND` | No Bolt driver available | Book again, switch to pickup, cancel |
| `AREA_NOT_SERVICED` / `NO_MATCHING_CITY` | Bolt does not deliver on this route | Switch to pickup, cancel |
| `CLIENT_DID_NOT_SHOW` (driver couldn't collect at the shop) | Couldn't collect at the shop | Book again, switch to pickup, cancel |
| `PAYMENT_BOOKING_FAILED` (Sokoni's Bolt account) | We could not book a driver | Book again, switch to pickup, cancel. **Support is alerted (critical log).** |
| `CANCELLED` / `CLIENT_CANCELLED` before pickup | Bolt cancelled the trip | Book again, switch to pickup, cancel |
| `CANCELLED` with the parcel in the car | Sokoni support will contact you | Nothing in the app. **Critical log; an admin handles it.** |
| `CANCELLED` with reason `FRAUD_DETECTED` | Bolt stopped this trip for a safety review | Nothing in the app (`fraud_detected`). **Critical log; an admin reviews it.** |
| `INVALID_PHONE_NUMBER` at booking (shop's number refused) | We could not book a driver | Book again once the shop fixed its number (the shop owner is told), switch to pickup, cancel |
| Bolt says the ride is no longer active (`INACTIVE_RIDE_REQUESTED`, `MISSING_ORDER`) | Bolt cancelled the trip (before pickup) / Sokoni support will contact you (parcel in the car) | Before pickup: book again, switch to pickup, cancel. In the car: **critical log; an admin handles it.** Tracking stops either way. |
| Bolt 429 / 5xx / unreachable | (nothing yet) | Retried 1, 2, 4, 8… minutes apart by `delivery:tick`, up to `BOLT_MAX_BOOKING_ATTEMPTS` (5), then "could not book" |
| `INVALID_PAYMENT_METHOD`, 401/403 (Sokoni's Bolt account) | (nothing yet) | Kept for a retry; **critical log**: an admin fixes the Bolt Business account or the credentials |
| Bolt refuses the request (400, validation) | We could not book a driver | Book again, switch to pickup, cancel |

A paid fee is refunded in full on switch-to-pickup or cancel in all of these. "Book again" reuses the paid fee and books with a new `fare_id`. Every Bolt error on a delivery's admin timeline starts with what it means and what to do (e.g. "Check the shop's location pin" for `NO_MATCHING_CITY`), followed by Bolt's code, message and `x-bolt-tracking`.

**Cancelling:** before the parcel leaves the shop the Bolt ride is cancelled first, after a fresh read of its state, so a parcel that left the shop a few seconds ago is never cancelled from a stale status. Once the parcel is in the car (Bolt `DRIVING_WITH_CLIENT`) only an admin can cancel, and Sokoni no longer cancels the Bolt ride.

- **Bolt's cancellation fee is admin-only.** Just before every cancel Sokoni asks `GET /rides/cancellation_fee?ride_id=…` and keeps the answer on the delivery's admin timeline and in its Money section ("Bolt's cancellation fee (admin only)"). The buyer never sees it: their timeline shows status changes only, and a buyer cancelling after a driver was assigned pays at most Sokoni's own fixed `SOKONI_DELIVERY_BUYER_CANCEL_FEE`. If Bolt doesn't answer, the cancel goes ahead and the timeline says so. (Return rides: logged.)
- **Bolt refuses because of the ride's state** (`ORDER_INVALID_STATE_FOR_CANCELLATION`): the ride is read again, as Bolt says. A parcel that has just been collected stays on its way (the buyer gets 409 `cannot_cancel_in_transit`); a ride that has just finished stays delivered.
- **Bolt refuses for another reason** or can't be reached: the delivery is still cancelled in Sokoni and the failure goes on the timeline (`provider_cancel_failed`) for an admin to check the bill.

## 2. Flags (dark launch)

| `.env` | Default | Meaning |
|---|---|---|
| `BOLT_ENABLED` | `false` | Master switch. Replaces the old `DELIVERY_ENABLED`, which is no longer read. |
| `BOLT_TEST_PHONES` | empty | Comma-separated E.164 numbers. **Set:** only these accounts see delivery and returns, and a delivery order needs **both** the buyer and the shop owner on the list, so no real shop is ever sent a driver it doesn't expect. **Empty:** everyone. |
| `DELIVERY_RETURNS_ENABLED` | `false` | Returns ([RETURNS.md](RETURNS.md)). Needs `BOLT_ENABLED` too. |
| `REVIEW_ACCOUNT_PHONE` | (existing) | The App Store review account **never** sees delivery or returns, even if it is in `BOLT_TEST_PHONES`. |

For anyone outside the launch the API behaves exactly as it did before delivery existed:

- every `/api/delivery/*`, `/api/returns*`, `/api/shop/return-policy` and `/api/webhooks/bolt` route answers like a route that doesn't exist (404 with Laravel's "The route … could not be found.", signed in or not)
- checkout ignores `fulfilment` and `delivery_phone` without validating them
- no order, shop or product response carries a delivery or return field (orders only show `fulfilment` on a Bolt order)
- the scheduler registers nothing new while there is neither `BOLT_ENABLED` nor a `BOLT_CLIENT_ID`

This was checked by replaying 26 requests the live apps make against production's code and this branch: identical, apart from the new `GET /api/features` and one fix already on `feature/delivery` (`POST /api/orders` now returns `status: "pending"` and `payment_status: "unpaid"` instead of `null`; see [RELEASE.md](RELEASE.md) § "What changes for the live apps").

**The app asks the server.** `GET /api/features` returns `{ delivery_enabled, returns_enabled }` for the signed-in user (plus the returns Terms state while returns are on). The app shows delivery and return UI only when it says so. Guests, older servers and errors all mean "off".

## 3. `.env` keys

Enter them on the server yourself. They are never committed, and none of them ever ships inside the app.

```
BOLT_ENABLED=false
DELIVERY_RETURNS_ENABLED=false
BOLT_TEST_PHONES=
BOLT_CLIENT_ID=
BOLT_CLIENT_SECRET=
BOLT_ENV=sandbox
BOLT_SANDBOX_UUID=
BOLT_WEBHOOK_TOKEN=
```

| Key | Where it comes from |
|---|---|
| `BOLT_CLIENT_ID`, `BOLT_CLIENT_SECRET` | ridebooker.bolt.eu → Ride Booker API → **Renew**. Write the secret down: Bolt shows it once. |
| `BOLT_ENV` | `sandbox` or `live`. |
| `BOLT_SANDBOX_UUID` | `php artisan bolt:sandbox create` (sandbox only; see § 5). |
| `BOLT_WEBHOOK_TOKEN` | A long random string you make up (e.g. 48 characters), **a different one on each server**: staging's (sandbox) token is never production's (live). You give it to Bolt with that server's webhook URL (§ 4, "Webhooks"). Empty = the webhook route doesn't exist. |

Optional overrides (defaults in `api/config/delivery.php`): `BOLT_LIVE_BASE_URL`, `BOLT_SANDBOX_BASE_URL`, `BOLT_ESTIMATE_VERSION` (`v2`; `v1` goes back to the older estimation endpoint), `BOLT_PAYMENT_METHOD` (`business`; empty = not sent), `BOLT_CANCEL_PATH`, `BOLT_CANCELLATION_FEE_PATH` (default `rides/cancellation_fee`), `BOLT_LOCATION_PATH` (default `rides/location`), `BOLT_LOCATION_CACHE_SECONDS` (5), `BOLT_WEBHOOK_IPS` (default Bolt's three: `18.197.164.122,18.184.149.227,3.120.3.19`), `BOLT_MAX_BOOKING_ATTEMPTS`, `BOLT_TIMEOUT_SECONDS`, plus Sokoni's own `SOKONI_DELIVERY_MAX_DISTANCE_KM` (10), `SOKONI_DELIVERY_BUYER_CANCEL_FEE` (1000), `SOKONI_DELIVERY_UNPAID_TIMEOUT_MINUTES` (20).

**Payment:** the delivery fee, and a buyer-paid return ride, are collected with Pay now through **Dalipay** mobile money when `PAYMENT_PROVIDER=dalipay` (§ 8). With `none` (production today) there is no Pay now, and the sandbox `fake` gateway is refused in production whatever `.env` says. Either way an admin can record a fee paid outside the app (M-Pesa to the company number) in **Bolt deliveries → Record fee paid** (returns: **Record ride fee paid**), which books the ride exactly like an in-app payment.

## 4. Under the hood

- **Auth:** OAuth2 client credentials at `https://oidc.bolt.eu/token`, form-encoded, scope `ridebooker:api`. The token is cached for 80% of Bolt's `expires_in` (8 of 10 minutes today) and fetched again, once, on a 401.
- **Estimate → book:** estimation with the two stops (shop, customer). The cheapest category whose `eta` is not null wins. Booking always estimates **again** and creates the ride with that new `fare_id` at once (`fare_id`s expire in 5 minutes and are single use), with exactly the estimated stops, the shop as the rider (mobile E.164), `note_to_driver` and `payment_method: "business"`. The checkout price is cached for 2 minutes without its `fare_id`. If Bolt refuses a `fare_id` (`INVALID_FARE_ID`, `FARE_ID_DECRYPTION_ERROR`) it estimates once more, never twice. An estimation answer without an `estimations` list is an error on the admin timeline, not "no driver".
- **Paths** (base `https://node.bolt.eu/ride-booker-api`, sandbox `https://node.bolt.eu/ride-booker-api-sandbox`; every sandbox call has `/sandbox/` after the version and `?uuid=BOLT_SANDBOX_UUID`; a test pins all of them):

  | Call | Live | Sandbox | Source |
  |---|---|---|---|
  | Estimate | `POST /reseller/v2/rides/estimations` | `POST /reseller/v2/sandbox/rides/estimations?uuid=` | Bolt's current docs (v2); the Sept 2025 guide showed v1. `BOLT_ESTIMATE_VERSION` |
  | Create | `POST /reseller/v1/rides` | `POST /reseller/v1/sandbox/rides?uuid=` | Guide |
  | Details | `GET /reseller/v1/rides?ride_id=` | `GET /reseller/v1/sandbox/rides?uuid=&ride_id=` | Guide |
  | Driver location | `GET /reseller/v1/rides/location?ride_id=` | same under `/sandbox/` | Path per Bolt's current docs; response fields read defensively (§ 6) |
  | Cancellation fee | `GET /reseller/v1/rides/cancellation_fee?ride_id=` | same under `/sandbox/` | Bolt's current docs; response fields read defensively, Bolt's whole answer kept |
  | Cancel | `POST /reseller/v1/rides/cancel` `{ ride_id }` | same under `/sandbox/` | Body to check against the OpenAPI file (§ 6) |
  | Receipt | `GET /reseller/v1/rides/receipt?ride_id=` | same under `/sandbox/` | Guide |
  | Sandbox create / destroy | | `POST /reseller/v1/sandbox/control/create`, `…/control/destroy { uuid }` | Guide |
  | Sandbox ride state | | `POST /reseller/v1/sandbox/rides/control/state?uuid= { ride_id, ride_state }` | Guide |

- **Tracking:** `delivery:track` runs every 10 seconds (Bolt's fair-use limit for ride details) and reads every running ride. A ride Bolt calls inactive or unknown (`INACTIVE_RIDE_REQUESTED`, `MISSING_ORDER`) is no longer polled: Bolt says "stop polling", so the delivery fails as `ride_inactive` (book again) or `ride_inactive_in_transit` (support). The buyer's and the shop's own screen polls refresh a ride too, at most once per 10 seconds per ride. `delivery:tick` (every minute) settles payments, cancels unpaid deliveries, retries quotes and bookings, and fetches receipts. Both are registered only once Bolt is switched on or has credentials, because a sub-minute task keeps `schedule:run` alive for the whole minute. On cPanel, check the account's CPU/entry-process limits when you switch Bolt on.
- **Live tracking:** the buyer's map polls `GET /api/delivery/orders/{order}/location` every 5 seconds while it is open and the app is in the foreground, and stops when the ride ends. The server asks Bolt's ride-location endpoint (`GET {base}/reseller/v1/{BOLT_LOCATION_PATH}?ride_id=…`; Bolt allows it every second) at most once per ride per 5 seconds, whoever polls: the answer is cached per ride. No fix (`UNABLE_TO_LOCATE_DRIVER`) or any other error shows the last known position as stale; a 429 leaves Bolt alone for its `Retry-After`; one attempt per poll, never a backoff sleep in a web request. The same poll refreshes the ride's state within the order screen's 10-second window, so it adds no ride-details calls. The map is OpenStreetMap through flutter_map, as at checkout: no map key. Admins see the same position (with a link that opens it on OpenStreetMap) on a running delivery's or return ride's page.
- **Webhooks:** see below. Polling keeps running as the safety net either way.
- **Errors:** every failed Bolt call is logged with `x-bolt-error-code`, `x-bolt-error-message` and `x-bolt-tracking` (what Bolt support asks for), and booking, cancel and tracking errors also go on the delivery's timeline (Admin → Bolt deliveries → the delivery) with a plain explanation first. Retries: 3 tries per call with backoff (honouring `Retry-After`), then the minute cron's 1, 2, 4… minute backoff.

### Webhooks

One route, `POST /api/webhooks/bolt`, on each server, with **that server's own URL and token**:

| | Production (live) | Staging (sandbox) |
|---|---|---|
| URL to give Bolt | `https://api.sokoni.co.tz/api/webhooks/bolt` | `https://<staging API host>/api/webhooks/bolt` |
| Token | production's `BOLT_WEBHOOK_TOKEN` | staging's own `BOLT_WEBHOOK_TOKEN` (never production's) |
| `.env` | `BOLT_ENV=live` | `BOLT_ENV=sandbox`, `BOLT_SANDBOX_UUID` |
| Accepts | live events only, from Bolt's three IPs (`BOLT_WEBHOOK_IPS`) | events whose `event_sandbox_id` is this server's `BOLT_SANDBOX_UUID`, from any IP (Bolt lists no sandbox IPs) |
| Ignores (200) | every sandbox event: header `X-Bolt-Environment: Sandbox` or an `event_sandbox_id` | live events and other sandboxes' events |

- **Auth:** `Authorization: Bearer <BOLT_WEBHOOK_TOKEN>`, compared in constant time; a wrong token is 401, an empty `BOLT_WEBHOOK_TOKEN` makes the route 404.
- **A webhook is a notice, never the truth.** Sokoni reads the ride back from Bolt and applies that, at most once per ride per 10 seconds whatever Bolt sends; anything skipped is read by the 10-second tracker. So late, out-of-order and repeated events can't move a delivery backwards (e.g. `SEARCHING` after the parcel is in the car), and a driver dropping the ride (`DRIVER_ON_ROUTE_TO_CLIENT` → `SEARCHING`) shows as "finding another driver". Events already seen (same `event_id` and `event_type`, kept 3 days) are answered without being read again.
- **Lenient:** `ride_id`, `type`, `state`, `reason`, `event_id`, `event_type` and `event_sandbox_id` are read at the top level or inside `data`/`payload`/`ride`; everything else is ignored. Bodies without a usable `ride_id`, ride types other than `ON_DEMAND`, unknown states and unknown rides all answer **200** so Bolt doesn't retry in a loop. Each handled event goes on the delivery's admin timeline (`provider_webhook`, with its event id, type, state and reason).
- **`FRAUD_DETECTED`** (as a webhook reason, or the reason of a `CANCELLED` ride) raises a critical log; the delivery fails as `fraud_detected` and can't simply be booked again.
- **Sandbox:** after `bolt:sandbox create`, give Bolt the staging URL and token for that sandbox. With `BOLT_WEBHOOK_TOKEN` set, the command prints the URL (never the token). Switching sandbox webhooks on from the command itself waits for the field names in Bolt's OpenAPI file (§ 6).
- **Code:** `app/Services/Delivery/Bolt/` (client, booker, state map), `DeliveryJobService` (the lifecycle), `DeliveryAccess` (who sees what), `routes/api_delivery.php`, `BoltWebhookController`.

### API (app)

All need `Authorization: Bearer <token>` and the user inside the launch.

| Route | |
|---|---|
| `GET /api/features` | Public. `{ delivery_enabled, returns_enabled }` |
| `GET /api/delivery/config` | Payment channels, sandbox, poll seconds, `returns_enabled` |
| `GET /api/delivery/quote?seller_id&lat&lng` | `{ fee, currency, category, eta_seconds, distance_km, return_policy }`: `fee` is the fixed delivery fee, never Bolt's range. `422 { code }`: `not_available` (shop outside the test), `too_far`, `shop_has_no_location`, `area_not_serviced`, `no_driver_available`; `503 quote_unavailable` |
| `POST /api/orders` | Existing; add `fulfilment: "dispatch"`, `delivery_lat/lng`, optional `delivery_phone` |
| `GET /api/delivery/orders/{order}` | Buyer or shop view (statuses above, `driver`, `tracking_url`, `payment`, `actions`, `timeline`, `return`; buyer also `fee` (fixed) and `live_location`) |
| `GET /api/delivery/orders/{order}/location` | Buyer only. The live map: `{ status, active, location: { lat, lng, bearing, recorded_at }, stale, reason, eta, pickup, dropoff, poll_seconds }` ([API.md](API.md)) |
| `POST /api/delivery/orders/{order}/pay` | `{ channel, msisdn, idempotency_key }` |
| `POST …/cancel`, `…/retry`, `…/switch-to-pickup` | Buyer |

## 5. Sandbox, end to end

On staging (or locally):

1. `.env`: `BOLT_ENABLED=true`, `BOLT_ENV=sandbox`, `BOLT_CLIENT_ID`/`BOLT_CLIENT_SECRET`, `PAYMENT_PROVIDER=fake`, `BOLT_TEST_PHONES=<buyer phone>,<shop owner phone>`.
2. `php artisan bolt:sandbox create`. Put the printed `BOLT_SANDBOX_UUID=…` in `.env` and clear the config cache.
3. In the app (1.1, signed in as the test buyer): checkout → Delivery → pin → the fixed delivery fee shows (from Bolt's sandbox mock prices) → Place order.
4. As the test shop: Accept. As the buyer: Pay now (the fake gateway approves after 8 s). As the shop: **Mark as Ready**. The ride is booked: the order shows "Finding a Bolt driver".
5. Move the ride as a Bolt driver would, by order code or ride id. Each command also syncs the delivery straight away:
   ```
   php artisan bolt:sandbox state SK7KX2M9QD DRIVER_ON_ROUTE_TO_CLIENT
   php artisan bolt:sandbox state SK7KX2M9QD ARRIVED_AT_CLIENT
   php artisan bolt:sandbox state SK7KX2M9QD DRIVING_WITH_CLIENT
   php artisan bolt:sandbox state SK7KX2M9QD COMPLETED
   ```
   Try `NO_DRIVER_FOUND`, `CLIENT_DID_NOT_SHOW`, `PAYMENT_BOOKING_FAILED` and `CANCELLED` on other orders to see the problem screens.
6. `php artisan bolt:sandbox destroy` when done. The command refuses to run with `BOLT_ENV=live`.

Bolt deletes sandboxes after a while, with every ride in them. When the uuid has expired, `bolt:sandbox` says so ("Bolt no longer knows the sandbox …") and the app logs the same hint: run `bolt:sandbox create` again, put the new uuid in `.env`, `php artisan config:clear`, and book a new test delivery.

The full flow also runs in the test suite without network (`api/tests/Feature/Delivery/Bolt/`, faked with `Http::fake`).

## 6. Confirm before going live

Bolt's September 2025 guide documents the sandbox paths and the error codes; the production and sandbox OpenAPI files Bolt has since sent were not in the repository when the code was last reviewed (`docs/delivery/bolt-api/` missing). Check these against them, and in a sandbox run, before `BOLT_ENV=live`:

- [ ] **Live base URL.** Default `https://node.bolt.eu/ride-booker-api` (the sandbox one without `-sandbox`). Override with `BOLT_LIVE_BASE_URL` if the OpenAPI file says otherwise.
- [ ] **Estimation v2 answer.** Sokoni reads `estimations[]` with `fare_id`, `vehicle_category`, `eta` and `price.minimum_amount`/`maximum_amount`/`currency_code`, as in v1. If v2 changed that, the admin timeline shows "no estimations list in the v2 answer"; `BOLT_ESTIMATE_VERSION=v1` is the fallback.
- [ ] **Payment method on create.** Sent as `"payment_method": "business"` (the form ride details use). If the OpenAPI file wants another shape, change it or set `BOLT_PAYMENT_METHOD=` (not sent).
- [ ] **Cancel body.** Default `POST {base}/reseller/v1/rides/cancel` with `{ ride_id }`. Override the path with `BOLT_CANCEL_PATH`.
- [ ] **Cancellation fee answer.** The amount is read from `cancellation_fee`, `fee`, `amount` or `price` (a number or `{ amount, currency_code }`); Bolt's whole answer is kept on the timeline regardless.
- [ ] **Webhook body and `FRAUD_DETECTED`.** Which fields carry `event_id`, `event_type`, the ride, the reason, and how a sandbox is switched to send webhooks (so `bolt:sandbox create` can do it).
- [ ] **Expired sandbox error.** Which code Bolt answers for an unknown `uuid` (recognised today by a code naming the sandbox/uuid, or a 404/410 without `MISSING_ORDER`).
- [ ] **Ride-location path and body.** Default `GET {base}/reseller/v1/rides/location?ride_id=…`. Override with `BOLT_LOCATION_PATH`. The body is read as `lat`/`lng` or `latitude`/`longitude`, at the top level or under `location`, `driver_location`, `position` or `data`, with an optional time and bearing; a body without coordinates is treated as "unavailable", never as a pin. Check the Swagger's field names; if Bolt nests them somewhere else, `BoltDriverLocation::CONTAINERS` is the one list to extend. In the sandbox, try it with `bolt:sandbox state … DRIVER_ON_ROUTE_TO_CLIENT` and the map; if the sandbox has no such endpoint the map shows "Locating the driver…" and everything else still works.
- [ ] **Parcels on Ride Booker.** Ride Booker is a passenger product; Bolt's docs ask partners not to use multi-stop rides for independent riders. Confirm in writing with your Bolt representative that sending a parcel with no passenger (shop as rider, customer as destination) is allowed in Tanzania, and whether Bolt Send / a delivery category exists there.
- [ ] **Currency.** Live estimates must be in TZS; a live estimate in any other currency is refused (logged) rather than charged.
- [ ] **Bolt Business payment method** set up and in good standing (`PAYMENT_BOOKING_FAILED` otherwise).
- [ ] **Webhooks:** send Bolt `https://api.sokoni.co.tz/api/webhooks/bolt` and production's own `BOLT_WEBHOOK_TOKEN` (§ 4, "Webhooks"), separate from staging's sandbox URL and token.
- [ ] **Dalipay live** (§ 8, "Going live"), or agree that admins record fees paid outside the app for the test period.

## 7. Rollout

1. **Deploy dark** ([RELEASE.md](RELEASE.md)): code and migrations live, all flags off. Nothing changes for the apps in the stores.
2. **Staging, sandbox:** § 5 with the 1.1 app pointed at staging.
3. **Production, test phones, live Bolt account:** set `BOLT_ENV=live`, credentials, `BOLT_TEST_PHONES=<staff buyer>,<staff shop>`, `BOLT_ENABLED=true`. Clear the config cache. Only those two accounts see anything. Do a few real deliveries; compare fee against receipt in Admin → Bolt deliveries.
4. **Returns, same test phones:** `DELIVERY_RETURNS_ENABLED=true` ([RETURNS.md](RETURNS.md)).
5. **Release app 1.1** to the stores (see the final report for the recommended version), still behind the flags.
6. **Open up:** empty `BOLT_TEST_PHONES`. Everyone but the review account sees Bolt delivery.

**Switching off again:** set `BOLT_ENABLED=false` and clear the config cache. New delivery orders stop at once and the routes disappear. Deliveries already in progress keep being tracked and completed in the background while the Bolt credentials stay in `.env`, so no paid order is stranded, but their order screens lose the delivery card until it is switched on again. Prefer switching off when Admin → Bolt deliveries shows nothing in progress.

## 8. Payments with Dalipay

Sokoni collects only the **Bolt delivery fee** and the **return ride fee** (when the buyer pays it) with Dalipay mobile-money collections. Goods are still paid to the shop directly and never pass through Sokoni or Dalipay. Source: https://dalipay.co.tz/documentation (read 2026-11-20).

### How it works

- **Pay now** sends a USSD push: `POST {DALIPAY_BASE_URL}/api/v1/collections` with `X-Public-Key` / `X-Secret-Key`, body `{ account_number: "0754123456", amount, currency: "TZS", external_id }`. **No `provider` is sent**: Dalipay takes the network from the number ("we don't need provider, just the number"). No customer name is sent. `external_id` is the attempt's idempotency key (or a 30-character hash of it when longer), so a lost answer can still be matched.
- **Timeouts:** creating a collection may take a while, because Dalipay can wait on its upstream (AzamPay) before answering, and hanging up early makes Dalipay fail it ("caller disconnected during a slow AzamPay round-trip"). So the create call gets `DALIPAY_CREATE_TIMEOUT_SECONDS` (40, between 15 and 60, under the app's 45-second wait); status checks keep `DALIPAY_TIMEOUT_SECONDS` (15). Connecting gets at most 10 s of either. Neither call is retried: a second create could send a second prompt. Every create is logged with how long Dalipay took, and kept on the payment (`dalipay_create_seconds`).
- **Networks** (the app shows the server's list, for display only): `mpesa` (M-Pesa), `airtel` (Airtel Money), `mixx` (Mixx by Yas, Dalipay's `Tigo`), `halopesa`, `azampesa` (`payments.dalipay.providers`). The buyer may pick none. The network Dalipay records is kept on the payment (`dalipay_provider`); the admin page notes when it differs from the buyer's pick.
- **Only the server marks a fee paid**, after `GET /api/v1/collections/{uuid}/status` answers `success`: when the buyer's order screen polls (at most every 3 s), every minute from `payments:reconcile`, and when Dalipay's webhook arrives.
- **Webhook:** `POST https://api.sokoni.co.tz/api/payments/webhook/dalipay`, outside the delivery flags so Dalipay can always reach it, throttled to 120 a minute.
  - `X-Signature` must be the HMAC-SHA256 (hex) of the raw body with `DALIPAY_WEBHOOK_SECRET`, compared in constant time. A wrong or missing signature is answered 401, logged without the body, and never stored, so it can't take a genuine event's place.
  - Each event is stored once in `payment_webhook_events` as `{uuid}:{event}`; a duplicate or replayed body is answered 200 and does nothing.
  - The body is only a hint: the payment is confirmed by asking the status API, and a payment only ever moves towards "paid". A signed body that says `success` while Dalipay says `processing` changes nothing.
  - Unknown collections are recorded (`unknown_payment`) and ignored. An amount that differs from the attempt is never applied (`amount_mismatch`, logged as critical).
  - Dalipay doesn't retry webhooks, which is why the reconcile cron exists.
- **States the buyer sees:** waiting for the PIN (with "don't pay twice"), "The payment didn't go through." (Dalipay's `failed`: its API gives no reason, `provider_failed`), expired (no answer within `PAYMENT_ATTEMPT_TIMEOUT_SECONDS`, 120 s), wrong number, payment service trouble, and paid. English and Swahili.
- **Late and lost answers:**
  - No answer when the push is sent: the attempt stays open until it expires (no second prompt meanwhile), and the webhook's `external_id` attaches it.
  - Approved after it expired here: Dalipay is asked again for `DALIPAY_LATE_CHECK_MINUTES` (60), so a late approval with a lost webhook is still applied.
  - Paid after the delivery was cancelled: kept for a refund (`refund_status = pending`), as before. A return that ended: `fee_status = refund_pending`, as before.
  - Paid when the fee was already settled (another attempt, or an admin's **Record fee paid**): the payment becomes `refund_pending`, shown as **REFUND OWED** on the admin page.
- **Admin:** Bolt deliveries and Returns show every attempt (provider, network, amount, status and reason, Dalipay uuid, reference and external_id, last three digits of the number) and every Dalipay webhook received for it, with its result. **Mark payment refunded** closes a payment owed back, with a reference. **Record fee paid** stays the manual fallback.
- **Code:** `app/Services/Payment/DalipayGateway.php`, `Dalipay/DalipayConfig.php`, `Dalipay/DalipayWebhookHandler.php`, `PaymentGatewayFactory.php`, `DeliveryPaymentService` (confirm, settle, late checks), `PaymentsReconcile`, `Filament/Support/PaymentAttempts.php`. Tests: `tests/Feature/Payments/`.

### Keys

All in `api/.env` only, typed on the server by you. Never committed, never pasted into a ticket or chat, never logged (the gateway logs HTTP status and Dalipay's message only).

| Key | Value |
|---|---|
| `PAYMENT_PROVIDER` | `dalipay` |
| `DALIPAY_ENV` | `test` or `live` |
| `DALIPAY_BASE_URL` | The host Dalipay gives you, without `/api/v1`. `https` required with `live` |
| `DALIPAY_PUBLIC_KEY` | `gw_pk_test_…` (test) or `gw_pk_production_…` (live) |
| `DALIPAY_SECRET_KEY` | `gw_sk_test_…` or `gw_sk_production_…` |
| `DALIPAY_WEBHOOK_SECRET` | The "callback secret" next to the webhook URL in Dalipay's Settings |

Optional: `DALIPAY_TIMEOUT_SECONDS` (15), `DALIPAY_CREATE_TIMEOUT_SECONDS` (40), `DALIPAY_LATE_CHECK_MINUTES` (60).

**Live keys anywhere but production never power the app's Pay now** (the log says `Dalipay live keys on a non-production server: Pay now stays off`). On staging, live keys are used only by the guarded staging live test ([STAGING-dalipay.md](STAGING-dalipay.md), Update 2). Payments already made with them are still confirmed.

**Refused, and Pay now disappears** (the log says `[payments] Dalipay is not used: <reason>`, never a key): a production key unless `DALIPAY_ENV=live`; a test key with `live`; one test and one production key; swapped keys; a missing key or URL; `live` over `http`; and test mode on a server with `APP_ENV=production`, because Dalipay's test mode approves payments that never happened and would book real Bolt rides. Without `DALIPAY_WEBHOOK_SECRET` every webhook is refused and the status checks alone confirm payments.

### Setup on staging (test keys)

The full staging package, `.env` lines and the PowerShell test (`tools/staging-dalipay-test.ps1`, which works with Bolt off) are in [STAGING-dalipay.md](STAGING-dalipay.md). In short:

1. **Dalipay dashboard:** register the merchant account, open the test keys. In **Settings**, set the webhook URL to `https://staging-api.sokoni.co.tz/api/payments/webhook/dalipay` and copy the callback secret. If you use Dalipay's **IP whitelist**, add the server's outgoing IP (ask the host for the shared server's outgoing address), or leave the list empty.
2. **Staging `.env`** (staging must not run with `APP_ENV=production`), then clear `bootstrap/cache/config.php` and `routes-v7.php`:
   ```
   PAYMENT_PROVIDER=dalipay
   DALIPAY_ENV=test
   DALIPAY_BASE_URL=https://<host from Dalipay>
   DALIPAY_PUBLIC_KEY=gw_pk_test_…
   DALIPAY_SECRET_KEY=gw_sk_test_…
   DALIPAY_WEBHOOK_SECRET=<callback secret>
   ```
3. **Cron:** nothing to add. The existing `schedule:run` line runs `payments:reconcile` every minute as soon as Dalipay is configured, whether or not Bolt is on.
4. **Check:** signed in as a test buyer, `GET /api/delivery/config` lists five networks with `sandbox: true`. Place a Bolt order, accept it as the shop, tap **Pay now** in app 1.1: Dalipay's test mode simulates the payment, and the order moves to "Paid". Admin → Bolt deliveries → the delivery shows the attempt with its Dalipay uuid and `col_…` reference, and the webhook with result `pending->succeeded`.
5. **Pay now missing?** `storage/logs/laravel-*.log`, search `[payments]`.

### Going live

- [ ] **KYC verified** in Dalipay (production settlements require it) and the merchant fee agreed.
- [ ] **`APP_DEBUG=false` on production** before any live key goes into `.env` (BLOCKERS.md notes it was `true`).
- [ ] Production keys with `DALIPAY_ENV=live`, the production host over https, the webhook URL `https://api.sokoni.co.tz/api/payments/webhook/dalipay` and its callback secret. Clear the config and routes caches.
- [ ] Ask Dalipay to confirm what its documentation leaves open: the production host; the webhook signature encoding (the code expects lowercase hex, as in their PHP example); whether a duplicate `external_id` is refused; accepted phone formats (the code sends `07…`/`06…`); amount limits; whether `Tigo` covers Mixx by Yas; rate limits.
- [ ] First live payments with `BOLT_TEST_PHONES` only and small fees; compare Admin → Bolt deliveries with Dalipay's dashboard for a few days.

### Refunds: recorded, not paid

Dalipay has no refund or reversal API for collections. Refunds stay recorded, as before: `delivery_jobs.refund_status = pending`, `return_requests.fee_status = refund_pending`, and now `payments.status = refund_pending` for a payment that arrived when the fee was already settled. An admin sends the money back outside the app and marks it (**Mark refund paid**, **Mark ride fee refunded**, **Mark payment refunded**).

**What paying refunds in the app would need:** Dalipay's disbursement API (`POST /api/v1/disbursements`: `account_number`, `amount`, `provider`, `external_id`) is the only way to send money from the app. It is a new transfer from Sokoni's Dalipay balance to the buyer's number, not a reversal; it holds the amount plus a fee at once; in production it waits for Dalipay's admin approval (`awaiting_approval`, then `success`, `failed` or `rejected`) and needs KYC. Building it means a payout record with its own states and reconciliation, the buyer's number and network (stored encrypted on the payment), a rule for who pays the payout fee, and a compliance answer on refunds (below).

### Funds flow

Buyer's mobile money → Dalipay collection → **Sokoni's Dalipay merchant balance** (net of Dalipay's fee) → Sokoni withdraws to its own mobile money ("Toa Pesa"; bank settlement isn't documented) → Sokoni pays Bolt through Bolt Business as before. Until Sokoni withdraws, the money sits with Dalipay (DALI GEOTECH INVESTMENT, "powered by PSP" per its site).
