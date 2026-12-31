Phase 1 — Completed

Phase 1 delivered the core security and backup work. White-label branding, the
setup wizard, and CSV import followed in Phase 2 (below). See `PHASES.MD` for
the full phase-by-phase record.

### Security

- CSRF tokens on every mutating API call, origin checks, login throttling, and
  hardening headers (CSP, `X-Content-Type-Options: nosniff`, frame and referrer
  policy).
- Default and admin-issued reset passwords are active immediately. There is no
  forced or self-service password-change screen.
- Sessions are revalidated against the users table on every request, so deleted
  or deactivated accounts lose access. The session ID is regenerated on login to
  prevent fixation.
- Path-traversal protection in `router.php`: encoded `..` and NUL paths are
  rejected, static files are confined to `public/`, and internal `api/` helpers
  are not web-reachable. This also applies to the PHP built-in server, where `.htaccess`
  rules do not run.
- Deny-all `.htaccess` files remain as defence in depth for Apache deployments.
- Database exception details are no longer returned to clients; they are written
  to `data/logs/app.log` instead.
- Blank `.env` entries no longer override built-in defaults (for example an empty
  `COMPANY_NAME` falls back to the built-in value).

### Backups And Restore

- Automatic daily backup on the first authenticated request, with pruning of old
  automatic backups (default keep: 30).
- Manual create, download, restore, and delete from **Reports & Backups**.
- Restore keeps a `pre_restore` safety copy, and now validates the candidate file
  first: `PRAGMA integrity_check` must pass and the required tables must exist.
  Corrupt or foreign files are rejected before the live database is touched.
- Verified end-to-end by `tests/restore_e2e.php`, including the corrupt-backup
  rejection path.

### Packaging And Release

- `powershell -ExecutionPolicy Bypass -File packaging\build-installer.ps1`
  produces the one-click installer `dist/Dukani-POS-<version>-setup.exe` from the
  bundled-PHP portable build, signs it, and rewrites `dist/SHA256SUMS.txt`.
- The script compiles `packaging/launcher/DukaniPosLauncher.cs` into
  `dukani-pos.exe`, which starts the bundled server on the first free port
  (8000-8010), waits for it to answer, opens the browser, and supports `--stop`.
  The launcher now supervises the server: the open POS page sends heartbeats
  (`api.php?action=heartbeat`) and a goodbye when the tab/window closes, and the
  server stops after a short grace period (or a two-minute stale heartbeat
  fallback) so the port is released with the app.
- The installer places the app in `Program Files\Dukani-POS` and grants standard
  users write access to `data`, `data\backups`, `data\logs`, and
  `public\uploads`. The database stays in `data` across upgrades, and the
  uninstaller asks before deleting it.
- Signing uses the newest code-signing certificate in `Cert:\CurrentUser\My`.
  If there is none, a self-signed development certificate is created, so
  Windows still shows "Unknown publisher" until a purchased OV/EV certificate is
  installed. Pass `-CertThumbprint <thumbprint>` to pick a specific certificate
  and `-SkipSign` to build unsigned. The public certificate is exported to
  `dist/Dukani-POS-code-signing.cer`.
- `powershell -ExecutionPolicy Bypass -File packaging\build-portable.ps1`
  still creates `dist/Dukani-POS-<version>.zip` on its own; add `-BundlePhp` to
  include a local PHP runtime.
- The launcher starts `php.exe` minimized (not `php-win.exe`, which cannot host
  the built-in server on PHP 8.5), disables OPcache, and uses the `DUKANIPOSID`
  session cookie.
- Packages exclude `tools/`, `tests/`, `data/`, `.env`, `.opencode`, signing
  keys, and `PHASES.MD`.

### Phase 1 Test Suites

Run from the project root with the bundled runtime config:

```powershell
php -c .\php-runtime.ini tests\phase1_smoke.php
php -c .\php-runtime.ini tests\restore_e2e.php
```

