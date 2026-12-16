<?php
require __DIR__ . '/lib.php';
$type = $_GET['type'] ?? '';
try { $pdo = db(); } catch (Throwable $e) { http_response_code(500); exit; }

function serve_image_rel(string $rel, int $maxAge = 86400): void {
    $path = learnly_private_dir() . '/' . ltrim($rel, '/');
    if (!is_file($path)) { http_response_code(404); exit; }
    $mime = mime_content_type($path) ?: 'application/octet-stream';
    if (strpos($mime, 'image/') !== 0 && $mime !== 'image/svg+xml') { http_response_code(415); exit; }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=' . $maxAge);
    readfile($path);
    exit;
}

if ($type === 'thumb' || $type === 'full') {
    $id = (int)($_GET['id'] ?? 0);
    $col = $type === 'thumb' ? 'thumb_path' : 'full_path';
    $st = $pdo->prepare("SELECT $col AS p FROM products WHERE id=? AND status IN ('published','soon')");
    $st->execute([$id]); $r = $st->fetch();
    if (!$r || empty($r['p'])) { http_response_code(404); exit; }
    serve_image_rel($r['p']);
}
if ($type === 'sample') {
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare("SELECT sample_path AS p FROM products WHERE id=? AND status='published'");
    $st->execute([$id]); $r = $st->fetch();
    if (!$r || empty($r['p'])) { http_response_code(404); exit; }
    serve_private_file($r['p'], '', false);
}
if ($type === 'illus') {
    $p = setting('hero_path', '');
    if (!$p) { http_response_code(404); exit; }
    serve_image_rel($p);
}
if ($type === 'qr') {
    $orderNo = (string)($_GET['order'] ?? '');
    $t = (string)($_GET['t'] ?? '');
    $st = $pdo->prepare("SELECT * FROM orders WHERE order_no=?");
    $st->execute([$orderNo]); $o = $st->fetch();
    if (!$o || !hash_equals($o['access_hash'], sha256hex($t))) { http_response_code(403); exit; }
    $qr = setting('upi_qr_path', '');
    if (!$qr) { http_response_code(404); exit; }
    $path = learnly_private_dir() . '/' . ltrim($qr, '/');
    if (!is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: ' . (mime_content_type($path) ?: 'image/png'));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}
if ($type === 'shot') {
    session_start(['cookie_httponly' => true, 'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'), 'cookie_samesite' => 'Lax']);
    if (empty($_SESSION['admin_id'])) { http_response_code(403); exit; }
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare("SELECT shot_path FROM orders WHERE id=?");
    $st->execute([$id]); $r = $st->fetch();
    if (!$r || empty($r['shot_path'])) { http_response_code(404); exit; }
    $path = learnly_private_dir() . '/' . ltrim($r['shot_path'], '/');
    if (!is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: ' . (mime_content_type($path) ?: 'image/jpeg'));
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}
http_response_code(404);
