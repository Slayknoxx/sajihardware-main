<?php
/**
 * Dukani POS — marketing site configuration.
 *
 * Everything that changes between deployments lives here (or in site/.env,
 * which overrides these values and is ignored by git). Prices are in integer
 * minor units (cents) so totals never drift, matching the POS app itself.
 */

declare(strict_types=1);

// --- Environment -------------------------------------------------------------
if (!function_exists('site_env')) {
    function site_env(string $key, mixed $default = null): mixed
    {
        static $fileValues = null;
        if ($fileValues === null) {
            $fileValues = [];
            $path = __DIR__ . DIRECTORY_SEPARATOR . '.env';
            if (is_file($path)) {
                foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    $line = trim($line);
                    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                        continue;
                    }
                    [$k, $v] = explode('=', $line, 2);
                    $v = trim($v);
                    if (strlen($v) > 1 && (($v[0] === '"' && str_ends_with($v, '"')) || ($v[0] === "'" && str_ends_with($v, "'")))) {
                        $v = substr($v, 1, -1);
                    }
                    $fileValues[trim($k)] = $v;
                }
            }
        }

        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($value === false || $value === null || trim((string)$value) === '') {
            $value = $fileValues[$key] ?? null;
        }
        if ($value === null || trim((string)$value) === '') {
            return $default;
        }
        return $value;
    }
}

