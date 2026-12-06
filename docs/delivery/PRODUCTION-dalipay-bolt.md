# Production: Dalipay code and the checked Bolt code on api.sokoni.co.tz, all switched off (checklist)

This updates `api.sokoni.co.tz` from the live-tracking release to `feature/bolt-sandbox`: the Dalipay mobile-money code and the Bolt code as checked against Bolt's OpenAPI file and guide. **Bolt, returns and Dalipay all stay switched off.** Nobody sees anything new: the apps in the stores keep working exactly as now. Switching anything on is a later step (§ 8 and § 9, then [BOLT.md](BOLT.md) § 7).

- **Branch:** `feature/bolt-sandbox`.
- **Code commit in the zips:** `84f20d2341e8272d982063762254bd49a270f4f1`
- **Production base it was built against:** `86b818136fa18d537bef4889186891e99260978f`, the live-tracking release ([RELEASE-live-tracking.md](RELEASE-live-tracking.md)), itself on the Bolt dark release `5fa4c80` ([RELEASE.md](RELEASE.md)). How this was established: the live-tracking checklist records `86b8181` as its code commit, and production answers like that code and nothing later: `GET /api/features` is 200 (dark release and later), `GET /auth/apple/callback` is 405 (a route that exists only from `86b8181`), and `GET /api/payments/webhook/dalipay` is 404 (no Dalipay code yet). Step 2.2 confirms it on the server itself.
- **Zips:** `D:\Projects\sokoni-release-production-bolt\` on the Windows PC:
  - `2-code.zip`: the 45 new or changed code files (13 new, 32 changed), plus `RELEASE-dalipay-bolt.txt` and `PRODUCTION-DELETE.txt`
  - `rollback-code.zip`: production's version of the 32 files `2-code.zip` changes, plus `ROLLBACK-DELETE.txt`
  - `BUILD.txt`: the commit, the base and the build time (the same text as `RELEASE-dalipay-bolt.txt`)
- **No migration, so no `1-migrations.zip`.** Nothing under `database/` changed since `86b8181`, and every one of the 75 migrations in this code already ran on production (the moderation release's own plus the dark release's 14). Step 2.1 checks that.
- **Tools:** cPanel File Manager, phpMyAdmin (one read-only query), cPanel Cron Jobs, and PowerShell on your PC. No SSH needed.
- **Time:** about 25 minutes, most of it waiting for one cron job.

### What changes for the live apps

- **Nothing they show.** With `BOLT_ENABLED=false` every delivery and returns route still answers like a route that doesn't exist, and with `PAYMENT_PROVIDER` unchanged there is no Pay now. No shop, product, order, user or conversation response gains or loses a field.
- **Two new routes that exist whatever the flags say:**
  - `POST /api/payments/webhook/dalipay`, for Dalipay's payment notices. Until `DALIPAY_WEBHOOK_SECRET` is set it answers `401 Webhook not configured.` to everyone and writes one warning line per call (`[payments] dalipay webhook refused`). Limited to 120 calls a minute per address.
  - `/api/staging/payments/*`, the staging test endpoint: always `404` on production (`APP_ENV=production`).
- **The scheduler runs exactly what it runs today** until you add `BOLT_CLIENT_ID` or Dalipay keys to `.env` (§ 8 says what each adds).
- **Admin:** Bolt deliveries and Returns gain a payments section and Bolt's cancellation fee (admin only). Both lists stay empty while Bolt is off.
- **Only with Bolt on, later:** the Bolt calls as Bolt documents them (create and details paths, v2 estimation with the `business` payment method, error codes, location time, `FRAUD_DETECTED` from the webhook), the shop's mobile check when a shop accepts a Bolt delivery order, and `bolt:sandbox create` switching sandbox webhooks on ([BOLT.md](BOLT.md)).

---

## 1. Back up

- [ ] **1.1 Database.** Nothing in the database changes, but take the usual export: cPanel → phpMyAdmin → the Sokoni database → **Export** → **Custom** → tick **Add DROP TABLE / VIEW / PROCEDURE / FUNCTION / EVENT / TRIGGER statement** → Compression **gzipped** → **Export**. Keep the `.sql.gz` on your PC.
- [ ] **1.2 Code.** File Manager → `/home/sokoftsn/sokoni-api` → select `app`, `bootstrap`, `config`, `lang`, `routes` and `RELEASE-live-tracking.txt` (Ctrl-click) → **Compress** → Zip Archive → `backup-before-dalipay-bolt.zip` → **Compress Files**. Right-click it → **Download**, then delete it from the server.
- [ ] **1.3 `.env`.** Right-click `/home/sokoftsn/sokoni-api/.env` → **Download**. (Turn on *Settings → Show Hidden Files* if you can't see it.)

## 2. Pre-flight checks (nothing changes yet)

- [ ] **2.1 No migration is waiting.** phpMyAdmin → Sokoni database → **SQL**:
  ```sql
  SELECT migration FROM migrations ORDER BY id DESC LIMIT 1;
  ```
  Expected: `2026_11_17_100500_add_returns_terms_to_users_table`. Anything else: **STOP** and send the row to your developer.
- [ ] **2.2 The code is the live-tracking release's.** File Manager:
  - Open `/home/sokoftsn/sokoni-api/RELEASE-live-tracking.txt`. It must say `commit: 86b818136fa18d537bef4889186891e99260978f`. Missing or different: **STOP**.
  - `/home/sokoftsn/sokoni-api/app/Services/Payment/DalipayGateway.php` and `/home/sokoftsn/sokoni-api/RELEASE-dalipay-bolt.txt` must **not** exist. If either does, this package (or part of it) is already there: **STOP** and ask your developer.
- [ ] **2.3 `.env`.** Right-click `.env` → **View**. Note:
  - `BOLT_ENABLED`, `DELIVERY_RETURNS_ENABLED` and `BOLT_ENV` (expected `false`, `false`, `sandbox`; step 4 makes sure)
  - `BOLT_CLIENT_ID` (expected empty)
  - `PAYMENT_PROVIDER` (expected missing or `none`). **Leave it as it is**, now and in step 4.
  - no line starts with `DALIPAY_`
- [ ] **2.4 From PowerShell, the old code answers.** Open **Windows PowerShell** on your PC and paste:
  ```powershell
  [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
  $api = 'https://api.sokoni.co.tz/api'
  try { Invoke-RestMethod -Method Post -Uri "$api/payments/webhook/dalipay" -Headers @{ Accept = 'application/json' } -ContentType 'application/json' -Body '{}' | Out-Null; 'Dalipay webhook: answered' } catch { "Dalipay webhook: $([int]$_.Exception.Response.StatusCode)   (expect 404: no Dalipay code yet)" }
  ```

## 3. Upload the code

- [ ] File Manager → `/home/sokoftsn/sokoni-api` → **Upload** `2-code.zip` → when it reaches 100%, **Go Back** → right-click `2-code.zip` → **Extract** → path `/home/sokoftsn/sokoni-api` → **Extract Files**. It overwrites the 32 old files and adds 13 new ones. The full list is in [Appendix A](#appendix-a-what-is-in-each-zip).
- [ ] Open `/home/sokoftsn/sokoni-api/RELEASE-dalipay-bolt.txt`. It must say `commit: 84f20d2341e8272d982063762254bd49a270f4f1`.
- [ ] Delete `2-code.zip` from the server.
- [ ] Never delete `.env`, `vendor/`, `storage/` or anything in `public_html/uploads`. `vendor/` doesn't change (`composer.json` and `composer.lock` are the same as production's), and nothing goes into `public/` or `database/`.

The new code is live from this moment. Do steps 4 and 5 straight away.

## 4. `.env`: everything stays dark

These three lines have been in `.env` since the dark release. Make sure they read exactly:

```
BOLT_ENABLED=false
DELIVERY_RETURNS_ENABLED=false
BOLT_ENV=sandbox
```

- If one reads differently or is missing: right-click `.env` → **Edit** → fix or add it (no spaces around `=`) → **Save Changes**.
- **Don't change `PAYMENT_PROVIDER`.** Don't add any `DALIPAY_` line. Leave `BOLT_CLIENT_ID`, `BOLT_CLIENT_SECRET`, `BOLT_TEST_PHONES`, `BOLT_SANDBOX_UUID` and `BOLT_WEBHOOK_TOKEN` empty. § 8 lists them for later.
- A `BOLT_ESTIMATE_VERSION` line, if anyone added one, is no longer read; delete it or leave it.

Step 5 clears the cached settings, so these take effect without anything else.

## 5. Remove the retired Sokoni Driver files and clear the caches (one-time cron job)

`2-code.zip` brought `PRODUCTION-DELETE.txt`: the 44 Sokoni Driver files that staging's update removed (Appendix A). Production's code never contained them (none is in its commits), so most likely there is nothing to remove. The job checks anyway, because one file left behind by hand would point the admin panel at models that no longer exist. It also deletes every cached file (config, routes, the Filament component cache, compiled pages), which Laravel rebuilds on the next request.

- [ ] cPanel → **Cron Jobs** → *Add New Cron Job* → Common Settings: **Once Per Five Minutes (\*/5 \* \* \* \*)** → paste this into **Command**, as one line → **Add New Cron Job**:
  ```
  cd /home/sokoftsn/sokoni-api && [ -f PRODUCTION-DELETE.txt ] && [ ! -e storage/app/production-dalipay-bolt-cleanup.lock ] && touch storage/app/production-dalipay-bolt-cleanup.lock && { while IFS= read -r f; do case "$f" in ''|/*|*..*) continue;; esac; [ -e "$f" ] && rm -v -- "$f"; done < PRODUCTION-DELETE.txt; find app/Filament/Resources/Drivers resources/views/filament/drivers -depth -type d -empty -delete 2>/dev/null; rm -rf bootstrap/cache/filament; find bootstrap/cache -maxdepth 1 -type f -name '*.php' -delete; find storage/framework/views -maxdepth 1 -type f -name '*.php' -delete; echo "DONE"; } > storage/logs/production-dalipay-bolt-cleanup.log 2>&1
  ```
  It deletes only the paths in the list, and skips empty lines, absolute paths and anything with `..`. The lock file makes it run exactly once, although the job fires every five minutes.
