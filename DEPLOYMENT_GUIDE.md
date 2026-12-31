# Dukani POS Deployment Guide

This guide explains how to deploy the Dukani POS system in two modes:

1. Online deployment for a hosted server or VPS
2. Offline deployment for a single computer or local network

The system is PHP-based and uses SQLite for local storage, so it works well both offline and online for sales, stock management, M-Pesa recording, and reporting.

---

## 1. System overview

This project is designed for:

- POS sales and stock tracking
- Product management
- Customer and supplier records
- Quotations and held sales
- Cash and sales reports
- Business analytics and stock analytics
- Current-data CSV exports from the Admin page
- Restocking and stock movement history
- Purchase orders with partial receiving, automatic supplier-credit posting, and a supplier payments form
- Credit sales with customer payments and receivables ageing
- Returns against a receipt with automatic restocking
- Cash shift reconciliation (opening float, expected vs declared, with cash in/out from manual movements, supplier payments and cash refunds)
- Admin-only full-field product and supplier editing with audit trail, including customer credit balance corrections
- Payment methods: Cash, M-Pesa, Card, Cheque, Credit
- Offline licensing: 14-day trial, Ed25519 license keys, 7-day grace period, Settings license panel, and unlicensed state banner
- Role-based workspace: employees see sales, the product catalogue, quotations, and settings only
- Collapsible sidebar that adapts to narrow windows
- Local SQLite database

Files important to deployment:

- [router.php](router.php) - main request router
- [api.php](api.php) - main API entry point
- [public/index.php](public/index.php) - frontend entry point
- [config.php](config.php) - app settings, including `LICENSE_*` constants
- [lib.php](lib.php) - shared logic and DB setup
- [lib/license.php](lib/license.php) - license states, activation, clock guard, check-in
- [lib/analytics.php](lib/analytics.php) - business analytics periods and reports
- [lib/stock.php](lib/stock.php) - restocking and stock movement history
- [lib/cashflow.php](lib/cashflow.php) - cash-flow ledger and admin entry editing
- [lib/people.php](lib/people.php) - customer and supplier record editing
- [lib/quotations.php](lib/quotations.php) - quotation line and customer detail editing
- [lib/products.php](lib/products.php) - existing product price and detail editing
- [lib/exports.php](lib/exports.php) - current-data CSV exports
- [lib/uploads.php](lib/uploads.php) - validated image uploads for products, barcodes, and logos
- [lib/staff.php](lib/staff.php) - employee and branch record editing
- [lib/credit.php](lib/credit.php) - credit sales, customer payments, and receivables
- [lib/returns.php](lib/returns.php) - product-linked sale returns
- [lib/purchases.php](lib/purchases.php) - purchase orders, receiving, supplier credit, and supplier payments
- [lib/shifts.php](lib/shifts.php) - cash shift reconciliation
- [lib/reset.php](lib/reset.php) - "Start afresh" business-data wipe
- [.env](.env) - environment configuration
- [data/dukani_pos.sqlite3](data/dukani_pos.sqlite3) - local SQLite database

---

## 2. Recommended deployment options

### Option A: Offline single computer
Use this when:

- the business is running on one PC
- no internet hosting is needed
- local sales and stock operations are enough
- you want a simple setup without cloud hosting

Best choice:

- XAMPP on Windows
- Apache + PHP + SQLite

### Option B: Online hosted deployment
Use this when:

- multiple staff need access from different devices
- you want remote access from another PC or browser
- you want to keep the app on a VPS or cloud server

Best choice:

- Ubuntu/Debian VPS
- Nginx or Apache
- PHP 8.2+
- SQLite or MariaDB/MySQL
- SSL certificate

---

## 3. Offline deployment on one computer (recommended for local use)

### Step 1: Install XAMPP

1. Download XAMPP for Windows.
2. Install it at:
   - C:\xampp
3. Make sure Apache and PHP are installed.
4. Open XAMPP Control Panel and start Apache.

### Step 2: Place the project in the web root

Copy the project folder into:

- C:\xampp\htdocs\dukani-pos

Your project should look like this:

- C:\xampp\htdocs\dukani-pos\
  - router.php
  - api.php
  - public/
  - data/
  - lib.php
  - config.php
  - .env

### Step 3: Check PHP configuration

1. Open:
   - C:\xampp\php\php.ini
