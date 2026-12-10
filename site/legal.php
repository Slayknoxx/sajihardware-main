<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

site_session();

$config = site_config();
$doc = (string)($_GET['doc'] ?? 'terms');
$docs = [
    'terms' => [
        'title' => 'Licence terms',
        'intro' => 'Plain-language terms for buying and using Dukani POS. Last updated ' . date('F Y') . '.',
        'sections' => [
            ['1. What you are buying', 'A one-off, perpetual licence to install and use Dukani POS for one business. The plan you choose sets how many tills and branches the licence covers and how long free updates are included (shown on the pricing section at the time of purchase).'],
            ['2. Your licence key', 'Your key is issued to the business named on the order. You may install the software on your own shop computers up to the limit of your plan. You may not resell, sublicense, rent or redistribute the software or your key.'],
            ['3. Updates and support', 'Free updates are included for the period shown on your plan from the date of purchase. After that you can keep using the version you have indefinitely. Support is provided by email and WhatsApp during normal business hours; on-site visits and data migration are quoted separately.'],
            ['4. Your data', 'All sales, stock and customer data lives on your own computer in a local database. We do not have remote access to it and we do not host it. You are responsible for your own backups, and the app includes automatic backups you can download or restore.'],
            ['5. Third-party services', 'Optional services such as KRA eTIMS, M-Pesa STK Push and card payments are provided by third parties under their own terms and fees. We configure the integration but do not control those services.'],
            ['6. Acceptable use', 'Do not use the software to record false sales, evade tax, or break Kenyan law. Do not attempt to remove licence notices, circumvent licence limits, or use the software to build a competing product.'],
            ['7. Liability', 'The software is provided as-is. To the extent permitted by Kenyan law, our total liability for any claim is limited to the amount you paid for the licence. We are not liable for lost profits or data loss caused by hardware failure, power cuts or operator error.'],
            ['8. Changes', 'We may update these terms for future purchases. The terms that applied when you bought your licence continue to apply to that licence.'],
        ],
    ],
    'refunds' => [
        'title' => 'Refund policy',
        'intro' => 'We would rather you try the software first than buy it and regret it.',
        'sections' => [
            ['Try before you pay', 'Book a free demo and run it on your own stock and your own shop computer before paying. That is the best way to be sure the software fits how your business works.'],
            ['If the installer will not run', 'If the paid installer cannot run on a supported Windows 10 or 11 machine, contact us. We will fix the problem or refund your licence in full.'],
            ['Duplicate or accidental payments', 'If you are charged twice for the same order, or pay the wrong amount by mistake, contact us with the M-Pesa or card reference and we will refund the difference or the duplicate.'],
            ['Changed your mind', 'Tell us within 7 days of purchase and do not activate or use the licence. We will refund the licence fee to the original payment method. Once a licence has been used in a live shop, the sale is final because the software cannot be returned.'],
            ['How refunds are paid', 'Refunds go back to the original payment method (M-Pesa or card) within 5–10 business days. Bank, gateway and currency charges are set by those providers and may not be refundable.'],
            ['How to request one', 'Email ' . $config['email'] . ' or WhatsApp ' . $config['phone'] . ' with your order reference and the reason. We reply within two business days.'],
        ],
    ],
    'privacy' => [
        'title' => 'Privacy policy',
        'intro' => 'What we collect when you buy or review Dukani POS, and what we do with it.',
        'sections' => [
            ['What we collect', 'When you buy a licence: your name, business name, email, phone number, town/county and the plan you chose. When you leave a review: your name, shop name, role, rating and message. We also store the order reference, payment status and licence key.'],
            ['Card and M-Pesa data', 'Card details are entered on the payment gateway’s own hosted page. They never reach our server. For manual M-Pesa payments we only see the confirmation code you send us.'],
            ['Why we use it', 'To issue and support your licence, to confirm payments, to send your installer link, to publish moderated reviews, and to keep basic sales records for accounting and tax.'],
            ['Cookies', 'The site uses one session cookie to protect forms against cross-site request forgery. It contains no advertising or tracking identifiers. No third-party analytics or advertising cookies are set by this site.'],
            ['Who we share it with', 'Only the payment gateway (to process your payment) and our email provider (to send your licence). We do not sell or rent personal data.'],
            ['How long we keep it', 'Order and licence records are kept for as long as the licence is supported, and longer where tax law requires it. Reviews stay published until you ask us to remove them.'],
            ['Your rights', 'Under the Kenya Data Protection Act you can ask for a copy of your data, ask us to correct it, or ask us to delete it where we are not required to keep it. Email ' . $config['email'] . ' and we will respond within 30 days.'],
            ['Security', 'Order data is stored in a local SQLite database that is not web-accessible, admin access is token-protected, and payment confirmations are verified with the gateway before a licence is issued.'],
        ],
    ],
];