- [ ] Wait **6 minutes**. Open `storage/logs/production-dalipay-bolt-cleanup.log`:
  - It ends with `DONE`. Most likely that is the only line; any `removed '…'` line above it is a Sokoni Driver file that was on the server.
  - `bootstrap/cache` now holds only `.gitignore` (Laravel writes `packages.php` and `services.php` back on the next request).
  - The log is missing after 10 minutes: check the command was pasted as one line and that `PRODUCTION-DELETE.txt` is in `/home/sokoftsn/sokoni-api`.
- [ ] **Delete the cron job:** cPanel → Cron Jobs → *Current Cron Jobs* → **Delete** on this line. Leave the lock file and `PRODUCTION-DELETE.txt`.

If cron can't be used: in File Manager delete whichever files from Appendix A ("Sokoni Driver files") exist, then in `bootstrap/cache` everything except `.gitignore`, and in `storage/framework/views` every `.php` file.

## 6. Checks

### 6.1 PowerShell

Open **Windows PowerShell** on your PC and paste the blocks below **in order into the same window**. Each prints what to expect next to what it got. They change nothing on the server except signing the review account in and out.

**Setup**

```powershell
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$api   = 'https://api.sokoni.co.tz/api'
$site  = 'https://sokoni.co.tz'
$plain = @{ Accept = 'application/json' }
function Status($scriptBlock) { try { & $scriptBlock | Out-Null; 200 } catch { [int]$_.Exception.Response.StatusCode } }
```