function site_bool(string $key, bool $default = false): bool
{
    return filter_var(site_env($key, $default ? 'true' : 'false'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
}

$detectedUrl = 'https://dukanipos.co.ke';
$isLocalHost = false;
if (PHP_SAPI !== 'cli' && !empty($_SERVER['HTTP_HOST'])) {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $detectedUrl = $scheme . '://' . $_SERVER['HTTP_HOST'];
    $hostOnly = strtolower((string)parse_url($detectedUrl, PHP_URL_HOST));
    $isLocalHost = in_array($hostOnly, ['localhost', '127.0.0.1', '::1'], true);
}

$version = '1.4.1.1';

return [
    // --- Identity ------------------------------------------------------------
    'site_url'     => rtrim((string)site_env('SITE_URL', $detectedUrl), '/'),
    'product'      => 'Dukani POS',
    'product_long' => 'Dukani Retail POS',
    'company'      => 'Dukani POS',
    'tagline'      => 'The point of sale built for Kenyan shops and supermarkets.',
    'domain'       => (string)site_env('SITE_DOMAIN', 'dukanipos.co.ke'),
    'email'        => (string)site_env('SALES_EMAIL', 'kimtaihassan131@gmail.com'),
    'phone'        => (string)site_env('SALES_PHONE', '+254 112 982 306'),
    'whatsapp'     => (string)site_env('SALES_WHATSAPP', '254112982306'),
    'location'     => 'Nairobi, Kenya',
    'app_version'  => '1.4.1.1',
    // --- Money ---------------------------------------------------------------
    'currency'      => 'KES',
    'currency_symbol' => 'Ksh',
    'usd_rate'      => (float)site_env('USD_RATE', '130'), // KES per USD, display only

    // One-off licence pricing. `usd` is informational; KES is charged.
    'plans' => [
        [
            'id'       => 'starter',
            'code'     => 'STR',
            'name'     => 'Starter',
            'tagline'  => 'For the shop with a single till.',
            'kes'      => 1950000,  // KES 19,500
            'usd'      => 149,
            'badge'    => null,
            'tills'    => '1 till · 1 branch',
            'support'  => '6 months of updates',
            'features' => [
                'One Windows till, one branch',
                'Barcode scanning & receipt printing',
                'Cash, M-Pesa, card & credit sales',
                'Product catalogue & stock control',
                'Daily sales and cash-shift reports',
                'Local backups included',
            ],
        ],
        [
            'id'       => 'business',
            'code'     => 'BIZ',
            'name'     => 'Business',
            'tagline'  => 'The complete package for a busy store.',
            'kes'      => 3950000,  // KES 39,500
            'usd'      => 299,
            'badge'    => 'Most popular',
            'tills'    => 'Up to 3 tills · 1 branch',
            'support'  => '12 months of updates',
            'features' => [
                'Everything in Starter',
                'Up to 3 tills on one branch',
                'Purchase orders & supplier credit',
                'Customer credit, payments & ageing',
                'Advanced analytics & CSV exports',
                'M-Pesa payment recording',
                'Priority WhatsApp support',
            ],
        ],
        [
            'id'       => 'enterprise',
            'code'     => 'ENT',
            'name'     => 'Enterprise',
            'tagline'  => 'Multi-branch retail, fully covered.',
            'kes'      => 7950000,  // KES 79,500
            'usd'      => 599,
            'badge'    => null,
            'tills'    => 'Unlimited tills · unlimited branches',
            'support'  => '24 months of updates',
            'features' => [
                'Everything in Business',
                'Unlimited tills and branches',
                'Per-branch stock and sales views',
                'KRA eTIMS / VSCU integration setup',
                'Guided onboarding & staff training',
                'Priority on-site support options',
                'Data migration from Excel or old POS',
            ],
        ],
    ],

    // Add-ons are quoted after purchase, shown on the pricing section.
    'addons' => [
        ['name' => 'KRA eTIMS / VSCU setup', 'price' => 'from KES 10,000'],
        ['name' => 'On-site training & data migration', 'price' => 'from KES 7,500'],
        ['name' => 'USB barcode scanner & thermal printer', 'price' => 'from KES 12,500'],
    ],

    // --- Payments ------------------------------------------------------------
    // mode: 'demo'      -> marks orders paid instantly (preview only!)
    //       'paystack'  -> hosted card + M-Pesa checkout
    //       'flutterwave' -> hosted card + M-Pesa checkout
    //       'manual'    -> shows M-Pesa Paybill instructions, admin confirms
    'payment' => [
        'mode' => (string)site_env('PAYMENT_MODE', 'demo'),
        // Demo checkout issues free licences. It is always allowed on
        // localhost; on a live domain it needs ALLOW_DEMO=true explicitly.
        'allow_demo' => site_bool('ALLOW_DEMO', false),

        'paystack' => [
            'secret_key' => (string)site_env('PAYSTACK_SECRET_KEY', ''),
            'public_key' => (string)site_env('PAYSTACK_PUBLIC_KEY', ''),
        ],
        'flutterwave' => [
            'secret_key'  => (string)site_env('FLW_SECRET_KEY', ''),
            'secret_hash' => (string)site_env('FLW_SECRET_HASH', ''),
        ],
        'manual' => [
            'paybill' => (string)site_env('MPESA_PAYBILL', '247247'),
            'account' => (string)site_env('MPESA_ACCOUNT', 'DUKANIPOS'),
            'till'    => (string)site_env('MPESA_TILL', ''),
            'note'    => 'Pay the exact amount, then send the M-Pesa confirmation code on WhatsApp so we can activate your licence.',
        ],
    ],

    // --- Delivery ------------------------------------------------------------
    // Where the paid installer lives. Keep it OUTSIDE the web root and point
    // this at the file; download.php streams it only for paid orders.
    'download_file' => (string)site_env('DOWNLOAD_FILE', dirname(__DIR__) . '/dist/Dukani-POS-' . $version . '-setup.exe'),
    'download_name' => 'Dukani-POS-setup.exe',

    // Optional transactional email (uses PHP mail()). Leave disabled until the
    // domain has SPF/DKIM set up, otherwise receipts land in spam.
    'mail' => [
        'enabled' => site_bool('MAIL_ENABLED', false),
        'from'    => (string)site_env('MAIL_FROM', 'licences@dukanipos.co.ke'),
        'bcc'     => (string)site_env('MAIL_BCC', ''),
    ],

    // --- Reviews -------------------------------------------------------------
    'reviews' => [
        'require_approval' => site_bool('REVIEWS_REQUIRE_APPROVAL', true),
        'max_per_ip_day'   => (int)site_env('REVIEWS_MAX_PER_DAY', '3'),
    ],

    // --- Licensing -----------------------------------------------------------
    // Ed25519 private key used to sign generated licence keys. The POS app
    // verifies them offline with the public key embedded in its config.php.
    // Keep this file outside the public web root; never commit it.
    'license_private_key_file' => (string)site_env(
        'LICENSE_PRIVATE_KEY_FILE',
        dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'keys' . DIRECTORY_SEPARATOR . 'private.key'
    ),

    // --- Admin ---------------------------------------------------------------
    // Set a random token (at least 32 characters) before enabling the dashboard.
    'admin_token' => (string)site_env('ADMIN_TOKEN', 'change-me-before-launch'),
    'secret'      => (string)site_env('SITE_SECRET', 'dev-secret-change-me'),
];