2. Confirm these are correctly set:
   - extension_dir = "C:/xampp/php/ext"
   - pdo_sqlite enabled
   - sqlite3 enabled
   - curl enabled
   - openssl enabled
3. Save the file.
4. Restart Apache from XAMPP.

### Step 4: Run the app

Use the project root router, not the public folder directly.

Open a terminal in the project folder and run:

```powershell
cd "C:\xampp\htdocs\dukani-pos"
& "C:\xampp\php\php.exe" -c ".\php.ini" -S localhost:8000 router.php
```

Then open:

```text
http://localhost:8000/
```

This is the safest way to serve the app because [router.php](router.php) handles both:

- the web interface
- the API routes
- static assets under `public/`

### Step 5: Sign in and change the default admin password

The default admin login is `admin` / `admin123`. Sign in after first startup: the
app requires you to choose your own password before any other action is
available. You can also initialize or recover the account from the machine that
stores the database:

```powershell
php -c .\php-runtime.ini tools\reset_password.php --user=admin
```

The command generates a strong temporary password and prints it once. Sign in
as `admin` with that password, choose your own password when prompted, then keep
it private.

### Step 6: Offline use

This build works offline because it uses SQLite locally and does not require an online database server.

For full offline operations:

- keep Apache running on the machine
- keep the database file in the project folder

> Note: Cash, M-Pesa, and other direct payment methods are recorded locally and need no internet connection. Optional KRA eTIMS submission requires internet access when enabled.

---

## 4. Online deployment to a VPS or hosting server

### Step 1: Prepare the server

Use any Linux server with:

- Ubuntu 22.04 or Debian 12 recommended
- PHP 8.2+
- Apache or Nginx
- SQLite support or MariaDB/MySQL
- SSL certificate

Install required packages:

```bash
sudo apt update
sudo apt install -y apache2 php8.2 php8.2-sqlite3 php8.2-curl php8.2-xml unzip curl
```

If using Nginx instead:

```bash
sudo apt install -y nginx php8.2-fpm php8.2-sqlite3 php8.2-curl
```

### Step 2: Upload the project files

Upload the full project folder to the server, for example:

```text
/var/www/dukani-pos/
```

Make sure the project includes:

- [router.php](router.php)
- [api.php](api.php)
- [public/index.php](public/index.php)
- [data/](data/)
- [.env](.env)

### Step 3: Configure the web root

If using Apache, set the DocumentRoot to the project folder or use a virtual host.

Example:

```apache
<VirtualHost *:80>
    ServerName yourdomain.com
    DocumentRoot /var/www/dukani-pos
    <Directory /var/www/dukani-pos>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

Enable the site:

```bash
sudo a2enmod rewrite
sudo a2ensite yoursite.conf
sudo systemctl reload apache2
```

### Step 4: Enable PHP and route requests correctly

Because the app uses a front controller, make sure the server routes all requests to [router.php](router.php).

For Apache, ensure the project has a .htaccess file or rewrite rules.

Example:

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [QSA,L]
```

If the project is served directly with Apache, the app should still work if the root folder is mapped to the project and [router.php](router.php) is used as the front controller.

### Step 5: Set file permissions

Set permissions for the app and database:

```bash
sudo chown -R www-data:www-data /var/www/dukani-pos
sudo chmod -R 775 /var/www/dukani-pos/data
sudo mkdir -p /var/www/dukani-pos/public/uploads
sudo chmod -R 775 /var/www/dukani-pos/public/uploads
sudo chmod -R 755 /var/www/dukani-pos
```

This ensures the PHP process can read and write the SQLite database, logs, and
uploaded product/branding images. Set `DUKANI_UPLOAD_PATH` in `.env` if uploads
must live outside `public/uploads`; the web server must still be able to serve
that folder as `uploads/`.

### Step 6: Configure environment variables

Open [.env](.env) and set values for:

- APP_NAME
- COMPANY_NAME
- COMPANY_EMAIL
- COMPANY_LOCATION
- KRA_PIN
- ETIMS settings if needed
- `LICENSE_PUBLIC_KEY` only if you rotate keys (the built-in key ships by default);
  optionally override `LICENSE_TRIAL_DAYS`, `LICENSE_GRACE_DAYS`,
  `LICENSE_SERVER_URL`, and `LICENSE_CHECKIN_HOURS`

Example:

```env
ETIMS_ENABLED=false
KRA_PIN=YOUR_KRA_PIN_HERE
```

