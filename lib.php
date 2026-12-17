<?php
// Learnly core library. Direct web access is denied (see .htaccess + guard below).
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) { http_response_code(404); exit; }

function learnly_config(): array {
    static $c = null;
    if ($c !== null) return $c;
    $cands = [];
    $env = getenv('LEARNLY_CONFIG');
    if ($env) $cands[] = $env;
    $cands[] = __DIR__ . '/private/config.php';
    $cands[] = dirname(__DIR__, 4) . '/learnly-private/config.php';
    $cands[] = dirname(__DIR__, 3) . '/learnly-private/config.php';
    $cands[] = __DIR__ . '/config.php';
    foreach ($cands as $f) {
        if (is_file($f)) {
            $r = include $f;
            if (is_array($r)) {
                $c = $r;
                // One-time migration: copy config outside the document root if possible,
                // so a git deploy of the document root can never remove it.
                $outside = dirname(__DIR__, 4) . '/learnly-private/config.php';
                if (realpath($f) !== $outside && !is_file($outside)) {
                    $dir = dirname($outside);
                    if ((is_dir($dir) || @mkdir($dir, 0755, true)) && is_writable($dir)) @copy($f, $outside);
                }
                return $c;
            }
        }
    }
    $c = [];
    return $c;
}

function learnly_private_dir(): string {
    static $d = null;
    if ($d !== null) return $d;
    $cfg = learnly_config();
    $cands = [];
    if (!empty($cfg['private_dir'])) $cands[] = $cfg['private_dir'];
    $cands[] = dirname(__DIR__, 4) . '/learnly-private';
    $cands[] = dirname(__DIR__, 3) . '/learnly-private';
    $cands[] = __DIR__ . '/private';
    $d = __DIR__ . '/private';
    foreach ($cands as $p) {
        if ((is_dir($p) || @mkdir($p, 0755, true) || is_dir($p)) && is_writable($p)) { $d = $p; break; }
    }
    foreach (['products', 'shots', 'media', 'samples'] as $s) { @mkdir($d . '/' . $s, 0755, true); }
    return $d;
}

function learnly_storage(string $sub): string {
    $base = learnly_private_dir() . '/' . $sub;
    if (!is_dir($base)) @mkdir($base, 0755, true);
    return $base;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $cfg = learnly_config();
    if (empty($cfg['db_name'])) throw new RuntimeException('config_missing');
    $dsn = 'mysql:host=' . ($cfg['db_host'] ?? '127.0.0.1')
         . ';port=' . ($cfg['db_port'] ?? 3306)
         . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $cfg['db_user'] ?? '', $cfg['db_pass'] ?? '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    ensure_schema($pdo);
    return $pdo;
}