The HTTP suite starts and stops its own server on port 8011:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\run_http_smoke.ps1
```

To run it against an already-running server, start
`php -c .\php-runtime.ini -S 127.0.0.1:8011 router.php` and run
`tests\http_smoke.ps1` directly.

Coverage at completion: 18 Phase 1 smoke checks, 16 restore checks, and HTTP
checks (including traversal, CSRF, immediate login, backup/restore, CSV import,
and password-reset endpoints). The licensing state and gate suites are listed
under "Licensing Restored" at the end of this file.

## Phase 2 — Completed

### White-Label Branding

- Company name, email, phone, location, tagline, logo path, receipt footer, and
  brand colour are stored in `app_settings` and read through `company_profile()`.
- The app title, login screen, sidebar logo, header subtitle, CSS brand colour,
  receipts, and quotation receipts all use the saved profile.
- **Settings → Business profile & branding** edits the same fields later, and
  changes apply immediately without a restart.

### First-Run Setup Wizard

- After an admin signs in, the setup wizard opens while `setup_completed` is not `1`.
- It collects the business profile and the first branch, then saves everything
  through the `save_setup` API action.
- **Later** hides the wizard without marking setup complete, so it returns on the
  next sign-in.
- The product catalogue starts empty. Add products on the **Products** page or
  import them in bulk from **Admin → CSV import**; no demo products are created.

### CSV Import

- **Admin → CSV import** handles products, customers, and suppliers.
- Download a template, choose **Skip existing rows** or **Update existing rows**,
  preview every row first, then import. Nothing is written during preview.
- Validation errors block the whole file. Commits run in one transaction, so a
  failed import never leaves a partial file behind.
- Product updates change descriptive fields and prices but never overwrite stock.
- Limits: 5,000 data rows per file, 200 preview rows shown.
- **Admin → Data exports** downloads current cash flow, analytics, quotation,
  customer, supplier, and product data as CSV. Analytics and cash flow use the
  selected report periods; exports include all matching records.
- Product buying prices and analytics cost figures remain restricted by the
  user's cost-view permission.

### Money And Checkout Safety

- Monetary values are stored as integer minor units (cents) to avoid floating
  point arithmetic errors; API responses convert amounts back to display units.
- Checkout recalculates prices, discounts, VAT, totals, and change on the server
  using current product records. It validates payment inputs and checks stock
  again inside the sale transaction before deducting inventory.
- Checkout requests require an idempotency key. Retrying the same request returns
  the original result instead of creating a duplicate sale; reusing a key with
  different sale details is rejected.
- Sales, stock deductions, stock ledger entries, and the saved checkout result
  are committed together, so failed checkouts do not leave partial updates.

### Roles, Sessions, And Audit History

- **Admin → Role & session settings** controls the idle session timeout
  (5–1,440 minutes) and Manager/Employee permissions for voiding sales, viewing
  cost prices, deleting records, and maximum discount percentages. Admin
  permissions remain unrestricted.
- Session permissions and account status are checked against the database on
  authenticated requests. Password resets invalidate existing sessions.
- Administrative and business actions—including sales, user/password changes,
  imports, settings, and backup operations—are recorded in the audit log.
  Admins can search and page through the log in the app.

### Health, Integrity, And Application Logs

- The health endpoint provides a basic availability check. Admin **System
  health** reports SQLite integrity, foreign-key violations, the latest
  integrity-check findings, the last backup, and application-log size.
- Scheduled integrity checks inspect SQLite, foreign keys, stock totals against
  the movement ledger, and negative stock; findings are stored and surfaced to
  admins.
- Application logs use structured JSON lines, redact sensitive messages, and
  rotate at a size limit.

### Account Recovery

- Admins can reset any user's password from **Admin → Employee accounts**.
  A strong temporary password is shown once and the user is signed out. Admins
  can also reset their own account and sign in again with the new password.
- Break-glass CLI recovery works without the web server or a session:

```powershell
php -c .\php-runtime.ini tools\reset_password.php --user=admin
php -c .\php-runtime.ini tools\reset_password.php --user=admin --password="NewSecret123!"
```

- Omitting `--password` generates a temporary password and prints it once. The
  script clears login lockouts, bumps `session_version`, and writes an audit entry.

### Phase 2 Test Suites

```powershell
php -c .\php-runtime.ini tests\phase2_smoke.php
php -c .\php-runtime.ini tests\cli_reset_e2e.php
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\run_http_smoke.ps1
```

The suites cover Phase 2 behavior, CLI password recovery, HTTP login without a
forced-change gate, CSRF, health headers, backups, imports, and password-reset
session invalidation. Phase 2 smoke checks also cover money conversion,
permissions, integrity checks, structured logging, and the one-time admin
credential reset.

## Phase 3 — Completed

### Business Analytics

- The Analytics screen is a period report driven by a single `analytics` API
  action (`lib/analytics.php`). Periods are **Today**, **7 days**, **This
  month**, **Last month**, **This quarter**, **This year**, plus a custom date
  range.
- Every figure uses confirmed money only (`sales.status = 'COMPLETED'`).
  Voids and discounts are reported as separate metrics and never inflate revenue.
- Each KPI shows a comparison (vs the previous period, same period last month,
  or same period last year) or an explicit **No comparison** label when there is
  no base to compare against.
- Report sections: sales summary, revenue trend (daily or monthly buckets) and
  hourly sales for today, money in (cash/M-Pesa/discounts/voids/
  VAT collected), top products by revenue and units, top cashiers, inventory,
  expenses by category (the Expenses form plus manual cash-movement expenses)
  using a fixed 21-line chart of accounts, category and brand sales mix,
  customer counts with top customers, and an eTIMS compliance strip. Admins
  also see the period's individual expense entries with an Edit action, so a
  wrong category or amount can be fixed without leaving the report.
- Cost-derived figures — gross profit, gross margin, inventory at cost, and
  potential margin — require the `cost.view` permission. Managers and employees
  without it see **Restricted** tiles instead of numbers.
- Gross profit is estimated from each product's current `buying_price` and is
  labelled accordingly. Accurate historical profit needs the deferred
  `sale_items.cost_price` snapshot (see `PHASES.MD`, Phase 6).
- Inventory value is a snapshot at current prices, not period movement, and the
  page says so.
- Empty periods render explicit empty states rather than blank panels or zeros
  without context.
- Dates are grouped in the shop timezone (`Africa/Nairobi`), while timestamps
  remain stored in UTC, so late-evening and early-morning sales land on the
  correct local day.
- **Stock analytics** now shows a summary strip (products, low/out of stock,
  inventory at cost and retail, potential margin) above the supplier
  sell-through table, with the same cost permission gating.
- Indexes on `sales.created_at`, `sales(status, created_at)`, and
  `expenses.created_at` keep the period queries responsive.


### Phase 3 Test Suite

```powershell
php -c .\php-runtime.ini tests\analytics_smoke.php
```

Covers period maths (including quarter/last-month/custom ranges), shop-local day
boundaries, confirmed-money filtering, comparison deltas, cost-permission gating,
breakdowns (including manual cash-movement expenses), compliance counts, and
empty-period behavior. 51 checks.

## Phase 4 — Completed

### Restocking And Stock Movements

- **Products → Restock** adds received units to an existing product. Select the
  product, enter units received, and optionally record a delivery note/invoice
  and a new buying price.
- Restocking updates `products.quantity` and `products.supplied_quantity` inside
  one transaction, so live stock and Stock Analytics sell-through stay aligned.
- Purchase-order receiving uses the **same primitive** (`stock_add_units()` in
  `lib/stock.php`), so both entry points move stock, supplied quantity, price,
  and movement history identically. PO receipts appear in Recent stock
  movements as `RESTOCK` rows tagged with the PO number.
- Every restock writes a `stock_movements` row with reason `RESTOCK`, the
  reference, the acting user, and a timestamp, plus a `RESTOCK_PRODUCT` audit
  entry (PO receipts audit as `RECEIVE_PURCHASE_ORDER` instead).
- **Recent stock movements** on the Products page shows opening stock, sales,
  voids, and restocks, newest first. This is also the quickest way to verify a
  restock was recorded.
- Optional buying-price updates apply to the product cost used by inventory and
  current profit reporting. Historical profit remains affected by the deferred
  cost snapshot (see Phase 6).
- Restocking and movement history are restricted to ADMIN and MANAGER; employees
  do not see the panels and the API rejects their requests. The Products page
  itself stays visible to employees for browsing.
- Indexes on `stock_movements(product_id)` and `stock_movements(created_at)` keep
  the ledger and integrity checks responsive.
- Duplicate submissions are limited by disabling the submit button while saving;
  there is no server-side idempotency key. Restocking does not create purchase
  orders or supplier invoices; that remains the deferred G5 work.

### Phase 4 Test Suite

```powershell
php -c .\php-runtime.ini tests\restock_smoke.php
```

Covers stock and supplied-quantity updates, movement and audit entries, optional
buying-price changes, invalid input handling with no partial writes, movement
history, role checks, and the analytics inventory link. 38 checks.

## Phase 5 — Completed

### Employee Workspace

- Employee accounts now open on **Sales** and only see **Sales**, **Products**,
  **Quotations**, and **Settings** in the sidebar. **Dashboard** and
  **Customers & Suppliers** are ADMIN/MANAGER pages.
- The Products page is catalogue-only for employees: the **Add product** form is
  hidden, while the product list stays visible. Restock and stock movement panels
  remain hidden as before.
- The **Recent sales** panel on the Sales page is limited to ADMIN and MANAGER;
  employees see the checkout and held sales only.
- **Customers & Suppliers** records can be edited in place. The **Edit** action
  opens a small form for name, phone, email, and KRA PIN, then refreshes the
  table. Sales keep their original customer-name snapshot, so receipts do not
  change retroactively.
- **Quotations** can be edited by ADMIN and MANAGER. The **Edit** action changes
  the customer name and KRA PIN, adds or removes products, and adjusts
  quantities. Existing lines keep their name/price snapshots, new lines use the
  current product price, and totals/VAT are recalculated. Converted quotations
  are locked because they already produced a sale.
- **Cash Flow** shows a combined **Expenses & cash movements** table for the
  selected period. Admins can edit an expense or manual cash movement in place;
  managers can read the table but see no Edit action. Summary cards and the
  chart refresh after each edit.
- The **Manual cash movement** form on Cash Flow has a category dropdown.
  Choosing **EXPENSE** lists the 21 standard business expense categories (Stock
  Purchase, Freight & Clearing, Rent & Rates, Utilities, and the rest); choosing
  **INCOME** swaps it for a free-text category. The same list drives the Admin
  expense form and the entry editor, so Analytics → Expenses groups spending
  consistently and lists the categories that had no spend in the period.
- **Employees and Branches** on the Admin page can be edited by ADMIN and
  MANAGER, with **Delete** reserved for admins. Managers can open the Admin page
  for these tables, while account creation, expense entry, reset, CSV import,
  system health, and audit history stay hidden and API-protected for admins.
  The duplicate expenses table was removed from the Admin page.
- **Products** rows have an **Edit** action for ADMIN and MANAGER. It changes
  the selling price, buying price, VAT rate, name, SKU, category, brand, branch,
  supplier, and reorder level while leaving stock quantity, supplied quantity,
  and stock movements untouched. Buying price is only shown and changed for
  roles with `cost.view`, so managers keep an unseen cost intact. Completed
  sales and quotations keep their own price/name snapshots, and each edit
  writes an `UPDATE_PRODUCT` audit entry with the old and new values plus an
  optional note. Stock still moves only through Restock.
- Products can be **deleted** by ADMIN and MANAGER from the Delete button next
  to Edit. The confirmation names any stock that will be discarded. A product
  is only removable while no sale, quotation, purchase order, or return refers
  to it, so receipts, quotations, and orders never point at a missing row;
  deleting writes a `DELETE_PRODUCT` audit entry including the SKU, name, and
  discarded units.
- **Quotations can be deleted** by roles with the `records.delete` permission
  via the **Delete** action in the quotation history. Deleting an unprocessed
  quotation removes its lines; deleting a converted quotation keeps the sale
  and its receipt but clears the stale quotation link first, so the sale stays
  intact. Each deletion writes a `DELETE_QUOTATION` audit entry.
- **Data exports** on the Admin page download the current data as CSV: cash
  flow, analytics, quotations, customers, suppliers, and products. Analytics
  and cash-flow exports follow the selected report periods, and every matching
  record is included — not just the 300 rows the on-screen tables show.
  Buying prices and analytics cost figures stay hidden for roles without
  `cost.view`, amounts are written in display units, spreadsheet-formula
  strings are escaped, and each export writes an `EXPORT_CSV` audit entry.
- The allowed page list is issued by the server (`role_pages()` in `lib.php`) at
  login and on session refresh. The browser also re-checks it, so a stale or
  manually opened page falls back to the role's first allowed page.
- The API enforces the same boundary: employees cannot add products, create
  suppliers, or list customers, suppliers, sales, or sale items. Those requests
  are rejected with 403.
- Managers and admins otherwise keep their existing workspace.

### Phase 5 Test Suites

```powershell
php -c .\php-runtime.ini tests\phase5_smoke.php
php -c .\php-runtime.ini tests\people_smoke.php
php -c .\php-runtime.ini tests\quotation_edit_smoke.php
php -c .\php-runtime.ini tests\cashflow_smoke.php
php -c .\php-runtime.ini tests\staff_smoke.php
php -c .\php-runtime.ini tests\product_edit_smoke.php
php -c .\php-runtime.ini tests\csv_export_smoke.php
```

The first covers employee page restrictions, manager/admin access, unknown roles,
and the API role gates for product creation, supplier creation, customer/supplier
lists, and sales history (22 checks). The second covers customer and supplier
editing, audit entries, validation, and no-change behavior on rejected edits
(27 checks). The third covers quotation line add/remove, quantity changes, price
snapshots, customer name/KRA PIN updates, totals, converted-quote locking,
quotation deletion with preserved sales, and role enforcement (47 checks). The
fourth covers the combined cash-flow ledger, expense and cash-movement edits,
audit entries, validation, admin-only editing, and the report/ledger link used
by exports (49 checks). The fifth covers employee and branch edits, unique branch
names, validation, admin-only deletion, and manager access (52 checks). The
sixth covers product price and detail edits, preserved stock and sale snapshots,
partial updates, manager cost restrictions, SKU uniqueness, validation, and API
role gates (69 checks). The seventh covers live CSV exports: full record sets,
report periods, cost visibility, formula escaping, money units, validation, and
API role gates (15 checks).

## Phase 6 — Completed

### Cost Snapshots And Branch Analytics

- Every sale line now stores a **cost snapshot** (`sale_items.cost_price`),
  captured at checkout and at quotation conversion from the product's buying
  price at the moment of sale. Gross profit uses the snapshot first and falls
  back to the current buying price for older sales, so historical margins no
  longer move when prices are edited.
- Every sale also records the **branch** (`sales.branch_id`), resolved from the
  signed-in user's branch. The Analytics page has a **by-branch** table with
  transactions and revenue per branch; sales made before this release read as
  "Unassigned".

### Payment Methods And Credit

- Checkout accepts **Cash, M-Pesa, Card, Bank, Mobile Money, Voucher, and
  Credit** (the shared `PAYMENT_METHODS` list in `config.php`). Cash keeps its
  change logic, and the remaining methods (including M-Pesa) are recorded as
  fully paid direct payments.
- **Credit** requires a saved customer and records any unpaid remainder on the
  customer's balance. The **People** page shows each customer's credit balance
  and a **Customer payments** form (ADMIN/MANAGER): a payment reduces the
  balance, is allocated oldest-first across the customer's unpaid credit sales
  (so each sale's paid amount tracks money actually received), and cash
  payments also log a cash income entry in the Cash Flow ledger.
- Quotation conversion supports every payment method, with the same Cash/Credit
  amount rules.
- The checkout form has a **saved-customer picker** fed by a lightweight
  `customer_options` API (id, name, phone only). Picking a customer snapshots
  the name and links the sale; typing a name still works for walk-ins.
  Analytics keeps its walk-in estimate for unnamed sales.

### Returns

- Returns are now recorded against a specific sale line with quantity caps so
  a line cannot be returned more times than it sold. Each return restocks the
  units through a `RETURN` stock movement, keeps the product link for
  analytics, and writes an audit entry. ADMIN/MANAGER only.
- Every return records a **refund method** (`Cash`, `M-Pesa`, `Card`, `Bank`,
  `Mobile Money`, `Voucher`, or `None` for an exchange). The panel defaults to
  the way the customer paid; credit sales default to `None` because they never
  took money in. Cash refunds are subtracted from the open shift's expected
  cash.
- The Sales page has a **Returns** panel: enter a receipt number, pick the line
  and quantity, add a reason, choose the refund method, and record. A
  recent-returns table sits below with the refund method per row.

### Purchase Orders

- Purchase orders carry **line items** with per-line unit cost. Create an order
  from the Products page: pick a supplier, add product lines (defaulting to the
  product's buying price), set an expected date and notes.
- **Receiving** is per line and can be partial: units go into live stock
  through the shared restock primitive (the same one the Products page uses),
  supplied quantity increases, and you can
  optionally update the buying price. The order moves OPEN → PARTIAL →
  RECEIVED automatically. Orders that have not received anything can be
  cancelled. ADMIN/MANAGER only.
- **Supplier credit is automatic.** Unless the receiving dialog's *Paid upfront*
  box is ticked, each receipt adds the received value (units × the line's unit
  cost, or the new buying price when one is entered) to the supplier's balance,
  so goods taken on credit create a payable. The People page has a **Supplier
  payments** form: pick a supplier, enter the amount and channel, and the
  balance drops straight away. Cash payments also log a `Supplier payment`
  cash expense so the Cash Flow ledger shows the money leaving the till.
  Payments above the balance, and suppliers with nothing owed, are rejected.
  These balance changes are not audited yet.

### Supplier Payments

- The **Supplier payments** form on Customers & Suppliers lists suppliers the
  business owes first (`Nairobi Cement Ltd · we owe KES 5,000.00`) and settled
  suppliers as `nothing owed`. Every payment is stored in `supplier_payments`
  with its method and reference. ADMIN/MANAGER only.

### Cash Shifts

- Any signed-in user can open a **cash shift** with an opening float from the
  Sales page and close it by declaring the cash in the till. Expected cash is
  the opening float plus that cashier's completed cash sales and cash income
  (manual INCOME movements), minus cash paid out of the till during the shift
  (manual EXPENSE movements, supplier payments, and cash refunds on returns).
  The close records the variance (short/over). One open shift per user.
- Returns recorded before refund methods existed have no method stored, so they
  are not counted against expected cash.
- The Cash Flow page shows the **shift history** with float, expected,
  declared, and variance per shift.

### Receivables And Analytics

- The Analytics report and the Cash Flow page both show **receivables**:
  outstanding credit, ageing buckets (0–30, 31–60, 61–90, and 90+ days), and
  the largest debtors.
- Analytics also gained a **by payment method** mix table, **returns refunded**
  figures for the period, and the branch table described above.

### Full-Field Product And Supplier Editing (Admin Only)

- The Admin page has an **Edit products & suppliers** panel (admins only).
  Pick a product and every column is editable: SKU, barcode, name, category,
  brand, image paths, warehouse, branch, supplier, buying and selling prices,
  VAT rate, reorder level, stock quantity, and supplied quantity. A stock
  quantity change is recorded as an `ADJUSTMENT` movement with the note as the
  reference, so the movement ledger stays truthful.
- Suppliers can be edited the same way: name, phone, email, KRA PIN, and the
  balance the business owes them. Customers get the same treatment: name,
  phone, email, KRA PIN, and the **credit balance** they owe the business —
  so admins can add credit to a customer or correct a balance without running
  a Credit sale (a blank balance keeps the current value).
- Every change is written to the audit log with the note attached. The six
  backing API actions (`admin_product_detail`, `admin_update_product`,
  `admin_supplier_detail`, `admin_update_supplier`, `admin_customer_detail`,
  `admin_update_customer`) are gated to ADMIN and reject managers and
  employees with 403.

### Phase 6 Test Suite

```powershell
php -c .\php-runtime.ini tests\phase6_smoke.php
php -c .\php-runtime.ini tests\admin_edit_smoke.php
```

Covers the cost snapshot and buying-price fallback, branch capture and the
"Unassigned" bucket, credit remainder arithmetic, FIFO payment allocation with
sale settlement, balance/cash-transaction effects, receivables ageing, return
recording with restock and movement caps, purchase order create/receive/cancel
with stock and price effects, supplier balance crediting on receipt (including
the paid-upfront skip), supplier payments with cash expenses, the shared
restock primitive behind receiving, shift open/close with expected cash
(including cash in, cash out, and cash refunds) and variance, refund methods on
returns, the payment-method allow-list,
customer capture in checkout and the idempotency hash, API role gates, the
business reset (children-first deletes under enforced foreign keys), and the
analytics payload shape (96 checks). The admin
editor suite covers the ADMIN-only gates, detail loading, full-column product
edits with ADJUSTMENT movements, supplier and customer edits including the
balances, validation failures, duplicate SKU handling, no-change saves, and
audit entries (47 checks).

## Phase 7 - Inspection

### Product Categories

- Product add, product edit, and admin product forms now use a **Category**
  dropdown with the shared `PRODUCT_CATEGORIES` list: General, Food & Beverages,
  Electronics, Clothing, Pharmacy, Hardware, Stationery, Agriculture, Beauty,
  and Other.
- Existing products whose stored category predates the list keep their legacy
  value selectable while editing, so no catalogue data is rewritten or lost.

### VAT Return

- The Analytics page has a **VAT Return** card for the selected report period:
  Taxable Sales (16%), Output VAT (red), Input VAT (Purchases) (green), and a
  highlighted **VAT Payable to KRA** box with the filing date (the 20th of the
  month after the period ends, for example `File by: 20 Jan 2027`).
- Figures derive from completed period sales VAT and purchase/expense VAT
  (active purchase orders plus `Stock Purchase` expenses); input VAT above
  output VAT is shown as a credit rather than a negative payment.
- **Export CSV** downloads the same figures and labels, and the export endpoint
  is restricted to ADMIN and MANAGER.

### Image Pickers And Previews

- Product add/edit, admin product edit, branding settings, and the setup wizard
  keep their manual path inputs and add file pickers plus live previews.
- Uploads accept JPG, PNG, WebP, and GIF up to 2 MB, store generated filenames
  under `public/uploads/<folder>/` (products, barcodes, branding, general), and
  write an `UPLOAD_IMAGE` audit entry. The router serves uploaded images, and
  the installer grants standard users write access to `public/uploads`.
- Image fields stay compact like the original forms: path input, small Upload
  button, and a 46px thumbnail preview sit inline instead of stacking into tall
  blocks; no form behaviour or hidden fields changed.

### Local Server Lifecycle

- The desktop launcher now supervises the bundled PHP server: the POS page sends
  heartbeats every two seconds and a goodbye when the tab/window closes. The
  launcher stops the server after a short grace period (with a two-minute stale
  heartbeat fallback) and releases the port; `--stop` still stops it at once.
- Signals are gated by the `data/logs/runtime.supervise` flag, so hosted
  deployments do not write runtime heartbeat files.

### Sales Cart Product Images

- Each cart line shows the selected product's image beside its name, with the
  product's initial as a placeholder when no image is set or the image fails to
  load. Images are preserved through held sales and resume, and the layout is
  responsive on mobile.

### Sequential Default SKUs

- New products default to the next sequential SKU (`sku-0000001`,
  `sku-0000002`, ...). `next_product_sku()` scans existing `sku-#######` values
  (legacy custom SKUs do not shift the sequence), the product list returns
  `next_sku`, and the add-product form refills after each save.
