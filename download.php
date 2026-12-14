<?php
require __DIR__ . '/lib.php';
$orderNo = (string)($_GET['order'] ?? '');
$exp = (int)($_GET['exp'] ?? 0);
$sig = (string)($_GET['sig'] ?? '');
try { $pdo = db(); } catch (Throwable $e) { http_response_code(500); echo 'Setup error'; exit; }
$cfg = learnly_config();
$key = (string)($cfg['app_key'] ?? 'learnly-default-key-change-me');
$expected = hash_hmac('sha256', $orderNo . '|' . $exp, $key);
if ($orderNo === '' || $exp < time() || !hash_equals($expected, $sig)) { http_response_code(403); echo 'Link invalid or expired'; exit; }
$st = $pdo->prepare("SELECT o.*, p.file_path, p.file_name FROM orders o LEFT JOIN products p ON p.id=o.product_id WHERE o.order_no=?");
$st->execute([$orderNo]);
$o = $st->fetch();
if (!$o || $o['status'] !== 'paid') { http_response_code(404); echo 'Order not found'; exit; }
if (!empty($o['dl_expires']) && strtotime($o['dl_expires']) < time()) { http_response_code(403); echo 'Download link expired. Contact support.'; exit; }
if ((int)$o['dl_count'] >= (int)$o['dl_limit']) { http_response_code(403); echo 'Download limit reached. Contact support.'; exit; }
if (empty($o['file_path'])) { http_response_code(404); echo 'File not ready'; exit; }
$pdo->prepare("UPDATE orders SET dl_count=dl_count+1 WHERE id=?")->execute([$o['id']]);
serve_private_file($o['file_path'], $o['file_name'] ?: basename($o['file_path']), true);