**Check 1: Bolt and returns are off**

```powershell
try { $f = (Invoke-RestMethod -Uri "$api/features" -Headers $plain).data; "features: delivery $($f.delivery_enabled), returns $($f.returns_enabled)   (expect False / False)" }
catch { "FAIL: /api/features answered $([int]$_.Exception.Response.StatusCode)" }
```

**Check 2: the delivery and returns routes look like they don't exist**

```powershell
foreach ($u in @('delivery/config', 'delivery/orders/1', 'delivery/orders/1/location', 'returns')) {
  "/api/$u : $(Status { Invoke-RestMethod -Uri "$api/$u" -Headers $plain })   (expect 404)"
}
"Bolt webhook: $(Status { Invoke-RestMethod -Method Post -Uri "$api/webhooks/bolt" -Headers $plain -ContentType 'application/json' -Body '{}' })   (expect 404)"
```

**Check 3: the new payment routes, switched off**

```powershell
"Dalipay webhook: $(Status { Invoke-RestMethod -Method Post -Uri "$api/payments/webhook/dalipay" -Headers ($plain + @{ 'X-Signature' = 'bad' }) -ContentType 'application/json' -Body '{}' })   (expect 401: the new code is live, no Dalipay secret set)"
"staging test endpoint: $(Status { Invoke-RestMethod -Method Post -Uri "$api/staging/payments" -Headers $plain })   (expect 404: never on production)"
```

- Dalipay webhook `404`: the old code, or cached routes: check step 3's `RELEASE-dalipay-bolt.txt`, then redo step 5.