- The server also generates the next SKU when creation omits one and rejects
  duplicate SKUs cleanly inside a transaction. Custom SKUs remain accepted.

### Payment Methods And Form Cleanup

- Checkout payment methods are now **Cash, M-Pesa, Card, Cheque, and Credit**:
  Mobile Money and Voucher were removed, and Bank was replaced by Cheque.
- Refund methods are **Cash, M-Pesa, Card, Cheque, and None**; customer and
  supplier payment channels are **Cash, M-Pesa, Card, and Cheque** via the shared
  `PAYMENT_CHANNELS` list. Legacy sales using Bank or Mobile Money map to
  Cheque or M-Pesa when a refund method is defaulted.
- The affected payment selects use the cleaned option lists; no other form
  fields or submission behaviour changed.

### Phase 7 Test Suite

```powershell
php -c .\php-runtime.ini tests\vat_return_smoke.php
php -c .\php-runtime.ini tests\image_upload_smoke.php
php -c .\php-runtime.ini tests\inspection_smoke.php
php -c .\php-runtime.ini tests\product_edit_smoke.php
php -c .\php-runtime.ini tests\phase6_smoke.php
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\run_http_smoke.ps1
```

Covers category lists, VAT Return arithmetic/export/role gates, image upload
validation and router serving, launcher heartbeat/goodbye endpoints, cart image
wiring, sequential SKUs, payment-method cleanup and compact image-field layout.
The full regression set (all PHP smoke suites, the site suite, and the HTTP
smoke suite) was run after these changes.

