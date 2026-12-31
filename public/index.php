<?php
require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../lib/security.php';
init_db();
security_send_headers();
$company = company_profile();
$brandColor = preg_match('/^#[0-9a-fA-F]{6}$/', $company['color']) ? $company['color'] : '#a70437';
$defaultBranch = db()->query('SELECT name, location, phone FROM branches ORDER BY id LIMIT 1')->fetch() ?: ['name' => 'Main', 'location' => $company['location'], 'phone' => $company['phone']];
$styleVersion = APP_VERSION . '-' . (string)@filemtime(__DIR__ . '/assets/styles.css');
$scriptVersion = APP_VERSION . '-' . (string)@filemtime(__DIR__ . '/assets/app.js');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($company['name'], ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="icon" type="image/png" href="<?= htmlspecialchars($company['logo'], ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="assets/styles.css?v=<?= htmlspecialchars($styleVersion, ENT_QUOTES, 'UTF-8') ?>">
    <style>:root{--brand:<?= htmlspecialchars($brandColor, ENT_QUOTES, 'UTF-8') ?>}</style>
</head>
<body>
<main id="login" class="login-screen">
    <section class="login-panel">
        <img id="loginLogo" src="<?= htmlspecialchars($company['logo'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($company['name'], ENT_QUOTES, 'UTF-8') ?>" class="login-logo">
        <form id="loginForm" class="stack">
            <label>Username<input name="username" autocomplete="username"></label>
            <label>Password<input name="password" type="password" autocomplete="current-password"></label>
            <button class="primary" type="submit">Sign in</button>
        </form>
    </section>
</main>

<section id="app" class="app hidden">
    <aside class="sidebar" id="sidebar" aria-label="Main navigation">
        <button id="sidebarToggle" class="sidebar-toggle" type="button" aria-label="Collapse menu" aria-expanded="true" title="Collapse menu">
            <svg class="menu-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
            <span class="menu-label">Menu</span>
            <svg class="menu-chevron" viewBox="0 0 24 24" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
        </button>
        <nav id="nav"></nav>
        <button id="logoutBtn" class="ghost" aria-label="Sign out" title="Sign out">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/></svg>
            <span class="nav-label">Sign out</span>
        </button>
    </aside>
    <section class="workspace">
        <div id="licenseBanner" class="license-banner hidden"></div>
        <header class="topbar">
            <div>
                <h1 id="pageTitle">Dashboard</h1>
                <p id="companySubtitle"><?= htmlspecialchars(trim($company['name'] . ' · ' . $company['email'] . ' · ' . $company['location'], ' ·'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <div class="topbar-actions">
                <div class="connection-pill offline" id="connectionPill">Offline</div>
                <div class="user-pill" id="userPill"></div>
            </div>
        </header>

        <section id="dashboard" class="view"></section>

        <section id="sales" class="view hidden">
            <div class="sales-grid">
                <section class="panel">
                    <div class="toolbar">
                        <input id="productSearch" class="search" placeholder="Scan barcode or search SKU/name">
                        <button id="clearCart" class="secondary">Clear</button>
                    </div>
                    <div id="productTiles" class="product-grid"></div>
                </section>
                <section class="panel checkout">
                    <h2>Cart</h2>
                    <div id="cartLines" class="cart-lines"></div>
                    <div class="checkout-form">
                        <select id="customerSelect" aria-label="Saved customer">
                            <option value="" selected>Walk-in Customer</option>
                        </select>
                        <input id="customerName" placeholder="Customer name">
                        <select id="paymentMethod">
                            <option value="" selected>Select payment method</option>
                            <?php foreach (PAYMENT_METHODS as $method): ?>
                            <option><?= htmlspecialchars($method, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p id="creditHint" class="muted hidden">Amount paid below the total records the remainder as credit on the customer account.</p>
                        <input id="discount" type="number" min="0" step="0.01" placeholder="Discount">
                        <input id="amountPaid" type="number" min="0" step="0.01" placeholder="Amount paid">
                    </div>
                    <div class="totals" id="totals"></div>
                    <div class="button-row">
                        <button id="holdSale" class="secondary" type="button">Hold sale</button>
                        <button id="proforma" class="secondary" type="button">Proforma</button>
                        <button id="checkoutBtn" class="primary complete-sale" type="button">Complete sale</button>
                    </div>
                </section>
            </div>
            <section class="panel held-sales-panel">
                <div class="section-heading"><h2>Held sales</h2><span class="muted">Continue a sale saved for later</span></div>
                <div id="heldSalesList"></div>
            </section>
            <section class="panel held-sales-panel" id="recentSalesPanel">
                <h2>Recent sales</h2>
                <div id="salesHistoryTable" class="table-wrap"></div>
            </section>
            <section class="panel held-sales-panel" id="returnsPanel">
                <div class="section-heading">
                    <div>
                        <h2>Returns</h2>
                        <span class="muted">Restock returned units and record the refund</span>
                    </div>
                </div>
                <div class="toolbar">
                    <input id="returnReceipt" class="search" placeholder="Receipt number">
                    <button id="returnLookup" class="secondary" type="button">Load receipt</button>
                </div>
                <div id="returnSaleItems" class="table-wrap"></div>
                <div class="toolbar hidden" id="returnSubmitRow">
                    <input id="returnReason" maxlength="200" placeholder="Reason for the return">
                    <select id="returnRefundMethod" title="How the refund is paid back">
                        <?php foreach (REFUND_METHODS as $refundMethod): ?>
                        <option><?= htmlspecialchars($refundMethod, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button id="returnSubmit" class="primary" type="button">Record return</button>
                </div>
                <h3>Recent returns</h3>
                <div id="returnsTable" class="table-wrap"></div>
            </section>
            <section class="panel held-sales-panel" id="cashShiftPanel">
                <div class="section-heading">
                    <div>
                        <h2>Cash shift</h2>
                        <span class="muted">Reconcile the till at opening and close</span>
                    </div>
                </div>
                <div id="shiftCurrent"></div>
                <div class="toolbar" id="shiftOpenForm">
                    <input id="shiftOpeningFloat" type="number" min="0" step="0.01" placeholder="Opening float">
                    <button id="shiftOpenBtn" class="primary" type="button">Open shift</button>
                </div>
                <div class="toolbar hidden" id="shiftCloseForm">
                    <input id="shiftCashDeclared" type="number" min="0" step="0.01" placeholder="Cash declared">
                    <button id="shiftCloseBtn" class="danger" type="button">Close shift</button>
                </div>
            </section>
        </section>

        <section id="products" class="view hidden">
            <form id="productForm" class="panel form-grid">
                <input id="productSku" name="sku" maxlength="80" placeholder="SKU" autocomplete="off" required>
                <input name="barcode" placeholder="Barcode">
                <input name="name" placeholder="Product name" required>
                <select name="category" required aria-label="Product category">
                    <option value="">Select category</option>
                    <?php foreach (PRODUCT_CATEGORIES as $category): ?>
                    <option value="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <input name="brand" placeholder="Brand">
                <div class="image-field">
                    <input id="productImagePath" name="image_path" placeholder="Product image path" data-image-path-preview="productImagePreview">
                    <label class="image-file-label" title="Upload product image">Upload<input class="image-file" type="file" accept="image/png,image/jpeg,image/webp,image/gif" data-image-folder="products" data-image-target="productImagePath" data-image-preview="productImagePreview"></label>
                    <img id="productImagePreview" class="image-preview hidden" alt="Product image preview">
                </div>
                <div class="image-field">
                    <input id="productBarcodeImagePath" name="barcode_image_path" placeholder="Barcode image path" data-image-path-preview="productBarcodeImagePreview">
                    <label class="image-file-label" title="Upload barcode image">Upload<input class="image-file" type="file" accept="image/png,image/jpeg,image/webp,image/gif" data-image-folder="barcodes" data-image-target="productBarcodeImagePath" data-image-preview="productBarcodeImagePreview"></label>
                    <img id="productBarcodeImagePreview" class="image-preview hidden" alt="Barcode image preview">
                </div>
                <input name="warehouse" placeholder="Warehouse" value="Main">
                <input name="branch" placeholder="Branch" value="Main">
                <input name="buying_price" type="number" min="0" step="0.01" placeholder="Buying price" required>
                <input name="selling_price" type="number" min="0" step="0.01" placeholder="Selling price" required>
                <input name="vat_rate" type="number" min="0" max="1" step="0.01" value="0.16" placeholder="VAT rate (0.16 = 16%)" required>
                <input name="quantity" type="number" min="0" step="1" placeholder="Stock quantity" required>
                <input name="reorder_level" type="number" min="0" step="1" placeholder="Reorder level" value="5">
                <div class="supplier-picker"><select name="supplier_id" id="productSupplier"><option value="">Supplier (optional)</option></select><button id="newSupplierBtn" class="secondary" type="button">New supplier</button></div>
                <div id="newSupplierFields" class="supplier-fields hidden"><input id="newSupplierName" placeholder="New supplier name"><input id="newSupplierPhone" placeholder="Supplier phone"><input id="newSupplierEmail" type="email" placeholder="Supplier email"><input id="newSupplierKraPin" placeholder="Supplier KRA PIN"></div>
                <button class="primary">Add product</button>
            </form>
            <section id="restockPanel" class="panel restock-panel hidden">
                <div class="section-heading">
                    <div>
                        <h2>Restock</h2>
                        <span class="muted">Add received units and record the movement</span>
                    </div>
                </div>
                <form id="restockForm" class="form-grid restock-form">
                    <select id="restockProduct" name="product_id" required><option value="">Select product</option></select>
                    <input id="restockQuantity" name="quantity" type="number" min="1" max="100000" step="1" placeholder="Units received" required>
                    <input id="restockReference" name="reference" maxlength="120" placeholder="Delivery note / invoice">
                    <input id="restockBuyingPrice" name="buying_price" type="number" min="0" step="0.01" placeholder="New buying price (optional)">
                    <button id="restockSubmit" class="primary" type="submit">Add stock</button>
                </form>
                <p id="restockSummary" class="muted"></p>
            </section>
            <section id="stockMovementsPanel" class="panel hidden" style="margin-top:16px">
                <div class="section-heading">
                    <div>
                        <h2>Recent stock movements</h2>
                        <span class="muted">Opening stock, sales, voids, and restocks</span>
                    </div>
                </div>
                <div id="stockMovementsTable" class="table-wrap"></div>
            </section>
            <section id="purchaseOrdersPanel" class="panel hidden" style="margin-top:16px">
                <div class="section-heading">
                    <div>
                        <h2>Purchase orders</h2>
                        <span class="muted">Order stock from suppliers and receive the deliveries</span>
                    </div>
                </div>
                <div class="form-grid">
                    <select id="poSupplier" required><option value="">Select supplier</option></select>
                    <select id="poProduct" required><option value="">Select product</option></select>
                    <input id="poQuantity" type="number" min="1" max="100000" step="1" placeholder="Quantity">
                    <input id="poUnitCost" type="number" min="0" step="0.01" placeholder="Unit cost">
                    <input id="poExpectedAt" type="date" placeholder="Expected date">
                    <button id="poAddLine" class="secondary" type="button">Add line</button>
                </div>
                <div id="poLines" class="table-wrap"></div>
                <div class="form-grid">
                    <input id="poNotes" maxlength="200" placeholder="Notes (optional)">
                    <button id="poCreateBtn" class="primary" type="button">Create purchase order</button>
                </div>
                <div id="purchaseOrdersTable" class="table-wrap"></div>
            </section>
            <div id="productsTable" class="panel table-wrap"></div>
        </section>

        <section id="people" class="view hidden">
            <div class="cards-2">
                <form class="panel simpleForm" data-table="customers"><h2>Customers</h2><input name="name" placeholder="Name"><input name="phone" placeholder="Phone"><input name="email" placeholder="Email"><input name="kra_pin" placeholder="KRA PIN"><button class="primary">Save customer</button></form>
                <form class="panel simpleForm" data-table="suppliers"><h2>Suppliers</h2><input name="name" placeholder="Name"><input name="phone" placeholder="Phone"><input name="email" placeholder="Email"><input name="kra_pin" placeholder="KRA PIN"><button class="primary">Save supplier</button></form>
            </div>
            <div id="peopleTables" class="panel table-wrap"></div>
            <form id="customerPaymentForm" class="panel" style="margin-top:16px">
                <h2>Customer payments</h2>
                <p class="muted">Record a payment against a customer's credit balance. Cash payments are logged as cash income.</p>
                <div class="form-grid">
                    <select id="paymentCustomer" required><option value="">Select customer</option></select>
                    <input id="paymentAmount" type="number" min="0" step="0.01" placeholder="Amount" required>
                    <select id="paymentChannel"><?php foreach (PAYMENT_CHANNELS as $channel): ?><option><?= htmlspecialchars($channel, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                    <input id="paymentReference" maxlength="120" placeholder="Reference (optional)">
                    <button class="primary" type="submit">Record payment</button>
                </div>
            </form>
            <form id="supplierPaymentForm" class="panel" style="margin-top:16px">
                <h2>Supplier payments</h2>
                <p class="muted">Pay down what the business owes a supplier. Cash payments are logged as cash expenses.</p>
                <div class="form-grid">
                    <select id="supplierPaymentSupplier" required><option value="">Select supplier</option></select>
                    <input id="supplierPaymentAmount" type="number" min="0" step="0.01" placeholder="Amount" required>
                    <select id="supplierPaymentChannel"><?php foreach (PAYMENT_CHANNELS as $channel): ?><option><?= htmlspecialchars($channel, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select>
                    <input id="supplierPaymentReference" maxlength="120" placeholder="Reference (optional)">
                    <button class="primary" type="submit">Record payment</button>
                </div>
            </form>
        </section>

        <section id="quotations" class="view hidden">
            <section class="panel">
                <h2>New quotation</h2>
                <div class="form-grid">
                    <input id="quoteCustomer" placeholder="Customer name" value="Walk-in Customer">
                    <input id="quoteCustomerKraPin" maxlength="40" placeholder="KRA PIN">
                    <input id="quoteValidUntil" type="date" placeholder="Valid until">
                    <input id="quoteDiscount" type="number" min="0" step="0.01" placeholder="Discount">
                </div>
                <div id="quoteCart" class="cart-lines"></div>
                <div id="quoteTotals" class="totals"></div>
                <button id="createQuoteBtn" class="primary" type="button">Save quotation</button>
            </section>
            <section class="panel" style="margin-top:16px"><h2>Quotation history</h2><div id="quotationsTable" class="table-wrap"></div></section>
        </section>

        <section id="analytics" class="view hidden">
            <section class="panel analytics-head">
                <div class="section-heading">
                    <div>
                        <h2>Business analytics</h2>
                        <p id="analyticsPeriodLabel" class="muted">Month to date</p>
                    </div>
                    <button id="analyticsRefresh" class="secondary" type="button">Refresh</button>
                </div>
                <div id="analyticsPeriodTabs" class="period-tabs" role="group" aria-label="Analytics period">
                    <button type="button" data-period="today">Today</button>
                    <button type="button" data-period="7d">7 days</button>
                    <button type="button" data-period="mtd" class="active">This month</button>
                    <button type="button" data-period="last_month">Last month</button>
                    <button type="button" data-period="qtd">This quarter</button>
                    <button type="button" data-period="ytd">This year</button>
                </div>
                <div class="custom-range">
                    <label>From<input id="analyticsStart" type="date"></label>
                    <label>To<input id="analyticsEnd" type="date"></label>
                    <button id="analyticsApplyRange" class="secondary" type="button">Apply range</button>
                </div>
            </section>
            <section class="panel vat-return-card" id="vatReturnCard">
                <div class="section-heading">
                    <div>
                        <h2>VAT Return</h2>
                        <p id="vatReturnPeriod" class="muted">Selected report period</p>
                    </div>
                    <button class="secondary" type="button" data-export-csv="vat_return">Export CSV</button>
                </div>
                <div class="vat-return-grid">
                    <div class="vat-return-row">
                        <span>Taxable Sales (16%)</span>
                        <strong id="vatTaxableSales">KES 0.00</strong>
                    </div>
                    <div class="vat-return-row vat-output">
                        <span>Output VAT</span>
                        <strong id="vatOutputVat">KES 0.00</strong>
                    </div>
                    <div class="vat-return-row vat-input">
                        <span>Input VAT (Purchases)</span>
                        <strong id="vatInputVat">KES 0.00</strong>
                    </div>
                </div>
                <div class="vat-payable-box">
                    <span>VAT Payable to KRA</span>
                    <strong id="vatPayable">KES 0.00</strong>
                    <small id="vatFileBy">File by: 20th of next month</small>
                </div>
            </section>
            <div id="analyticsBody" class="analytics-body"></div>
        </section>

        <section id="cashflow" class="view hidden">
            <section class="panel">
                <div class="section-heading"><h2>Cash flow</h2><span class="muted">Cash sales are fetched from completed sales</span></div>
                <div class="toolbar"><select id="cashFlowPeriod"><option value="day">Daily</option><option value="month" selected>Monthly</option><option value="year">Yearly</option></select><input id="cashFlowDate" type="date"><button id="cashFlowRefresh" class="secondary" type="button">Refresh</button></div>
                <div id="cashFlowCardsPage" class="kpis"></div>
                <div id="cashFlowChart" class="cash-flow-chart"></div>
            </section>
            <section class="panel" style="margin-top:16px">
                <div class="section-heading">
                    <div>
                        <h2>Expenses &amp; cash movements</h2>
                        <span class="muted">Entries for the selected period. Admins can edit a row.</span>
                    </div>
                </div>
                <div id="cashFlowEntries" class="table-wrap"></div>
            </section>
            <form id="cashMovementForm" class="panel simpleForm" data-table="cash_transactions" style="margin-top:16px">
                <h2>Manual cash movement</h2>
                <div class="form-grid">
                    <select name="type" id="cashMovementType">
                        <option>INCOME</option>
                        <option>EXPENSE</option>
                    </select>
                    <select name="category" id="cashMovementExpenseCategory" title="Expense category">
                        <?php foreach (EXPENSE_CATEGORIES as $expenseCategory): ?>
                        <option><?= htmlspecialchars($expenseCategory, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input name="category" id="cashMovementIncomeCategory" placeholder="Income category" required>
                    <input name="description" placeholder="Description">
                    <input name="amount" type="number" min="0" step="0.01" placeholder="Amount" required>
                    <input name="reference" placeholder="Reference">
                </div>
                <button class="primary">Add movement</button>
            </form>
            <section class="panel" style="margin-top:16px">
                <div class="section-heading"><h2>Receivables</h2><span class="muted">Outstanding credit balances and ageing</span></div>
                <div id="receivablesCards" class="analytics-kpis"></div>
                <div id="receivablesTable" class="table-wrap"></div>
            </section>
            <section class="panel" style="margin-top:16px">
                <div class="section-heading"><h2>Cash shift history</h2><span class="muted">Declared cash versus expected and the variance</span></div>
                <div id="shiftHistoryTable" class="table-wrap"></div>
            </section>
        </section>

        <section id="stockanalytics" class="view hidden">
            <section class="panel">
                <div class="section-heading"><h2>Stock analytics</h2><span class="muted">Inventory value and supplier sell-through</span></div>
                <div id="stockAnalyticsCards" class="analytics-kpis"></div>
            </section>
            <section class="panel" style="margin-top:16px">
                <h2>Supplier sell-through</h2>
                <div id="stockAnalyticsPage" class="table-wrap"></div>
            </section>
        </section>

        <section id="admin" class="view hidden">
            <div class="cards-2">
                <form id="userForm" class="panel admin-only"><h2>Create account</h2><input name="full_name" placeholder="Full name"><input name="username" placeholder="Username"><input name="password" placeholder="Temporary password"><select name="role"><option>EMPLOYEE</option><option>MANAGER</option><option>ADMIN</option></select><input name="branch" value="Main"><button class="primary">Create user</button></form>
                <form class="panel simpleForm" data-table="employees"><h2>Employees</h2><input name="name" placeholder="Name"><input name="phone" placeholder="Phone"><input name="role" placeholder="Role"><input name="salary" type="number" placeholder="Salary"><button class="primary">Save employee</button></form>
                <form class="panel simpleForm" data-table="branches"><h2>Branches</h2><input name="name" placeholder="Branch name"><input name="location" placeholder="Location"><input name="phone" placeholder="Phone"><button class="primary">Save branch</button></form>
                <form class="panel simpleForm admin-only" data-table="expenses"><h2>Expenses</h2><input name="title" placeholder="Title"><select name="category"><?php foreach (EXPENSE_CATEGORIES as $expenseCategory): ?><option><?= htmlspecialchars($expenseCategory, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select><input name="amount" type="number" placeholder="Amount"><input name="paid_by" placeholder="Paid by"><button class="primary">Record expense</button></form>
                <form id="resetBusinessForm" class="panel admin-only"><h2>Start afresh</h2><p class="muted">Deletes sales, stock, customers, suppliers, quotations, expenses, cash movements, employees, branches, and operational history. User accounts are preserved.</p><input name="confirmation" placeholder="Type RESET BUSINESS DATA"><button class="danger" type="submit">Delete all business data</button></form>
            </div>
            <section id="adminRecordEdit" class="panel admin-only" style="margin-top:16px">
                <div class="section-heading"><h2>Edit products &amp; suppliers</h2><span class="muted">Full-field editing, admin only. Changes are audited.</span></div>
                <h3>Product</h3>
                <div class="toolbar">
                    <select id="adminProductPick"><option value="">Select product</option></select>
                    <button id="adminProductLoad" class="secondary" type="button">Load product</button>
                </div>
                <form id="adminProductEditForm" class="form-grid hidden">
                    <input type="hidden" name="id">
                    <label>SKU<input name="sku" maxlength="80" required></label>
                    <label>Barcode<input name="barcode" maxlength="80"></label>
                    <label>Product name<input name="name" maxlength="120" required></label>
                    <label>Category<select name="category" id="adminProductCategory" required>
                        <option value="">Select category</option>
                        <?php foreach (PRODUCT_CATEGORIES as $category): ?>
                        <option value="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Brand<input name="brand" maxlength="80"></label>
                    <div class="image-field">
                        <label>Product image path<input id="adminProductImagePath" name="image_path" maxlength="255" data-image-path-preview="adminProductImagePreview"></label>
                        <label class="image-file-label" title="Upload product image">Upload<input class="image-file" type="file" accept="image/png,image/jpeg,image/webp,image/gif" data-image-folder="products" data-image-target="adminProductImagePath" data-image-preview="adminProductImagePreview"></label>
                        <img id="adminProductImagePreview" class="image-preview hidden" alt="Product image preview">
                    </div>
                    <div class="image-field">
                        <label>Barcode image path<input id="adminProductBarcodeImagePath" name="barcode_image_path" maxlength="255" data-image-path-preview="adminProductBarcodeImagePreview"></label>
                        <label class="image-file-label" title="Upload barcode image">Upload<input class="image-file" type="file" accept="image/png,image/jpeg,image/webp,image/gif" data-image-folder="barcodes" data-image-target="adminProductBarcodeImagePath" data-image-preview="adminProductBarcodeImagePreview"></label>
                        <img id="adminProductBarcodeImagePreview" class="image-preview hidden" alt="Barcode image preview">
                    </div>
                    <label>Warehouse<input name="warehouse" maxlength="80"></label>
                    <label>Branch<input name="branch" maxlength="80"></label>
                    <label>Supplier<select name="supplier_id" id="adminProductSupplier"><option value="">Unassigned</option></select></label>
                    <label>Buying price<input name="buying_price" type="number" min="0" step="0.01" required></label>
                    <label>Selling price<input name="selling_price" type="number" min="0" step="0.01" required></label>
                    <label>VAT rate<input name="vat_rate" type="number" min="0" max="1" step="0.01" required></label>
                    <label>Stock quantity<input name="quantity" type="number" min="0" step="1" required></label>
                    <label>Supplied quantity<input name="supplied_quantity" type="number" min="0" step="1" required></label>
                    <label>Reorder level<input name="reorder_level" type="number" min="0" step="1"></label>
                    <label>Note<input name="note" maxlength="200" placeholder="Reason for the change (goes to the audit log)"></label>
                    <button class="primary">Save product</button>
                </form>
                <p class="muted hidden" id="adminProductHint">Stock quantity edits are recorded as an ADJUSTMENT movement. Completed sales keep their original prices.</p>
                <h3>Customer</h3>
                <div class="toolbar">
                    <select id="adminCustomerPick"><option value="">Select customer</option></select>
                    <button id="adminCustomerLoad" class="secondary" type="button">Load customer</button>
                </div>
                <form id="adminCustomerEditForm" class="form-grid hidden">
                    <input type="hidden" name="id">
                    <label>Name<input name="name" maxlength="120" required></label>
                    <label>Phone<input name="phone" maxlength="40"></label>
                    <label>Email<input name="email" type="email" maxlength="120"></label>
                    <label>KRA PIN<input name="kra_pin" maxlength="40"></label>
                    <label>Balance<input name="balance" type="number" min="0" step="0.01"></label>
                    <label>Note<input name="note" maxlength="200" placeholder="Reason for the change (goes to the audit log)"></label>
                    <button class="primary">Save customer</button>
                </form>
                <p class="muted hidden" id="adminCustomerHint">The balance is what the customer owes on credit. Enter the full amount owed; a blank value keeps the current balance.</p>
                <h3>Supplier</h3>
                <div class="toolbar">
                    <select id="adminSupplierPick"><option value="">Select supplier</option></select>
                    <button id="adminSupplierLoad" class="secondary" type="button">Load supplier</button>
                </div>
                <form id="adminSupplierEditForm" class="form-grid hidden">
                    <input type="hidden" name="id">
                    <label>Name<input name="name" maxlength="120" required></label>
                    <label>Phone<input name="phone" maxlength="40"></label>
                    <label>Email<input name="email" type="email" maxlength="120"></label>
                    <label>KRA PIN<input name="kra_pin" maxlength="40"></label>
                    <label>Balance<input name="balance" type="number" min="0" step="0.01"></label>
                    <label>Note<input name="note" maxlength="200" placeholder="Reason for the change (goes to the audit log)"></label>
                    <button class="primary">Save supplier</button>
                </form>
            </section>
            <section id="importPanel" class="panel admin-only" style="margin-top:16px">
                <div class="section-heading"><h2>CSV import</h2><span class="muted">Preview first; nothing is written until you import</span></div>
                <div class="form-grid">
                    <label>Data type<select id="importType"><option value="products">Products</option><option value="customers">Customers</option><option value="suppliers">Suppliers</option></select></label>
                    <label>Duplicates<select id="importMode"><option value="skip">Skip existing rows</option><option value="update">Update existing rows</option></select></label>
                    <label>CSV file<input id="importFile" type="file" accept=".csv,text/csv"></label>
                </div>
                <div class="button-row">
                    <button id="importTemplateBtn" class="secondary" type="button">Download template</button>
                    <button id="importPreviewBtn" class="secondary" type="button">Preview</button>
                    <button id="importCommitBtn" class="primary" type="button" disabled>Import rows</button>
                </div>
                <div id="importPreviewResult" class="table-wrap"></div>
            </section>
            <section class="panel" style="margin-top:16px">
                <div class="section-heading"><h2>Data exports</h2><span class="muted">Download current data. Analytics and cash flow use their selected report periods.</span></div>
                <div class="button-row">
                    <button class="secondary" type="button" data-export-csv="cash_flow">Cash flow CSV</button>
                    <button class="secondary" type="button" data-export-csv="analytics">Analytics CSV</button>
                    <button class="secondary" type="button" data-export-csv="vat_return">VAT Return CSV</button>
                    <button class="secondary" type="button" data-export-csv="quotations">Quotations CSV</button>
                    <button class="secondary" type="button" data-export-csv="customers">Customers CSV</button>
                    <button class="secondary" type="button" data-export-csv="suppliers">Suppliers CSV</button>
                    <button class="secondary" type="button" data-export-csv="products">Products CSV</button>
                </div>
            </section>
            <div id="adminTables" class="panel table-wrap"></div>
            <section id="systemHealthPanel" class="panel admin-only" style="margin-top:16px">
                <div class="section-heading"><h2>System health</h2><button id="healthRefreshBtn" class="secondary" type="button">Refresh</button></div>
                <div id="systemHealth"></div>
            </section>
            <section id="auditPanel" class="panel admin-only" style="margin-top:16px">
                <div class="section-heading"><h2>Audit history</h2><div class="toolbar"><input id="auditSearch" placeholder="Search actor, action, details"><button id="auditSearchBtn" class="secondary" type="button">Search</button></div></div>
                <div id="auditTable" class="table-wrap"></div>
                <div class="button-row"><button id="auditPreviousBtn" class="secondary" type="button">Previous</button><span id="auditPageLabel" class="muted"></span><button id="auditNextBtn" class="secondary" type="button">Next</button></div>
            </section>
        </section>

        <section id="reports" class="view hidden">
            <div class="cards-2">
                <section class="panel"><h2>Sales history</h2><div id="salesTable" class="table-wrap"></div></section>
                <section class="panel"><h2>Reliability</h2><button id="backupBtn" class="primary">Create backup</button><button id="retryBtn" class="secondary">Retry sync queue</button><div id="syncTable"></div></section>
            </div>
            <section class="panel" style="margin-top:16px">
                <div class="section-heading"><h2>Backups</h2><span class="muted">Automatic daily backup, manual backup, restore and download</span></div>
                <div class="toolbar">
                    <label class="inline-check"><input id="autoBackupToggle" type="checkbox"> Automatic daily backup</label>
                    <button id="backupRefreshBtn" class="secondary" type="button">Refresh</button>
                </div>
                <div id="backupsTable" class="table-wrap"></div>
            </section>
        </section>

        <section id="settings" class="view hidden">
            <form id="roleSettingsForm" class="panel settings-panel admin-only" style="margin-top:16px">
                <h2>Sessions &amp; permissions</h2>
                <label>Session timeout (minutes)<input id="sessionTimeoutMinutes" type="number" min="5" max="1440" required></label>
                <div class="cards-2">
                    <fieldset><legend>Manager</legend>
                        <label class="inline-check"><input id="managerSaleVoid" type="checkbox"> Void completed sales</label>
                        <label class="inline-check"><input id="managerCostView" type="checkbox"> View cost prices</label>
                        <label class="inline-check"><input id="managerRecordsDelete" type="checkbox"> Delete customer/supplier/quotation records</label>
                        <label>Maximum discount (%)<input id="managerDiscountLimit" type="number" min="0" max="100" required></label>
                    </fieldset>
                    <fieldset><legend>Employee</legend>
                        <label class="inline-check"><input id="employeeSaleVoid" type="checkbox"> Void completed sales</label>
                        <label class="inline-check"><input id="employeeCostView" type="checkbox"> View cost prices</label>
                        <label class="inline-check"><input id="employeeRecordsDelete" type="checkbox"> Delete customer/supplier/quotation records</label>
                        <label>Maximum discount (%)<input id="employeeDiscountLimit" type="number" min="0" max="100" required></label>
                    </fieldset>
                </div>
                <button class="primary">Save session and permission settings</button>
            </form>
            <section id="licensePanel" class="panel settings-panel" style="margin-top:16px">
                <h2>License</h2>
                <div id="licenseStatus" class="license-status">Loading…</div>
                <p class="muted">Paste the license key supplied by your vendor. The key is verified offline against the app's public key.</p>
                <textarea id="licenseKeyInput" rows="4" placeholder="Paste license key here"></textarea>
                <div class="button-row">
                    <button id="activateLicenseBtn" class="primary" type="button">Activate license</button>
                    <button id="deactivateLicenseBtn" class="secondary" type="button">Remove license</button>
                </div>
            </section>
            <form id="brandingForm" class="panel settings-panel admin-only" style="margin-top:16px">
                <h2>Business profile &amp; branding</h2>
                <p class="muted">These details appear in the app header and on printed receipts.</p>
                <div class="form-grid">
                    <label>Company name<input name="company_name" value="<?= htmlspecialchars($company['name'], ENT_QUOTES, 'UTF-8') ?>" required></label>
                    <label>Email<input name="company_email" type="email" value="<?= htmlspecialchars($company['email'], ENT_QUOTES, 'UTF-8') ?>"></label>
                    <label>Phone<input name="company_phone" value="<?= htmlspecialchars($company['phone'], ENT_QUOTES, 'UTF-8') ?>"></label>
                    <label>Location<input name="company_location" value="<?= htmlspecialchars($company['location'], ENT_QUOTES, 'UTF-8') ?>"></label>
                    <label>Tagline<input name="company_tagline" value="<?= htmlspecialchars($company['tagline'], ENT_QUOTES, 'UTF-8') ?>"></label>
                    <label>Brand colour<input name="brand_color" type="color" value="<?= htmlspecialchars($brandColor, ENT_QUOTES, 'UTF-8') ?>"></label>
                    <div class="image-field">
                        <label>Logo path<input id="brandingLogoPath" name="logo_path" value="<?= htmlspecialchars($company['logo'], ENT_QUOTES, 'UTF-8') ?>" placeholder="assets/dukani-logo.png" data-image-path-preview="brandingLogoPreview"></label>
                        <label class="image-file-label" title="Upload logo image">Upload<input class="image-file" type="file" accept="image/png,image/jpeg,image/webp,image/gif" data-image-folder="branding" data-image-target="brandingLogoPath" data-image-preview="brandingLogoPreview"></label>
                        <img id="brandingLogoPreview" class="image-preview branding-preview" src="<?= htmlspecialchars($company['logo'], ENT_QUOTES, 'UTF-8') ?>" alt="Logo preview">
                    </div>
                    <label>Receipt footer<input name="receipt_footer" value="<?= htmlspecialchars($company['footer'], ENT_QUOTES, 'UTF-8') ?>"></label>
                </div>
                <button class="primary">Save business profile</button>
            </form>
        </section>
    </section>
</section>

<div id="toast"></div>
<div id="setupWizard" class="hidden payment-loading-backdrop" aria-live="polite">
    <form id="setupWizardForm" class="setup-panel setup-wizard stack">
        <header class="setup-header">
            <div>
                <span class="setup-eyebrow">First-time setup</span>
                <h2>Set up your shop</h2>
                <p class="muted">Finish the business profile now, or choose Later and update it from Settings.</p>
            </div>
        </header>
        <section class="setup-section">
            <div class="setup-section-heading">
                <h3>Business profile</h3>
                <p class="muted">These details appear in the app header and on printed receipts.</p>
            </div>
            <div class="setup-grid">
                <label>Company name<input name="company_name" value="<?= htmlspecialchars($company['name'], ENT_QUOTES, 'UTF-8') ?>" required></label>
                <label>Email<input name="company_email" type="email" value="<?= htmlspecialchars($company['email'], ENT_QUOTES, 'UTF-8') ?>"></label>
                <label>Phone<input name="company_phone" value="<?= htmlspecialchars($company['phone'], ENT_QUOTES, 'UTF-8') ?>"></label>
                <label>Location<input name="company_location" value="<?= htmlspecialchars($company['location'], ENT_QUOTES, 'UTF-8') ?>"></label>
                <label class="setup-span-2">Tagline<input name="company_tagline" value="<?= htmlspecialchars($company['tagline'], ENT_QUOTES, 'UTF-8') ?>"></label>
                <label class="setup-span-2">Receipt footer<input name="receipt_footer" value="<?= htmlspecialchars($company['footer'], ENT_QUOTES, 'UTF-8') ?>"></label>
                <label>Brand colour<input name="brand_color" type="color" value="<?= htmlspecialchars($brandColor, ENT_QUOTES, 'UTF-8') ?>"></label>
            </div>
        </section>
        <section class="setup-section">
            <div class="setup-section-heading">
                <h3>Shop logo</h3>
                <p class="muted">Upload a PNG, JPG, WebP or GIF image, or keep the current path.</p>
            </div>
            <div class="setup-logo-field">
                <div class="setup-logo-controls">
                    <label>Logo path<input id="setupLogoPath" name="logo_path" value="<?= htmlspecialchars($company['logo'], ENT_QUOTES, 'UTF-8') ?>" data-image-path-preview="setupLogoPreview"></label>
                    <label class="image-file-label setup-upload-label" title="Upload logo image">Upload image<input class="image-file" type="file" accept="image/png,image/jpeg,image/webp,image/gif" data-image-folder="branding" data-image-target="setupLogoPath" data-image-preview="setupLogoPreview"></label>
                </div>
                <div class="setup-logo-preview-wrap">
                    <img id="setupLogoPreview" class="setup-logo-preview" src="<?= htmlspecialchars($company['logo'], ENT_QUOTES, 'UTF-8') ?>" alt="Logo preview">
                    <span class="muted">Preview</span>
                </div>
            </div>
        </section>
        <section class="setup-section">
            <div class="setup-section-heading">
                <h3>First branch</h3>
                <p class="muted">You can add more branches later from Admin.</p>
            </div>
            <div class="setup-grid setup-grid-3">
                <label>Branch name<input name="branch_name" value="<?= htmlspecialchars($defaultBranch['name'], ENT_QUOTES, 'UTF-8') ?>"></label>
                <label>Branch location<input name="branch_location" value="<?= htmlspecialchars($defaultBranch['location'], ENT_QUOTES, 'UTF-8') ?>"></label>
                <label>Branch phone<input name="branch_phone" value="<?= htmlspecialchars($defaultBranch['phone'], ENT_QUOTES, 'UTF-8') ?>"></label>
            </div>
        </section>
        <section class="setup-section">
            <div class="setup-section-heading">
                <h3>License key <span class="setup-optional">Optional</span></h3>
                <p class="muted">Paste a license key now, or activate it later from Settings.</p>
            </div>
            <textarea name="license_key" rows="4" class="setup-license-input" placeholder="Paste your license key here"></textarea>
        </section>
        <div class="setup-actions">
            <button id="setupLaterBtn" class="secondary" type="button">Later</button>
            <button class="primary" type="submit">Save and finish</button>
        </div>
    </form>
</div>
<div id="passwordChangeModal" class="hidden payment-loading-backdrop" role="dialog" aria-modal="true" aria-labelledby="passwordChangeTitle" aria-live="polite">
    <form id="passwordChangeForm" class="password-change-panel stack">
        <span class="setup-eyebrow">Account security</span>
        <h2 id="passwordChangeTitle">Choose a new password</h2>
        <p class="muted">The default or temporary password must be replaced before you continue.</p>
        <label>Current password<input name="current_password" type="password" autocomplete="current-password" required></label>
        <label>New password<input name="new_password" type="password" autocomplete="new-password" minlength="10" required placeholder="At least 10 characters"></label>
        <label>Confirm new password<input name="confirm_password" type="password" autocomplete="new-password" minlength="10" required></label>
        <div class="password-change-actions">
            <button class="primary" type="submit">Save new password</button>
            <button id="passwordChangeLogoutBtn" class="secondary" type="button">Sign out</button>
        </div>
    </form>
</div>
<div id="tempPasswordModal" class="hidden payment-loading-backdrop" aria-live="polite">
    <div class="payment-loading-panel">
        <h3>Temporary password</h3>
        <p id="tempPasswordText"></p>
        <p class="muted">Give this password to the user securely.</p>
        <button id="tempPasswordCloseBtn" class="primary" type="button">Done</button>
    </div>
</div>
<div id="productEditModal" class="hidden payment-loading-backdrop" aria-live="polite">
    <form id="productEditForm" class="setup-panel stack product-edit-panel">
        <h2 id="productEditTitle">Edit product</h2>
        <input type="hidden" name="id">
        <div class="product-edit-grid">
            <label>SKU<input name="sku" maxlength="80" required></label>
            <label>Barcode<input name="barcode" maxlength="80"></label>
            <label>Product name<input name="name" maxlength="120" required></label>
            <label>Category<select name="category" id="productEditCategory" required>
                <option value="">Select category</option>
                <?php foreach (PRODUCT_CATEGORIES as $category): ?>
                <option value="<?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($category, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Brand<input name="brand" maxlength="80"></label>
            <div class="image-field">
                <label>Product image path<input id="productEditImagePath" name="image_path" maxlength="255" data-image-path-preview="productEditImagePreview"></label>
                <label class="image-file-label" title="Upload product image">Upload<input class="image-file" type="file" accept="image/png,image/jpeg,image/webp,image/gif" data-image-folder="products" data-image-target="productEditImagePath" data-image-preview="productEditImagePreview"></label>
                <img id="productEditImagePreview" class="image-preview hidden" alt="Product image preview">
            </div>
            <div class="image-field">
                <label>Barcode image path<input id="productEditBarcodeImagePath" name="barcode_image_path" maxlength="255" data-image-path-preview="productEditBarcodeImagePreview"></label>
                <label class="image-file-label" title="Upload barcode image">Upload<input class="image-file" type="file" accept="image/png,image/jpeg,image/webp,image/gif" data-image-folder="barcodes" data-image-target="productEditBarcodeImagePath" data-image-preview="productEditBarcodeImagePreview"></label>
                <img id="productEditBarcodeImagePreview" class="image-preview hidden" alt="Barcode image preview">
            </div>
            <label>Warehouse<input name="warehouse" maxlength="80"></label>
            <label>Branch<input name="branch" maxlength="80"></label>
            <label>Supplier<select name="supplier_id" id="productEditSupplier"><option value="">Unassigned</option></select></label>
            <label id="productBuyingWrap">Buying price<input name="buying_price" type="number" min="0" step="0.01"></label>
            <label>Selling price<input name="selling_price" type="number" min="0" step="0.01" required></label>
            <label>VAT rate<input name="vat_rate" type="number" min="0" max="1" step="0.01" required></label>
            <label>Reorder level<input name="reorder_level" type="number" min="0" step="1"></label>
            <label class="product-edit-note">Note<input name="note" maxlength="200" placeholder="Reason for the change (optional)"></label>
        </div>
        <p class="muted product-edit-hint">Stock quantity is unchanged. Use Restock to add units. Completed sales keep their original prices.</p>
        <div class="button-row product-edit-actions">
            <button id="productEditCancel" class="secondary" type="button">Cancel</button>
            <button class="primary">Save changes</button>
        </div>
    </form>
</div>
<div id="personEditModal" class="hidden payment-loading-backdrop" aria-live="polite">
    <form id="personEditForm" class="setup-panel stack person-edit-panel">
        <h2 id="personEditTitle">Edit customer</h2>
        <input type="hidden" name="table">
        <input type="hidden" name="id">
        <label>Name<input name="name" maxlength="120" required></label>
        <label>Phone<input name="phone" maxlength="40"></label>
        <label>Email<input name="email" type="email" maxlength="120"></label>
        <label>KRA PIN<input name="kra_pin" maxlength="40"></label>
        <div class="button-row person-edit-actions">
            <button id="personEditCancel" class="secondary" type="button">Cancel</button>
            <button class="primary">Save changes</button>
        </div>
    </form>
</div>
<div id="staffEditModal" class="hidden payment-loading-backdrop" aria-live="polite">
    <form id="staffEditForm" class="setup-panel stack staff-edit-panel">
        <h2 id="staffEditTitle">Edit employee</h2>
        <input type="hidden" name="table">
        <input type="hidden" name="id">
        <label>Name<input name="name" maxlength="120" required></label>
        <label>Phone<input name="phone" maxlength="40"></label>
        <label id="staffRoleWrap">Role<input name="role" maxlength="80"></label>
        <label id="staffSalaryWrap">Salary<input name="salary" type="number" min="0" step="0.01"></label>
        <label id="staffLocationWrap" class="hidden">Location<input name="location" maxlength="120"></label>
        <label>Status<select name="active"><option value="1">Active</option><option value="0">Inactive</option></select></label>
        <div class="button-row staff-edit-actions">
            <button id="staffEditCancel" class="secondary" type="button">Cancel</button>
            <button class="primary">Save changes</button>
        </div>
    </form>
</div>
<div id="cashEntryEditModal" class="hidden payment-loading-backdrop" aria-live="polite">
    <form id="cashEntryEditForm" class="setup-panel stack cash-entry-edit-panel">
        <h2 id="cashEntryEditTitle">Edit entry</h2>
        <input type="hidden" name="source">
        <input type="hidden" name="id">
        <label id="cashEntryTypeWrap">Type<select name="type"><option value="INCOME">Cash in</option><option value="EXPENSE">Cash out</option></select></label>
        <label id="cashEntryExpenseCategoryWrap">Category<select name="category" id="cashEntryExpenseCategory"><?php foreach (EXPENSE_CATEGORIES as $expenseCategory): ?><option><?= htmlspecialchars($expenseCategory, ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></label>
        <label id="cashEntryIncomeCategoryWrap">Category<input name="category" id="cashEntryIncomeCategory" maxlength="80"></label>
        <label><span id="cashEntryDescriptionLabel">Description</span><input name="description" maxlength="255"></label>
        <label>Amount<input name="amount" type="number" min="0" step="0.01" required></label>
        <label><span id="cashEntryReferenceLabel">Reference</span><input name="reference" maxlength="120"></label>
        <div class="button-row cash-entry-edit-actions">
            <button id="cashEntryEditCancel" class="secondary" type="button">Cancel</button>
            <button class="primary">Save changes</button>
        </div>
    </form>
</div>
<div id="quotationEditModal" class="hidden payment-loading-backdrop" aria-live="polite">
    <form id="quotationEditForm" class="setup-panel stack quotation-edit-panel">
        <h2 id="quotationEditTitle">Edit quotation</h2>
        <input type="hidden" name="id">
        <div class="form-grid">
            <label>Customer name<input name="customer_name" maxlength="120" required></label>
            <label>KRA PIN<input name="customer_kra_pin" maxlength="40"></label>
        </div>
        <div id="quotationEditLines" class="table-wrap quotation-edit-lines"></div>
        <div class="quotation-add-line">
            <select id="quotationAddProduct"><option value="">Select product</option></select>
            <input id="quotationAddQty" type="number" min="1" max="10000" step="1" value="1" placeholder="Qty">
            <button id="quotationAddBtn" class="secondary" type="button">Add product</button>
        </div>
        <div id="quotationEditTotals" class="totals"></div>
        <div class="button-row quotation-edit-actions">
            <button id="quotationEditCancel" class="secondary" type="button">Cancel</button>
            <button class="primary">Save changes</button>
        </div>
    </form>
</div>
<div id="poReceiveModal" class="hidden payment-loading-backdrop" aria-live="polite">
    <form id="poReceiveForm" class="setup-panel stack quotation-edit-panel">
        <h2 id="poReceiveTitle">Receive purchase order</h2>
        <input type="hidden" name="purchase_order_id">
        <p class="muted">Enter the units received per line. A buying price updates the product cost.</p>
        <div id="poReceiveLines" class="table-wrap quotation-edit-lines"></div>
        <label class="inline-check"><input type="checkbox" id="poReceivePaidUpfront"> Paid upfront (skip adding the value to the supplier balance)</label>
        <div class="button-row quotation-edit-actions">
            <button id="poReceiveCancel" class="secondary" type="button">Cancel</button>
            <button class="primary">Receive units</button>
        </div>
    </form>
</div>
<div id="supervisorAuthModal" class="hidden payment-loading-backdrop" role="dialog" aria-modal="true" aria-labelledby="supervisorAuthTitle" aria-live="polite">
    <form id="supervisorAuthForm" class="password-change-panel stack">
        <span class="setup-eyebrow">Supervisor authorization</span>
        <h2 id="supervisorAuthTitle">ADMIN or MANAGER approval</h2>
        <p id="supervisorAuthMessage" class="muted">Enter an ADMIN or MANAGER username and password to continue.</p>
        <label>Supervisor username<input id="supervisorAuthUsername" name="supervisor_username" type="text" autocomplete="off" required></label>
        <label>Supervisor password<input id="supervisorAuthPassword" name="supervisor_password" type="password" autocomplete="off" required></label>
        <p id="supervisorAuthError" class="muted" role="alert"></p>
        <div class="password-change-actions">
            <button class="primary" type="submit">Authorize</button>
            <button id="supervisorAuthCancel" class="secondary" type="button">Cancel</button>
        </div>
    </form>
</div>
<script src="assets/app.js?v=<?= htmlspecialchars($scriptVersion, ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