**Check 4: Sign in with Apple's Android callback is still there**

```powershell
"apple callback by GET: $(Status { Invoke-WebRequest -Uri "$site/auth/apple/callback" -UseBasicParsing -MaximumRedirection 0 })   (expect 405)"
```

**Check 5: the App Store review account signs in and sees nothing new**

```powershell
$pw    = Read-Host 'Review account password'
$login = Invoke-RestMethod -Method Post -Uri "$api/auth/login" -Headers $plain -ContentType 'application/json' -Body (@{ login = 'appreview'; password = $pw; terms_version = '1.1' } | ConvertTo-Json)
$token = $login.token
$auth  = @{ Accept = 'application/json'; Authorization = "Bearer $token" }
$me    = (Invoke-RestMethod -Uri "$api/auth/me" -Headers $auth).data
"signed in: $([bool]$token)   terms_accepted $($me.terms_accepted)   (expect True / True)"
$rf = Invoke-WebRequest -Uri "$api/features" -Headers $auth -UseBasicParsing
"features as review account: $($rf.Content)   (expect {""data"":{""delivery_enabled"":false,""returns_enabled"":false}})"
"delivery config signed in: $(Status { Invoke-RestMethod -Uri "$api/delivery/config" -Headers $auth })   (expect 404)"
```

**Check 6: the feed and a shop still load**

```powershell
$product = (Invoke-RestMethod -Uri "$api/products" -Headers $plain).data | Select-Object -First 1
"product #$($product.id): $(Status { Invoke-RestMethod -Uri "$api/products/$($product.id)" -Headers $auth })   shop @$($product.seller.handle): $(Status { Invoke-RestMethod -Uri "$api/sellers/$($product.seller.handle)" -Headers $auth })   (expect 200 / 200)"
```

**Check 7: sign the review account out**

```powershell
Invoke-RestMethod -Method Post -Uri "$api/auth/logout" -Headers $auth | Out-Null; 'signed out'
```

If any check prints `FAIL`, an unexpected value, or a red PowerShell error with a 500 status, look at `storage/logs/laravel-*.log` (or `laravel.log`), then go to step 7 (rollback) if it can't be fixed.

### 6.2 Admin panel (browser)

- [ ] Sign in at `https://api.sokoni.co.tz/admin`. The dashboard loads, and there is no **Drivers** entry.
- [ ] **Commerce → Bolt deliveries** and **Trust & Safety → Returns** open (empty while Bolt is off, unless staff tested). If a row exists, open it: the page loads with its payments section.
- [ ] **Trust & Safety → Reports** and **Commerce → Orders** open as before.

### 6.3 The apps already in the stores

- [ ] On the live Android app and the iOS build: the feed loads, a product and a shop open, an existing chat opens and you can send a message, and a shop can accept an order.

### 6.4 Logs

- [ ] After 10 minutes: `/home/sokoftsn/sokoni-api/storage/logs/` → today's `laravel-*.log` (if any). No `ERROR` line written since the upload should mention `Dalipay`, `PaymentGateway`, `Bolt`, `Delivery` or `Driver`. A `[payments] dalipay webhook refused` warning only means someone called the Dalipay webhook (check 3 does); it's expected until § 8.

When all of step 6 passes, the release is done.

## 7. Rollback

