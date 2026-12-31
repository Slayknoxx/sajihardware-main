Dukani POS

Dukani POS is a local web-based point-of-sale system for shops. It uses PHP, HTML, CSS, JavaScript, SQLite, and a small optional Python backup helper. Each shop sets its own company name, logo and contact details in **Settings** after installation.

> **License — Commercial Use Only:** Dukani POS is proprietary software licensed
> strictly for commercial and business purposes under a paid commercial licence.
> No open-source rights are granted; personal, non-commercial, resale, and
> redistribution use are prohibited. See [LICENSE](LICENSE) and
> [TERMS_AND_CONDITIONS.md](TERMS_AND_CONDITIONS.md).

> **Selling it:** the one-page sales site (pricing, checkout and reviews) lives
> in `site/`. See `site/README.md` to deploy it on its own domain and connect
> Paystack, Flutterwave or manual M-Pesa. It is excluded from the POS installer.

<img width="1920" height="1080" alt="Screenshot 2026-11-14 233050" src="https://github.com/user-attachments/assets/123565fc-b754-4393-9dc7-46da34cb8742" />
<img width="1920" height="1080" alt="Screenshot 2026-11-14 233003" src="https://github.com/user-attachments/assets/36d8a3e5-f98d-45ee-80b3-d5444244c8bd" />
<img width="1920" height="1080" alt="Screenshot 2026-11-14 232736" src="https://github.com/user-attachments/assets/79ac91a7-f877-4cee-8977-ae6b61c63c83" />



## Features Included

- Responsive touchscreen-friendly sales screen.
- White-label branding: company name, logo, contact details, receipt footer, and
  brand colour are configurable and applied to the app shell and printed receipts.
- Sales-site admin licence key manager: generate random alphanumeric + symbol
  keys per tier, check status, activate/revoke/restore/delete, filter and export.
  Generated keys are Ed25519-signed and activate the POS app offline; run
  `run-site-admin.bat` to launch the local admin site.
- First-run setup wizard for the business profile, first branch, and an optional
  license key.
- Offline licensing: a 14-day trial with a 7-day grace period after expiry,
  Ed25519-signed license keys (perpetual one-time install or time-limited), a
  Settings license panel, and an unlicensed state banner. Invalid, revoked,
  expired, wrong-machine, and clock-tampered states are blocked while the
  license and backup screens stay reachable.
- CSV import for products, customers, and suppliers with preview, duplicate
  handling, and all-or-nothing commits.
- Product catalog with SKU (new products default to the next sequential code: `sku-0000001`, `sku-0000002`, ...), barcode, product image, barcode image, category dropdown, branch, warehouse, buying price, selling price, stock, and reorder level.
- Image pickers with upload and preview for product photos, barcode images, and branding logos (JPG, PNG, WebP, or GIF, up to 2 MB).
- Barcode scanner support through the search box. Most USB scanners work like a keyboard, so click the search field and scan.
- Cart, discount, cash/M-Pesa/card/cheque/credit/mixed payment methods, VAT-inclusive totals, sale hold, proforma print, checkout, stock deduction, and receipt printing.
- Branded receipts using the configured company profile and logo (default
  `public/assets/dukani-logo.png`).
- Admin, Manager, and Employee login roles, with a forced password-change screen for the default admin password and for new/reset temporary passwords.
- Admin user creation, employee records, branches, customers, suppliers, expenses, reports, sync queue, audit logs, and backups. Backup restore is staged with automatic rollback and preserves the active license, setup/branding, security settings, and restoring admin session.
- Business analytics with selectable periods, comparisons, revenue trends, top products and cashiers, payment mix, inventory, expenses, sales mix, customers, and eTIMS compliance.
- VAT Return card with taxable sales, output VAT, input VAT from purchases and stock expenses, VAT payable or credit, the 20th-of-next-month filing date, and CSV export for Admins and Managers.
- Collapsible sidebar that remembers its state and switches to an icon rail on narrow or split windows.
- Restocking from the Products page, with an optional buying-price update and a visible stock movement ledger.
- Purchase orders with per-line unit costs, partial receiving, automatic PARTIAL/RECEIVED status, optional buying-price updates on delivery, and automatic supplier-credit posting (skippable with *Paid upfront*) plus a supplier payments form that reduces the balance and logs a cash expense.
- Returns recorded against a receipt line with quantity caps, automatic restocking, and a recent-returns table.
- Credit sales on a saved customer balance, customer payments with oldest-first settlement, receivables ageing on Analytics and Cash Flow, and supplier credit from purchase-order receiving with a supplier payments form.
- Cash shift reconciliation: opening float, expected cash from the cashier's cash sales plus cash income minus cash expenses, declared cash, and variance, with shift history on Cash Flow.
- Editing an existing product's selling price, buying price, VAT rate, category, supplier, and reorder level without changing stock; completed sales keep their original price snapshots.
- Admin-only full-field editing on the Admin page: every product column (SKU, barcode, images, warehouse, stock quantity, supplied quantity, prices, VAT, supplier) and every customer and supplier column (name, phone, email, KRA PIN, credit/owed balance), with changes written to the audit log and stock adjustments recorded as movements.
- Per-line cost snapshots at checkout so historical gross profit stays stable when buying prices change, plus per-branch sales analytics.
- Employee accounts are limited to Sales, the product catalogue, Quotations, and Settings — no Dashboard, Customers & Suppliers, or product-entry form.
- SQLite database stored locally in `data/dukani_pos.sqlite3`, with WAL mode for better safety and concurrency.
- Atomic checkout transaction so stock and sale records are not partially saved.


