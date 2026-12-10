<?php
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: max-age=3600');

$urls = [
    ['loc' => site_url(), 'priority' => '1.0'],
    ['loc' => site_url('#features'), 'priority' => '0.8'],
    ['loc' => site_url('#pricing'), 'priority' => '0.9'],
    ['loc' => site_url('#reviews'), 'priority' => '0.7'],
    ['loc' => site_url('legal.php?doc=terms'), 'priority' => '0.3'],
    ['loc' => site_url('legal.php?doc=refunds'), 'priority' => '0.3'],
    ['loc' => site_url('legal.php?doc=privacy'), 'priority' => '0.3'],
];

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as $url) {
    echo '  <url><loc>' . h($url['loc']) . '</loc><lastmod>' . date('Y-m-d') . '</lastmod><priority>' . $url['priority'] . '</priority></url>' . "\n";
}
echo '</urlset>' . "\n";
