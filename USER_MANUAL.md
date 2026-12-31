# Dukani POS — User Manual

**Version:** 1.4.1.1
**Last updated:** December 2026

Dukani POS is a local, web-based point-of-sale system for retail shops and
supermarkets. It runs on PHP with a local SQLite database, so it works offline
and keeps all sales, stock and customer data on your own computer.

This manual covers installation, first-time setup, daily use, administration,
backups, and the companion sales website in `site/`.

> **Licence notice:** Dukani POS is licensed for **commercial use only**. See
> [`TERMS_AND_CONDITIONS.md`](TERMS_AND_CONDITIONS.md) before installing or using it.

---

## Table of Contents

1. [What You Need](#1-what-you-need)
2. [Installation](#2-installation)
3. [First Login and Setup Wizard](#3-first-login-and-setup-wizard)
4. [Roles and Permissions](#4-roles-and-permissions)
5. [Daily Use — Sales](#5-daily-use--sales)
6. [Products and Stock](#6-products-and-stock)
7. [Customers and Suppliers](#7-customers-and-suppliers)
8. [Quotations](#8-quotations)
9. [Analytics](#9-analytics)
10. [Cash Flow](#10-cash-flow)
11. [Stock Analytics](#11-stock-analytics)
12. [Admin Page](#12-admin-page)
13. [Reports and Backups](#13-reports-and-backups)
14. [Settings](#14-settings)
15. [Printer and Barcode Scanner](#15-printer-and-barcode-scanner)
16. [Command-Line Tools and Recovery](#16-command-line-tools-and-recovery)
17. [KRA eTIMS / VSCU Integration](#17-kra-etims--vscu-integration)
18. [Sales Website (`site/`)](#18-sales-website-site)
19. [Building an Installer or Portable ZIP](#19-building-an-installer-or-portable-zip)
20. [Security Checklist](#20-security-checklist)
21. [Troubleshooting](#21-troubleshooting)

---

## 1. What You Need

| Item | Requirement |
| --- | --- |
| Operating system | Windows 10/11 (installer/portable), or Linux VPS for hosted use |
| PHP | PHP 8.2+ (project is tested on PHP 8.5) |
| PHP extensions | `pdo_sqlite`, `sqlite3`, `openssl`, `curl`, `mbstring`, `sodium`, `gd`, `fileinfo`, `zip` |
| Database | SQLite (bundled with PHP; no separate database server needed) |
| Browser | Current Edge, Chrome, or Firefox |
| Hardware (optional) | USB barcode scanner (keyboard-wedge), receipt printer |
| Internet | Optional. Only needed for KRA eTIMS submission or online hosting |

The app stores its data in:

- `data/dukani_pos.sqlite3` — the live database
- `data/backups/` — manual and automatic backups
- `data/logs/app.log` — application logs
- `public/uploads/` - uploaded product images, barcode images, and branding logos

---

## 2. Installation

Choose **one** of the installation methods below.

### 2.1 Windows Installer (recommended for a single shop PC)

1. Run `Dukani-POS-<version>-setup.exe`.
2. Follow the installer prompts. The app is installed to
   `C:\Program Files\Dukani-POS` (per-machine).
3. Start **Dukani POS** from the Start Menu or desktop shortcut.
   The launcher (`dukani-pos.exe`):
   - starts the bundled PHP server on the first free port from **8000-8010**,
   - waits until the app answers,
   - opens the app in your default browser,
   - keeps the server running while the POS page is open, and stops it when the
     POS tab/window is closed so the port is released.
4. To stop the server immediately, run `dukani-pos.exe --stop` (also available
   as **Stop Dukani POS Server** in the Start Menu). Closing the POS browser
   window stops it automatically; if the browser is killed without closing
   cleanly, the launcher releases the port within about two minutes.
5. Database and backups live in the install folder under `data\`. Upgrades keep
   your existing database. The uninstaller asks before deleting it.

> Windows may show **"Unknown publisher"** until a purchased OV/EV code-signing
> certificate is used at build time. The self-signed development certificate is
> only for testing.

### 2.2 Portable ZIP (no installer)

1. Extract `Dukani-POS-<version>.zip` (or the `-with-php` bundle) to a folder you
   can write to, for example `C:\DukaniPOS`.
2. If you used the bundled-PHP build, run `dukani-pos.exe`. Otherwise double-click
   `run-pos.bat`, or run the command in section 2.3.
3. The browser opens at `http://127.0.0.1:8000`.

### 2.3 Local Development / Manual Start with PHP

From the project root in PowerShell:

```powershell
$env:PHP_INI_SCAN_DIR=""
php -c .\php-runtime.ini -S 127.0.0.1:8000 router.php
```

Open <http://127.0.0.1:8000>.

Notes:

- Always use the root `router.php`, not `public/index.php` directly. The router
  serves the UI, the JSON API, and static assets under `public/`, and blocks
  path-traversal and internal files.
- `run-pos.bat` finds a PHP build with working SQLite (PATH, XAMPP, Laragon, or
  WAMP), writes `php-runtime.ini`, starts the server on port 8000, and opens the
  browser.
- On XAMPP you can also use
  `C:\xampp\php\php.exe -c .\php-runtime.ini -S 127.0.0.1:8000 router.php`.

### 2.4 Online Hosted Deployment (VPS or shared host)

1. Use a Linux server (Ubuntu 22.04+ / Debian 12) with PHP 8.2+ and Apache or
   Nginx, plus HTTPS (Let's Encrypt).
2. Install PHP packages:
   ```bash
   sudo apt install -y apache2 php8.2 php8.2-sqlite3 php8.2-curl php8.2-xml unzip curl
   ```
3. Upload the project to `/var/www/dukani-pos` (or your host's web root).
4. Point the web server's DocumentRoot at the project root and route requests
   through `router.php` (the included `.htaccess` handles Apache; for Nginx deny
   access to `data/`, `.env`, and internal `api/` helpers).
5. Make `data/`, `data/backups/`, `data/logs/`, and `public/uploads/` writable by
   the web server user:
   ```bash
   sudo chown -R www-data:www-data /var/www/dukani-pos
   sudo chmod -R 775 /var/www/dukani-pos/data
   ```
6. Copy `.env.example` to `.env` and set any values you need (see
   [Environment Settings](#24-environment-settings)).
7. Enable HTTPS before allowing staff or customers to use it.
8. Open `https://yourdomain.com/` and continue with section 3.

See `DEPLOYMENT_GUIDE.md` for full deployment details and hybrid offline/online
setups.

### 2.5 Environment Settings (`.env`)

Copy `.env.example` to `.env`. Never commit `.env`. Blank values do not override
built-in defaults.

| Variable | Purpose |
| --- | --- |
| `DUKANI_DATA_PATH` | Alternative data folder (used by tests) |
| `DUKANI_DB_FILE` | Alternative database filename |
| `DUKANI_BACKUP_PATH` | Alternative backup folder |
| `LICENSE_PUBLIC_KEY` | Base64 Ed25519 public key used to verify offline license keys |
| `LICENSE_TRIAL_DAYS` | Free trial length in days (default 14) |
| `LICENSE_GRACE_DAYS` | Grace period after a license expires (default 7) |
| `LICENSE_SERVER_URL` | Optional hybrid check-in server; blank works fully offline (`run-pos.bat` defaults local runs to `http://127.0.0.1:8020`) |
| `LICENSE_CHECKIN_HOURS` | Hours between optional check-ins (default 24) |
| `ETIMS_ENABLED` | `true` to enable KRA eTIMS submission |
| `KRA_PIN` | Your KRA PIN |
| `VSCU_SERIAL` | VSCU device serial |
| `VSCU_VERIFICATION_KEY` | VSCU verification key from KRA |
| `VSCU_DEVICE_ID` | Device/location identifier |
| `ETIMS_SANDBOX` | `true` for the KRA sandbox |
| `ETIMS_BASE_URL` | eTIMS API base URL |

Company name, logo, colours, and receipt details are **not** set in `.env` —
configure them in the app under **Settings → Business profile & branding**.

---

## 3. First Login and Setup Wizard

### 3.1 Default Admin Login

Fresh installations, including the Windows installer and portable build, use the
default login:

```text
Username: admin
Password: admin123
```

The default password is temporary. On first sign-in the app opens **Choose a new
password** and blocks every other action until you set your own password (at
least 10 characters, not `admin123`). Existing installations that still use
`admin123` are flagged automatically on upgrade. New user accounts created by an
admin, admin password resets, and CLI password resets also require a new
password on the next sign-in.

To set a custom or recovered password from the machine that stores the database:

```powershell
php -c .\php-runtime.ini tools\reset_password.php --user=admin --password="YourStrongPassword!"
```

Omitting `--password` generates a strong temporary password and prints it
**once**:

```powershell
php -c .\php-runtime.ini tools\reset_password.php --user=admin
```

For the Windows installer, run the same command with the bundled PHP or use the
reset utility included with the portable build. It clears login lockouts, signs
out existing sessions, and writes an audit entry. The CLI password must be
changed again at the next sign-in.

### 3.2 Sign In

1. Open the app (`http://127.0.0.1:8000` or your domain).
2. Enter username `admin` and password `admin123` (or the password you set).
3. Click **Sign in**.
4. If the account is using the default or a temporary password, choose and
   confirm a new password in the dialog. You are signed in immediately
   afterward; the new password must be used next time.

### 3.3 Setup Wizard

After the password change (on the first admin sign-in), the **Set up your shop**
wizard opens until setup is completed. It uses a clean sectioned layout on
desktop and a single-column form on small screens, and collects:

- Business profile: company name, email, phone, location, tagline, receipt
  footer, brand colour
- Shop logo: path field with upload button and inline preview
- First branch: name, location, phone
- Optional license key (offline activation; can also be entered later in
  **Settings → License**)

The optional license key is a full-width text area. Click **Save and finish**
to complete setup. Click **Later** to skip for now - the wizard returns on the
next admin sign-in. Restoring a backup never reopens the setup wizard or rolls
back an activated license. You can edit all of these later in
**Settings → Business profile & branding** (and manage the license under
**Settings → License**).

The product catalogue starts empty. Add products manually or import them from
CSV (section 12.4).

---

## 4. Roles and Permissions

Dukani POS has three roles:

| Page | Admin | Manager | Employee |
| --- | :---: | :---: | :---: |
| Dashboard | Yes | Yes | No |
| Sales | Yes | Yes | Yes |
| Products | Yes | Yes | Yes (catalogue only) |
| Customers & Suppliers | Yes | Yes | No |
| Quotations | Yes | Yes | Yes |
| Analytics | Yes | Yes | No |
| Cash Flow | Yes | Yes | No |
| Stock Analytics | Yes | Yes | No |
| Admin | Yes | Limited | No |
| Reports & Backups | Yes | Yes | No |
| Settings | Yes | Yes | Yes (profile view) |

**Admin-only** features include: creating user accounts, CSV import, system
health, audit history, full-field product/customer/supplier editing, "Start
afresh" data reset, business profile/branding, and session/permission settings.

**Manager and Employee permissions** (configured by an Admin under
**Settings → Sessions & permissions**):

- Void completed sales
- View cost prices (buying prices, gross profit, inventory at cost)
- Delete customer/supplier/quotation records
- Maximum discount percentage

Admins always have unrestricted permissions. The session idle timeout (5–1,440
minutes) is also set there.

Employees see only **Sales**, **Products**, **Quotations**, and **Settings** in
the sidebar. On Products they can browse the catalogue but cannot add, edit,
restock, or delete products. The API enforces the same boundaries.

---

## 5. Daily Use — Sales

Open **Sales** from the sidebar.

### 5.1 Add Items to the Cart

- Click a product tile, or
- Type in **Scan barcode or search SKU/name** and press Enter. USB barcode
  scanners work like a keyboard: click the search box, then scan.
- Each cart line shows the product's image (or its initial when no image is
  set) next to the product name and line total.
- Adjust quantities and discounts in the cart.
- Click **Clear** to empty the cart.

### 5.2 Customer and Payment

1. Choose a saved customer from the dropdown, or type a walk-in customer name.
2. Choose a **payment method**:
   - **Cash** — enter amount paid; change is calculated automatically.
   - **M-Pesa**, **Card**, **Cheque** - recorded as fully paid direct payments
     (confirm the payment on your side first). Mobile Money and Voucher are no
     longer listed; use M-Pesa for mobile payments and Cheque for bank payments.
   - **Credit** - requires a saved customer; any unpaid remainder is added to
     that customer's credit balance.
3. Optionally enter a discount (subject to your role's maximum discount).
4. Click **Complete sale**.

The server recalculates prices, discounts, VAT (16% inclusive by default), and
totals. Stock is checked and deducted inside a single transaction. A failed
checkout leaves no partial changes. Retrying the same checkout returns the
original result instead of creating a duplicate sale.

### 5.3 Hold, Proforma, and Receipts

- **Hold sale** saves the cart under **Held sales** so you can continue later.
- **Proforma** prints a non-final document.
- After checkout, the receipt prints with your company profile, logo, VAT
  breakdown, payment method, cashier, and timestamp. Use the browser print
  dialog to choose a printer.

### 5.4 Recent Sales and Voids

Admins and Managers see **Recent sales** on the Sales page and can void a
completed sale if their role allows it. Voids restock items through the stock
ledger and are excluded from confirmed revenue.

### 5.5 Returns

The **Returns** panel (Admin/Manager) lets you:

1. Enter a receipt number and click **Load receipt**.
2. Pick the sale line and quantity to return (capped at the quantity sold).
3. Add a reason and choose the **refund method** (`Cash`, `M-Pesa`, `Card`,
   `Cheque`, or `None` for exchanges).
4. Click **Record return**.

Returned units are restocked via a `RETURN` stock movement. Cash refunds reduce
the open shift's expected cash. **Recent returns** lists past returns.

### 5.6 Cash Shift

Open a shift at the start of the day with an **opening float**. While the shift
is open, the app tracks:

- Opening float
- The cashier's completed cash sales
- Cash income (manual INCOME movements)
- Less: cash expenses, supplier payments, and cash refunds

At the end of the day, enter the **cash declared** in the till and click
**Close shift**. The variance (short/over) is recorded. Only one shift per user
can be open at a time. Shift history is available on **Cash Flow**.

---

## 6. Products and Stock

Open **Products**.

### 6.1 Add a Product (Admin/Manager)

Fill in the **Add product** form:

- SKU (required, unique; defaults to the next sequential code such as
  `sku-0000001`, `sku-0000002`, ...), Barcode, Product name, Category, Brand
- Category is chosen from the dropdown: General, Food & Beverages, Electronics,
  Clothing, Pharmacy, Hardware, Stationery, Agriculture, Beauty, Other
- Product image and barcode image: type a path or use **Upload** to pick an
  image from your computer; a thumbnail preview appears after upload
  (JPG, PNG, WebP, or GIF, maximum 2 MB). The path input, Upload button, and
  preview stay inline in a compact field.
- Warehouse, Branch
- Buying price, Selling price (required)
- VAT rate (required; `0.16` = 16%)
- Stock quantity (required), Reorder level
- Supplier (optional — or create a new supplier inline)

Click **Add product**.

### 6.2 Edit and Delete a Product (Admin/Manager)

- **Edit** changes SKU, barcode, name, category, brand, product image, barcode
  image, warehouse, branch, supplier, selling price, VAT rate, and reorder
  level. Buying price is shown only to roles with cost-view permission. Older
  products keep their existing category value even if it is not in the dropdown
  list.
- Stock quantity is **not** changed by Edit — use Restock.
- Completed sales and quotations keep their original price snapshots.
- **Delete** removes a product only if no sale, quotation, purchase order, or
  return refers to it. The confirmation names any stock that will be discarded.

Every edit and delete writes an audit entry.

### 6.3 Restock (Admin/Manager)

1. Select the product.
2. Enter **Units received**.
3. Optionally add a delivery note/invoice reference and a new buying price.
4. Click **Add stock**.

Restock updates live stock and supplied quantity in one transaction and writes a
`RESTOCK` movement plus an audit entry. **Recent stock movements** shows opening
stock, sales, voids, and restocks newest-first.

### 6.4 Purchase Orders (Admin/Manager)

1. Select a supplier, product, quantity, unit cost, and optional expected date.
2. Click **Add line** for each product, then **Create purchase order**.
3. To receive a delivery, open the order and enter units received per line.
   Receiving can be partial; the order moves `OPEN → PARTIAL → RECEIVED`.
4. You may optionally update the product's buying price.
5. Unless **Paid upfront** is ticked, the received value (units × unit cost) is
   added to the supplier's balance as a payable.
6. Orders with nothing received can be cancelled.

---

## 7. Customers and Suppliers

Open **Customers & Suppliers** (Admin/Manager).

- Add customers and suppliers with name, phone, email, and KRA PIN.
- **Edit** a record in place. Sales keep the customer-name snapshot printed at
  the time of sale.
- **Delete** is allowed only for roles with record-delete permission.

### 7.1 Customer Payments

Record a payment against a customer's credit balance:

1. Select the customer.
2. Enter the amount and channel (Cash, M-Pesa, Card, Cheque).
3. Optionally add a reference and click **Record payment**.

Payments reduce the balance and are allocated oldest-first across the customer's
unpaid credit sales. Cash payments also log a cash income entry in Cash Flow.

### 7.2 Supplier Payments

1. Select the supplier (those the business owes are listed first).
2. Enter the amount, channel, and optional reference.
3. Click **Record payment**.

Payments reduce the balance and are stored in `supplier_payments`. Cash payments
log a `Supplier payment` cash expense. Payments above the balance are rejected.

---

## 8. Quotations

Open **Quotations**.

### 8.1 Create a Quotation

1. Enter customer name, KRA PIN, optional valid-until date, and discount.
2. Add products and quantities to the quote cart.
3. Click **Save quotation**.

Quotation history lists saved quotes with actions to view/print, edit, convert to
a sale, or delete.

### 8.2 Edit and Convert

- **Edit** (Admin/Manager) changes customer name and KRA PIN, adds or removes
  products, and adjusts quantities. Existing lines keep their name/price
  snapshots; new lines use current prices. Totals and VAT are recalculated.
- Converted quotations are locked.
- **Convert** creates a sale using the chosen payment method (same Cash/Credit
  rules as checkout).
- **Delete** (roles with delete permission) removes an unprocessed quote; for a
  converted quote, the sale and receipt are preserved and only the quote link is
  cleared.

---

## 9. Analytics

Open **Analytics** (Admin/Manager).

Choose a period: **Today**, **7 days**, **This month**, **Last month**,
**This quarter**, **This year**, or a custom date range, then click **Apply
range** or **Refresh**.

Only confirmed money (`COMPLETED` sales) is included in revenue. Voids and
discounts are reported separately. Each KPI shows a comparison with the previous
period, or **No comparison** when there is no base.

Report sections include:

- Sales summary and revenue trend (daily/monthly) plus hourly sales for today
- Money in (cash, M-Pesa, discounts, voids, VAT collected)
- Top products by revenue and units
- Top cashiers
- Inventory snapshot
- Expenses by category (21-line chart of accounts) and individual expense entries
  (admins can edit an entry inline)
- Category and brand sales mix
- Customer counts and top customers
- Payment-method mix
- Returns refunded
- By-branch sales table
- Receivables and ageing buckets
- eTIMS compliance strip

The **VAT Return** card at the top of Analytics follows the selected period:

- **Taxable Sales (16%)** - completed sales total for the period
- **Output VAT** - VAT extracted from completed sales
- **Input VAT (Purchases)** - VAT portion of active purchase orders plus
  `Stock Purchase` expenses and cash movements
- **VAT Payable to KRA** - output VAT minus input VAT; when input VAT is higher
  the return shows a carried-forward credit
- **File by** - the 20th of the month after the period ends

Click **Export CSV** on the card (or **VAT Return CSV** under Data Exports on the
Admin page) to download the figures for the selected period. VAT Return export
is available to Admins and Managers.

Cost-derived figures (gross profit, gross margin, inventory at cost, potential
margin) require the **cost-view** permission; otherwise they show as
**Restricted**. Gross profit uses per-sale cost snapshots captured at checkout.

Dates are grouped in the shop timezone (`Africa/Nairobi`), while timestamps are
stored in UTC.

---

## 10. Cash Flow

Open **Cash Flow** (Admin/Manager).

- Choose **Daily**, **Monthly**, or **Yearly**, pick a date, and click
  **Refresh** to see summary cards and a chart.
- **Expenses & cash movements** lists entries for the selected period. Admins
  can **Edit** an expense or manual cash movement in place; managers can view
  but not edit.
- **Manual cash movement** form:
  - Type `EXPENSE` → choose from the 21 standard expense categories.
  - Type `INCOME` → enter a free-text category.
  - Add description, amount, and reference, then **Add movement**.
- **Receivables** shows outstanding credit, ageing buckets (0–30, 31–60, 61–90,
  90+ days), and the largest debtors.
- **Cash shift history** shows float, expected, declared, and variance per shift.

---

## 11. Stock Analytics

Open **Stock Analytics** (Admin/Manager).

- Summary strip: products, low/out of stock, inventory at cost and retail,
  potential margin (cost figures require cost-view permission).
- **Supplier sell-through** table shows how much of supplied stock has sold.

---

## 12. Admin Page

Open **Admin**. Managers see only the Employees and Branches tables (with Edit,
no Delete); all other panels are admin-only and API-protected.

### 12.1 Accounts and Records (Admin)

- **Create account** — full name, username, temporary password, role, branch.
- **Employees** — add/edit employee records (name, phone, role, salary, status);
  admins can delete.
- **Branches** — add/edit branches (name, location, phone, status); branch names
  are unique; admins can delete.
- **Expenses** — record an expense with a standard category, amount, and who
  paid.
- **Start afresh** — type `RESET BUSINESS DATA` to delete sales, stock,
  customers, suppliers, quotations, expenses, cash movements, employees,
  branches, and operational history. User accounts are preserved.

### 12.2 Full-Field Editing (Admin Only)

The **Edit products & suppliers** panel can edit every column of a product
(SKU, barcode, name, category, brand, warehouse, branch, supplier, prices, VAT,
stock quantity, supplied quantity, reorder level) and every customer or supplier
field (including credit/owed balance). Stock changes are recorded as `ADJUSTMENT`
movements. Every change is audited with an optional note.

### 12.3 Password Reset (Admin)

On the Employees/accounts list, reset any user's password. A strong temporary
password is shown once and the user is signed out. Admins can reset their own
account the same way.

### 12.4 CSV Import (Admin)

Import **products**, **customers**, or **suppliers**:

1. Choose data type and duplicate handling: **Skip existing rows** or **Update
   existing rows**.
2. Download a **template** if needed.
3. Choose a CSV file and click **Preview**. Nothing is written during preview.
4. Review errors; any validation error blocks the whole file.
5. Click **Import rows**. Commits run in one transaction (all or nothing).

Limits: 5,000 data rows per file; 200 preview rows shown. Product updates change
descriptive fields and prices but never overwrite stock.

### 12.5 Data Exports

Download current data as CSV: cash flow, analytics, VAT Return, quotations,
customers, suppliers, and products. Analytics, VAT Return, and cash-flow exports
follow their selected report periods and include all matching records. Cost
figures stay hidden for roles without cost-view permission. Spreadsheet-formula
strings are escaped. Each export is audited. VAT Return export is restricted to
Admins and Managers.

### 12.6 System Health and Audit History

- **System health** shows SQLite integrity, foreign-key violations, latest
  integrity findings, last backup, and log size.
- **Audit history** lets admins search and page through recorded actions (sales,
  logins, user/password changes, imports, settings, backups, edits, exports).

---

## 13. Reports and Backups

Open **Reports & Backups**.

- **Sales history** lists completed sales.
- **Create backup** makes an on-demand backup.
- **Automatic daily backup** toggle controls the daily backup on the first
  authenticated request; old automatic backups are pruned (default keep 30).
- **Backups** table lets you download, restore, or delete backups.
  - Restore validates the backup first (`PRAGMA integrity_check` and required
    tables) and keeps a `pre_restore` safety copy.
  - Corrupt or foreign files are rejected before the live database is touched.
  - The restored data is staged and swapped in with automatic rollback if
    anything fails, so a failed restore leaves the current database usable.
  - Business data comes from the backup, while installation state is preserved:
    the active license/trial and install ID, setup-completed state, business
    profile/branding, security settings, and the restoring admin's current
    password/session. Older backups therefore never reopen setup, revert a
    license, or lock you out.
- **Retry sync queue** retries pending sync items.

Backups are stored in `data/backups/`. Also copy backups off the machine
regularly. Optional Python helper:

```powershell
python scripts\backup.py
```

Scheduled integrity check (Task Scheduler example):

```powershell
php -c .\php-runtime.ini scripts\check_integrity.php
```

---

## 14. Settings

Open **Settings**.

### 14.1 Business Profile & Branding (Admin)

Edit company name, email, phone, location, tagline, brand colour, logo path,
and receipt footer. Changes apply immediately to the app shell, login screen,
receipts, and quotation receipts without a restart.

The default logo is `public/assets/dukani-logo.png` (web path
`assets/dukani-logo.png`). Replace it with your own image of the same name, set
a different logo path, or use **Upload** to upload a logo image (JPG, PNG,
WebP, or GIF, maximum 2 MB). Uploaded images are saved under `public/uploads/`
with generated filenames and a compact thumbnail preview shown inline in the
form. The setup wizard uses a dedicated logo field with a larger preview, while
product edit forms use the compact inline image field.

### 14.2 Sessions & Permissions (Admin)

Set the idle session timeout (5–1,440 minutes) and Manager/Employee permissions:
void sales, view cost prices, delete records, and maximum discount percentage.
Save to apply immediately.

### 14.3 License (Admin)

**Settings → License** shows the current status, plan, customer, expiry (or
trial end date), days left, and the machine ID. The status banner at the top of
the workspace stays visible while the trial is active or the license is expired,
in grace, invalid, revoked, or clock-tampered.

New installations start with a 14-day trial. Admins can paste a license key in
the License panel and click **Activate license**; **Remove license** clears it.
Keys are verified offline against the app's embedded public key, so activation
works without internet. A time-limited key keeps working during its grace
period after expiry; a perpetual key has no expiry. Invalid keys, keys bound to
another machine, revoked licenses, and an expired trial block regular actions
with a license-required error, but the License panel, setup, and backup/restore
screens remain reachable so the installation can be recovered once any forced
password change is complete.

If `LICENSE_SERVER_URL` is configured, activating a key immediately checks in
with the sales site so the admin dashboard marks the key as `active`.
If the system clock is moved backwards significantly, the app enters the
`clock_tampered` state; correct the clock and activate a valid key to clear it.

### 14.4 My Account

All signed-in users can view their account details here.

---

## 15. Printer and Barcode Scanner

- **Receipt printer:** after checkout, use the browser print dialog. Set your
  receipt printer as the default printer or select it in the dialog.
- **Barcode scanner:** plug in a USB barcode scanner, focus the POS search field
  on the Sales page, then scan. Keyboard-wedge scanners work without extra
  drivers.
- **Silent printing:** browser security normally blocks silent printing; a local
  bridge such as RawBT, QZ Tray, or a Windows service can be added later.

---

## 16. Command-Line Tools and Recovery

Run from the project root with the runtime config.

### Reset a Password (break-glass recovery)

```powershell
php -c .\php-runtime.ini tools\reset_password.php --user=admin
php -c .\php-runtime.ini tools\reset_password.php --user=admin --password="NewSecret123!"
```

Omitting `--password` generates a temporary password and prints it once. The
script clears login lockouts, bumps the session version, and writes an audit
entry. It works without the web server or a session.

### Issue a License Key

Run these on the vendor/build machine only. `tools/keys/private.key` is the
signing secret: keep it private, never commit it, and never copy it to a
customer machine or package.

```powershell
# Only if no key pair exists yet
php -c .\php-runtime.ini tools\make_license.php keygen

# Perpetual one-time install key (omit --days)
php -c .\php-runtime.ini tools\make_license.php issue --customer="Shop Name" --plan=standard

# Time-limited key, optionally bound to the Machine ID from Settings -> License
php -c .\php-runtime.ini tools\make_license.php issue --customer="Shop Name" --plan=standard --days=365 --pin=P000000000X --machine=<Machine ID>
```

Paste the printed key into **Settings → License** (or the setup wizard) on the
customer machine. If you use `--machine`, copy the **Machine ID** exactly from
the customer's License panel.

### Integrity Check

```powershell
php -c .\php-runtime.ini scripts\check_integrity.php
```

A non-zero exit code means findings were recorded or the check could not run.

### Running the Test Suites

```powershell
php -c .\php-runtime.ini tests\phase1_smoke.php
php -c .\php-runtime.ini tests\restore_e2e.php
php -c .\php-runtime.ini tests\license_states.php
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\license_gate_http_smoke.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\run_http_smoke.ps1
```

Other suites live in `tests/` (analytics, restock, phase 5/6, exports, etc.).
The sales-site smoke test is:

```powershell
php -c .\php-runtime.ini site\tests\site_smoke.php
```

---

## 17. KRA eTIMS / VSCU Integration

KRA eTIMS submission is **optional** and disabled by default. To enable it:

1. Set `ETIMS_ENABLED=true` in `.env`.
2. Fill in `KRA_PIN`, `VSCU_SERIAL`, `VSCU_VERIFICATION_KEY`, `VSCU_DEVICE_ID`,
   and `ETIMS_BASE_URL`. Set `ETIMS_SANDBOX=true` while testing.
3. Placeholder values cause startup validation to fail with a clear error.
4. Receipts include VAT breakdown, eTIMS identifiers and QR codes when enabled.

VAT is inclusive in the total by default:
`VAT = Total / 1.16 × 0.16`. See `ETIMS_SETUP_GUIDE.txt` and
`README_ETIMS.txt` for details.

---

## 18. Sales Website (`site/`)

The `site/` folder is a separate one-page storefront for selling Dukani POS. It
is **not** part of the POS installer.

### 18.1 Preview Locally

```powershell
$env:PHP_INI_SCAN_DIR=""
php -c .\php-runtime.ini -S 127.0.0.1:8000 -t site site\router.php
```

Open <http://127.0.0.1:8000>. By default it runs in `demo` payment mode, which
completes checkout instantly and issues a licence key. Demo mode is blocked off
localhost unless `ALLOW_DEMO=true`.

### 18.2 Deploy to a Domain

1. Upload the contents of `site/` to your host's web root (for example
   `public_html/`). PHP 8.1+ with `pdo_sqlite`, `curl`, and `mbstring` is enough.
2. Create `site/.env` from `site/.env.example` and set at least:
   ```
   SITE_URL=https://yourdomain.com
   SITE_DOMAIN=yourdomain.com
   ADMIN_TOKEN=<random token, 32+ characters>
   SITE_SECRET=<separate random secret, 32+ characters>
   PAYMENT_MODE=paystack
   PAYSTACK_SECRET_KEY=sk_live_...
   ```
3. Enable HTTPS.
4. Ensure `site/data/` is writable by the web server; `.htaccess` blocks public
   access to the database and `.env`.
5. Point `DOWNLOAD_FILE` at the installer kept **outside** the web root.
6. Never leave `PAYMENT_MODE=demo` on a live domain.

### 18.3 Payment Modes

| Mode | Behaviour |
| --- | --- |
| `demo` | Order marked paid instantly, licence issued (localhost preview only) |
| `paystack` | Paystack hosted checkout (card + M-Pesa), server-verified |
| `flutterwave` | Flutterwave hosted checkout |
| `manual` | Shows M-Pesa details; mark the order paid in admin |

Webhook URL for Paystack/Flutterwave: `https://<domain>/webhook.php`.
Callback URL: `https://<domain>/callback.php`.

### 18.4 Admin Dashboard and Reviews

- Open `https://<domain>/admin.php` and enter `ADMIN_TOKEN` in the sign-in form.
  Do not put the token in a URL.
- View revenue, paid/pending orders, and the review queue.
- **Mark paid** confirms manual M-Pesa payments and issues the licence.
- Resend licence emails (only sent when `MAIL_ENABLED=true`).
- Approve/reject/delete reviews; export orders and reviews as CSV.
- Reviews can require approval (`REVIEWS_REQUIRE_APPROVAL=true`) and are
  rate-limited per IP.

### 18.5 Licensing Status

The sales site admin (`admin.php`) includes a **Licence keys** manager.
It can generate random keys for each tier (Starter, Business, Enterprise),
individually or in batches, with optional customer details; check a full key's
status; filter/search keys; mark a key active, revoke, restore or delete it; and
export the key list as CSV. Site keys look like
`DKP-BIZ-XXXXXX-XXXXXX-XXXXXX-XXXXXX.<signature>` and mix uppercase letters,
digits and symbols at random. Each key is Ed25519-signed with the same private
key as `tools/make_license.php`, so pasting it into the POS activation screen
(**Settings → License**, the setup wizard, or the unlicensed banner) activates
the tier offline. Paid orders issue a key automatically and register it as
`issued`.

Run `run-site-admin.bat` from the project root to start the local site on
port 8020, create `site/.env` on first run, copy the admin token to the
clipboard and open the admin page in the browser.

The POS app enforces offline Ed25519 license keys, including both
`tools/make_license.php` tokens (section 16) and signed site keys. When
`LICENSE_SERVER_URL` is set, the POS app checks in on activation and while
signed in; the matching key in the site admin switches to `active`
automatically and the open dashboard refreshes itself. A key manually marked
`revoked` is reported as revoked on the next check-in. `run-pos.bat` defaults
local POS runs to `http://127.0.0.1:8020` unless `.env` overrides
`LICENSE_SERVER_URL`.

See `site/README.md` for full storefront deployment, customisation, and
security notes.

---

## 19. Building an Installer or Portable ZIP

From PowerShell in the project root:

```powershell
powershell -File packaging\build-installer.ps1
```

This produces:

- `dist\Dukani-POS-<version>-setup.exe`
- `dist\Dukani-POS-<version>-with-php.zip`
- `dist\SHA256SUMS.txt`
- `dist\Dukani-POS-code-signing.cer`

Requirements: Inno Setup 6 and .NET `csc`. Signing uses the newest code-signing
certificate in `Cert:\CurrentUser\My`; if none exists, a self-signed development
certificate is created. Pass `-CertThumbprint <thumbprint>` to pick a specific
certificate, or `-SkipSign` to build unsigned.

Portable ZIP only:

```powershell
powershell -ExecutionPolicy Bypass -File packaging\build-portable.ps1
```

Add `-BundlePhp` to include a local PHP runtime.

---

## 20. Security Checklist

Before going live:

- [ ] Replace the default `admin` / `admin123` password at first sign-in (the
      app enforces this); never keep a default or shared password in production.
- [ ] Use HTTPS for any hosted deployment.
- [ ] Restrict file permissions; make only `data/` and `public/uploads/` writable.
- [ ] Keep the database and `.env` outside web access (deny rules are included).
- [ ] Set independent random `ADMIN_TOKEN` and `SITE_SECRET` (32+ characters) for
      `site/`, and turn off `demo` payment mode.
- [ ] Keep backups, and store at least one copy off the machine.
- [ ] Keep `tools/keys/private.key` off customer machines and out of packages;
      activate a valid offline license key after the trial.
- [ ] Review roles and permissions; restrict cost-view and delete rights.
- [ ] Check **Admin → System health** and the audit log regularly.
- [ ] Keep PHP updated and rotate passwords periodically.

Built-in protections: CSRF tokens on mutating API calls, origin checks, login
throttling, hardening headers (CSP, `nosniff`, frame and referrer policy),
session revalidation and regeneration, path-traversal protection in
`router.php`, and database errors written to logs instead of returned to clients.

---

## 21. Troubleshooting

| Problem | What to do |
| --- | --- |
| Cannot sign in as admin | Run `tools\reset_password.php --user=admin` on the machine with the database, then sign in with the temporary password and choose a new one. |
| Asked to choose a new password | The account is using the default `admin123` or an admin/CLI temporary password. Enter the current/temporary password, then choose a new password of at least 10 characters; every other action is blocked until then. |
| "No PHP build with working SQLite was found" | Install XAMPP/Laragon/WampServer or PHP for Windows, then run `run-pos.bat` again. |
| Port 8000 is in use | Close the old server window, or let the Windows launcher pick another port (8000–8010). |
| Page loads but API fails | Make sure you started the server with the root `router.php`, not `public/` directly. |
| Login appears to do nothing | Clear browser cache/cookies; check that the system clock is correct; try another browser. |
| Trial ended or license blocked | Activate a valid key in **Settings → License** (still reachable while unlicensed), or correct the system clock if it was moved backwards. |
| Password reset not taking effect | Existing sessions are invalidated on reset — sign in again with the new password. |
| Backup restore rejected | The file failed SQLite integrity or required-table validation, or the live database file was locked. Close other copies of the app and retry with a known-good backup; the current data is left unchanged on failure. Restore preserves your login, license, setup state, and branding. |
| Receipt printer does not print | Check the browser print dialog and default printer; allow pop-ups for the app. |
| Barcode scanner types into the wrong place | Click the POS search field first, then scan. |
| eTIMS startup error | Replace placeholder values in `.env` (`KRA_PIN`, `VSCU_*`, `ETIMS_BASE_URL`). |
| App runs slowly or analytics times out | Check database size and indexes; run `scripts\check_integrity.php`; keep PHP updated. |
| Sales site shows demo checkout on live domain | Set `PAYMENT_MODE` to a real gateway and remove `ALLOW_DEMO`. |

Logs are in `data/logs/app.log`. Never share the database or `.env` publicly.

---

## Support

- Email: `kimtaihassan131@gmail.com`
- Phone / WhatsApp: `+254 112 982 306`
- Location: Nairobi, Kenya

See also: `README.md`, `DEPLOYMENT_GUIDE.md`, `PHASES.MD`, `site/README.md`,
and [`TERMS_AND_CONDITIONS.md`](TERMS_AND_CONDITIONS.md).
