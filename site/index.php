<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

site_session();

$config  = site_config();
$plans   = $config['plans'];
$reviews = review_approved(12);
$summary = review_summary();
$year    = date('Y');
$mode    = (string)$config['payment']['mode'];
// The static export (tools/export-static-site.php) renders this same page for
// GitHub Pages. There is no PHP backend there, so checkout and reviews hand
// off to WhatsApp instead of calling api.php.
$staticExport = defined('DUKANI_STATIC_EXPORT');
$pricingNote = $staticExport
    ? 'Order on WhatsApp · M-Pesa, Visa & Mastercard'
    : ($mode === 'demo' ? 'Preview mode: checkout is simulated until a payment gateway is connected.' : 'Secure checkout · M-Pesa, Visa & Mastercard');

$faqs = [
    ['Do I need the internet to use it?', 'No. Every sale, product and report lives in a local SQLite database on your shop computer, so checkout keeps working through any outage. Internet is only needed for optional services like KRA eTIMS submission, M-Pesa STK Push and card payments.'],
    ['What computer do I need?', 'Any Windows 10 or 11 PC or laptop with 4 GB RAM and 2 GB free disk space. A USB barcode scanner and a 58 mm or 80 mm thermal receipt printer are optional but recommended. No server, no monthly hosting and no technical setup.'],
    ['Is this a subscription?', 'No. You buy a one-off licence and own it. The price includes a set period of free updates (6, 12 or 24 months depending on the plan). After that you can keep using your version forever, or renew updates and support at a discount.'],
    ['Can it handle KRA eTIMS?', 'Yes. The POS supports VSCU/eTIMS device registration, signed receipts and submissions, and keeps an eTIMS compliance view in analytics. Our team configures it with your KRA PIN as an add-on because every taxpayer device has its own credentials.'],
    ['Can I import my existing stock?', 'Yes. Import products, customers and suppliers from CSV with a preview before anything is written. Duplicate handling is built in, and you can update prices without ever overwriting stock. Enterprise plans include done-for-you migration from Excel or your old POS.'],
    ['Does it work with multiple tills and branches?', 'Business covers up to three tills and Enterprise covers unlimited tills and branches, each with its own stock and sales views. If your tills need to share live data over a network, talk to us before buying and we will plan the right setup for your shop.'],
    ['What happens to my data if I stop using it?', 'It is your data, in your shop. You can export products, customers, suppliers, sales, cash flow and analytics to CSV at any time, and take a full database backup from inside the app.'],
    ['What if it will not run on my machine?', 'Install the free demo on the actual shop computer before you pay. If the paid installer cannot run on a supported Windows machine, contact us and we will fix it or refund the licence in full.'],
    ['How do I get support?', 'Email or WhatsApp us. Business licences get priority WhatsApp support, and Enterprise includes guided onboarding, staff training and data migration. On-site visits are quoted separately.'],
];

$stats = [
    ['value' => '100%', 'label' => 'Local & offline-first'],
    ['value' => '4-in-1', 'label' => 'Cash, M-Pesa, card, credit'],
    ['value' => 'eTIMS', 'label' => 'KRA-ready receipts'],
    ['value' => '1-click', 'label' => 'Windows installer'],
];

$features = [
    ['bolt', 'Checkout that keeps up', 'Scan a barcode or search, apply a line or cart discount, take cash, M-Pesa, card, voucher or credit — even mixed payments — and print a branded receipt in seconds.'],
    ['wifi-off', 'Works when the internet does not', 'Sales, stock and reports run entirely on the shop computer. Power cuts and dead fibre links no longer stop you from selling.'],
    ['box', 'Stock you can actually trust', 'Per-branch stock, reorder levels, restocking with buying-price updates, and a full stock movement ledger so every packet, crate and kilo is accounted for.'],
    ['truck', 'Purchasing without the paperwork', 'Raise purchase orders with per-line costs, receive partially, auto-post supplier credit, then pay suppliers and track the balance.'],
    ['users', 'Customer credit, under control', 'Save customers with balances, settle payments oldest-first, and see receivables ageing before it becomes a problem.'],
    ['clock', 'Cash shifts that balance', 'Open a shift with a float, close it with declared cash, and instantly see expected cash versus variance for every cashier.'],
    ['chart', 'Reports that answer real questions', 'Revenue trends, top products and cashiers, payment mix, gross profit, expenses, inventory and per-branch performance — with CSV exports.'],
    ['receipt', 'KRA eTIMS / VSCU ready', 'Signed, encrypted receipts and compliance reporting built in. Add eTIMS configuration and we set it up with your KRA PIN.'],
    ['roles', 'The right access for every role', 'Admin, Manager and Employee logins. Employees see sales and the catalogue, not your costs, customers or dashboard.'],
    ['spark', 'Your brand, not ours', 'Company name, logo, colours, contacts and receipt footer are yours. White-label the app shell and every printed receipt.'],
    ['refresh', 'Returns done properly', 'Record a return against the original receipt line, restock automatically, choose the refund method, and keep an audit trail.'],
    ['shield', 'Backups and a paper trail', 'Automatic daily backups with verified restore, login throttling, CSRF protection and an audit log for sensitive changes.'],
];

