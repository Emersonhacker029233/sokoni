# Production: Bolt sandbox test by hand (checklist)

A full Bolt delivery on `api.sokoni.co.tz` against **Bolt's sandbox**: mock drivers, no real car, no real money. You use only the buyer app, the shop app, the admin panel, cPanel File Manager and cron jobs. No terminal. It is [BOLT.md](BOLT.md) § 5 done on production, with § 7's switch-on order: test phones first, then Bolt on.

- **Starting point:** production runs the `feature/bolt-sandbox` package ([PRODUCTION-dalipay-bolt.md](PRODUCTION-dalipay-bolt.md)). `.env` has the sandbox `BOLT_CLIENT_ID` and `BOLT_CLIENT_SECRET`, the `BOLT_SANDBOX_UUID` from that runbook's § 9.2, and `BOLT_ENABLED=false`.
- **What it proves:** Sokoni's estimate, create, details, state, cancellation-fee, cancel and receipt calls against Bolt's real sandbox (until now they ran only against Sokoni's own fake of Bolt); the admin's **Record fee paid**; both apps' delivery screens; and, if the sandbox has webhooks on, Bolt's webhook reaching production. This is the first box of [BOLT.md](BOLT.md) § 6.
- **What differs from § 5 on staging:**
  - No terminal: every `bolt:sandbox` command runs from a cron job (§ 2).
  - No Pay now: `PAYMENT_PROVIDER` stays as it is (production has no online payment), so the buyer's pay card says online payment isn't available and an admin records the fee in **Bolt deliveries → Record fee paid**.
- **People and devices:** two phones with the Sokoni app (one signed in as the test buyer, one as the test shop owner); a browser signed in to `https://api.sokoni.co.tz/admin` as an **admin-role** user (Record fee paid, Cancel delivery and Mark refund paid are admin-role only); cPanel; PowerShell on your PC.
- **Time:** about 90 minutes for tests A and B. Test C (optional) adds 20.

### Rules for the whole test

- **Never `BOLT_ENABLED=true` with `BOLT_TEST_PHONES` empty.** An empty list means everyone: every buyer would be offered Bolt delivery, booked with sandbox drivers who never come. § 1 sets the list first.
- `DELIVERY_RETURNS_ENABLED` stays `false`. `PAYMENT_PROVIDER` stays as it is. No `DALIPAY_` line.
- **After every `.env` change:** **Save Changes**, then delete `/home/sokoftsn/sokoni-api/bootstrap/cache/config.php` if it exists, so the next request reads `.env` again. Each key appears once: change the existing line, never add a second.
- **To stop at any moment:** `BOLT_ENABLED=false` and delete `config.php` (§ 7).
- **References:** the three admin actions each ask for one. Type `SANDBOX-TEST` so the activity log shows they were test entries.

### What the sandbox shows that live Bolt won't

Bolt's sandbox answers with mock data. None of this is a fail:

- **Prices:** mock amounts, possibly not in shillings, shown as TSh anyway, so the fee can look tiny or odd. (On `BOLT_ENV=live` an estimate in any currency other than TZS is refused.)
- **The driver:** a mock one. Bolt's guide shows "Seyf Driver", a BMW, plate ABC-123 and phone +37255667788. **Don't tap Call**: it is a foreign mock number. The driver photo and the **Track on Bolt** link point to placeholder addresses that open no real page.
- **The live map** (app 1.2 only): the sandbox may have no driver position, so the map can stay on "Locating the driver…" and the admin's **Driver position now** can stay empty.
- **Pushes:** phones get real delivery pushes only if `storage/app/firebase.json` and `FIREBASE_CREDENTIALS` are in place. Otherwise `laravel.log` shows `[MOCK DELIVERY PUSH]` lines. Either way every update lands in both apps' Notifications list.
- **App versions:** app 1.2.0+12 or later shows **Track live on the map**. 1.1.0+11 doesn't have it; everything else below is the same in both.

---

## 0. Before you start (nothing changes yet)

- [ ] **0.1 The checked code is on the server.** File Manager → `/home/sokoftsn/sokoni-api/RELEASE-dalipay-bolt.txt` says `commit: 84f20d2341e8272d982063762254bd49a270f4f1`. If it's missing or different, stop: this test is written for that code.
- [ ] **0.2 `.env`.** Right-click `/home/sokoftsn/sokoni-api/.env` → **View**. Check (the values are yours, don't copy them anywhere):
  - `BOLT_ENABLED=false`, `DELIVERY_RETURNS_ENABLED=false`, `BOLT_ENV=sandbox`
  - `BOLT_CLIENT_ID` and `BOLT_CLIENT_SECRET` filled (sandbox credentials), `BOLT_SANDBOX_UUID` filled
  - `BOLT_WEBHOOK_TOKEN` filled if you want to test webhooks. Empty is fine: the 10-second tracker reads every ride without them.
  - `BOLT_TEST_PHONES` empty or already the two test numbers (§ 1.1 sets it)
  - `PAYMENT_PROVIDER` as it was
- [ ] **0.3 The sandbox.** `storage/logs/bolt-sandbox-create.log` ends with `EXIT CODE: 0`, and its `BOLT_SANDBOX_UUID=` is the one in `.env`. Note which line it has:
  - `Sandbox webhooks: on …`: do every **Webhook** check below. Bolt must also have `https://api.sokoni.co.tz/api/webhooks/bolt` with this server's token as the sandbox webhook (PRODUCTION-dalipay-bolt.md § 9.1); without that, no events arrive.
  - `Sandbox webhooks: off …` or `… asked for, but …`: skip every **Webhook** check.
- [ ] **0.4 The scheduler runs.** cPanel → **Cron Jobs** → *Current Cron Jobs* still has the original line:
  ```
  * * * * * /usr/local/bin/php /home/sokoftsn/sokoni-api/artisan schedule:run >> /dev/null 2>&1
  ```
  With `BOLT_CLIENT_ID` set it runs `delivery:tick` (every minute: the 20-minute unpaid-fee timeout, booking retries, Bolt receipts) and `delivery:track` (every 10 seconds: reads every running ride). If the line is missing, stop and add it as in [docs/DEPLOY.md](../DEPLOY.md) step 9 first.
- [ ] **0.5 Two test accounts**, both staff, neither of them the App Store review account:
  - **Test buyer** and **test shop owner**, each with a phone number on the account. Admin → Users → open each and note the phone exactly as shown (`+2557…` or `+2556…`). An account with no phone (signed up with Google or Apple): add one in the app first (Settings → Phone number). The shop owner's phone is also the number Bolt books the ride with.
  - **The test shop** is verified, has its map pin, and has a product in stock you don't mind ordering.
  - **The drop-off** you will pin is within **10 km in a straight line** of the shop.
- [ ] **0.6 PowerShell.** Open **Windows PowerShell** on your PC, paste this, and keep the window open for the whole test:
  ```powershell
  [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
  $api   = 'https://api.sokoni.co.tz/api'
  $plain = @{ Accept = 'application/json' }
  function Status($scriptBlock) { try { & $scriptBlock | Out-Null; 200 } catch { [int]$_.Exception.Response.StatusCode } }
  function BoltWebhook { "Bolt webhook without a token: $(Status { Invoke-RestMethod -Method Post -Uri "$api/webhooks/bolt" -Headers $plain -ContentType 'application/json' -Body '{}' })" }
  BoltWebhook
  ```
  Expect `404`: Bolt is off.
- [ ] **0.7** Admin → **Commerce → Bolt deliveries** open in a browser tab. Note any rows already there, so you can tell the test's rows apart.

## 1. Switch on, in this order

### 1.1 Test phones first, Bolt still off

- [ ] Edit `.env` (right-click → **Edit**). Change the `BOLT_TEST_PHONES=` line to the two numbers from 0.5, buyer and shop owner, comma-separated, no spaces:
  ```
  BOLT_TEST_PHONES=+2557XXXXXXXX,+2557YYYYYYYY
  ```
- [ ] Save, then delete `bootstrap/cache/config.php` if it exists.
- [ ] `BoltWebhook` → still `404`. Nobody sees anything new yet.

### 1.2 Then Bolt on

- [ ] Edit `.env`: `BOLT_ENABLED=true`. `DELIVERY_RETURNS_ENABLED` stays `false`. Save, delete `config.php`.
- [ ] `BoltWebhook` → **`401`**: the route exists and refuses a call without the token (and writes one `[bolt] webhook with a wrong or missing token` warning to `laravel.log`: that's this check). `404` means either `BOLT_ENABLED` isn't read yet (is `config.php` still there?) or `BOLT_WEBHOOK_TOKEN` is empty (fine if you skip webhooks).

### 1.3 Only the test accounts see it

- [ ] **Test buyer's phone:** close the app completely and open it again. Put the test shop's product in the cart → checkout → **Delivery**. Under it: *Delivered by a Bolt driver, booked by Sokoni.* Don't place the order yet.
- [ ] **Any account not on the list** (on a third phone, or sign out and in): the same checkout → **Delivery** has no *Delivered by a Bolt driver* line; delivery is arranged with the shop as before.
- [ ] *Optional, the App Store review account.* It must never see Bolt, even with Bolt on:
  ```powershell
  $pw    = Read-Host 'Review account password'
  $login = Invoke-RestMethod -Method Post -Uri "$api/auth/login" -Headers $plain -ContentType 'application/json' -Body (@{ login = 'appreview'; password = $pw; terms_version = '1.1' } | ConvertTo-Json)
  $auth  = @{ Accept = 'application/json'; Authorization = "Bearer $($login.token)" }
  "features as review account: $((Invoke-WebRequest -Uri "$api/features" -Headers $auth -UseBasicParsing).Content)   (expect delivery_enabled false)"
  Invoke-RestMethod -Method Post -Uri "$api/auth/logout" -Headers $auth | Out-Null; 'signed out'
  ```

**Pass:** `401`, and the Bolt line for the test buyer only. **Fail:** any other account sees the Bolt line: switch off at once (§ 7) and check `BOLT_TEST_PHONES`.

## 2. The cron job that moves the ride

`artisan bolt:sandbox state ORDERCODE STATE` tells Bolt's sandbox that the ride is now in that state, as a real driver's app would, then reads the ride back and moves the Sokoni delivery at once. The apps show it on their next poll, within 10 seconds.

You add **one** cron job the first time it's needed (step A5), and at each later step change two values in it:

- `O=` the order code, e.g. `SK7KX2M9QD`: on the buyer's order screen, or in the **Order** column of Bolt deliveries.
- `S=` the Bolt state the step names.

The lock file is named after both, so each order and state runs exactly once although the job fires every minute.

**The job** (cPanel → **Cron Jobs** → *Add New Cron Job* → Common Settings **Once Per Minute (\* \* \* \* \*)** → **Command**, as one line; step A5 gives the first `O=` and `S=`):

```
cd /home/sokoftsn/sokoni-api && O=SKXXXXXXXX && S=DRIVER_ON_ROUTE_TO_CLIENT && L="storage/app/bolt-sandbox-$O-$S.lock" && [ ! -e "$L" ] && touch "$L" && PHP=$(ls /opt/cpanel/ea-php84/root/usr/bin/php /opt/alt/php84/usr/bin/php /usr/local/bin/php 2>/dev/null | head -n 1) && { echo "=== $(date) bolt:sandbox state $O $S"; "$PHP" artisan bolt:sandbox state "$O" "$S" --no-interaction; echo "EXIT CODE: $?"; } >> storage/logs/bolt-sandbox-test.log 2>&1
```

- **At each later step:** *Current Cron Jobs* → **Edit** on this line → change `S=` (and `O=` for a new order) → **Edit Line**. It runs within a minute.
- **The result:** File Manager → `/home/sokoftsn/sokoni-api/storage/logs/bolt-sandbox-test.log` → **View** (open it again to refresh). Each run adds a block like:
  ```
  === Sat Dec 6 10:15:01 EAT 2026 bolt:sandbox state SK7KX2M9QD DRIVER_ON_ROUTE_TO_CLIENT
  Ride 1001 is now DRIVER_ON_ROUTE_TO_CLIENT at Bolt.
  Sokoni delivery #12 (order SK7KX2M9QD) is now: driver_assigned
  EXIT CODE: 0
  ```
- **A failed run** ends with `EXIT CODE: 1` after Bolt's explanation and lines such as `status:`, `x-bolt-error-code:`, `x-bolt-error-message:` and `x-bolt-tracking:`. Keep them: Bolt support asks for the tracking value.
  - *Bolt no longer knows the sandbox BOLT_SANDBOX_UUID=…*: Bolt has deleted the sandbox, with its rides. Make a new one (PRODUCTION-dalipay-bolt.md § 9.2, "A new sandbox later"), put the new uuid in `.env`, delete `config.php`, and start again with a **new** order.
  - *No `Sokoni delivery #…` line*: the order code in `O=` is wrong (the command then sends it to Bolt as a ride id). Fix `O=`.
- **No new block after 2 minutes:** the command wasn't pasted as one line, or `O=` or `S=` contains a space.
- **To run the same order and state again:** delete `storage/app/bolt-sandbox-ORDERCODE-STATE.lock` (with the real code and state) first.

## 3. Test A: one delivery from order to completed

Each step says what you do, what the buyer app, the shop app and the admin show, and what counts as a pass or a fail. In the admin, the list is **Commerce → Bolt deliveries**; click the row (or **View**) for its page with the **Delivery**, **Bolt ride**, **Money** and **Timeline** sections. Timeline lines read `time · who · what`, for example `06 Dec 10:15:02 · system · awaiting_ready → pending_driver`.

**A1. The buyer places the order**

- **You:** as the test buyer, checkout → **Delivery** → **Deliver to** → **Choose a location** → move the pin onto the drop-off → **Confirm location** → leave the phone for the driver empty (the account phone is used) → **Place order**.
- **Buyer app, before placing:** *Fixed delivery fee (N km)* with an amount, *Nearest Bolt driver about N min away*, and the note that the fee is fixed. **After:** the order, its code (write it down: **order 1**), and *Waiting for the shop to accept your order.* In the orders list it is labelled *Sokoni delivery*.
- **Shop app:** the new order, with **Bolt delivery** and *Accept the order and a Bolt driver, booked by Sokoni, collects it from your shop. The buyer pays for delivery.*
- **Admin:** nothing in Bolt deliveries yet: the delivery is created when the shop accepts. **Commerce → Orders** shows the order as pending.
- **Pass:** a fee shows, and the order is placed. **Fail:** an error instead of the fee (no Bolt driver, route not served, couldn't check delivery options): look in `storage/logs/laravel.log` (or `laravel-*.log`) for lines starting `[bolt]` and stop.

**A2. The shop accepts**

- **You:** as the test shop, open the order → **Accept order**.
- **Shop app:** *Waiting for the buyer to pay for delivery.*
- **Buyer app:** briefly *The shop accepted. Getting the delivery price from Bolt…*, then **Pay for delivery**: *Fixed delivery fee* with the amount, *Pay within 20 min or the order is cancelled.*, and in red *Online payment isn't available right now. Contact Sokoni support.* The red line is expected here: production has no online payment, so the fee is recorded in A3.
- **Admin:** a new row: status `pending_payment`, **Customer paid** = the fee the buyer sees, **Bolt estimate** filled. On its page: **Fee** `unpaid`, **Category** filled, **Ride ID** *Not booked yet*. Timeline: `system ·  → pending_quote`, then `system · pending_quote → pending_payment`.
- **Pass:** all of the above. **Fail:**
  - The shop gets a message that a mobile number is needed: the owner's phone isn't a Tanzanian mobile (0.5).
  - The row stays `pending_quote` with a Bolt error on the timeline: the explanation comes first; note `x-bolt-tracking`.
  - No row at all: the shop has no map pin (`laravel.log`: `[delivery] order #… accepted but shop or drop-off has no coordinates`).

**A3. The admin records the fee as paid**

Within **20 minutes** of A2, or the scheduler cancels the order for an unpaid fee.

- **You:** admin → the delivery's page → **Record fee paid** → reference `SANDBOX-TEST` → confirm.
- **Admin:** "Fee recorded as paid". Status `awaiting_ready`, **Fee** `paid`. Timeline: `admin · pending_payment → awaiting_ready`.
- **Buyer app:** *Paid. A Bolt driver is booked as soon as the shop has packed your order.* and the stage *Shop packing your order*.
- **Shop app:** *The buyer paid for delivery. Pack the order and tap "Mark as Ready": a Bolt driver is booked straight away.*
- **Pass:** all three. **Fail:** no **Record fee paid** button: you're not signed in as an admin-role user, or the status isn't `pending_payment` (cancelled for the timeout: start again with a new order).

**A4. The shop marks the order ready: the ride is booked**

- **You:** as the shop, **Mark as Ready**.
- **Admin:** status `pending_driver`. **Bolt ride** has a number, **Bolt state** `SEARCHING`. Timeline: `system · awaiting_ready → pending_driver`.
- **Buyer app:** *Finding a Bolt driver*.
- **Shop app:** *Bolt is finding a driver. Keep the order ready.*
- **Pass:** a ride number and `SEARCHING`. No webhook is expected here: the sandbox sends events only for state changes and cancels. **Fail:**
  - Still `awaiting_ready` with a Bolt error on the timeline: Bolt refused or didn't answer (the scheduler retries 1, 2, 4… minutes apart). Note the error and `x-bolt-tracking`.
  - `no_driver_found`: the page's **Problem** field says why.

**A5. A driver accepts: `DRIVER_ON_ROUTE_TO_CLIENT`**

- **You:** add the § 2 cron job with `O=` order 1's code and `S=DRIVER_ON_ROUTE_TO_CLIENT`. Wait for its block in `bolt-sandbox-test.log`: `… is now: driver_assigned`, `EXIT CODE: 0`.
- **Buyer app:** *Driver on the way to the shop*; **Your Bolt driver** with the name, car · plate, photo, *About N min away*, **Call** and **Track on Bolt**; app 1.2 also **Track live on the map** (the map may say *Locating the driver…* in the sandbox). The **Cancel delivery** button is still there.
- **Shop app:** *A Bolt driver is coming to your shop.* with the driver's name, car, plate and phone, and the tracking link.
- **Admin:** status `driver_assigned`, **Bolt state** `DRIVER_ON_ROUTE_TO_CLIENT`, **Driver** filled, **Tracking link** filled. Timeline: `provider · pending_driver → driver_assigned`.
- **Webhook:** within a few seconds also `provider · provider_webhook` on the timeline.
- **Pass:** status and driver as above in all three. **Fail:** `EXIT CODE: 1` (§ 2), or the log says `driver_assigned` but an app still shows *Finding a Bolt driver* after 30 seconds (pull to refresh, then reopen the order).

**A6. The driver reaches the shop: `ARRIVED_AT_CLIENT`**

- **You:** edit the job: `S=ARRIVED_AT_CLIENT`. Log: `… is now: arrived_at_shop`.
- **Buyer app:** *Driver at the shop*. **Shop app:** *The Bolt driver is at your shop. Hand over the order.*
- **Admin:** `arrived_at_shop`, Bolt state `ARRIVED_AT_CLIENT`, timeline `provider · driver_assigned → arrived_at_shop`. **Webhook:** another `provider_webhook`.
- **Pass:** all three show it. **Fail:** as A5.

**A7. The parcel leaves the shop: `DRIVING_WITH_CLIENT`**

- **You:** `S=DRIVING_WITH_CLIENT`. Log: `… is now: on_the_way`.
- **Buyer app:** *On the way to you*. **Cancel delivery** and **Switch to pickup** are gone: once the parcel is in the car only an admin can cancel.
- **Shop app:** *The Bolt driver is delivering the order.* The driver's phone and the tracking link are gone from the shop's view.
- **Admin:** `on_the_way`, Bolt state `DRIVING_WITH_CLIENT`. **Webhook:** another `provider_webhook`.
- **Pass:** as above, including the missing cancel button. **Fail:** the buyer can still cancel.

**A8. Delivered: `COMPLETED`**

- **You:** `S=COMPLETED`. Log: `… is now: delivered`.
- **Buyer app:** *Delivered*; the order is **Completed**; the live map (1.2) says *Delivered. Live tracking has stopped.* The **Call** button is gone.
- **Shop app:** *Delivered to the customer.*; the order is **Completed**.
- **Admin:** `delivered`, **Delivered (Bolt COMPLETED)** has the time; **Commerce → Orders** shows the order completed. **Webhook:** another `provider_webhook`.
- **Pass:** delivered and completed on both sides. **Fail:** delivered in admin but the order isn't completed.

**A9. Bolt's receipt (wait up to 10 minutes)**

- **You:** nothing; `delivery:tick` asks Bolt for the receipt every minute.
- **Admin:** **Money** → **Bolt receipt** has an amount and **Difference (paid − receipt)** is filled (empty if Bolt's receipt is in another currency); **Bolt invoice** may have a link. Timeline: `provider · provider_receipt`. The list's **Bolt charged** column fills in.
- **Buyer and shop apps:** no change. Bolt's prices are never shown to them.
- **Pass:** the receipt arrives. **Not a fail** if it is still *Not received yet* after 30 minutes: the sandbox may not issue receipts. Note it as a question for Bolt; `laravel.log` has a `[bolt]` line for the `receipt` call with Bolt's code.

## 4. Test B: the buyer cancels after a driver is assigned

This checks Sokoni asks Bolt for its cancellation fee, cancels the ride at Bolt, keeps Sokoni's buyer cancel fee and records the refund.

- [ ] **B1–B4.** As A1–A4 with a **new order** (write down its code: **order 2**): place it, accept, **Record fee paid** (`SANDBOX-TEST`), **Mark as Ready**. Same pass and fail as A1–A4.
- [ ] **B5.** Edit the job: `O=` order 2's code, `S=DRIVER_ON_ROUTE_TO_CLIENT`. Log: `… is now: driver_assigned`. The apps show the driver, as in A5.
- [ ] **B6. The buyer cancels.**
  - **You:** as the buyer, the order → **Cancel delivery** → the dialog says *Cancel this delivery? If a rider is already on the way, part of the delivery fee may go to them.* → confirm.
  - **Buyer app:** *Delivery cancelled* and *You cancelled this delivery.*; the order is **Cancelled**. If the fee was more than Sokoni's buyer cancel fee (TSh 1,000 by default, `SOKONI_DELIVERY_BUYER_CANCEL_FEE`): *Refund of TSh … pending. Sokoni will send it to the number you paid with.* with the fee minus that amount. If the fee was TSh 1,000 or less, the whole fee is kept and no refund line shows: that is correct.
  - **Shop app:** *Delivery cancelled. Don't hand the order over.*; the order is **Cancelled**.
  - **Admin:** status `cancelled`. Timeline, in this order: `buyer · provider_cancellation_fee · …` (Bolt's amount and currency), `buyer · provider_ride_cancelled`, `buyer · driver_assigned → cancelled`. **Money**: **Bolt's cancellation fee (admin only)** shows Bolt's amount; **Refund to customer** `TSh … (pending)` (if any). The **Bolt deliveries** menu item gets a badge for the pending refund. **Webhook:** a `provider_webhook` after the cancel.
  - **Pass:** cancelled everywhere, Bolt's cancellation fee recorded, the refund amount right. **Fail:**
    - `provider_cancellation_fee_unavailable` on the timeline: Bolt didn't answer the fee question. The cancel still goes ahead; note Bolt's error.
    - `provider_cancel_failed`: Bolt refused the cancel. Sokoni still cancels the delivery; note Bolt's error.
    - The buyer gets *can't cancel* with the parcel still at the shop: check the log's last state for order 2.
- [ ] **B7. The admin marks the refund paid** (only if B6 recorded one). No money moves in this test.
  - **You:** the delivery's page → **Mark refund paid** → reference `SANDBOX-TEST` → confirm.
  - **Admin:** "Refund marked as paid"; **Refund to customer** `(refunded)`; the badge goes.
  - **Buyer app:** *TSh … refunded.*
  - **Pass:** as above.

## 5. Test C (optional): Bolt cancels, the buyer books again, the admin cancels

- [ ] **C1–C4.** As A1–A4 with a new order (**order 3**).
- [ ] **C5.** Edit the job: `O=` order 3's code, `S=CANCELLED`. Log: `… is now: failed`.
  - **Buyer app:** *Delivery problem* and *Bolt cancelled the trip before the parcel was collected. Book again, switch to pickup, or cancel.* with **Try again**, **Switch to pickup** and **Cancel delivery**.
  - **Shop app:** *The Bolt delivery did not complete. Sokoni support helps if the parcel left your shop.*
  - **Admin:** `failed`, **Problem** `provider_cancelled`, and a badge on the menu item.
- [ ] **C6.** As the buyer, **Try again**. No new payment: the fee is reused. **Admin:** a **new** ride number, `SEARCHING`; timeline `buyer · failed → awaiting_ready · retry`, then `system · awaiting_ready → pending_driver`. **Buyer app:** *Finding a Bolt driver*.
- [ ] **C7.** Admin → the delivery's page → **Cancel delivery** → reason `SANDBOX-TEST` → confirm. **Admin:** `cancelled`, Bolt's cancellation fee recorded, **Refund to customer** the full fee `(pending)` (an admin cancel refunds in full). **Buyer app:** *This delivery was cancelled by Sokoni.* **Shop app:** *Delivery cancelled. Don't hand the order over.* Then **Mark refund paid** as in B7.

**Pass:** the new booking in C6 and the full refund in C7.

## 6. Tear down

- [ ] **6.1 Close every test delivery.** Bolt deliveries: every test row is `delivered` or `cancelled`. For any other (`failed`, `no_driver_found`, or one still running): its page → **Cancel delivery** → reason `SANDBOX-TEST`. Then **Mark refund paid** (`SANDBOX-TEST`) on every test row with a pending refund. The menu item's badge is gone.
- [ ] **6.2 Bolt off.** `.env`: `BOLT_ENABLED=false`. Save, delete `config.php`. `BoltWebhook` → `404`. On the test buyer's phone (app closed and reopened), checkout → **Delivery** has no Bolt line.
- [ ] **6.3 Destroy the sandbox (one-time cron job).** First **Delete** the § 2 job in *Current Cron Jobs*. Then add this one, **Once Per Five Minutes (\*/5 \* \* \* \*)**, as one line:
  ```
  cd /home/sokoftsn/sokoni-api && [ ! -e storage/app/bolt-sandbox-destroy.lock ] && touch storage/app/bolt-sandbox-destroy.lock && PHP=$(ls /opt/cpanel/ea-php84/root/usr/bin/php /opt/alt/php84/usr/bin/php /usr/local/bin/php 2>/dev/null | head -n 1) && { "$PHP" -v | head -n 1; "$PHP" artisan bolt:sandbox destroy --no-interaction; echo "EXIT CODE: $?"; } > storage/logs/bolt-sandbox-destroy.log 2>&1
  ```
  Wait 6 minutes. `storage/logs/bolt-sandbox-destroy.log`: the PHP version, `Sandbox … destroyed. Remove BOLT_SANDBOX_UUID from .env.` and `EXIT CODE: 0`. *Bolt no longer knows the sandbox*: Bolt had already deleted it, which is fine. Delete the cron job.
- [ ] **6.4 `.env`.** Empty these lines (keep the key, nothing after `=`):
  ```
  BOLT_SANDBOX_UUID=
  BOLT_CLIENT_ID=
  BOLT_CLIENT_SECRET=
  ```
  - Emptying `BOLT_CLIENT_ID` takes `delivery:tick` and the 10-second `delivery:track` out of the scheduler, so cPanel's CPU goes back to what it was. Do it only after 6.1, and after test A's receipt arrived or you stopped waiting for it: without credentials nothing more is asked of Bolt.
  - **Keep `BOLT_TEST_PHONES`.** If someone switches Bolt on later, only staff see it.
  - `BOLT_ENV=sandbox` stays. `BOLT_WEBHOOK_TOKEN` can stay (it does nothing while Bolt is off); when production goes live, make a new one (PRODUCTION-dalipay-bolt.md § 9.1).
  - Save, delete `config.php`.
- [ ] **6.5 Files.** In `storage/app`, delete every `bolt-sandbox-*.lock`. Download `storage/logs/bolt-sandbox-test.log` and `bolt-sandbox-destroy.log` if you want them for the record, then delete them.
- [ ] **6.6 Last checks.** `BoltWebhook` → `404`. *Current Cron Jobs* holds only the original `schedule:run` line (and any job that was there before the test). 10 minutes later, today's `laravel.log` has no new `[bolt]` or `[delivery]` `ERROR` line.

The test orders stay in the database as completed or cancelled orders between the two staff accounts. Don't delete them: their delivery rows, timelines and activity-log entries are the record of this test.

## 7. If something goes wrong

- **Switch off now:** `.env` → `BOLT_ENABLED=false` → Save → delete `bootstrap/cache/config.php`. New delivery orders stop at once, and both apps hide the delivery card. A delivery already booked keeps being tracked by the scheduler while the credentials stay in `.env` ([BOLT.md](BOLT.md) § 7, "Switching off again"); close it later from admin (6.1, which works with Bolt off).
- **Where to look:**
  - the delivery's **Timeline** in the admin: every Bolt error, with a plain explanation first, then Bolt's code and `x-bolt-tracking`;
  - `storage/logs/bolt-sandbox-test.log`: each cron step;
  - `storage/logs/laravel.log` (or `laravel-*.log`): lines starting `[bolt]` or `[delivery]`.
- **For Bolt support:** the ride number, the time, and the `x-bolt-tracking` value.
- **The sandbox expired mid-test:** § 2, then start again from a new order.

## Result sheet

| Step | Pass / fail | Notes (order code, ride number, `x-bolt-tracking`) |
|---|---|---|
| 1.1–1.3 Switch-on and test phones only | | |
| A1 Checkout fee | | |
| A2 Accept, priced | | |
| A3 Record fee paid | | |
| A4 Booked, `SEARCHING` | | |
| A5 `DRIVER_ON_ROUTE_TO_CLIENT` | | |
| A6 `ARRIVED_AT_CLIENT` | | |
| A7 `DRIVING_WITH_CLIENT` | | |
| A8 `COMPLETED` | | |
| A9 Bolt receipt | | |
| B6 Buyer cancel, Bolt's cancellation fee | | |
| B7 Mark refund paid | | |
| C5–C7 Bolt cancel, book again, admin cancel (optional) | | |
| Webhooks (a `provider_webhook` per state change and cancel) | | |
| 6 Tear down | | |

When A1–A8 and B6 pass, tick "A real sandbox run" in [BOLT.md](BOLT.md) § 6, and send Bolt the open questions: the receipt (A9) if it never came, and anything the timeline flagged.