$page = $docs[$doc] ?? $docs['terms'];
$doc = isset($docs[$doc]) ? $doc : 'terms';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($page['title']) ?> · <?= h($config['product']) ?></title>
<meta name="description" content="<?= h($page['intro']) ?>">
<link rel="canonical" href="<?= h(site_url('legal.php?doc=' . $doc)) ?>">
<meta name="robots" content="index,follow">
<link rel="icon" href="assets/img/logo.png" type="image/png">
<link rel="stylesheet" href="assets/site.css?v=<?= h($config['app_version']) ?>">
</head>
<body class="legal-body">
<header class="site-header">
    <div class="shell header-inner">
        <a class="brand" href="index.php" aria-label="Dukani POS home">
            <span class="brand-mark"><img src="assets/img/logo.png" alt="" width="40" height="40"></span>
            <span class="brand-text">DUKANI<em>POS</em></span>
        </a>
        <nav class="site-nav legal-nav" aria-label="Legal">
            <a href="index.php#pricing">Pricing</a>
            <a href="index.php#reviews">Reviews</a>
            <a href="legal.php?doc=terms"<?= $doc === 'terms' ? ' aria-current="page"' : '' ?>>Terms</a>
            <a href="legal.php?doc=refunds"<?= $doc === 'refunds' ? ' aria-current="page"' : '' ?>>Refunds</a>
            <a href="legal.php?doc=privacy"<?= $doc === 'privacy' ? ' aria-current="page"' : '' ?>>Privacy</a>
        </nav>
        <div class="header-actions">
            <a class="btn btn-sm btn-primary" href="index.php#pricing">Buy now</a>
        </div>
    </div>
</header>

<main class="legal-page">
    <div class="shell">
        <a class="back-link" href="index.php">&larr; Back to <?= h($config['product']) ?></a>
        <nav class="legal-docs" aria-label="Legal documents">
            <a href="legal.php?doc=terms"<?= $doc === 'terms' ? ' aria-current="page"' : '' ?>>Terms</a>
            <a href="legal.php?doc=refunds"<?= $doc === 'refunds' ? ' aria-current="page"' : '' ?>>Refunds</a>
            <a href="legal.php?doc=privacy"<?= $doc === 'privacy' ? ' aria-current="page"' : '' ?>>Privacy</a>
        </nav>
        <h1><?= h($page['title']) ?></h1>
        <p class="legal-intro"><?= h($page['intro']) ?></p>
        <?php foreach ($page['sections'] as $section): ?>
            <section class="legal-section">
                <h2><?= h($section[0]) ?></h2>
                <p><?= h($section[1]) ?></p>
            </section>
        <?php endforeach; ?>
        <div class="legal-contact">
            <strong>Questions?</strong>
            <span>Email <a href="mailto:<?= h($config['email']) ?>"><?= h($config['email']) ?></a> or WhatsApp <a href="https://wa.me/<?= h($config['whatsapp']) ?>"><?= h($config['phone']) ?></a>.</span>
        </div>
    </div>
</main>

<footer class="site-footer">
    <div class="shell footer-bottom">
        <span>&copy; <?= date('Y') ?> <?= h($config['company']) ?>. All rights reserved.</span>
        <span class="footer-legal">
            <a href="legal.php?doc=terms">Terms</a>
            <a href="legal.php?doc=refunds">Refunds</a>
            <a href="legal.php?doc=privacy">Privacy</a>
        </span>
    </div>
</footer>
</body>
</html>