## License

Dukani POS is **proprietary commercial software — commercial use only**.

- [LICENSE](LICENSE) — proprietary copyright and commercial-use-only notice.
- [TERMS_AND_CONDITIONS.md](TERMS_AND_CONDITIONS.md) — full licence terms and conditions.

No open-source licence is granted. Use is permitted only for commercial business
purposes under a paid licence. Copying, reselling, sublicensing, redistributing,
or non-commercial use is prohibited. For licensing enquiries, email
kimtaihassan131@gmail.com.

## Documentation

- [USER_MANUAL.md](USER_MANUAL.md) — installation, setup, daily use, admin, backups, and the sales site.
- [TERMS_AND_CONDITIONS.md](TERMS_AND_CONDITIONS.md) — commercial-use-only licence terms.
- [LICENSE](LICENSE) — proprietary licence notice.
- [DEPLOYMENT_GUIDE.md](DEPLOYMENT_GUIDE.md) — offline and online deployment.
- [PHASES.MD](PHASES.MD) — phase-by-phase record of delivered work.

## First Admin Login

```text
Username: admin
Password: admin123
```

The default password is temporary: on the first sign-in the app requires you to
choose your own password (at least 10 characters) before any other action is
available. Existing installations still using `admin123` are flagged
automatically, and newly created accounts and admin/CLI password resets must also
choose a new password on next sign-in. To set or recover a password from the
machine that stores the database, run:

```powershell
php -c .\php-runtime.ini tools\reset_password.php --user=admin
```

It generates and prints a strong temporary password once. Portable builds include
this reset utility.

## Offline Licensing

New installations start with a 14-day local trial. When no paid license is
stored, the app stays usable during the trial and then shows an activation
banner; regular actions return `402 LICENSE_REQUIRED` until an admin activates a
valid key. **Settings -> License** (and the first-run setup wizard) accept the
license key. Invalid keys, revoked keys, keys bound to another machine, and an
expired trial or license are rejected. While unlicensed, the license panel,
setup, and backup/restore actions remain reachable so an installation can be
recovered.

License keys are signed offline with Ed25519. Only the public key is embedded
in `config.php` (`LICENSE_PUBLIC_KEY`); the private key stays in
`tools/keys/private.key` and must never be committed, copied to a customer
machine, or included in a package. A one-time install uses a perpetual key
(omit `--days`); time-limited keys honour `LICENSE_GRACE_DAYS` after expiry.
Sales-site keys generated from `site/admin.php` (random tier keys signed with
the same private key) are accepted by the same offline verifier.

```powershell
# Run once on the build machine when no key pair exists yet (do not ship the private key)
php -c .\php-runtime.ini tools\make_license.php keygen

# Issue a perpetual one-time install key, or add --days=365 for a time-limited key
php -c .\php-runtime.ini tools\make_license.php issue --customer="Shop Name" --plan=standard
php -c .\php-runtime.ini tools\make_license.php issue --customer="Shop Name" --plan=standard --days=365 --machine=<Machine ID from Settings>
```

The **Machine ID** shown in **Settings -> License** can be used with `--machine`
to bind a key to one computer. Optional hybrid check-in is disabled unless
`LICENSE_SERVER_URL` is set; leaving it blank keeps licensing fully offline.
When check-in is configured, activating a key immediately calls the site's
`/license/checkin` endpoint so the sales-site admin marks it `active`
(`run-pos.bat` defaults local runs to `http://127.0.0.1:8020` unless `.env`
sets `LICENSE_SERVER_URL`). A clock-rollback guard persists
`license_clock_tampered` and is cleared by activating a valid key.