## Licensing Restored

- Offline Ed25519 licensing is active again per `BACKLOG.md`: 14-day trial,
  optional perpetual one-time-install keys or time-limited keys with a 7-day
  grace period, machine binding, revocation flag, optional hybrid check-in
  (`LICENSE_SERVER_URL`, blank by default), and the clock-rollback guard.
- `lib/license.php` restores the state machine, activation/deactivation, and a
  shared exempt-action list. `config.php` restores the `LICENSE_*` constants
  with the existing public key; `tools/make_license.php` issues keys from the
  private key kept outside packages.
- `api.php` returns `license` from `login` and `me` (with optional check-in on
  `me`), adds `license_status`, `license_activate`, and `license_deactivate`,
  gates non-exempt actions with `402 LICENSE_REQUIRED`, and accepts an optional
  key in `save_setup`. Exempt actions keep the license, setup, and backup/restore
  screens reachable while unlicensed.
- The app shell restores the license state banner, **Settings -> License** panel
  (status, machine ID, activate/remove), and the optional setup-wizard key field.
- New databases seed `install_id`, `trial_started_at`, and the `license_*`
  settings. Databases from 1.3.0 that still hold a stale trial start are migrated
  once: when no license is stored the trial restarts, so restoring licensing does
  not lock existing installs.
