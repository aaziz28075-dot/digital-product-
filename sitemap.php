<?php
// Dynamic sitemap: static pages + every public product page.
require __DIR__ . '/lib.php';
$base = rtrim(site_base(), '/');
header('Content-Type: application/xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
$urls = [
    ['/', '1.0', 'daily'],
    ['/about', '0.7', 'monthly'],
    ['/contact', '0.7', 'monthly'],
    ['/refund', '0.5', 'yearly'],
    ['/privacy', '0.5', 'yearly'],
    ['/terms', '0.5', 'yearly'],
];
try {
    $pdo = db();
    $rows = $pdo->query("SELECT slug FROM products WHERE status IN ('published','soon') ORDER BY sort,id")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $slug) $urls[] = ['/product/' . rawurlencode((string)$slug), '0.8', 'weekly'];
} catch (Throwable $e) { }
foreach ($urls as [$p, $pr, $cf]) {
    echo '<url><loc>' . htmlspecialchars($base . $p, ENT_QUOTES, 'UTF-8') . '</loc><changefreq>' . $cf . '</changefreq><priority>' . $pr . '</priority></url>' . "\n";
}
echo '</urlset>' . "\n";