## Run Locally

Install PHP for Windows from `https://windows.php.net/download/` or install XAMPP, Laragon, or WampServer.

From PowerShell:

```powershell
cd "C:\xamppnew3\htdocs\dukani-pos"
php -c .\php-runtime.ini -S 127.0.0.1:8000 router.php
```

Open:

```text
http://localhost:8000
```

## Printer And Barcode Scanner

- Receipt printer: use the browser print dialog after checkout. Set your receipt printer as the default printer or choose it in the print dialog.
- Barcode scanner: plug in a USB barcode scanner, focus the POS search field, then scan. Keyboard-wedge scanners work without extra drivers.
- For direct silent printing, you can later add a local printer bridge such as RawBT, QZ Tray, or a Windows service. Browser security normally prevents silent printing without a helper.

## Backups

From the Reports & Backups screen, click **Create backup**.

Optional Python backup:

```powershell
cd "C:\xamppnew3\htdocs\dukani-pos"
python scripts\backup.py
```

Backups are saved in:

```text
data\backups
```

## Build As A Local App

Option 1: run it as a browser app with PHP built-in server. Use `run-pos.bat` or the router command above so the app shell and JSON API are reachable.

Option 2: install XAMPP/Laragon and put this folder in the local web root.

Option 3: wrap it as a Windows desktop app with NativePHP, Electron, or WebView2. The simplest packaging path is:

1. Install PHP locally.
2. Create a shortcut or `.bat` file that runs `php -c .\php-runtime.ini -S 127.0.0.1:8000 router.php`.
3. Open `http://127.0.0.1:8000` in Edge/Chrome app mode.

Example `run-pos.bat`:

```bat
cd /d "C:\xamppnew3\htdocs\dukani-pos"
php -c "%~dp0php-runtime.ini" -S 127.0.0.1:8000 "%~dp0router.php"
```

## Project Structure

```text
dukani_hardware_pos_web/
  api.php                  JSON API for login, sales, products, reports, backups
  api/
    VsculEtims.php         KRA eTIMS / VSCU helper
    migrations/
      001_add_etims_fields.sql
  config.php               Company details, integration placeholders
  lib.php                  SQLite connection, schema, auth helpers, backups
  router.php               Router for the built-in server with traversal guard
  lib/
    analytics.php         Business analytics periods, KPIs, and reports
    exports.php           Current-data CSV exports
    import.php            CSV templates, parsing, validation/preview, commit
    license.php           License states, clock guard, activation, check-in
    cashflow.php           Cash-flow ledger and admin entry editing
    people.php             Customer and supplier record editing
    products.php           Existing product price and detail editing
    quotations.php         Quotation line and customer detail editing
    security.php           CSRF, security headers, origin checks, throttling
    staff.php              Employee and branch record editing
    stock.php              Restocking and stock movement history
  tests/                   Phase 1–5 regression suites and helpers
  tools/
    make_license.php       Issues signed offline license keys
    reset_password.php     Break-glass CLI password recovery
    phase1_snapshot.php    Backup/integrity snapshot helper
  packaging/
    build-installer.ps1    Installer builder: launcher, signing, checksums
    build-portable.ps1     Portable ZIP builder (optional bundled PHP)
    dukani-pos.iss           Inno Setup 6 script for the Windows installer
    make-icon.ps1          Builds dukani-pos.ico from the logo
    sign-file.ps1          Authenticode signing helper
    sign-tool.cmd          Inno Setup SignTool wrapper
    launcher/
      DukaniPosLauncher.cs   dukani-pos.exe source (starts server, opens browser)
  .env.example             Environment template (no secrets)
  PHASES.MD                Phase-by-phase completed-work reference
  data/
    dukani_pos.sqlite3       Local secure database file created on first run
    backups/               Manual and Python backups
  public/
    index.php              Web app shell
    assets/
      app.js               POS frontend logic
      styles.css           Responsive/touch CSS
      dukani-logo.png        Company logo for app and receipts
    uploads/               Future product image storage
  scripts/
    backup.py              Optional Python backup helper
```

## M-Pesa Payments

M-Pesa is recorded as a direct payment method at checkout, alongside Card and
Cheque. Confirm the customer's payment on your phone, select
M-Pesa in the POS, and complete the sale. The sale is saved as fully paid in the
local SQLite database without calling an external payment gateway, so it works
offline and needs no external gateway, MySQL database, or callback endpoint.