Licensing works offline: after the 14-day trial an admin must activate a signed
license key from **Settings -> License** (or the setup wizard). The private
signing key stays in `tools/keys/private.key` on the vendor machine only; it
must never be uploaded to a hosted server or included in a deployment package.
If you point `LICENSE_SERVER_URL` at the sales site, POS check-ins call
`/license/checkin` so the site admin marks activated keys as `active`. Keep the
site rewrite rule for that path (`.htaccess` includes it; for Nginx, route it to
`api.php?action=license_checkin`). Leaving `LICENSE_SERVER_URL` blank keeps POS
fully offline.

### Step 7: Enable HTTPS

Use Let’s Encrypt to secure production traffic:

```bash
sudo apt install -y certbot python3-certbot-apache
sudo certbot --apache -d yourdomain.com
```

This is strongly recommended for online use.

### Step 8: Test the site

Open the server in a browser:

```text
https://yourdomain.com/
```

Then login with the admin account and make a test sale. Open **Analytics** to
confirm the period report loads, and try **Stock Analytics** to confirm inventory
values and sell-through render. On **Products**, restock an item and confirm the
new quantity and movement appear in the stock ledger.

Existing databases pick up the new stock movement indexes automatically on the
first request after upgrade; no manual migration is needed. Log in with an
employee account and confirm **Dashboard** and **Customers & Suppliers** are
absent, the Products page has no Add product form, and the Sales page has no
Recent sales panel. On **Customers & Suppliers**, use **Edit** to change a
record and confirm the table refreshes with the new details. On **Quotations**,
an admin or manager can use **Edit** to change the customer name and KRA PIN,
add or remove products, and adjust quantities; converted quotations show no Edit
action. On **Cash Flow**, confirm the **Expenses & cash movements** table lists
the period's entries, then edit a row as an admin and confirm the cards and chart
refresh. A manager should see the same table without Edit actions.

In the **Manual cash movement** form, choose **EXPENSE** and confirm the
category field becomes the 21-item expense list; choosing **INCOME** returns it
to free text. Record an expense, then open **Analytics → Expenses** and confirm
the category appears in the table with its total, while the categories with no
spend are listed separately below.

On **Analytics → Expenses**, the **Entries** table lists each expense and manual
cash-out for the selected period. As an admin, use **Edit** on one row, change
the category or amount, and confirm both the Entries table and the By-category
total refresh. A manager sees the same tables with no Edit actions.

On **Admin**, confirm the Employees and Branches tables have Edit actions for
both admins and managers, and Delete only for admins. Managers should see the
Employees and Branches tables without the account, import, health, audit, reset,
or expense panels. The old expenses table should no longer appear on Admin; use
the Cash Flow ledger instead.

On **Products**, use **Edit** on a stocked product and change its selling price.
Confirm the catalogue shows the new price while the stock quantity is unchanged,
no new stock movement appears, and an `UPDATE_PRODUCT` audit entry records the
old and new values. A manager should see the same Edit action without the buying
price field; saving must leave the stored buying price untouched. Previously
completed sales should still print their original prices.

Next to **Edit**, use **Delete** on a product that has no sales, quotations,
purchase orders, or returns. The confirmation names any stock that will be
discarded, the row disappears from the table, and a `DELETE_PRODUCT` audit entry
records the SKU and units. Trying the same on a product with a sale line must
show “... cannot be deleted” and leave the product in place. A manager sees the
same Delete action.

On **Quotations**, a role with record-deletion permission should see **Delete**
on a quotation. Deleting an unprocessed quote removes it; deleting a converted
quote must keep the sale and its receipt working afterwards.

On **Admin**, use the **Data exports** buttons to download each CSV: products,
customers, suppliers, quotations, cash flow, and analytics. Cash flow and
analytics exports should follow the report periods currently selected on their
pages. Open a product CSV as an admin and confirm the buying-price column and
current stock; as a manager the buying-price column must be absent. Confirm
`EXPORT_CSV` entries appear in the audit history for each download.

---

## 5. Online + offline hybrid setup

This is the best model for a business shop that needs both local and hosted access.

### Recommended hybrid design

- Local machine runs the POS in offline mode using XAMPP
- A shared hosted copy runs the same app online for administration or remote monitoring
- Each environment keeps its own SQLite database file or the same DB is copied periodically

