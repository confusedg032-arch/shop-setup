# Conventions (read before adding code)

Paths are inside `private/` unless stated. Classes in `App\` live in `app/src/` (folder = namespace, one class per file).

## Add a route
1. Create `app/routes/<name>.php` (a new file; do not edit the core). It returns a function that receives the router:
   ```php
   return static function (App\Http\Router $r): void {
       $r->get('/products/{id:\d+}', fn(App\Http\Request $req) => ['id' => $req->param('id')], ['auth', 'perm:products.manage']);
   };
   ```
2. Paths are relative to `/api/v1`. Admin routes start with `/admin/`.
3. A handler returns an array (becomes `data`), a `Response`, or throws `ApiException(status, code, message, fields)`.
   Lists: `Response::paginated($items, $total, $req->page(), $req->perPage())` (per_page is capped at 100).
4. Middleware are named strings. Task 02 registers `auth`, `perm:<name>` and `csrf` with `$router->middleware(...)`. An unknown name returns 500 (fails closed).
5. Read JSON with `$req->json()` and validate every field yourself. Never return secrets; use `Settings::masked()`.

## Add a migration
1. New file in `migrations/` named `NNNN_short_name.sql` (4 digits, lowercase). Task 01 = 0100-0199, task 02 = 0200-0299, and so on.
2. Never edit a released file. Add a new one.
3. Use `CREATE TABLE IF NOT EXISTS`, one table change per file. Statements end with `;` at the end of a line.
4. Every table: `id` BIGINT UNSIGNED AUTO_INCREMENT, `created_at`, `updated_at` (UTC), InnoDB, utf8mb4. Money is DECIMAL(12,2).
5. Apply: the installer does it, or `php private/bin/migrate.php`, or call `App::migrator()->run()`.

## Add a setting
1. Pick a key: lowercase, dot-separated, group first: `payments.bkash_app_secret`. The part before the first dot is the group.
2. Save: `App::settings()->set('payments.bkash_app_secret', $value, true)` (third argument true = secret, encrypted).
   Several at once: `setMany([...], 'payments', ['payments.bkash_app_secret'])`.
3. Read on the server: `get($key, $default)` or `getMany($group)`. Values are strings; convert them yourself.
4. For an API response use only `masked($key)` or `maskedGroup($group)`. A secret then shows `is_set` and never its value.
5. A secret can never be turned back into a plain setting.

## Add a permission (task 02 creates the central file)
Task 02 adds one permission map file (`app/config/permissions.php`). Add the permission name there, add it to the roles that get it, then attach it to routes as `'perm:<name>'`. Never check roles by name in a handler; check permissions.

## Logging
`App\Core\Logger::error|warning|info($message, $context)`. Passwords, tokens, keys, wallet and card numbers and secret setting values are removed automatically, but never pass them on purpose. Files: `storage/logs/app-YYYY-MM-DD.log` (UTC), 14 days kept.

## Other rules
- Prepared statements only. No string-built SQL with user input.
- Times are stored in UTC and shown in Asia/Dhaka (`Env::timezone()`).
- A deliberate shortcut gets a comment: `shortcut: <limit>, <when to upgrade>`.
- Tests: `php private/tests/run.php` (SQLite in memory by default; see the top of that file for the MySQL option).

## Admin accounts, login and security (task 02)

Load with `require_once __DIR__ . '/Auth/bootstrap.php';` (route files in `private/app/routes/` already do).

### Protect a route
```php
use App\Auth\Guard;
Guard::route('GET', '/api/v1/admin/products', ['permission' => 'products.manage'], function (array $params, array $auth) {
    // $auth['user'], $auth['permissions'], $auth['csrf']
});
```
- Every route under `/api/v1/admin/` must go through `Guard::route`. Without the `public` option it requires login.
- POST, PUT, PATCH and DELETE require the `X-CSRF-Token` header automatically.
- Options: `permission`, `public` (no login, no CSRF), `csrf` (force on or off), `allow_must_change` (only for me, logout and change-password).
- Responses: use `App\Auth\Http::ok($data, $status)` and `Http::fail($status, $code, $message, $fields)`. Both end the request (they throw an internal `HttpResult`, which `Bridge` turns into a task 01 `Response`). Never wrap a call to them in a broad `catch (\Throwable)`.
- Lists: return `['items' => [...], 'pagination' => ['page' => n, 'per_page' => n, 'total' => n, 'total_pages' => n]]` inside `data` (the same shape as task 01's `Response::paginated()`); use `Http::paging()`.
- Security headers are added to every `/api/v1/*` answer by `public_html/api/index.php` (including 404, 405 and health). Nothing else to do.
- Route files must `return static function (Router $r): void { Bridge::useRouter($r); ... }` and register every admin route through `Guard::route`. A route added straight on the router skips login, CSRF and permission checks.

### Add a permission
Edit only `private/app/Auth/permissions.php`: add the name to `permissions`, and to a role if staff should have it. Add it to `never_for_staff` if staff must never get it. Run `php private/tests/auth_unit_test.php`.

### Add a migration
Task 02 owns 0200 to 0299 (0200 to 0202 used). Tables use `id`, `created_at`, `updated_at`, UTC times written by PHP with `gmdate()`.

### Settings read by task 02
`admin_idle_minutes` (default 30) and `admin_max_hours` (default 12). Not secret. Read on every request, so changes apply at once.

### Emergency access (owner locked out)
There is no browser reset page, by design. Two ways:

1. Terminal (SSH or hosting terminal): `php private/bin/reset-owner-password.php`. It asks for the owner email and a new password, re-activates the account, forces a password change at next sign-in, ends open sessions and clears the lockout.
2. No terminal, phpMyAdmin only:
   1. On any computer with PHP 8.1 or newer run `php private/bin/make-password-hash.php`. Type the new password twice. It prints a hash.
   2. In phpMyAdmin open the SQL tab and run (replace both values; keep the single quotes):
```sql
UPDATE admin_users SET password_hash = 'PASTE_HASH_HERE', must_change_password = 1, is_active = 1,
  session_version = session_version + 1, updated_at = UTC_TIMESTAMP()
WHERE email = 'owner@example.com' AND role = 'owner';
DELETE FROM login_attempts WHERE email = 'owner@example.com';
```
   3. Sign in with the new password and change it when asked.
Use the SQL tab, not the row edit form (the form can change `$` characters in the hash).

### Note for task 03: Content Security Policy for the admin files
Send this from `public_html/admin/.htaccess` (task 02 already added the other four headers there). Planner hints, check against the real build before relying on it:
`Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'`
- Material UI injects style tags at run time, so `style-src` needs `'unsafe-inline'` (or a nonce, which static hosting cannot provide).
- The template loads fonts from Google by default. Self-host them (or allow `fonts.googleapis.com` in `style-src` and `fonts.gstatic.com` in `font-src`).
- No inline scripts in the built `index.html`. Do not put `/admin` in `robots.txt` or in any public link.
- The login form must send a hidden field named `website` (empty, hidden from people with CSS and `tabindex="-1"`, `autocomplete="off"`). Send the CSRF token from `GET /api/v1/auth/me` (or the login response) in the `X-CSRF-Token` header on every POST, PUT, PATCH and DELETE.
- Error codes the UI must handle: `unauthenticated`, `session_expired` (401, go to login), `password_change_required` (403, go to change-password screen), `csrf_invalid` (403, reload), `forbidden` (403), `login_failed` (401), `login_locked` (429, message holds the minutes), `validation_failed` (422, `fields` map).

## Orders (task 05)

Code: `app/src/Orders/` (autoloaded, namespace `App\Orders`). Routes: `app/routes/admin_orders.php`. Migrations 0500 to 0502 (task 05 owns 0500 to 0599).

### Create an order (the storefront checkout calls only this)
```php
$result = App\Orders\OrderService::default()->create([
    'lines' => [['product_id' => 12, 'variant_id' => 40, 'quantity' => 2]],   // variant_id only for products with variants
    'customer_name' => '...', 'phone' => '01712345678', 'email' => null,
    'address_line' => '...', 'area' => '...', 'district' => '...', 'customer_note' => null,
    'payment_method' => 'cod',        // cod | bkash | nagad
    'payment_mode' => 'none',         // cod: none. bkash/nagad: manual (also send payment_sender and payment_reference) or gateway
    'coupon_code' => null, 'idempotency_key' => $keyFromTheCheckoutPage, 'customer_id' => null, 'ip' => $req->ip(),
]);
// ['ok' => true, 'order' => {...full view incl. public_token}, 'duplicate' => bool, 'discount_message' => ?string]
// ['ok' => false, 'problems' => [['field' => 'phone'|null, 'line' => 0-based cart line|null, 'message' => 'text safe to show']]]
```
Prices in the input are ignored. Money in answers is a decimal string ("1860.00").

### Hooks (`App\Orders\Hooks`)
- Discount: `Hooks::setDiscountResolver(fn (string $subtotal, string $phone, ?string $code): array => ['amount' => '50.00', 'code' => 'EID', 'message' => null])`. Default: no discount.
- Events: `Hooks::listen('created', fn (array $order) => ...)` and `Hooks::listen('status_changed', fn (array $order, string $from, string $to) => ...)`. A listener that throws is logged and skipped; the order is never undone. Register listeners from your own route or boot file, not from inside the order code.
- Notification status: the order service sets `pending` after commit. The notification task changes it to `sent`, `failed` (with `notification_error`) or `not_needed`.

### Stock and catalog
Orders only touch stock through `StockPort` and the catalog through `CatalogPort` (`app/src/Orders/`). `DbStock` and `DbCatalog` are stand-ins written to task 04's specification. When task 04 is stitched in, make them call task 04's service and keep the interfaces.

### Admin API (all `orders.manage`, answers in the standard envelope)
`GET /admin/orders` (q, status, payment_status, from, to, page, per_page; answer has `items`, `pagination`, `status_counts`), `GET /admin/orders/export` (CSV, same filters), `GET /admin/orders/{id}`, `GET /admin/orders/{id}/slip`, `POST /admin/orders/{id}/status`, `POST /admin/orders/{id}/payment`, `POST /admin/orders/{id}/note`, `PATCH /admin/orders/{id}`. No delete.
Error codes added: `invalid_transition` (409), `status_conflict` (409), `payment_locked` (409), `not_editable` (409), `not_found` (404), plus the usual `validation_failed` (422) with `fields`.

### Tests
`php private/tests/orders_test.php` (service, status flow, CSV, search; SQLite, no server) and `php private/tests/orders_live_test.php` (real front controller on PHP's built-in server with a SQLite file: 401, CSRF 403, staff access, CSV download). Both run the real migration files through a MySQL-to-SQLite translator; they do not prove the SQL is valid MySQL.


### Admin users list (task 15)
`GET /api/v1/admin/users` accepts `q` (searches name and email; `%`, `_` and `!` are taken literally; up to 100 characters), `sort` (`name`, `email`, `last_login`, `created`; default `created`) and `dir` (`asc` or `desc`; default `asc`). An unknown `sort` or `dir` gives 422 `validation_failed` with a `fields` entry. Accounts that never signed in count as the oldest in `last_login`. Ties break on `id`, so paging is stable. Test: `php private/tests/users_list_test.php`.

## Settings registry (task 07)

Every setting the owner can change is one entry in `app/config/settings.php`. The list is the only place to edit.

**Add a setting (3 lines):**
1. Add the key to `fields` in `config/settings.php`: `'my_key' => ['group' => 'shop', 'label' => '...', 'help' => '...', 'type' => 'text', 'default' => '', 'max' => 80]`.
   Types: text, textarea, int, money, bool, choice, email, phone, url, secret, rows. Add `'public' => true` only if the storefront may read it. A secret can never be public.
2. Read it on the server with `SettingsService::make()->typed('my_key')` (a secret: `App::settings()->get('my_key')`, server side only).
3. That is all: validation, saving, the audit entry (keys only), the API and the admin form already work.

**Add a group (5 lines):**
1. Add `'mygroup' => ['label' => 'My group', 'help' => '...', 'permission' => 'payments.settings', 'order' => 60]` to `groups` (name: lower-case letters only; permission: a name from `Auth/permissions.php`).
2. Add its fields (step 1 above) with `'group' => 'mygroup'`.
3. If the group needs its own menu item and page, add its name to `GROUPS_WITH_OWN_PAGE` in `admin-src/src/layouts/settings/index.js` and render `<SettingsForm group={...} />` on that page (see `layouts/chat-links`). Every other group the person may see is a tab on the Settings page.
4. For a secret field the form shows "Saved" and never the value; the API answer has `is_set` only. Send `clear_secrets: [key]` to remove one.
5. Test: add the group to the lists in `tests/settings_test.php` (permission, public/private keys).

**API:** `GET /admin/settings` (groups the person may see), `GET /admin/settings/{group}`, `PUT /admin/settings/{group}` with `{ "values": {...}, "clear_secrets": [...] }` (all or nothing, errors in `fields`), `GET /admin/config`.
**Storefront:** `SettingsService::make()->publicSettings()` returns only public values (never a secret or a private key).
## Coupons and customers (task 06)
- Code in `app/src/Coupons` and `app/src/Customers`; routes in `app/routes/admin_coupons.php` (`coupons.manage`, `customers.view`). Migrations 0600 to 0604.
- `Wiring::register()` (called from the route file) is the ONE place that attaches task 06 to task 05: discount resolver, redemption step, `created` and `status_changed` listeners. `OrderService` knows only `Hooks::redeem()`.
- Rules live in `CouponRules` (`evaluate` = the single check used by orders and `Preview::check`). Redemption and release live in `Redemption`.
- Admin API: `/api/v1/admin/coupons` (list, create, get, PATCH, DELETE, `/activate`, `/deactivate`, `/redemptions`) and `/api/v1/admin/customers` (list, get; view only).
- Tests: `php private/tests/coupons_test.php`, `php private/tests/coupons_live_test.php`.

## Notifications (task 08)

- **Raise an alert:** `App\Notifications\Runner::raise(Events::NEW_ORDER, $orderId)`. It writes the outbox row first, then sends after the response (or at the end of the request). It never throws and never changes the order.
- **Add an event:** add it to `Events::LABELS` and to `events` of `notification_routes` in `config/settings.php`, then raise it where it happens.
- **Add a channel (task 09):** implement `App\Notifications\Channel` (name, label, isReady, send returning `SendResult`, secrets), add its settings group to `config/settings.php`, register it in `Runner::service()`, and add its name to `channels` of `notification_routes`. The engine, retries, outbox and admin log need no change.
- **Retries:** 1 first try + 5 retries after 1, 5, 15, 60, 240 minutes (`NotificationService::MAX_ATTEMPTS = 6`). They also run at the end of some requests (at most once a minute). For a real cron job (recommended) add: `0,10,20,30,40,50 * * * * /usr/bin/php /home/YOURUSER/private/bin/notify-run.php >/dev/null 2>&1`
- **Never** put a token, password or a URL containing one in a message, log or database field; pass error texts through `Redactor::clean()`.

## WhatsApp and Messenger (task 09)

- **WhatsApp** is one channel per owner number: `whatsapp_1` to `whatsapp_3`, grouped under the route name `whatsapp` (`NotificationService` `$groups`). Each number has its own outbox row and retries, so a failing number never repeats the message to the other. A slot with no number gets no row.
- **Messenger** is the single channel `messenger`. It sends only inside Meta's 24-hour window (see `MessengerChannel`); a closed window is not retried on a timer, the owner presses "Retry notification".
- **Meta calls** use `JsonTransport` (Bearer header, JSON body). The Graph API version is the constant `Meta::GRAPH_VERSION`, nothing else hard-codes a version or host.
- `Message` now carries `event` and `orderId`. The WhatsApp template reads the order from them (`WhatsAppTemplate::values`).
- **Phone numbers** are stored in international digits by the `phones` setting type (`PhoneNumber::normalize`).
- **Webhook** `/api/v1/webhooks/messenger` is public and unsigned requests get 403. Only `MessengerWebhook` and `MessengerController::webhook*` touch it. It stores page-scoped IDs only (`messenger_contacts`, newest 20).
- No token, secret, verify token or signature may be logged or stored outside the encrypted settings. `Redactor` hides `EAA...` tokens and `Bearer` values as a second line of defence.

## Appearance (task 12)

- **Style packs** are JSON files in `app/config/style_packs/` (id = file name, name, description, `reference_note`, tokens). Add a look = add a file; it is validated at load and skipped (and logged) if wrong. Legal values and the allowed fonts are in `app/config/appearance.php`.
- **Fonts** are self-hosted in `public_html/assets/fonts/` (latin woff2 + licence text). To add one: put the file there, add one line to `config/appearance.php`.
- **Read for the storefront:** `App\Appearance\Appearance::make()->storefront()` (tokens, `css_url` with `?v=`, `preload`, `variants`, `file_ready`) and `->publicData()` (menus as trees, announcement, social links, footer text). If `file_ready` is false, keep built-in safe defaults.
- **Save:** the look and the announcement, social and footer settings are the registry group `appearance` (`appearance.manage`). `PUT /admin/settings/appearance` hands over to `AppearanceController::saveSettings`, which checks contrast, writes the settings and `public_html/assets/theme.css` together (atomic; a failed file write rolls the settings back).
- **Never** put owner text into CSS yourself. `Theme::vars()` is the only source of CSS values; it uses fixed lists and checked `#rrggbb`.
- **Menus:** table `menu_items` (migration 1200). Validate with `MenuValidator::check`, save with `Menus::save`, read with `Menus::tree`. Page targets resolve through `Menus::setPageResolver(fn(string $slug): bool)` once pages exist.
- New setting types: `color` (`#rrggbb` or empty) and `link` (`/path` or `https://`).
- Tests: `php private/tests/appearance_test.php`.

## Dashboard (task 13)

`GET /api/v1/admin/dashboard?range=today|7d|30d` (default `today`; anything else is 422 with a `range` field). Through `Guard::route`, permission `dashboard.view` (owner and staff). Code in `app/src/Dashboard` (`Dashboard`, `Range`, `Checklist`), route in `app/routes/admin_dashboard.php`, migrations 1300 and 1301 (indexes only, no tables). Tests: `php private/tests/dashboard_test.php`, `dashboard_live_test.php`, `dashboard_perf.php`.

**Definitions. The tests enforce every one of them.**
- **Days use the shop time zone.** Setting `shop_timezone` (default `Asia/Dhaka`; an invalid value falls back to the default). A day runs from local midnight to the next local midnight and is converted to UTC for the queries. "Today" is the shop's today. A range is half open: `created_at >= start AND created_at < end`.
- **Ranges.** `today` = the shop's today. `7d` = today and the 6 days before. `30d` = today and the 29 days before. The **previous period** has the same number of days and ends where this one starts (`today`: yesterday, the whole day).
- **Sales** are orders whose status is not `cancelled`. **Revenue** is the sum of their `total`. The UI says "Sales", never "Income" or "Profit". **Average order** = revenue / sales, rounded half up to 0.01; `0.00` with no sales.
- **Collected** is the sum of `total` of sales (not cancelled) whose payment status is `paid`. It is shown separately from revenue.
- **Change** against the previous period for orders and revenue: `{percent, trend}`. `percent` is a string with one decimal worked out with whole numbers (half rounds away from zero), `trend` is `up`, `down`, `same` or `new`. `new` (percent null) only when the earlier period was zero and this one is not; zero against zero is `same` / `0.0`.
- **New customers** = rows of `customers` created in the range.
- **Needs attention** (right now, not limited to the range): orders in `new`; orders with payment status `pending_verification`; orders with notification status `failed`; products that track stock and are low (`0 < stock <= threshold`); products that track stock and are out (`stock <= 0`). Order counts include every order with that value, cancelled or not, so each count equals the list its link opens. Stock uses `Pricing::sqlStockTotal` (variants added up), the same rule as the Products screen filters `stock=low` and `stock=out`, so the counts equal that list. Items carry `href` (an address inside the admin) or `null` when the person may not open that page.
- **Sales chart**: per hour for `today`, per day otherwise; every bucket is present (zero orders and `0.00` revenue when empty). A day with a clock change has 23 or 25 hourly buckets.
- **Top products**: five best sellers by units, grouped by product (variants together), names from the order items, cancelled orders excluded. An item whose product no longer exists is grouped by its saved name.
- **Low stock**: `Products::lowStock(1, 5)` (products or active variants at or below the threshold, closest to zero first; includes zero).
- **Recent orders**: the 8 newest by id whatever the range. Only: id, number, customer name, total, statuses, time. **Never a phone number, address or email.**
- **Getting started**: `complete`, `done`, `total` and items `{key, done, href}`. Items: shop name set; delivery (default charge above 0, or at least one area, or "free over" set; free delivery everywhere = add one area with charge 0); a published product; a photo on a product; a payment method (cash on delivery is built in and counts as on until on/off settings `cod_enabled`, `bkash_enabled`, `nagad_enabled` exist, then one must be `1`); an alert channel enabled (`telegram_enabled`, `smtp_enabled`, `wa_enabled`, `fb_enabled`); a chat link; a logo; `shop_email` (the "owner email"). The answer has keys and addresses only; the words are in the admin `strings.js`.
- Money is a string with two decimals. Times are ISO UTC. The answer has no English sentences.

**Queries.** About a dozen reads per answer, each bounded by the range, an index or a LIMIT: status and sums in one `GROUP BY`; the previous period; new customers; the chart in one `GROUP BY` on "number of bucket boundaries at or before the order time"; top products starting from the orders in the range (so only their items are read); three index-only counts for attention; one for the stock counts; the low-stock list (3 reads); the newest 8; one for the checklist's two facts; one for all settings. No cache (every answer is fresh).

**Orders list filter added for the dashboard link:** `GET /admin/orders?notification_status=not_needed|pending|sent|failed`.

## Nagad (task 11)
- Nagad sits beside bKash in `src/Payments/`: `Nagad/Api.php` (all protocol constants, each marked UNVERIFIED), `Nagad/Keys.php` (OpenSSL: parse, encrypt, sign), `Nagad/Transport.php` + `CurlTransport.php`. Order paid only in `PaymentService::finalize`, from Nagad's own verify answer. There is no Nagad refund on purpose.
- Settings: group `payments`, keys `nagad_*`. A registry field with `'pem' => 'private'|'public'` is checked as an RSA key when saved (`FieldValidator::pem`) and stored as clean PEM; the private one is a secret.
- Tests: `php private/tests/nagad_test.php` (a fake Nagad with its own generated keys). No migration was needed.