- `tests/license_states.php` covers every state and activation path;
  `tests/license_gate_http_smoke.ps1` verifies the HTTP 402 gate and exempt
  actions on an isolated server; `phase1_smoke`, `restore_e2e`, and the HTTP
  smoke suite now cover the restored licensing fields and endpoints.

```powershell
php -c .\php-runtime.ini tests\license_states.php
php -c .\php-runtime.ini tests\phase1_smoke.php
php -c .\php-runtime.ini tests\restore_e2e.php
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\license_gate_http_smoke.ps1
```

## Sales Site Licence Key Manager

- `site/lib.php` adds a `license_keys` table and helpers for generating,
  looking up, filtering, counting, status-changing and deleting site licence
  keys. Existing paid-order keys are backfilled once.
- Generated keys use the format
  `DKP-<TIER>-XXXXXX-XXXXXX-XXXXXX-XXXXXX` with 24 random characters mixing
  uppercase letters, digits and symbols (`!@#$%^&*+=?`), guaranteeing each
  character class is present. Paid orders use the same generator and register
  their key as `issued` with customer/order details.
- `site/admin.php` adds the **Licence keys** panel: generate per tier (1-50 at a
  time, optional customer/business/email/note), exact key status lookup, search
  and status/tier filters, mark active, revoke, restore, delete, copy button,
  and CSV export. Statuses are `unused`, `issued`, `active`, `revoked`.