**When:** after step 3, the app or website breaks (feed doesn't load, sign-in fails, 500 errors) and step 5 didn't fix it.

**Code only, about 10 minutes.** Nothing in the database changed, so there is nothing to undo there.

1. [ ] File Manager → `/home/sokoftsn/sokoni-api` → **Upload** `rollback-code.zip` → **Extract** into `/home/sokoftsn/sokoni-api` → delete the zip. This puts back production's (`86b8181`) version of all 32 changed files and brings `ROLLBACK-DELETE.txt`.
2. [ ] **Once Per Five Minutes** cron job, one line. It deletes the 13 files this release added, `RELEASE-dalipay-bolt.txt`, `PRODUCTION-DELETE.txt` and `ROLLBACK-DELETE.txt` (the list is in `ROLLBACK-DELETE.txt`), the two folders they leave empty, and the caches:
   ```
   cd /home/sokoftsn/sokoni-api && [ -f ROLLBACK-DELETE.txt ] && [ ! -e storage/app/production-dalipay-bolt-rollback.lock ] && touch storage/app/production-dalipay-bolt-rollback.lock && { while IFS= read -r f; do case "$f" in ''|/*|*..*) continue;; esac; [ -e "$f" ] && rm -v -- "$f"; done < ROLLBACK-DELETE.txt; for d in app/Services/Payment/Dalipay app/Http/Controllers/Api/Payments; do find "$d" -depth -type d -empty -delete 2>/dev/null; done; rm -rf bootstrap/cache/filament; find bootstrap/cache -maxdepth 1 -type f -name '*.php' -delete; find storage/framework/views -maxdepth 1 -type f -name '*.php' -delete; echo "DONE"; } > storage/logs/production-dalipay-bolt-rollback.log 2>&1
   ```
   Wait 6 minutes. The log lists 16 `removed '…'` lines and ends with `DONE`. Delete the cron job.
3. [ ] Check with the **Setup** block from 6.1, then:
   ```powershell
   "Dalipay webhook after rollback: $(Status { Invoke-RestMethod -Method Post -Uri "$api/payments/webhook/dalipay" -Headers $plain -ContentType 'application/json' -Body '{}' })   (expect 404: the live-tracking code answers)"
   try { $f = (Invoke-RestMethod -Uri "$api/features" -Headers $plain).data; "features: delivery $($f.delivery_enabled), returns $($f.returns_enabled)   (expect False / False)" } catch { "FAIL: /api/features $([int]$_.Exception.Response.StatusCode)" }
   "apple callback by GET: $(Status { Invoke-WebRequest -Uri "$site/auth/apple/callback" -UseBasicParsing -MaximumRedirection 0 })   (expect 405)"
   ```
   and the app's feed and sign-in work again. `RELEASE-live-tracking.txt` again describes the code on the server.
4. [ ] `.env`: whatever step 4 set can stay; the live-tracking code reads the three flags the same way.

If `rollback-code.zip` isn't to hand, extract the step 1.2 backup zip the same way, then do 2.

If cron can't be used for 2: in File Manager delete the files listed in `ROLLBACK-DELETE.txt`, then in `bootstrap/cache` everything except `.gitignore`, and in `storage/framework/views` every `.php` file.

## 8. Later: the `.env` lines you will add

Not part of this release. Add a line only once you have its real value, replacing the whole placeholder. A value has no spaces, no quotes and no angle brackets. After saving `.env`, delete `/home/sokoftsn/sokoni-api/bootstrap/cache/config.php` if it exists.

**Bolt** (sandbox credentials first; `BOLT_ENV=sandbox` stays):

```
BOLT_CLIENT_ID=PASTE_BOLT_CLIENT_ID
BOLT_CLIENT_SECRET=PASTE_BOLT_CLIENT_SECRET
BOLT_WEBHOOK_TOKEN=PASTE_48_HEX_CHARACTERS
BOLT_TEST_PHONES=+2557XXXXXXXX,+2557YYYYYYYY
BOLT_SANDBOX_UUID=PASTE_UUID_FROM_THE_BOLT_SANDBOX_CREATE_LOG
```

These lines replace the empty ones from the dark release (`BOLT_CLIENT_ID=` and so on); don't add a second copy of a key.

- `BOLT_CLIENT_ID` and `BOLT_CLIENT_SECRET`: ridebooker.bolt.eu → Ride Booker API → **Renew**.
- `BOLT_WEBHOOK_TOKEN`: production's own, never staging's. Make one on your PC (it prints only in your PowerShell window):
  ```powershell
  $b = New-Object byte[] 24; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); -join ($b | ForEach-Object { $_.ToString('x2') })
  ```
- `BOLT_TEST_PHONES`: the staff buyer's and the staff shop owner's numbers in E.164, comma-separated.
- `BOLT_SANDBOX_UUID`: from § 9.2.

**What a line does just by being there, with `BOLT_ENABLED=false`:**

- `BOLT_CLIENT_ID` adds `delivery:tick` (every minute) and `delivery:track` (every 10 seconds) to the scheduler, so a sandbox ride is tracked. A 10-second task keeps the minute's `schedule:run` running for the whole minute: watch the account's CPU and entry-process graphs in cPanel. Nothing is booked while `BOLT_ENABLED=false`.
- `BOLT_WEBHOOK_TOKEN`, `BOLT_TEST_PHONES`, `BOLT_SANDBOX_UUID`: nothing until `BOLT_ENABLED=true`.

**Dalipay** (production keys only: production refuses test keys and Dalipay's test mode):

```
DALIPAY_ENV=live
DALIPAY_BASE_URL=PASTE_DALIPAY_PRODUCTION_URL
DALIPAY_PUBLIC_KEY=PASTE_DALIPAY_LIVE_PUBLIC_KEY
DALIPAY_SECRET_KEY=PASTE_DALIPAY_LIVE_SECRET_KEY
DALIPAY_WEBHOOK_SECRET=PASTE_DALIPAY_CALLBACK_SECRET
```

- `DALIPAY_BASE_URL` is the full `https://…` host Dalipay gives you, without `/api/v1`. The keys start `gw_pk_` and `gw_sk_` (never `gw_pk_test_` / `gw_sk_test_`). The callback secret is next to the webhook URL in Dalipay's dashboard; the webhook URL to give Dalipay is `https://api.sokoni.co.tz/api/payments/webhook/dalipay`.
- **What they do just by being there:** the keys add `payments:reconcile` (every minute) to the scheduler; it finds nothing to check while nobody pays. Pay now stays off until `PAYMENT_PROVIDER=dalipay`, which is a separate decision ([BOLT.md](BOLT.md) § 8, "Going live"), and the Pay now routes need Bolt on as well.

## 9. Later: Bolt's sandbox from production

### 9.1 Webhook URL for sandbox events

```
https://api.sokoni.co.tz/api/webhooks/bolt
```

with production's `BOLT_WEBHOOK_TOKEN` as the bearer token. Send both to Bolt as the **sandbox** webhook.

- It answers only once **`BOLT_ENABLED=true`** (with `BOLT_TEST_PHONES` set, so only staff see delivery). While Bolt is off it answers 404, and Bolt's sandbox events, which are sent once and never retried, are lost. The 10-second tracker still reads every sandbox ride once `BOLT_CLIENT_ID` is set.
- With `BOLT_ENV=sandbox` it acts only on events whose `event_sandbox_id` is `BOLT_SANDBOX_UUID`, and ignores (200) everything else.
- When production later moves to `BOLT_ENV=live`: make a **new** `BOLT_WEBHOOK_TOKEN`, give Bolt the same URL with the new token as the **production** webhook, and ask Bolt to stop sending sandbox events there. A live server ignores sandbox events anyway, with a warning in the log. Bolt's guide asks for a separate URL and token per environment; the token changes, the URL stays, and the server tells the two apart by `X-Bolt-Environment` and `event_sandbox_id`.

### 9.2 `bolt:sandbox create` by cron

Before: `BOLT_ENV=sandbox`, `BOLT_CLIENT_ID` and `BOLT_CLIENT_SECRET` (sandbox credentials) and `BOLT_WEBHOOK_TOKEN` are in `.env`, and `bootstrap/cache/config.php` is deleted if it exists. With the token set, the command asks Bolt to switch sandbox webhooks on (they can only be switched on when a sandbox is created).

- [ ] cPanel → **Cron Jobs** → **Once Per Five Minutes (\*/5 \* \* \* \*)** → **Command**, as one line:
  ```
  cd /home/sokoftsn/sokoni-api && [ ! -e storage/app/bolt-sandbox-create.lock ] && touch storage/app/bolt-sandbox-create.lock && PHP=$(ls /opt/cpanel/ea-php84/root/usr/bin/php /opt/alt/php84/usr/bin/php /usr/local/bin/php 2>/dev/null | head -n 1) && { "$PHP" -v | head -n 1; "$PHP" artisan bolt:sandbox create --no-interaction; echo "EXIT CODE: $?"; } > storage/logs/bolt-sandbox-create.log 2>&1
  ```
- [ ] Wait **6 minutes**. `storage/logs/bolt-sandbox-create.log` shows the PHP version, `BOLT_SANDBOX_UUID=…`, `Sandbox webhooks: on. Sokoni takes them at …/api/webhooks/bolt …` and `EXIT CODE: 0`. It never shows the token or the client secret. (The host in that line comes from `APP_URL`; the URL to give Bolt is § 9.1's either way.)
  - `Sandbox webhooks: off, BOLT_WEBHOOK_TOKEN is empty`: the sandbox works without webhooks; to have them, set the token and run the job again (below).
  - `BOLT_ENV is "live"`: set `BOLT_ENV=sandbox`, delete `config.php` as above, run it again.
  - `skipped: BOLT_CLIENT_ID/BOLT_CLIENT_SECRET …`, or a 401/403/`NOT_AUTHORIZED` line: the credentials are missing, wrong, or not enabled by Bolt for the sandbox.
- [ ] **Delete the cron job.** Copy the uuid into `.env` as `BOLT_SANDBOX_UUID=…`, save, and delete `bootstrap/cache/config.php` if it exists.

**A new sandbox later** (Bolt deletes sandboxes after a while; `bolt:sandbox` and the log then say "Bolt no longer knows the sandbox"): delete `storage/app/bolt-sandbox-create.lock` and `storage/logs/bolt-sandbox-create.log`, add the same cron job again, and replace `BOLT_SANDBOX_UUID`.

The end-to-end sandbox run and the switch-on order are in [BOLT.md](BOLT.md) § 5 and § 7; on this server, step by step without a terminal, in [PRODUCTION-bolt-sandbox-test.md](PRODUCTION-bolt-sandbox-test.md).

---

## Appendix A: what is in each zip

**`2-code.zip`** has 45 code files plus `RELEASE-dalipay-bolt.txt` and `PRODUCTION-DELETE.txt`: every runtime file added or changed since production's code (`86b8181`). Tests, factories and `.env.example` are left out. ✱ = changed, the rest are new.

- `app/Console/Commands/`: BoltSandbox.php ✱, PaymentsReconcile.php
- `app/Filament/Resources/BoltDeliveries/Pages/`: ViewBoltDelivery.php ✱
- `app/Filament/Resources/BoltDeliveries/Schemas/`: BoltDeliveryInfolist.php ✱
- `app/Filament/Resources/ReturnRequests/Pages/`: ViewReturnRequest.php ✱
- `app/Filament/Resources/ReturnRequests/Schemas/`: ReturnRequestInfolist.php ✱
- `app/Filament/Support/`: PaymentAttempts.php
- `app/Http/Controllers/Api/`: OrderController.php ✱, ReturnController.php ✱
- `app/Http/Controllers/Api/Delivery/`: BoltWebhookController.php ✱, CustomerDeliveryController.php ✱
- `app/Http/Controllers/Api/Payments/`: DalipayWebhookController.php, StagingPaymentTestController.php
- `app/Http/Middleware/`: EnsureStagingPaymentsTest.php
- `app/Http/Requests/Delivery/`: PayDeliveryRequest.php ✱
- `app/Providers/`: AppServiceProvider.php ✱
- `app/Services/Delivery/`: DeliveryJobService.php ✱, DeliveryMessages.php ✱, DeliveryPaymentService.php ✱, DeliveryUnavailableException.php ✱
- `app/Services/Delivery/Bolt/`: BoltApiException.php ✱, BoltCancellationFee.php, BoltClient.php ✱, BoltDriverLocation.php ✱, BoltEstimate.php ✱, BoltPhone.php, BoltRideBooker.php ✱, BoltRideDetails.php ✱, BoltStates.php ✱, BoltWebhookEvent.php
- `app/Services/Payment/`: CollectionRequest.php ✱, CollectionResult.php ✱, CollectionStatus.php ✱, DalipayGateway.php, PaymentGatewayFactory.php
- `app/Services/Payment/Dalipay/`: DalipayConfig.php, DalipayException.php, DalipayWebhookHandler.php
- `app/Services/Returns/`: ReturnService.php ✱
- `config/`: delivery.php ✱, payments.php ✱
- `lang/en/`: delivery.php ✱
- `lang/sw/`: delivery.php ✱
- `routes/`: api.php ✱, console.php ✱

**`rollback-code.zip`:** production's (`86b8181`) version of the 32 files marked ✱, plus `ROLLBACK-DELETE.txt` (the 13 new files, `RELEASE-dalipay-bolt.txt`, `PRODUCTION-DELETE.txt` and itself).

**Sokoni Driver files** (step 5, from `PRODUCTION-DELETE.txt`; the same 44 staging's update removed; none is in production's commits):

- `app/Console/Commands/`: DeliveryDispatchTick.php, PurgeDriverLocations.php
- `app/Filament/Resources/Drivers/`: DriverResource.php
- `app/Filament/Resources/Drivers/Pages/`: ListDrivers.php, ViewDriver.php
- `app/Filament/Resources/Drivers/Schemas/`: DriverInfolist.php
- `app/Filament/Resources/Drivers/Tables/`: DriversTable.php
- `app/Http/Controllers/Admin/`: DriverDocumentController.php
- `app/Http/Controllers/Api/Delivery/`: DriverAvailabilityController.php, DriverJobController.php, DriverOfferController.php, DriverProfileController.php
- `app/Http/Middleware/`: EnsureApprovedDriver.php
- `app/Http/Requests/Delivery/`: DriverDocumentsRequest.php, DriverJobStatusRequest.php, DriverLocationRequest.php, RateDeliveryRequest.php, StoreDriverProfileRequest.php, UpsertVehicleRequest.php
- `app/Http/Resources/Delivery/`: DeliveryOfferResource.php, DriverProfileResource.php
- `app/Models/`: DeliveryOffer.php, DeliveryRating.php, DriverLocation.php, DriverPayout.php, DriverProfile.php, Vehicle.php
- `app/Policies/`: DriverProfilePolicy.php
- `app/Services/Delivery/`: DeliveryQuote.php, DispatchService.php, DistanceResult.php, DriverAccountMessages.php, DriverEarnings.php, DriverReviewException.php, DriverReviewService.php, FeeCalculator.php, FirebaseLiveTracking.php, LiveTracking.php, NullLiveTracking.php, OpenRouteServiceDistance.php, RouteDistance.php, StraightLineDistance.php
- `app/Support/`: DriverDocuments.php
- `resources/views/filament/drivers/`: documents.blade.php

## Appendix B: how the zips were made

From the committed branch only (`git archive`), on the Windows PC, in Git Bash. `STAGING-DELETE.txt` is the list from the staging package (`D:\Projects\sokoni-release-staging-dalipay\2-code.zip`):

```bash
cd /d/Projects/sokoni-bolt-live
C=84f20d2341e8272d982063762254bd49a270f4f1   # feature/bolt-sandbox, code
P=86b818136fa18d537bef4889186891e99260978f   # production (live-tracking release)
git diff --name-status $P..$C -- api/ | grep -v -E 'api/tests/|api/database/factories/|api/\.env\.example$' | sed 's#\tapi/#\t#' > all.txt
grep -P '^[AM]\tdatabase/migrations/' all.txt | cut -f2 > migrations.txt     # empty: no migration
grep -P '^[AM]\t' all.txt | cut -f2 | grep -v '^database/migrations/' > code.txt
grep -P '^D\t' all.txt | cut -f2 > deleted.txt                               # empty: nothing removed
while read f; do git cat-file -e $P:api/$f 2>/dev/null && echo $f; done < code.txt > rollback.txt
while read f; do git cat-file -e $P:api/$f 2>/dev/null || echo $f; done < code.txt > new.txt
tr -d '\r' < STAGING-DELETE.txt | grep -v '^$' > PRODUCTION-DELETE.txt
(cat new.txt; printf 'RELEASE-dalipay-bolt.txt\nPRODUCTION-DELETE.txt\nROLLBACK-DELETE.txt\n') > ROLLBACK-DELETE.txt
git archive --format=zip -o 2-code.zip --add-file=RELEASE-dalipay-bolt.txt --add-file=PRODUCTION-DELETE.txt $C:api $(cat code.txt)
git archive --format=zip -o rollback-code.zip --add-file=ROLLBACK-DELETE.txt $P:api $(cat rollback.txt)
```

**Safety checks on the lists.** None of the 44 Sokoni Driver paths exists in the new code (`git cat-file -e $C:api/<path>` fails for every one), and none of the paths in `ROLLBACK-DELETE.txt` exists in production's code, so neither cron job can delete a file the code it leaves behind needs.

**Byte-for-byte check.** Each zip was extracted into an empty folder and every file compared with the blob in the commit it came from (`git hash-object --no-filters` against `git rev-parse <commit>:api/<file>`, then `cmp` against `git cat-file blob`), and the extracted file list compared with the expected list:

```
2-code.zip: 47 identical, 0 different, file list exactly as expected: yes
rollback-code.zip: 33 identical, 0 different, file list exactly as expected: yes
```

**Secrets check.** Both extracted zips were searched for `.env*`, keystores, `key.properties`, `google-services.json`, `.pem`/`.p12`/`.key` files, Dalipay keys (`gw_pk_…`/`gw_sk_…` beyond the bare prefixes), private keys, `base64:` app keys, cloud API keys, literal passwords and secret-looking strings of 32+ characters. Nothing was found: the only matches were Bolt error-code names, Bolt's public token URL and the `gw_sk_test_` prefix the code checks keys against.

`api/.gitattributes` sets `eol=lf`, so `git archive` writes the committed bytes even with `core.autocrlf=true`. If the code changes after `84f20d2`, rebuild both zips from the new commit and update the commit lines in this file and in `BUILD.txt`.