### Example business pattern

- Daily sales happen on the local machine
- The local computer stays online or offline depending on internet connectivity
- Backups are exported to a shared folder or cloud storage
- The system is restored from backup when needed

This gives you:

- offline reliability
- local operation without downtime
- optional online access for reporting or central management

---

## 6. Backup strategy

Back up the SQLite database often.

### Backup command

The project already includes backup helpers and backup directory support.
In-app restore validates the snapshot, stages the replacement with automatic
rollback, and keeps a `pre_restore` safety copy. Restoring older backups keeps
the current installation's license/trial state, setup/branding, security
settings, and the restoring admin's password and session, so a restore cannot
lock out the operator or revert an activated license.

Recommended approach:

- Daily backup at midnight
- Copy [data/dukani_pos.sqlite3](data/dukani_pos.sqlite3) to a safe folder
- Keep at least 7 days of backups
- Save one backup outside the server or computer

Example:

```bash
cp /var/www/dukani-pos/data/dukani_pos.sqlite3 /backup/dukani-pos-$(date +%F).sqlite3
```

## 7. Database integrity monitoring

The application runs a bounded integrity check at most once per UTC day when an
authenticated user is active. The check verifies SQLite integrity, foreign keys,
negative stock and agreement between product quantities and the stock-movement
ledger. Results are available to administrators under **Admin → System health**.
On the first launch after upgrading, the application applies its versioned
database migration, which converts existing monetary values to integer cents.
Take and verify a backup before upgrading; do not manually multiply database
values. Product CSV prices remain entered in KES, and `vat_rate` is a fraction
(for example, `0.16` for 16%).

For Windows installations, add a daily task in Task Scheduler:

1. Select **Create Basic Task** and choose a daily trigger.
2. Set the action to **Start a program**.
3. Use your PHP CLI executable as the program (for example,
   `C:\xampp\php\php.exe`).
4. Set arguments to
   `-c "C:\xampp\php\php.ini" "C:\xampp\htdocs\dukani-pos\scripts\check_integrity.php"`.
   Replace both paths with the actual PHP and project locations.
5. Set **Start in** to the project root (for example,
   `C:\xampp\htdocs\dukani-pos`) and run the task with the same account that
   can write to the app's `data` directory.

The scheduled task and the in-app daily fallback use the same local database
and persist their results in `integrity_runs`. A non-zero task exit code means
the database has findings or the check could not run; see `data\logs\app.log`
for operational errors.

On Windows:

```powershell
Copy-Item "C:\xampp\htdocs\dukani-pos\data\dukani_pos.sqlite3" "D:\Backups\dukani-pos-backup.sqlite3"
```

---

## 7. M-Pesa payments

M-Pesa is recorded as a direct payment method like Card or Cheque. The cashier
confirms the customer's payment and completes the sale, which is saved as fully
paid in the local SQLite database. No external gateway, MySQL database, public
callback URL, or additional credentials are required, and it works offline.

---

## 8. Security checklist before going online

Before deployment:

- Replace the default `admin` / `admin123` login at first sign-in (enforced by the forced password-change screen; `tools/reset_password.php` also issues a temporary password that must be changed)
- Use HTTPS
- Restrict file permissions
- Keep the database file outside public access if possible
- Add firewall rules
- Keep backups encrypted if possible
- Never deploy `tools/keys/private.key` or commit it; activate a valid offline license key after the trial
- Only expose necessary ports

---

## 9. Quick deployment summary

### Offline computer

1. Install XAMPP
2. Place the project under htdocs
3. Start Apache
4. Run the PHP router on localhost:8000
5. Log in with `admin` / `admin123` and choose a new password when prompted (or reset it with `tools/reset_password.php`)
6. Use the app normally

### Online server

1. Deploy PHP app to a VPS or hosted server
2. Configure Apache/Nginx and PHP
3. Set DocumentRoot to the project directory
4. Enable rewrite/routing with [router.php](router.php)
5. Configure [.env](.env)
6. Enable HTTPS
7. Test login and sales flow
8. Set up backup automation

---

## 10. Final recommendation

For a shop that needs reliability:

- use the XAMPP local install as the main offline working environment
- keep an online VPS copy for remote access and staging
- use regular SQLite backups
- configure optional eTIMS submission only on the online environment with proper HTTPS

This gives you strong reliability and a smooth path from local to public deployment.