- `site/tests/site_smoke.php` covers random key format/mixing, order-to-manager
  registration, batch generation, assigned keys, lookup, filters, status
  transitions, stats, deletion and validation errors.

- Site keys are signed with the POS Ed25519 private key:
  `DKP-<TIER>-XXXXXX-XXXXXX-XXXXXX-XXXXXX.<base64url-signature>` over
  `dukani-site-license-v1|<core>`. `lib/license.php` verifies these in
  `license_decode()` and maps `STR`/`BIZ`/`ENT` to starter/business/enterprise
  perpetual plans; legacy unsigned site keys are signed in place once the
  private key is available (`LICENSE_PRIVATE_KEY_FILE` overrides the default
  `tools/keys/private.key`).
- `run-site-admin.bat` launches the local site admin on port 8020, creates
  `site/.env` with random local-only secrets on first run, copies the admin
  token to the clipboard and opens `admin.php`.
- POS check-in sends the full licence key and activation forces an immediate
  check-in. The site exposes `/license/checkin` (`api.php?action=license_checkin`,
  routed by `site/router.php`, `.htaccess`, and documented for Nginx) which
  marks a matching `unused`/`issued` key `active` and leaves revoked/expired
  keys unchanged. The admin dashboard polls `admin.php?ajax=key_statuses` and
  refreshes itself when a key status changes. `run-pos.bat` defaults local
  `LICENSE_SERVER_URL` to `http://127.0.0.1:8020` unless `.env` sets it.
