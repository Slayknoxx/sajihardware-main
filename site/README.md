# Dukani POS — sales site

A self-contained one-page storefront for selling Dukani POS:

- Landing page with features, product tour, pricing, payments, reviews and FAQ.
- Checkout that creates an order and starts a real payment (Paystack, Flutterwave
  or manual M-Pesa), then issues a licence key and a signed download link.
- Moderated customer reviews with a rating summary.
- A small owner dashboard for orders, review moderation and licence key
  management (generate keys per tier, check status, filter, activate, revoke,
  restore, delete, CSV export).

No framework, no build step, no external services beyond the payment gateway and
PHP's cURL/SQLite extensions. The whole site is a handful of PHP files.

```
site/
├─ index.php        one-page storefront
├─ api.php          JSON API (checkout, payment status, reviews)
├─ callback.php     gateway return URL
├─ webhook.php      gateway server-to-server webhooks
├─ download.php     streams the installer to paid orders only
├─ admin.php        orders + review moderation (token protected)
├─ legal.php        licence terms, refunds and privacy pages
├─ sitemap.php      XML sitemap (also served as /sitemap.xml)
├─ robots.txt       crawler rules (admin, data and API disallowed)
├─ lib.php          helpers: SQLite, orders, licences, gateways
├─ config.php       brand, plans, prices, gateway keys
├─ assets/          CSS, JS, screenshots, logo
├─ data/            SQLite database + logs (created at runtime, gitignored)
└─ .env.example     copy to .env and fill in
```

## 1. Preview locally

From the repository root:

```powershell
$env:PHP_INI_SCAN_DIR=""
php -c .\php-runtime.ini -S 127.0.0.1:8000 -t site site\router.php
```

Open <http://127.0.0.1:8000>. The site starts in `demo` payment mode, so the
checkout completes instantly and shows a licence key — perfect for checking the
whole flow. Demo checkout is allowed only through PHP's built-in development
server for loopback clients; on other servers it is blocked unless you set
`ALLOW_DEMO=true`. To enable the local admin
dashboard, create `site/.env` and set `ADMIN_TOKEN` and `SITE_SECRET` to separate
random values of at least 32 characters, then sign in at
<http://127.0.0.1:8000/admin.php> using the token.

## 2. Put it on its own domain

You need two things: a domain and PHP hosting with HTTPS. Any cPanel host, small
VPS or the existing POS server will do. PHP 8.1+ with `pdo_sqlite`, `curl` and
`mbstring` is enough.

1. **Register the domain** (for example `dukanipos.co.ke` at a Kenyan registrar, or
   any `.com`). At build time no DNS record existed for `dukanipos.co.ke`, so the
   name is only a placeholder — check availability and register the one you
   want. Point its nameservers at your host, or add an `A` record to the server
   IP. DNS can take up to a few hours to propagate.
2. **Upload this folder** so `index.php` is the web root of the domain
   (`public_html/` on cPanel). Nothing outside `site/` needs to be uploaded.
3. **Create `site/.env`** from `.env.example` and set at least:

   ```
   SITE_URL=https://dukanipos.co.ke
   SITE_DOMAIN=dukanipos.co.ke
   ADMIN_TOKEN=<random token, at least 32 characters>
   SITE_SECRET=<separate random secret, at least 32 characters>
   PAYMENT_MODE=paystack
   PAYSTACK_SECRET_KEY=sk_live_...
   ```

4. **Enable HTTPS.** Use the host's free Let's Encrypt certificate (AutoSSL on
   cPanel) and force HTTPS. Payment webhooks and the M-Pesa/card redirect will
   not work reliably on plain HTTP.
5. **Permissions.** The web server user must be able to write to `site/data/`.
   On cPanel that is usually automatic; otherwise `chmod 775 site/data`. The
   `.htaccess` files block public access to the database and `.env`.
6. **Remove the demo warning.** `PAYMENT_MODE=demo` gives every visitor a free
   licence. Set it to a real gateway before you announce the site.

### Domain checklist

- [ ] `https://<domain>/` loads the storefront over HTTPS.
- [ ] `https://<domain>/admin.php` asks for a token (never link it publicly).
- [ ] `https://<domain>/data/site.sqlite3` returns 404/403.
- [ ] `https://<domain>/.env` returns 404/403.
- [ ] A real test purchase (gateway test keys) produces a paid order and key.

### Nginx (if not using Apache)

`.htaccess` does nothing on Nginx, so add the equivalent:

```nginx
root /var/www/dukanipos;
index index.php;

location ^~ /data/ { deny all; }
location ~ ^/(config|lib|router)\.php$ { deny all; }
location ~ /\.(env|git) { deny all; }
location = /license/checkin { rewrite ^ /api.php?action=license_checkin last; }

location ~ \.php$ {
    include fastcgi_params;
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
}

location /assets/ { expires 7d; }
```

## 3. Payments

Everything is controlled by `PAYMENT_MODE` in `site/.env`.

| Mode | What happens | Use when |
| --- | --- | --- |
| `demo` | Order marked paid instantly, licence issued | Previewing on localhost |
| `paystack` | Buyer goes to Paystack hosted checkout (card + M-Pesa) | Recommended for Kenya |
| `flutterwave` | Buyer goes to Flutterwave hosted checkout | Alternative gateway |
| `manual` | Shows your M-Pesa Paybill/Till and reference; you mark the order paid in admin | No gateway yet |

Demo checkout is refused on a live domain unless `ALLOW_DEMO=true`, so an
unconfigured deployment cannot accidentally hand out free licences.

### Paystack

1. Create a Paystack account and complete business verification (KES supported).
2. Copy the **secret key** into `PAYSTACK_SECRET_KEY`.
3. In the Paystack dashboard, set the **Webhook URL** to
   `https://<domain>/webhook.php`.
4. Leave the callback as `https://<domain>/callback.php` (the site sends it on
   every transaction).

Amounts are sent in minor units (cents) and verified server-to-server after the
redirect and again on the webhook. An order is only marked paid when the
gateway reports `success`, the amount is at least the plan price and the
currency matches.

### Flutterwave

1. Copy the secret key to `FLW_SECRET_KEY` and set a random string as the
   dashboard **secret hash** (`FLW_SECRET_HASH`).
2. Set the webhook URL to `https://<domain>/webhook.php`.

### Manual M-Pesa

Set `PAYMENT_MODE=manual` and fill in `MPESA_PAYBILL`, `MPESA_ACCOUNT` and
optionally `MPESA_TILL`. The buyer sees the payment details and your WhatsApp
link. When the money lands, open `admin.php`, find the order and press **Mark
paid** — the licence key, email and download link are generated at that moment.

### Installer hosting

The download button is only enabled for paid orders and uses a signed,
per-order token. Point `DOWNLOAD_FILE` at the real installer and keep it
**outside** the web root:

```
DOWNLOAD_FILE=/home/you/releases/Dukani-POS-1.4.1.1-setup.exe
```

If the file is missing, buyers still see their licence key and a friendly
message asking them to contact you. Build the installer with
`packaging\build-installer.ps1` (see the main README).

## 4. Reviews

The form on the page writes to SQLite with a honeypot-free, rate-limited
endpoint (3 per IP per day by default). With
`REVIEWS_REQUIRE_APPROVAL=true` every review waits in **admin.php → Reviews**
until you approve or reject it. Approval updates the star summary immediately.

## 5. Admin

Open `https://<domain>/admin.php` and enter the `ADMIN_TOKEN` in the sign-in
form. Do not put the token in a URL, where it could be recorded in browser
history, server logs, or referrer headers.

- Paid revenue, paid orders, pending orders and the review queue.
- **Licence keys**: generate keys per tier (Starter, Business, Enterprise),
  single or in batches up to 50, optionally assigned to a customer/business/email,
  check a full key's status, filter/search keys, mark active/revoke/restore/delete,
  and download the filtered list as CSV.
- Keys are random strings using letters, digits and symbols, e.g.
  `DKP-BIZ-AB3#KM-....<signature>` (four six-character groups with mixed
  character types, followed by an Ed25519 signature so the POS app can verify
  them offline).
- Run `..\run-site-admin.bat` from the project root to start the local site on
  port 8020, create `site/.env` on first run, copy the admin token to the
  clipboard and open `admin.php`.
- **Mark paid** confirms a manual M-Pesa payment and issues a licence key, which
  is also registered in the licence key manager as `issued`.
- Resend the licence email (only actually sends when `MAIL_ENABLED=true`).
- Approve / reject / delete reviews.
- CSV exports for orders, licence keys and reviews.

Treat the URL as a password. Better: bookmark it after signing in — the session
keeps you logged in. Do not link it from the public page.

## 6. Email (optional)

Set `MAIL_ENABLED=true` and `MAIL_FROM` once the domain has SPF/DKIM records.
The licence email contains the key and the signed download link. If email is
off, the success screen still shows everything and the buyer can download
immediately.