$steps = [
    ['Pick your licence', 'Choose Starter, Business or Enterprise and pay by M-Pesa or card. Your licence key is issued instantly.'],
    ['Install in minutes', 'Download the Windows installer, run it, and paste your key. The setup wizard captures your shop name, logo and first branch.'],
    ['Start selling', 'Scan, sell, print. Import your stock from CSV whenever you are ready — no consultant required.'],
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($config['product']) ?> — Point of sale for Kenyan shops &amp; supermarkets</title>
<meta name="description" content="Offline-first Windows POS built for Kenyan shops and supermarkets: barcode checkout, stock control, customer credit, cash shifts, analytics and KRA eTIMS. One-off licence from Ksh 19,500.">
<meta name="theme-color" content="#101d24">
<link rel="canonical" href="<?= h(site_url()) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= h($config['product']) ?>">
<meta property="og:title" content="<?= h($config['product']) ?> — run your shop or supermarket from one screen">
<meta property="og:description" content="Offline-first POS for Kenyan shops and supermarkets. Barcode checkout, stock, credit, cash shifts, analytics and KRA eTIMS. One-off licence, no monthly fees.">
<meta property="og:url" content="<?= h(site_url()) ?>">
<meta property="og:image" content="<?= h(site_url('assets/img/shot-sales.png')) ?>">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" href="assets/img/logo.png" type="image/png">
<link rel="stylesheet" href="assets/site.css?v=<?= h($config['app_version']) ?>">
<script type="application/ld+json">
<?= json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'SoftwareApplication',
    'name' => $config['product'],
    'applicationCategory' => 'BusinessApplication',
    'operatingSystem' => 'Windows 10, Windows 11',
    'description' => $config['tagline'],
    'url' => site_url(),
    'offers' => array_map(static fn(array $p): array => [
        '@type' => 'Offer',
        'name' => $p['name'] . ' licence',
        'price' => (string)($p['kes'] / 100),
        'priceCurrency' => 'KES',
        'availability' => 'https://schema.org/InStock',
        'url' => site_url('#pricing'),
    ], $plans),
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?>
</script>
</head>
<body>
<a class="skip-link" href="#main">Skip to content</a>

<header class="site-header" id="top">
    <div class="shell header-inner">
        <a class="brand" href="#top" aria-label="Dukani POS home">
            <span class="brand-mark"><img src="assets/img/logo.png" alt="" width="40" height="40"></span>
            <span class="brand-text">DUKANI<em>POS</em></span>
        </a>

        <nav class="site-nav" id="siteNav" aria-label="Main">
            <a href="#features">Features</a>
            <a href="#tour">Tour</a>
            <a href="#pricing">Pricing</a>
            <a href="#reviews">Reviews</a>
            <a href="#faq">FAQ</a>
        </nav>

        <div class="header-actions">
            <a class="link-quiet" href="https://wa.me/<?= h($config['whatsapp']) ?>" target="_blank" rel="noopener" aria-label="Talk to sales on WhatsApp">
                <?= icon('whatsapp', 'ico sm') ?> <span>Talk to sales</span>
            </a>
            <button class="btn btn-primary btn-sm" type="button" data-buy="business">Buy now</button>
            <button class="nav-toggle" type="button" id="navToggle" aria-expanded="false" aria-controls="siteNav" aria-label="Open menu">
                <span></span><span></span><span></span>
            </button>
        </div>
    </div>
</header>

<main id="main">
    <!-- Hero -->
    <section class="hero">
        <div class="hero-glow" aria-hidden="true"></div>
        <div class="shell hero-grid">
            <div class="hero-copy">
                <p class="eyebrow"><span class="pulse"></span> Built in a Kenyan shop</p>
                <h1>Run your whole shop or supermarket from <span class="accent">one screen.</span></h1>
                <p class="lede">Dukani POS is the offline-first point of sale for shops and supermarkets — barcode checkout, stock, supplier orders, customer credit, cash shifts and KRA eTIMS, in one fast Windows app.</p>
                <div class="hero-cta">
                    <button class="btn btn-primary btn-lg" type="button" data-buy="business">
                        Get your licence <?= icon('arrow', 'ico sm') ?>
                    </button>
                    <a class="btn btn-ghost btn-lg" href="#tour">See it in action</a>
                </div>
                <ul class="hero-trust">
                    <li><?= icon('check', 'ico xs') ?> One-off licence, no monthly fees</li>
                    <li><?= icon('check', 'ico xs') ?> Works without internet</li>
                    <li><?= icon('check', 'ico xs') ?> Installs on Windows in minutes</li>
                </ul>
            </div>

            <div class="hero-visual">
                <div class="browser-frame">
                    <div class="browser-bar">
                        <span class="dot red"></span><span class="dot amber"></span><span class="dot green"></span>
                        <span class="browser-url">localhost:8000 &nbsp;·&nbsp; <?= h($config['product']) ?></span>
                    </div>
                    <img src="assets/img/shot-sales.png" alt="Dukani POS sales screen with a cart, discounts and payment options" width="960" height="540" loading="eager">
                </div>

                <div class="float-card float-sales">
                    <span class="float-label">Today&rsquo;s sales</span>
                    <strong>Ksh 184,250</strong>
                    <span class="delta up">▲ 12.4% vs last Tuesday</span>
                </div>

                <div class="float-card float-stock">
                    <span class="float-icon warn"><?= icon('box', 'ico sm') ?></span>
                    <div>
                        <strong>Low stock</strong>
                        <span>Maize flour 2kg — 4 packets left</span>
                    </div>
                </div>

                <div class="float-card float-receipt">
                    <span class="float-icon ok"><?= icon('receipt', 'ico sm') ?></span>
                    <div>
                        <strong>Receipt printed</strong>
                        <span>Sale #4821 · Cash</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="shell">
            <ul class="stat-strip">
                <?php foreach ($stats as $stat): ?>
                    <li><strong><?= h($stat['value']) ?></strong><span><?= h($stat['label']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <!-- Story -->
    <section class="section story">
        <div class="shell story-grid">
            <div class="story-copy">
                <p class="eyebrow muted">Built in the shop, not in a boardroom</p>
                <h2>It runs a real shop every day.</h2>
                <p>Dukani POS was not designed from a pitch deck. It was built inside a working duka — one that sells unga by the packet, sugar by the kilo and sodas by the crate, and needs change for a thousand-shilling note at 7 pm.</p>
                <p>Every feature comes from a problem the shop actually had: a cashier whose shift did not balance, a customer whose credit was ageing, a supplier delivery that arrived in two parts, or a stock count that never matched the shelf.</p>
                <ul class="tick-list">
                    <li><?= icon('check', 'ico xs') ?> Same software, sold to other shops</li>
                    <li><?= icon('check', 'ico xs') ?> Your branding, your data, your shop</li>
                    <li><?= icon('check', 'ico xs') ?> No cloud lock-in, no per-sale fees</li>
                </ul>
            </div>
            <figure class="story-shot">
                <img src="assets/img/shot-dashboard.png" alt="Dashboard with revenue trend, top products and payment mix" width="960" height="540" loading="lazy">
                <figcaption>Business analytics, straight from the shop&rsquo;s own books.</figcaption>
            </figure>
        </div>
    </section>

    <!-- Features -->
    <section class="section" id="features">
        <div class="shell">
            <div class="section-head">
                <p class="eyebrow">Everything in one install</p>
                <h2>One system. The whole counter.</h2>
                <p class="section-lede">Stop stitching together a till, a stock book, a credit notebook and an Excel sheet. Dukani POS replaces all four — and keeps working when the internet does not.</p>
            </div>

            <div class="feature-grid">
                <?php foreach ($features as $feature): ?>
                    <article class="feature-card">
                        <span class="feature-icon"><?= icon($feature[0]) ?></span>
                        <h3><?= h($feature[1]) ?></h3>
                        <p><?= h($feature[2]) ?></p>
                    </article>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- Product tour -->
    <section class="section section-dark" id="tour">
        <div class="shell">
            <div class="section-head light">
                <p class="eyebrow">A quick tour</p>
                <h2>Fast to learn. Hard to outgrow.</h2>
                <p class="section-lede">Three screens your staff will live in. Tap a tab to look around.</p>
            </div>

            <div class="tour-tabs" role="tablist" aria-label="Product screenshots">
                <button type="button" class="tour-tab is-active" role="tab" aria-selected="true" data-shot="sales" id="tab-sales" aria-controls="tourImage">
                    <span class="tab-index">01</span> Sales counter
                </button>
                <button type="button" class="tour-tab" role="tab" aria-selected="false" data-shot="dashboard" id="tab-dashboard" aria-controls="tourImage">
                    <span class="tab-index">02</span> Dashboard
                </button>
                <button type="button" class="tour-tab" role="tab" aria-selected="false" data-shot="reports" id="tab-reports" aria-controls="tourImage">
                    <span class="tab-index">03</span> Analytics
                </button>
            </div>

            <figure class="tour-shot" id="tourFigure">
                <img id="tourImage" src="assets/img/shot-sales.png" alt="Sales counter with barcode search, cart and payment panel" width="1200" height="675">
                <figcaption id="tourCaption">Scan or search, build the cart, then take cash, M-Pesa, card or credit.</figcaption>
            </figure>

            <div class="tour-points">
                <div><strong>Barcode-first</strong><span>Most USB scanners work like a keyboard — click, scan, done.</span></div>
                <div><strong>Live totals</strong><span>VAT-inclusive pricing, discounts and change calculated for you.</span></div>
                <div><strong>Hold &amp; resume</strong><span>Park a cart for the customer who forgot their wallet.</span></div>
                <div><strong>Branded receipts</strong><span>Your logo, contacts and footer on every print.</span></div>
            </div>
        </div>
    </section>

    <!-- How it works -->
    <section class="section">
        <div class="shell">
            <div class="section-head">
                <p class="eyebrow">From payment to first sale</p>
                <h2>Live in an afternoon.</h2>
            </div>
            <ol class="steps">
                <?php foreach ($steps as $index => $step): ?>
                    <li class="step">
                        <span class="step-number"><?= $index + 1 ?></span>
                        <h3><?= h($step[0]) ?></h3>
                        <p><?= h($step[1]) ?></p>
                    </li>
                <?php endforeach; ?>
            </ol>
            <div class="requirement">
                <?= icon('windows', 'ico') ?>
                <div>
                    <strong>Runs on Windows 10 &amp; 11</strong>
                    <span>Installer bundles everything it needs. No PHP, Apache or database setup. Data stays in your shop and survives upgrades.</span>
                </div>
                <a class="link-arrow" href="#faq">Read the requirements <?= icon('arrow', 'ico xs') ?></a>
            </div>
        </div>
    </section>

    <!-- Pricing -->
    <section class="section section-tint" id="pricing">
        <div class="shell">
            <div class="section-head">
                <p class="eyebrow">Simple, one-off pricing</p>
                <h2>Buy it once. Own it forever.</h2>
                <p class="section-lede">Licences are per business, not per sale. Prices are in Kenyan shillings and include setup of the software plus the update window for your plan.</p>
            </div>

            <div class="currency-toggle" role="group" aria-label="Currency">
                <button type="button" class="is-active" data-currency="KES">Ksh</button>
                <button type="button" data-currency="USD">USD</button>
            </div>

            <div class="pricing-grid">
                <?php foreach ($plans as $plan): ?>
                    <article class="price-card<?= $plan['badge'] ? ' is-featured' : '' ?>">
                        <?php if ($plan['badge']): ?>
                            <span class="price-badge"><?= h($plan['badge']) ?></span>
                        <?php endif; ?>
                        <header>
                            <h3><?= h($plan['name']) ?></h3>
                            <p><?= h($plan['tagline']) ?></p>
                        </header>
                        <div class="price">
                            <span class="price-amount" data-kes="<?= (int)$plan['kes'] ?>" data-usd="<?= (int)$plan['usd'] ?>">
                                Ksh <?= number_format($plan['kes'] / 100) ?>
                            </span>
                            <span class="price-period">one-off</span>
                        </div>
                        <p class="price-meta"><?= h($plan['tills']) ?> · <?= h($plan['support']) ?></p>
                        <ul class="price-features">
                            <?php foreach ($plan['features'] as $line): ?>
                                <li><?= icon('check', 'ico xs') ?><?= h($line) ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <button class="btn <?= $plan['badge'] ? 'btn-primary' : 'btn-outline' ?> btn-block" type="button" data-buy="<?= h($plan['id']) ?>">
                            Buy <?= h($plan['name']) ?>
                        </button>
                        <p class="price-fine">Instant licence · M-Pesa or card</p>
                    </article>
                <?php endforeach; ?>
            </div>

            <div class="pricing-foot">
                <div class="addons">
                    <strong>Optional extras</strong>
                    <ul>
                        <?php foreach ($config['addons'] as $addon): ?>
                            <li><span><?= h($addon['name']) ?></span><em><?= h($addon['price']) ?></em></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <div class="pricing-promise">
                    <span class="promise-icon"><?= icon('shield', 'ico') ?></span>
                    <div>
                        <strong>Try it before you pay</strong>
                        <p>Book a free demo on your own stock. If the paid installer will not run on a supported Windows machine, we repair it or refund you in full.</p>
                    </div>
                    <a class="btn btn-ghost btn-sm" href="https://wa.me/<?= h($config['whatsapp']) ?>?text=<?= rawurlencode('Hi, I would like a demo of Dukani POS for my shop.') ?>" target="_blank" rel="noopener">Book a demo</a>
                </div>
            </div>

            <div class="pay-strip" aria-label="Accepted payment methods">
                <span class="pay-label">Pay with</span>
                <span class="pay-chip"><b>M-PESA</b></span>
                <span class="pay-chip"><b>VISA</b></span>
                <span class="pay-chip"><b>Mastercard</b></span>
                <span class="pay-chip">Bank transfer</span>
                <span class="pay-note"><?= h($pricingNote) ?></span>
            </div>
        </div>
    </section>

    <!-- Reviews -->
    <section class="section" id="reviews">
        <div class="shell">
            <div class="section-head split">
                <div>
                    <p class="eyebrow">From the counter</p>
                    <h2>What shop owners say.</h2>
                </div>
                <button class="btn btn-outline" type="button" id="reviewOpen">Write a review</button>
            </div>

            <div class="reviews-layout">
                <aside class="rating-panel">
                    <div class="rating-big<?= $summary['count'] ? '' : ' is-new' ?>" id="ratingAverage"><?= $summary['count'] ? number_format((float)$summary['average'], 1) : 'New' ?></div>
                    <div class="stars stars-lg" id="ratingStars" role="img" aria-label="<?= h((string)$summary['average']) ?> out of 5">
                        <?php for ($i = 1; $i <= 5; $i++): ?>
                            <span class="star<?= $i <= round((float)$summary['average']) ? ' on' : '' ?>"><?= icon('star', 'ico sm') ?></span>
                        <?php endfor; ?>
                    </div>
                    <p class="rating-count" id="ratingCount"><?= $summary['count'] ?> review<?= $summary['count'] === 1 ? '' : 's' ?></p>
                    <div class="rating-bars" id="ratingBars">
                        <?php foreach ([5, 4, 3, 2, 1] as $star): ?>
                            <?php $pct = $summary['count'] ? round($summary['dist'][$star] / $summary['count'] * 100) : 0; ?>
                            <div class="rating-bar"><span><?= $star ?></span><div><i style="width:<?= $pct ?>%"></i></div><em><?= $summary['dist'][$star] ?></em></div>
                        <?php endforeach; ?>
                    </div>
                    <p class="rating-hint">Reviews are moderated so only real shops appear here.</p>
                </aside>

                <div class="reviews-list" id="reviewsList">
                    <?php if (!$reviews): ?>
                        <div class="review-empty" id="reviewEmpty">
                            <span class="empty-icon"><?= icon('receipt', 'ico') ?></span>
                            <h3>No reviews yet — be the first.</h3>
                            <p>Using Dukani POS in your shop? Tell other shop owners what changed. Reviews are published after a quick check.</p>
                            <button class="btn btn-primary btn-sm" type="button" data-review-open>Write the first review</button>
                        </div>
                    <?php else: ?>
                        <?php foreach ($reviews as $review): ?>
                            <article class="review-card">
                                <header>
                                    <span class="avatar" aria-hidden="true"><?= h(mb_strtoupper(mb_substr($review['name'], 0, 1))) ?></span>
                                    <div>
                                        <strong><?= h($review['name']) ?></strong>
                                        <span><?= h(trim($review['role'] . ($review['business'] ? ' · ' . $review['business'] : ''), ' ·')) ?></span>
                                    </div>
                                    <div class="stars" role="img" aria-label="<?= (int)$review['rating'] ?> out of 5">
                                        <?php for ($i = 1; $i <= 5; $i++): ?>
                                            <span class="star<?= $i <= (int)$review['rating'] ? ' on' : '' ?>"><?= icon('star', 'ico sm') ?></span>
                                        <?php endfor; ?>
                                    </div>
                                </header>
                                <p><?= nl2br(h($review['message'])) ?></p>
                                <time datetime="<?= h($review['created_at']) ?>"><?= h(date('M Y', strtotime($review['created_at']) ?: time())) ?></time>
                            </article>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </section>

    <!-- FAQ -->
    <section class="section section-tint" id="faq">
        <div class="shell faq-grid">
            <div class="faq-intro">
                <p class="eyebrow">Questions, answered</p>
                <h2>Before you buy.</h2>
                <p>Still unsure whether it fits your shop? Send us a photo of your counter and we will tell you honestly what you need.</p>
                <a class="btn btn-primary" href="https://wa.me/<?= h($config['whatsapp']) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 'ico sm') ?> Ask on WhatsApp</a>
            </div>
            <div class="faq-list">
                <?php foreach ($faqs as $faq): ?>
                    <details class="faq-item">
                        <summary><?= h($faq[0]) ?><span class="faq-plus" aria-hidden="true"></span></summary>
                        <p><?= h($faq[1]) ?></p>
                    </details>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    <!-- Final CTA -->
    <section class="cta-band">
        <div class="shell cta-inner">
            <div>
                <p class="eyebrow light">Ready when you are</p>
                <h2>Give your counter the system it deserves.</h2>
                <p>One licence. One install. Every sale, bag and shilling accounted for.</p>
            </div>
            <div class="cta-actions">
                <button class="btn btn-light btn-lg" type="button" data-buy="business">Buy a licence</button>
                <a class="btn btn-outline-light btn-lg" href="https://wa.me/<?= h($config['whatsapp']) ?>" target="_blank" rel="noopener">Talk to a human</a>
            </div>
        </div>
    </section>
</main>

<footer class="site-footer">
    <div class="shell footer-grid">
        <div class="footer-brand">
            <a class="brand" href="#top">
                <span class="brand-mark"><img src="assets/img/logo.png" alt="" width="40" height="40"></span>
                <span class="brand-text">DUKANI<em>POS</em></span>
            </a>
            <p><?= h($config['tagline']) ?></p>
            <p class="footer-meta">Version <?= h($config['app_version']) ?> · <?= h($config['location']) ?></p>
        </div>
        <div>
            <h3>Product</h3>
            <a href="#features">Features</a>
            <a href="#tour">Screenshots</a>
            <a href="#pricing">Pricing</a>
            <a href="#faq">FAQ</a>
        </div>
        <div>
            <h3>Contact</h3>
            <a href="mailto:<?= h($config['email']) ?>"><?= h($config['email']) ?></a>
            <a href="tel:<?= h(preg_replace('/\s+/', '', $config['phone'])) ?>"><?= h($config['phone']) ?></a>
            <a href="https://wa.me/<?= h($config['whatsapp']) ?>" target="_blank" rel="noopener">WhatsApp</a>
            <a href="#reviews">Leave a review</a>
        </div>
        <div class="footer-badges">
            <h3>Good to know</h3>
            <span><?= icon('shield', 'ico xs') ?> Local data, no cloud lock-in</span>
            <span><?= icon('windows', 'ico xs') ?> Windows 10 &amp; 11</span>
            <span><?= icon('receipt', 'ico xs') ?> eTIMS-ready receipts</span>
        </div>
    </div>
    <div class="shell footer-bottom">
        <span>&copy; <?= $year ?> <?= h($config['company']) ?>. All rights reserved.</span>
        <span class="footer-legal">
            <a href="legal.php?doc=terms">Terms</a>
            <a href="legal.php?doc=refunds">Refunds</a>
            <a href="legal.php?doc=privacy">Privacy</a>
        </span>
        <span>Prices in KES. eTIMS and gateway fees are charged by their providers.</span>
    </div>
</footer>

<!-- Buy modal -->
<div class="modal" id="buyModal" role="dialog" aria-modal="true" aria-labelledby="buyTitle" hidden>
    <div class="modal-backdrop" data-close></div>
    <div class="modal-panel modal-wide">
        <button class="modal-close" type="button" data-close aria-label="Close">&times;</button>

        <div class="checkout" id="checkoutForm">
            <div class="checkout-summary">
                <p class="eyebrow">Order summary</p>
                <h2 id="buyTitle">Get your Dukani POS licence</h2>
                <div class="summary-card">
                    <div>
                        <span class="summary-plan" id="summaryPlan">Business</span>
                        <span class="summary-meta" id="summaryMeta">Up to 3 tills · 1 branch</span>
                    </div>
                    <strong id="summaryPrice">Ksh 39,500</strong>
                </div>
                <ul class="summary-includes" id="summaryIncludes"></ul>
                <p class="summary-note"><?= icon('bolt', 'ico xs') ?> Licence key issued instantly after payment.</p>
                <?php if ($staticExport): ?>
                    <p class="demo-note"><?= icon('code', 'ico xs') ?> This is the static preview site, so payment cannot be taken here. Send your order on WhatsApp and we will reply with a secure M-Pesa or card payment link.</p>
                <?php elseif ($mode === 'demo'): ?>
                    <p class="demo-note"><?= icon('code', 'ico xs') ?> Preview mode — this checkout is simulated. Connect Paystack, Flutterwave or manual M-Pesa in <code>site/.env</code> to take real money.</p>
                <?php endif; ?>
            </div>

            <form class="checkout-form" id="orderForm" novalidate>
                <?php if (!$staticExport): ?>
                    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                <?php endif; ?>
                <input type="hidden" name="plan" id="planInput" value="business">
                <div class="field-row">
                    <label>Full name<input name="name" autocomplete="name" required maxlength="80" placeholder="e.g. John Wekesa"></label>
                    <label>Shop / business<input name="business" autocomplete="organization" maxlength="120" placeholder="e.g. Wekesa Stores"></label>
                </div>
                <div class="field-row">
                    <label>Email<input name="email" type="email" autocomplete="email" required maxlength="120" placeholder="you@example.com"></label>
                    <label>Phone (M-Pesa)<input name="phone" type="tel" autocomplete="tel" required maxlength="20" placeholder="07xx xxx xxx"></label>
                </div>
                <label>Town / county<input name="location" autocomplete="address-level2" maxlength="120" placeholder="e.g. Bungoma"></label>

                <label class="check">
                    <input type="checkbox" name="terms" required>
                    <span>I agree to the <a href="legal.php?doc=terms" target="_blank" rel="noopener">licence terms</a> and understand this is a one-off purchase for <strong id="termsPlan">Business</strong>.</span>
                </label>

                <p class="form-error" id="orderError" role="alert" hidden></p>

                <button class="btn btn-primary btn-block btn-lg" type="submit" id="orderSubmit">
                    <?= $staticExport ? 'Order' : 'Pay' ?> <span id="payAmount">Ksh 39,500</span>
                </button>
                <p class="secure-note" id="fxNote" hidden><?= icon('bolt', 'ico xs') ?> USD is shown for reference — you are charged the KES amount.</p>
                <p class="secure-note"><?= icon('shield', 'ico xs') ?> <?= $staticExport ? 'We reply with a secure payment link · No card details touch this site' : 'Secure checkout · Card &amp; M-Pesa · No card details touch our server' ?></p>
            </form>
        </div>

        <?php if ($staticExport): ?>
        <div class="checkout-state" id="checkoutHandoff" hidden>
            <span class="state-icon"><?= icon('whatsapp', 'ico') ?></span>
            <h2>Send your order on WhatsApp</h2>
            <p>Check the details below and tap the button. We reply with a secure M-Pesa or card payment link, then issue your licence key straight after payment.</p>
            <div class="manual-lines" id="manualLines"></div>
            <a class="btn btn-primary btn-block" id="manualWhatsapp" href="#" target="_blank" rel="noopener"><?= icon('whatsapp', 'ico sm') ?> Send order on WhatsApp</a>
            <a class="btn btn-ghost btn-block" id="manualEmail" href="#">Or email <?= h($config['email']) ?></a>
            <button class="btn btn-ghost btn-block" type="button" data-close>I&rsquo;ll do this later</button>
            <p class="manual-note" id="manualNote"></p>
        </div>
        <?php else: ?>
        <div class="checkout-state" id="checkoutManual" hidden>
            <span class="state-icon"><?= icon('phone', 'ico') ?></span>
            <h2>Complete your M-Pesa payment</h2>
            <p>Pay the exact amount using the details below, then send us the confirmation code so we can activate your licence.</p>
            <div class="manual-lines" id="manualLines"></div>
            <a class="btn btn-primary btn-block" id="manualWhatsapp" href="#" target="_blank" rel="noopener"><?= icon('whatsapp', 'ico sm') ?> Send confirmation on WhatsApp</a>
            <button class="btn btn-ghost btn-block" type="button" id="manualCheck">I have paid — check status</button>
            <button class="btn btn-ghost btn-block" type="button" data-close>I&rsquo;ll do this later</button>
            <p class="manual-note" id="manualNote"></p>
        </div>

        <div class="checkout-state" id="checkoutPending" hidden>
            <span class="state-icon spin"><?= icon('refresh', 'ico') ?></span>
            <h2 id="pendingTitle">Waiting for your payment</h2>
            <p id="pendingText">Check your phone for the M-Pesa prompt and enter your PIN. This page updates automatically.</p>
            <div class="pending-ref">Order <strong id="pendingRef"></strong></div>
        </div>

        <div class="checkout-state" id="checkoutSuccess" hidden>
            <span class="state-icon ok"><?= icon('check', 'ico') ?></span>
            <h2>You&rsquo;re in. Licence issued.</h2>
            <p class="success-lede" id="successCopy">Keep this key safe — it is tied to your order.</p>

            <div class="license-box">
                <span>Licence key</span>
                <div><code id="licenseKey">DKP-BIZ-XXXX-XXXX-XXXX</code>
                    <button class="icon-btn" type="button" id="copyLicense" title="Copy licence key"><?= icon('copy', 'ico sm') ?></button>
                </div>
            </div>

            <div class="success-actions">
                <a class="btn btn-primary btn-block" id="downloadBtn" href="#"><?= icon('download', 'ico sm') ?> Download installer</a>
                <p class="download-note" id="downloadNote"></p>
            </div>

            <ol class="success-steps">
                <li>Run the installer on the shop computer.</li>
                <li>Paste your licence key on the welcome screen.</li>
                <li>Add your business name, logo and first branch.</li>
                <li>Import your stock or add products and start selling.</li>
            </ol>

            <button class="btn btn-ghost btn-block" type="button" data-close>Done</button>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Review modal -->
<div class="modal" id="reviewModal" role="dialog" aria-modal="true" aria-labelledby="reviewTitle" hidden>
    <div class="modal-backdrop" data-close></div>
    <div class="modal-panel">
        <button class="modal-close" type="button" data-close aria-label="Close">&times;</button>
        <form id="reviewForm" novalidate>
            <p class="eyebrow">Your experience</p>
            <h2 id="reviewTitle">Write a review</h2>
            <p class="modal-sub">Reviews are checked before publishing. Please use the shop name you actually run.</p>
            <?php if (!$staticExport): ?>
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <?php endif; ?>
            <input type="hidden" name="rating" id="reviewRating" value="5">

            <fieldset class="rating-picker">
                <legend>Your rating</legend>
                <div class="star-picker" role="radiogroup" aria-label="Rating out of 5">
                    <?php for ($i = 1; $i <= 5; $i++): ?>
                        <button type="button" class="star-pick<?= $i <= 5 ? ' on' : '' ?>" data-rating="<?= $i ?>" role="radio" aria-checked="<?= $i === 5 ? 'true' : 'false' ?>" aria-label="<?= $i ?> star<?= $i === 1 ? '' : 's' ?>"><?= icon('star', 'ico') ?></button>
                    <?php endfor; ?>
                </div>
            </fieldset>

            <div class="field-row">
                <label>Your name<input name="name" required maxlength="60" autocomplete="name"></label>
                <label>Shop name<input name="business" maxlength="80" autocomplete="organization"></label>
            </div>
            <label>Role <span class="optional">(optional)</span>
                <select name="role">
                    <option value="">Choose…</option>
                    <option>Owner</option>
                    <option>Manager</option>
                    <option>Cashier</option>
                    <option>Accountant</option>
                </select>
            </label>
            <label>What changed in your shop?<textarea name="message" rows="4" required minlength="20" maxlength="700" placeholder="What did you use before, and what is easier now?"></textarea></label>
            <p class="form-error" id="reviewError" role="alert" hidden></p>
            <button class="btn btn-primary btn-block" type="submit" id="reviewSubmit">Submit review</button>
        </form>
        <?php if ($staticExport): ?>
        <div class="checkout-state" id="reviewThanks" hidden>
            <span class="state-icon ok"><?= icon('check', 'ico') ?></span>
            <h2>Send it on WhatsApp</h2>
            <p>Your review is ready in the WhatsApp message. Send it and we will publish it here after a quick check.</p>
            <a class="btn btn-primary btn-block" id="reviewWhatsapp" href="#" target="_blank" rel="noopener"><?= icon('whatsapp', 'ico sm') ?> Open WhatsApp</a>
            <button class="btn btn-ghost btn-block" type="button" data-close>Close</button>
        </div>
        <?php else: ?>
        <div class="checkout-state" id="reviewThanks" hidden>
            <span class="state-icon ok"><?= icon('check', 'ico') ?></span>
            <h2>Thank you.</h2>
            <p>Your review is in the queue. Once it is approved it will appear on this page.</p>
            <button class="btn btn-ghost btn-block" type="button" data-close>Close</button>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="toast" id="toast" role="status" aria-live="polite" hidden></div>

<?php
$jsPlans = array_map(static fn(array $p): array => [
    'id'       => $p['id'],
    'name'     => $p['name'],
    'kes'      => (int)$p['kes'],
    'usd'      => (int)$p['usd'],
    'tills'    => $p['tills'],
    'support'  => $p['support'],
    'features' => $p['features'],
], $plans);

$sitePayload = $staticExport
    ? [
        'static'   => true,
        'mode'     => 'whatsapp',
        'whatsapp' => $config['whatsapp'],
        'email'    => $config['email'],
        'phone'    => $config['phone'],
        'currency' => $config['currency'],
        'rate'     => $config['usd_rate'],
        'plans'    => $jsPlans,
    ]
    : [
        'api'         => site_url('api.php'),
        'csrf'        => csrf_token(),
        'mode'        => $mode,
        'currency'    => $config['currency'],
        'rate'        => $config['usd_rate'],
        'plans'       => $jsPlans,
        'downloads'   => (bool)is_file((string)$config['download_file']),
        'mailEnabled' => (bool)$config['mail']['enabled'],
        'initialOrder' => isset($_GET['paid'], $_GET['t']) ? ['ref' => (string)$_GET['paid'], 'token' => (string)$_GET['t']] : null,
    ];
?>
<script>
window.DUKANI_SITE = <?= json_encode($sitePayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="assets/site.js?v=<?= h($config['app_version']) ?>" defer></script>
</body>
</html>