- `tests/site_key_e2e.php` generates keys through `site/lib.php` and verifies
  they activate the POS offline verifier (all three tiers plus tamper checks).
  `site/tests/site_smoke.php` also covers check-in state transitions and the
  admin live snapshot.

```powershell
php -c .\php-runtime.ini site\tests\site_smoke.php
php -c .\php-runtime.ini tests\site_key_e2e.php
```

## Release 1.4.0

- Bumped the POS app version (`APP_VERSION`), sales-site version, docs and
  installer version to **1.4.0**.
- Rebuilt the Windows installer and bundled-PHP portable zip with the restored
  Ed25519 licensing, sales-site key manager and automatic check-in update.
- Hardened `site/admin.php` with Post/Redirect/Get and a submit guard so
  reloading or auto-refreshing the dashboard can never resubmit **Generate
  keys** and create duplicate keys.
- `run-pos.bat` points local POS runs at the local site admin
  (`http://127.0.0.1:8020`) unless `.env` overrides `LICENSE_SERVER_URL`;
  packaged installs remain fully offline unless that setting is configured.

## Release 1.4.1

- Restyled the **Set up your shop** wizard into a sectioned, responsive layout
  with a dedicated logo upload/preview field and full-width optional license
  input.
- Added a forced password-change flow: fresh `admin` / `admin123` accounts,
  existing accounts still on `admin123`, newly created users, admin resets and
  CLI resets must choose their own password (at least 10 characters) before any
  other action. Password changes work while unlicensed, rotate the session id,
  and are written to the audit log.