## 7. Legal pages and SEO

- `legal.php?doc=terms`, `legal.php?doc=refunds` and `legal.php?doc=privacy`
  hold the licence terms, refund policy and privacy policy. Payment providers
  usually check for these before approving a live account. Edit the copy in
  `legal.php` — it is plain-language, and does not replace advice from a lawyer.
- `robots.txt` keeps crawlers out of `admin.php`, `data/` and the API.
- `sitemap.php` (also reachable as `/sitemap.xml`) lists the storefront and the
  legal pages. Submit `https://<domain>/sitemap.xml` in Google Search Console
  after the domain is live.

## 8. Licensing status (read this before selling)

The site issues random licence keys like
`DKP-BIZ-AB3#KM-...<signature>` (four six-character groups mixing letters,
digits and symbols) and stores them in the `license_keys` table. Each key is
signed with the Ed25519 private key (`tools/keys/private.key` by default, or
`LICENSE_PRIVATE_KEY_FILE`) using the same domain separator as the POS app, so
the POS offline activation screen accepts it directly and maps the tier prefix
to Starter, Business or Enterprise. Paid orders automatically register their
key as `issued`; admins can also generate keys per tier from
**Admin -> Licence keys**. Statuses are `unused`, `issued`, `active`, `revoked`
(and `expired` is reserved for future time-limited keys).

Keep the private key secret and outside the public web root; only the matching
public key is embedded in the POS `config.php`. On an existing database, old
unsigned `DKP-...` keys are signed in place automatically the next time the
site opens while the private key is available.

The POS app checks in to `/license/checkin` on activation (and periodically
while signed in) when `LICENSE_SERVER_URL` points at this site. A matching
`unused` or `issued` key becomes `active` automatically, and the open admin
dashboard refreshes itself when a key status changes. Revoked keys are returned
as revoked on the next check-in and are not reactivated by check-ins.
`run-pos.bat` defaults local POS runs to `http://127.0.0.1:8020` unless
`LICENSE_SERVER_URL` is set in `.env`; leaving it blank keeps POS fully offline.

## 9. Customising

- **Prices and plan copy** — `site/config.php` (`plans`, `addons`). Prices are
  integer cents: `1950000` = KES 19,500.
- **Contact details** — `.env` (`SALES_EMAIL`, `SALES_PHONE`, `SALES_WHATSAPP`).
- **Screenshots** — replace `site/assets/img/shot-sales.png`,
  `shot-dashboard.png`, `shot-reports.png` (keep the same names). The shipped
  screenshots still show the original shop's app skin.
- **Logo** — `site/assets/img/logo.png` is a placeholder monogram. Replace it with
  a square logo (512×512 or larger) and keep the filename.
- **Colours and type** — `site/assets/site.css`, variables at the top.
- **FAQs and features** — the `$faqs`, `$features` and `$steps` arrays in
  `site/index.php`.
- **SEO / social preview** — meta tags in `site/index.php`; the JSON-LD product
  schema is generated from the plans automatically.

## 10. Testing

```powershell
php -c .\php-runtime.ini site\tests\site_smoke.php
```

The smoke test runs against a temporary SQLite file and covers order creation,
licence formatting, signed access/download tokens, manual instructions, review
moderation and the rating summary. It never touches `site/data/site.sqlite3`.

Manual flow to check after any change:

1. Choose a plan → fill the form → pay (demo or gateway test keys).
2. Confirm the success screen shows the licence key and the download button.
3. Open `admin.php`, confirm the order is `paid` and appears in the CSV.
4. Submit a review, approve it in admin, refresh the page and see it live.
5. Try `/data/site.sqlite3` and `/.env` — both must be blocked in production.

## 11. Security notes

- CSRF tokens on checkout and reviews; all output escaped.
- Amounts are always recalculated from `config.php`, never trusted from the
  browser.
- Payment success is confirmed with the gateway API, not the query string.
- Webhooks verify the Paystack signature / Flutterwave hash.
- Download links are HMAC-signed per order and only work when the order is paid.
  Changing `SITE_SECRET` later invalidates links that were already emailed.
- Review and checkout endpoints are rate-limited per IP.
- Admin token comparison is constant-time and the session id is regenerated on
  login. The dashboard refuses the documented default and tokens shorter than
  32 characters; token authentication is POST-only.

Before launch, configure independent random `ADMIN_TOKEN` and `SITE_SECRET`
values of at least 32 characters, switch off `demo`, enable HTTPS and confirm
the database is not web-readable.
