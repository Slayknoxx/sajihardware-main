<?php
/**
 * Export the Dukani POS marketing site to static HTML in docs/ so it can be
 * published with GitHub Pages.
 *
 * The PHP site in site/ stays the real storefront (payments, licences,
 * reviews). This exporter renders the same templates with DUKANI_STATIC_EXPORT
 * defined, which swaps checkout and review submission for a WhatsApp hand-off,
 * then rewrites the internal links to the static file names.
 *
 * Usage (from the project root):
 *   php -c .\php-runtime.ini tools\export-static-site.php
 *
 * Optional overrides (defaults come from site/config.php and site/.env):
 *   --whatsapp=254712345678   WhatsApp number, digits only, with country code
 *   --email=sales@example.com  Contact email
 *   --phone=+254 712 345 678   Phone number shown on the page
 *   --url=https://example.com  Canonical site URL
 *
 * docs/assets/site.js is maintained by hand for the static site and is never
 * overwritten by this script.
 */

declare(strict_types=1);

// Keep all output buffered until the pages are rendered, so session_set_cookie_params()
// in site/lib.php does not warn about headers already being sent in CLI.
ob_start();

$root = dirname(__DIR__);

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $arg, $match) && $match[2] !== '') {
        $options[$match[1]] = $match[2];
    }
}

$envMap = [
    'whatsapp' => 'SALES_WHATSAPP',
    'email'    => 'SALES_EMAIL',
    'phone'    => 'SALES_PHONE',
    'url'      => 'SITE_URL',
];
foreach ($envMap as $option => $envName) {
    if (isset($options[$option])) {
        putenv($envName . '=' . $options[$option]);
    }
}

define('DUKANI_STATIC_EXPORT', true);

require_once $root . '/site/lib.php';

$config = site_config();
$docsDir = $root . '/docs';
$assetsDir = $docsDir . '/assets';

if (!is_dir($assetsDir . '/img') && !mkdir($assetsDir . '/img', 0775, true) && !is_dir($assetsDir . '/img')) {
    fwrite(STDERR, "Cannot create {$assetsDir}/img\n");
    exit(1);
}

/**
 * Render a site page the way the web server would, but into a string.
 */
function export_render(string $file, array $query = []): string
{
    $_GET = $query;
    ob_start();
    try {
        require $file;
    } finally {
        $html = (string)ob_get_clean();
    }
    return $html;
}

/**
 * Point links at the static file names instead of the PHP entry points.
 */
function export_rewrite_links(string $html): string
{
    $map = [
        'legal.php?doc=terms'   => 'legal-terms.html',
        'legal.php?doc=refunds' => 'legal-refunds.html',
        'legal.php?doc=privacy' => 'legal-privacy.html',
        'index.php'             => 'index.html',
    ];
    return strtr($html, $map);
}

function export_check(string $label, string $html): void
{
    if (str_contains($html, '<?php') || str_contains($html, '?>')) {
        fwrite(STDERR, "Export check failed: {$label} still contains PHP tags.\n");
        exit(1);
    }
    if (str_contains($html, 'api.php') || str_contains($html, 'legal.php') || str_contains($html, 'index.php')) {
        fwrite(STDERR, "Export check failed: {$label} still links to a .php file.\n");
        exit(1);
    }
}

function export_write(string $path, string $contents): void
{
    if (file_put_contents($path, $contents) === false) {
        fwrite(STDERR, "Cannot write {$path}\n");
        exit(1);
    }
    printf("  wrote %s (%s)\n", substr($path, strlen(dirname(__DIR__)) + 1), number_format(strlen($contents)) . ' bytes');
}

echo "Exporting Dukani POS static site to docs/\n";
echo '  canonical URL : ' . site_config('site_url') . "\n";
echo '  WhatsApp      : ' . site_config('whatsapp') . "\n";
echo '  email         : ' . site_config('email') . "\n";

// --- Pages -------------------------------------------------------------------
$pages = [
    'index.html' => export_render($root . '/site/index.php'),
];

foreach (['terms', 'refunds', 'privacy'] as $doc) {
    $pages['legal-' . $doc . '.html'] = export_render($root . '/site/legal.php', ['doc' => $doc]);
}

foreach ($pages as $name => $html) {
    $html = export_rewrite_links($html);
    export_check($name, $html);
    export_write($docsDir . '/' . $name, $html);
}

// --- Assets ------------------------------------------------------------------
$assets = [
    $root . '/site/assets/site.css' => $assetsDir . '/site.css',
];
foreach (glob($root . '/site/assets/img/*.png') ?: [] as $image) {
    $assets[$image] = $assetsDir . '/img/' . basename($image);
}

foreach ($assets as $from => $to) {
    if (!is_file($from)) {
        fwrite(STDERR, "Missing asset {$from}\n");
        exit(1);
    }
    if (!copy($from, $to)) {
        fwrite(STDERR, "Cannot copy {$from} to {$to}\n");
        exit(1);
    }
}
echo '  copied ' . count($assets) . " asset file(s)\n";

if (!is_file($assetsDir . '/site.js')) {
    fwrite(STDERR, "docs/assets/site.js is missing — it is the static-site script and must exist.\n");
    exit(1);
}

// --- Publishing helpers ------------------------------------------------------
export_write($docsDir . '/.nojekyll', '');

export_write($docsDir . '/robots.txt', "User-agent: *\nAllow: /\n\nSitemap: " . site_url('sitemap.xml') . "\n");

$urls = array_map(
    static fn(string $path): string => '  <url><loc>' . h(site_url($path)) . "</loc></url>",
    array_merge(['index.html'], array_map(static fn(string $doc): string => 'legal-' . $doc . '.html', ['terms', 'refunds', 'privacy']))
);
export_write(
    $docsDir . '/sitemap.xml',
    "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
    . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
    . implode("\n", $urls)
    . "\n</urlset>\n"
);

echo "Done. Upload the contents of docs/ to your GitHub Pages branch or /docs folder.\n";

ob_end_flush();