- Hardened backup restore so automatic and manual snapshots restore reliably:
  new backups are self-contained rollback-journal files; validation and restore
  work on copies and leave no SQLite sidecars or staging files; the live swap is
  staged with automatic rollback; restore preserves the active license/trial,
  setup state, branding, security/backup settings, and the restoring admin's
  password and session. Older backups can no longer reset the admin password or
  invalidate the active session.
- Updated tests for forced password changes and added restore coverage for old
  snapshots, preserved installation state, corrupt files, sidecar cleanup and
  rollback, plus focused password-change and license-gate HTTP tests.
- Fixed the installed launcher supervisor so a reload/second tab clears its
  shutdown request instead of staying permanently in a short grace period, and
  a missed heartbeat alone no longer kills the bundled server during a busy or
  backgrounded session. Explicit `--stop` and page-close shutdown still work.
- Fixed remaining intermittent button/refresh issues: `api()` now reports
  non-JSON/network failures, session expiry, CSRF expiry and forced password
  changes cleanly; logout, backups, retry/sync, hold sale and proforma actions
  catch errors; reset-password modal close no longer double-reloads; and
  asset URLs are version+mtime cache-busted while HTML/JS/CSS are served with
  `Cache-Control: no-store`, `Pragma: no-cache` and `Expires: 0`.
- Fixed role consistency: MANAGER can now load the Reports sync queue
  (`list&table=sync_queue` matches `retry_sync`/Reports visibility), and the
  Returns panel is hidden from EMPLOYEE accounts that cannot use returns.
- Added `tests/role_matrix_http_smoke.ps1` (run from `run_http_smoke.ps1`) to
  cover MANAGER/EMPLOYEE access and denial matrices, employee Returns gating,
  asset no-store headers/cache-busting, and sync-queue role regression.
- Bumped the app, sales-site, docs and installer version to **1.4.1**.

```powershell
php -c .\php-runtime.ini site\tests\site_smoke.php
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\run_http_smoke.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\license_gate_http_smoke.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\password_change_http_smoke.ps1
```

## Release 1.4.1.1

- Restricted EMPLOYEE access to completed sales to the current business day;
  employee sales lists and receipts now exclude previous-day and voided sales.
- Required active ADMIN or MANAGER credentials for every sale void and for
  employee receipt reprints, enforced server-side with
  `SUPERVISOR_AUTH_REQUIRED` / `SUPERVISOR_AUTH_FAILED` responses and audited
  with both the actor and authorizing supervisor.
- Added a supervisor authorization modal for reprint and void actions while
  checkout and quotation conversion now return a printable receipt payload so
  first print does not prompt for credentials.
- Allowed deleting a product whose only sales were voided: voided sale lines
  are cleared with the product while the voided sale header remains for void
  reporting and audit history; active sale/quotation/purchase/return references
  still block deletion.
- Added `tests/employee_sales_http_smoke.ps1` (included in
  `tests/run_http_smoke.ps1`) and extended `phase2`, `phase5`,
  `product_edit_smoke` and `role_matrix_http_smoke.ps1` coverage.
- Bumped the app, sales-site, docs and installer version to **1.4.1.1** and
  rebuilt the Windows installer and bundled-PHP portable zip.

```powershell
php -c .\php-runtime.ini tests\product_edit_smoke.php
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\employee_sales_http_smoke.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File .\tests\run_http_smoke.ps1
```