function ensure_schema(PDO $pdo): void {
    try { $v = $pdo->query("SELECT v FROM settings WHERE k='schema_v'")->fetchColumn(); if ((string)$v === '3') return; } catch (Throwable $e) { }
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k VARCHAR(80) PRIMARY KEY, v TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS admins (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(191) NOT NULL UNIQUE,
        pass_hash VARCHAR(255) NOT NULL,
        otp_hash VARCHAR(64) NULL, otp_expires DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS products (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        slug VARCHAR(120) NOT NULL UNIQUE,
        name VARCHAR(200) NOT NULL,
        descr TEXT NOT NULL,
        price_inr DECIMAL(10,2) NULL, price_usd DECIMAL(10,2) NULL,
        status ENUM('draft','published','soon') NOT NULL DEFAULT 'draft',
        thumb_path VARCHAR(255) NULL, full_path VARCHAR(255) NULL,
        sample_path VARCHAR(255) NULL, file_path VARCHAR(255) NULL, file_name VARCHAR(200) NULL,
        sort INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS pages (
        slug VARCHAR(60) PRIMARY KEY, title VARCHAR(200) NOT NULL, body TEXT NOT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS orders (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        order_no VARCHAR(24) NOT NULL UNIQUE,
        product_id BIGINT UNSIGNED NULL, product_name VARCHAR(200) NOT NULL,
        amount DECIMAL(10,2) NOT NULL, currency ENUM('INR','USD') NOT NULL,
        region ENUM('IN','INTL') NOT NULL,
        method ENUM('upi','razorpay','paypal') NOT NULL,
        buyer_name VARCHAR(150) NOT NULL, buyer_email VARCHAR(191) NOT NULL, buyer_phone VARCHAR(40) NOT NULL,
        status ENUM('created','awaiting_utr','utr_pending','paid','rejected','failed','expired') NOT NULL DEFAULT 'created',
        utr VARCHAR(64) NULL UNIQUE, shot_path VARCHAR(255) NULL,
        gateway_order_id VARCHAR(120) NULL, gateway_payment_id VARCHAR(120) NULL, paypal_order_id VARCHAR(120) NULL,
        access_hash CHAR(64) NOT NULL,
        dl_expires DATETIME NULL, dl_limit INT NOT NULL DEFAULT 5, dl_count INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        paid_at DATETIME NULL,
        INDEX orders_status_idx (status), INDEX orders_created_idx (created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    try { $pdo->exec("ALTER TABLE orders ADD COLUMN archived TINYINT NOT NULL DEFAULT 0"); } catch (Throwable $e) { }
    try { $pdo->exec("ALTER TABLE orders ADD COLUMN access_plain VARCHAR(96) NOT NULL DEFAULT ''"); } catch (Throwable $e) { }
    try { $pdo->exec("CREATE INDEX orders_archived_idx ON orders (archived)"); } catch (Throwable $e) { }
    $pdo->exec("CREATE TABLE IF NOT EXISTS notify_emails (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        product_id BIGINT UNSIGNED NOT NULL, email VARCHAR(191) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY notify_uq (product_id, email)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits (
        `key` VARCHAR(191) PRIMARY KEY, count INT NOT NULL, window_start DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $defaults = [
        'brand' => 'Learnly', 'payments_enabled' => '1', 'pay_mode' => 'test',
        'upi_enabled' => '1', 'upi_id' => '', 'upi_qr_path' => '',
        'razorpay_enabled' => '1', 'razorpay_key_id' => '', 'razorpay_key_secret' => '', 'razorpay_webhook_secret' => '',
        'paypal_enabled' => '1', 'paypal_client_id' => '', 'paypal_client_secret' => '', 'paypal_webhook_id' => '',
        'dl_days' => '7', 'dl_limit' => '5', 'twofa_enabled' => '0', 'hero_path' => '',
        'notify_email' => '', 'mail_from' => '', 'mail_from_name' => 'Learnly',
        'smtp_host' => '', 'smtp_port' => '465', 'smtp_user' => '', 'smtp_pass' => '', 'smtp_secure' => 'ssl',
    ];
    $st = $pdo->prepare("INSERT IGNORE INTO settings (k,v) VALUES (?,?)");
    foreach ($defaults as $k => $v) $st->execute([$k, $v]);

    $pages = [
        ['about', 'About Learnly', "Learnly makes short, practical e-books and templates you can use the same day.\n\nNo account is needed. Pay once, download instantly, and keep the file."],
        ['contact', 'Contact', "Email us at info@yourstore247.com and we usually reply within one business day.\n\nFor order help, please include your order number."],
        ['refund', 'Refund Policy', "Because our products are digital downloads, refunds are not normally available after download.\n\nIf you were charged but did not receive your file, contact us with your order number and we will fix it or refund you."],
        ['privacy', 'Privacy Policy', "We collect your name, email and phone only to deliver your order and send receipts.\n\nWe never sell your details. Payment details are handled by the payment provider, not stored on this site."],
        ['terms', 'Terms of Use', "By buying from Learnly you get a personal licence to use the file. Please do not resell or share the download link.\n\nLinks expire after the period shown at checkout and allow a limited number of downloads."],
    ];
    $st = $pdo->prepare("INSERT IGNORE INTO pages (slug,title,body) VALUES (?,?,?)");
    foreach ($pages as $p) $st->execute($p);

    $n = (int)$pdo->query("SELECT COUNT(*) FROM products")->fetchColumn();
    if ($n === 0) {
        $st = $pdo->prepare("INSERT INTO products (slug,name,descr,price_inr,price_usd,status,sort) VALUES (?,?,?,?,?,?,?)");
        $st->execute(['ai-guide', 'Study and work smarter with AI', '30 ready prompts and a 7-day practice plan.', '199.00', '5.00', 'published', 1]);
        $st->execute(['budget', 'Budget spreadsheet', 'Enter spending and the totals update themselves.', '99.00', '3.00', 'published', 2]);
        $st->execute(['starter', 'Starter pack', 'The guide, prompts and templates together.', null, null, 'soon', 3]);
    }
    try { $pdo->prepare("INSERT INTO settings (k,v) VALUES ('schema_v','3') ON DUPLICATE KEY UPDATE v='3'")->execute(); } catch (Throwable $e) { }
}

function setting(string $k, ?string $default = null): ?string {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try { foreach (db()->query("SELECT k,v FROM settings") as $r) $cache[$r['k']] = $r['v']; } catch (Throwable $e) { }
    }
    if (array_key_exists($k, $cache)) return $cache[$k];
    // config file can override secrets
    $cfg = learnly_config();
    if (isset($cfg[$k])) return (string)$cfg[$k];
    return $default;
}
function set_setting(string $k, string $v): void {
    $st = db()->prepare("INSERT INTO settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)");
    $st->execute([$k, $v]);
}
function settings_all(): array {
    $out = [];
    foreach (db()->query("SELECT k,v FROM settings") as $r) $out[$r['k']] = $r['v'];
    return $out;
}

function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function site_base(): string {
    $cfg = learnly_config();
    if (!empty($cfg['site_url'])) return rtrim((string)$cfg['site_url'], '/');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'something.yourstore247.com');
}
function json_out($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function sha256hex(string $s): string { return hash('sha256', $s); }
function client_ip(): string {
    $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if ($xff !== '') { $parts = array_map('trim', explode(',', $xff)); return substr((string)end($parts), 0, 64); }
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 64);
}
function rate_allow(string $key, int $limit, int $windowSec): bool {
    $k = substr($key, 0, 191); $w = (int)$windowSec;
    $st = db()->prepare("INSERT INTO rate_limits (`key`,count,window_start) VALUES (?,1,UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE count = IF(window_start < UTC_TIMESTAMP() - INTERVAL $w SECOND, 1, count+1),
        window_start = IF(window_start < UTC_TIMESTAMP() - INTERVAL $w SECOND, UTC_TIMESTAMP(), window_start)");
    $st->execute([$k]);
    $st = db()->prepare("SELECT count FROM rate_limits WHERE `key`=?");
    $st->execute([$k]);
    $row = $st->fetch();
    return (int)($row['count'] ?? 0) <= $limit;
}
function csrf_cookie_token(): string {
    $t = $_COOKIE['learnly_csrf'] ?? '';
    if (strlen($t) < 32) {
        $t = bin2hex(random_bytes(16));
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        setcookie('learnly_csrf', $t, ['expires' => time() + 86400, 'path' => '/', 'secure' => $secure, 'httponly' => false, 'samesite' => 'Lax']);
    }
    return $t;
}
function csrf_check(): bool {
    $c = (string)($_COOKIE['learnly_csrf'] ?? '');
    $h = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
    if ($h === '') $h = (string)($_POST['csrf'] ?? '');
    return $c !== '' && $h !== '' && hash_equals($c, $h);
}
function referer_ok(): bool { return true; } // CSRF double-submit is the check; tokens also in forms.

function send_mail(string $to, string $subject, string $htmlBody): bool {
    $from = setting('mail_from', '') ?: setting('smtp_user', '');
    $fromName = setting('mail_from_name', 'Learnly') ?: 'Learnly';
    if ($from === '') return false;
    $text = trim(html_entity_decode(strip_tags($htmlBody), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $host = setting('smtp_host', ''); $port = (int)(setting('smtp_port', '465') ?: 465);
    $user = setting('smtp_user', ''); $pass = setting('smtp_pass', ''); $secure = setting('smtp_secure', 'ssl');
    if ($host === '') {
        $hdr = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nFrom: $fromName <$from>\r\n";
        return @mail($to, $subject, $text, $hdr);
    }
    $remote = ($secure === 'ssl' || $port === 465) ? "ssl://$host" : $host;
    $fp = @stream_socket_client("$remote:$port", $errno, $errstr, 20);
    if (!$fp) return false;
    stream_set_timeout($fp, 20);
    $read = function () use ($fp) { $r = ''; while (!feof($fp)) { $l = fgets($fp, 515); if ($l === false) break; $r .= $l; if (isset($l[3]) && $l[3] === ' ') break; } return $r; };
    $cmd = function ($c) use ($fp, $read) { fwrite($fp, $c . "\r\n"); return $read(); };
    $read();
    $cmd("EHLO learnly.local");
    if ($secure === 'tls' || $port === 587) { $cmd("STARTTLS"); if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) { fclose($fp); return false; } $cmd("EHLO learnly.local"); }
    if ($user !== '') { $cmd("AUTH LOGIN"); $cmd(base64_encode($user)); $r = $cmd(base64_encode((string)$pass)); }
    $cmd("MAIL FROM:<$from>");
    $cmd("RCPT TO:<$to>");
    $cmd("DATA");
    $boundary = 'b' . bin2hex(random_bytes(8));
    $msg = "From: $fromName <$from>\r\nTo: <$to>\r\nSubject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n--$boundary\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$text\r\n--$boundary\r\nContent-Type: text/html; charset=utf-8\r\n\r\n$htmlBody\r\n--$boundary--\r\n.";
    fwrite($fp, $msg . "\r\n");
    $r = $read(); $cmd("QUIT"); fclose($fp);
    return strpos($r, '250') !== false;
}
function mail_button(string $url, string $label): string {
    return '<p style="margin:18px 0"><a href="' . e($url) . '" style="background:#5b3df5;color:#fff;padding:12px 22px;border-radius:30px;text-decoration:none;font-weight:700;display:inline-block">' . e($label) . '</a></p>';
}
function access_matches(array $order, string $access): bool {
    if ($access === '') return false;
    if (!empty($order['access_hash']) && hash_equals((string)$order['access_hash'], sha256hex($access))) return true;
    if (!empty($order['access_plain']) && hash_equals((string)$order['access_plain'], $access)) return true;
    return false;
}
function dl_url(array $order): string {
    $exp = !empty($order['dl_expires']) ? strtotime($order['dl_expires']) : time() + 7 * 86400;
    $cfg = learnly_config();
    $key = (string)($cfg['app_key'] ?? 'learnly-default-key-change-me');
    $sig = hash_hmac('sha256', $order['order_no'] . '|' . $exp, $key);
    return site_base() . '/download.php?order=' . urlencode($order['order_no']) . '&exp=' . $exp . '&sig=' . $sig;
}
function send_order_mail(array $order, string $kind, string $access = ''): bool {
    $brand = setting('brand', 'Learnly') ?: 'Learnly';
    $to = $order['buyer_email'];
    $wrap = function ($inner) { return '<div style="font-family:system-ui,sans-serif;max-width:560px;margin:auto;color:#1b1638"><h2 style="color:#5b3df5">' . e(setting('brand', 'Learnly')) . '</h2>' . $inner . '</div>'; };
    if ($kind === 'paid') {
        $url = dl_url($order);
        $orderLink = site_base() . '/order/' . $order['order_no'] . '?t=' . ($access !== '' ? $access : ($order['access_plain'] ?? ''));
        return send_mail($to, "Your $brand download link", $wrap('<p>Payment confirmed. Thank you!</p><p>Product: <strong>' . e($order['product_name']) . '</strong></p>' . mail_button($url, 'Download file') . '<p style="color:#5a5575;font-size:13px">Link valid until ' . e($order['dl_expires'] ?? '') . '. If the button does not work, copy this link:<br>' . e($url) . '</p><p style="color:#5a5575;font-size:13px">If this email is not in your inbox, please also check your <strong>Spam / Junk folder</strong>. You can also reopen your order anytime: <a href="' . e($orderLink) . '">' . e($orderLink) . '</a></p>'));
    } elseif ($kind === 'awaiting_utr') {
        $url = site_base() . '/order/' . $order['order_no'] . ($access !== '' ? '?t=' . $access : '');
        $sent = send_mail($to, "Complete your payment — $brand", $wrap('<p>Order <strong>' . e($order['order_no']) . '</strong> is waiting for payment.</p><p>Product: <strong>' . e($order['product_name']) . '</strong><br>Amount: <strong>' . e($order['amount'] . ' ' . $order['currency']) . '</strong></p>' . ($access !== '' ? mail_button($url, 'Open order & pay') . '<p style="color:#5a5575;font-size:13px">If the button does not work, copy this link:<br>' . e($url) . '</p>' : '<p>Open your order page to pay and submit your UTR.</p>')));
        return $sent;
    } elseif ($kind === 'utr_received') {
        $sent = send_mail($to, "We received your UTR — $brand", $wrap('<p>Your UTR <strong>' . e($order['utr'] ?? '') . '</strong> was submitted for order <strong>' . e($order['order_no']) . '</strong>.</p><p>We will verify and email your download link. This usually takes a few hours.</p>' . ($access !== '' ? '<p>You can check your order anytime: <a href="' . e(site_base() . '/order/' . $order['order_no'] . '?t=' . $access) . '">' . e(site_base() . '/order/' . $order['order_no']) . '</a></p>' : '')));
        $n = setting('notify_email', '') ?: setting('mail_from', '');
        if ($n) send_mail($n, "New UPI UTR to verify", $wrap('<p>Order: <strong>' . e($order['order_no']) . '</strong><br>UTR: ' . e($order['utr'] ?? '') . '<br>Amount: ' . e($order['amount'] . ' ' . $order['currency']) . '<br><a href="' . e(site_base() . '/admin/') . '">Open admin panel</a></p>'));
    } elseif ($kind === 'rejected') {
        return send_mail($to, "Payment could not be verified — $brand", $wrap('<p>We could not verify the UTR for order <strong>' . e($order['order_no']) . '</strong>. If you already paid, please reply to this email with a clear screenshot.</p>'));
    }
    return false;
}
function mark_paid(array $order): bool {
    if (($order['status'] ?? '') === 'paid') return true;
    $days = max(1, (int)(setting('dl_days', '7') ?: 7));
    $limit = max(1, (int)(setting('dl_limit', '5') ?: 5));
    $st = db()->prepare("UPDATE orders SET status='paid', paid_at=UTC_TIMESTAMP(), dl_expires=DATE_ADD(UTC_TIMESTAMP(), INTERVAL $days DAY), dl_limit=$limit WHERE id=? AND status<>'paid'");
    $st->execute([$order['id']]);
    if ($st->rowCount() === 0) return (($order['status'] ?? '') === 'paid');
    $fresh = db()->prepare("SELECT * FROM orders WHERE id=?"); $fresh->execute([$order['id']]);
    $row = $fresh->fetch();
    if ($row) { $accRow = $row['access_plain'] ?? ''; if ($accRow === '') { $stA = db()->prepare("SELECT access_plain FROM orders WHERE id=?"); $stA->execute([$row['id']]); $accRow = (string)$stA->fetchColumn(); } send_order_mail($row, 'paid', $accRow); }
    return true;
}
function sniff_image(string $tmp): ?string {
    $info = @getimagesize($tmp);
    if (!$info) return null;
    $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    return $map[$info['mime']] ?? null;
}
function store_image_upload($file, string $sub): ?string {
    if (!isset($file) || !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return null;
    if (($file['size'] ?? 0) > 5 * 1024 * 1024) return null;
    $ext = sniff_image($file['tmp_name']);
    if (!$ext) return null;
    $name = bin2hex(random_bytes(10)) . '.' . $ext;
    $dest = learnly_storage($sub) . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        if (!@copy($file['tmp_name'], $dest)) return null;
    }
    return $sub . '/' . $name;
}
function store_doc_upload($file, string $sub, int $maxBytes = 64 * 1024 * 1024): ?array {
    if (!isset($file) || !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return null;
    if (($file['size'] ?? 0) > $maxBytes || ($file['size'] ?? 0) === 0) return null;
    $orig = basename((string)($file['name'] ?? 'file'));
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    $allowed = ['zip', 'pdf', 'epub', 'mobi', 'txt', 'md', 'docx', 'xlsx', 'pptx', 'csv', 'png', 'jpg', 'jpeg', 'webp', 'mp3', 'mp4'];
    if (!in_array($ext, $allowed, true)) return null;
    $safe = preg_replace('/[^\w.\-]+/', '_', $orig);
    $name = bin2hex(random_bytes(8)) . '_' . $safe;
    $dest = learnly_storage($sub) . '/' . $name;
    if (!move_uploaded_file($file['tmp_name'], $dest) && !@copy($file['tmp_name'], $dest)) return null;
    return ['path' => $sub . '/' . $name, 'name' => $orig];
}
function serve_private_file(string $rel, string $downloadName = '', bool $attachment = true): void {
    $path = learnly_private_dir() . '/' . ltrim($rel, '/');
    if (!is_file($path)) { http_response_code(404); header('Content-Type: text/plain'); echo 'Not found'; exit; }
    $mime = mime_content_type($path) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    if ($attachment) header('Content-Disposition: attachment; filename="' . str_replace('"', '', $downloadName ?: basename($path)) . '"');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
}
function curl_json(string $method, string $url, $body = null, array $headers = [], ?string $basicUserPass = null): array {
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers];
    if ($basicUserPass !== null) $opts[CURLOPT_USERPWD] = $basicUserPass;
    if ($method === 'POST') { $opts[CURLOPT_POST] = true; if ($body !== null) $opts[CURLOPT_POSTFIELDS] = $body; }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    return ['code' => $code, 'json' => is_array($j) ? $j : [], 'raw' => is_string($raw) ? $raw : ''];
}
function pay_looks_like_url(string $v): bool {
    $v = trim($v);
    return $v !== '' && (strpos($v, '://') !== false || strpos($v, '/') !== false || preg_match('/\s/', $v) === 1);
}
function paypal_ready_live(): ?string {
    if ((setting('pay_mode', 'test') ?? 'test') !== 'live') return null;
    $id = trim((string)setting('paypal_client_id', ''));
    $sec = trim((string)setting('paypal_client_secret', ''));
    if ($id === '' || $sec === '') return 'paypal_not_configured';
    if (pay_looks_like_url($id) || pay_looks_like_url($sec)) return 'paypal_credentials_look_invalid';
    $env = paypal_detect_env($id, $sec);
    if ($env === 'sandbox') return 'paypal_sandbox_credentials_in_live_mode';
    if ($env === 'unknown') return 'paypal_credentials_rejected_by_both';
    return null;
}
function razorpay_ready_live(): ?string {
    if ((setting('pay_mode', 'test') ?? 'test') !== 'live') return null;
    $kid = trim((string)setting('razorpay_key_id', ''));
    $ksec = trim((string)setting('razorpay_key_secret', ''));
    if ($kid === '' || $ksec === '') return 'razorpay_not_configured';
    if (strpos($kid, 'rzp_test_') === 0) return 'razorpay_test_key_in_live_mode';
    if (strpos($kid, 'rzp_live_') !== 0) return 'razorpay_key_invalid';
    if (pay_looks_like_url($ksec)) return 'razorpay_secret_looks_like_url';
    if (strlen($ksec) < 16) return 'razorpay_secret_too_short';
    return null;
}
function paypal_base(): string {
    $mode = setting('pay_mode', 'test') ?? 'test';
    if ($mode === 'live') {
        // Live mode must use the live API with live credentials. (Sandbox credentials
        // will 401 here by design — set_setting warning surfaces this in admin.)
        return 'https://api-m.paypal.com';
    }
    return 'https://api-m.sandbox.paypal.com';
}
function paypal_detect_env(string $id, string $sec): string {
    if ($id === '' || $sec === '') return 'none';
    foreach (['https://api-m.paypal.com', 'https://api-m.sandbox.paypal.com'] as $i => $base) {
        $ch = curl_init($base . '/v1/oauth2/token');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'grant_type=client_credentials', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_USERPWD => $id . ':' . $sec, CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']]);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code === 200) return $i === 0 ? 'live' : 'sandbox';
    }
    return 'unknown';
}
function paypal_access_token(): ?string {
    $id = setting('paypal_client_id', ''); $sec = setting('paypal_client_secret', '');
    if (!$id || !$sec) return null;
    $r = curl_json('POST', paypal_base() . '/v1/oauth2/token', 'grant_type=client_credentials', ['Content-Type: application/x-www-form-urlencoded'], "$id:$sec");
    return $r['json']['access_token'] ?? null;
}
function razorpay_api(string $method, string $path, ?array $body = null): array {
    $key = setting('razorpay_key_id', ''); $sec = setting('razorpay_key_secret', '');
    $headers = ['Content-Type: application/json'];
    $payload = $body !== null ? json_encode($body) : null;
    return curl_json($method, 'https://api.razorpay.com/v1' . $path, $payload, $headers, "$key:$sec");
}
