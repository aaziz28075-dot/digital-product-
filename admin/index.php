<?php
require dirname(__DIR__) . '/lib.php';
session_start(['cookie_httponly' => true, 'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'), 'cookie_samesite' => 'Lax', 'cookie_path' => '/']);
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");

function ahead(string $s = ''): void { header('Location: ?' . $s); exit; }
function flash(string $m): void { $_SESSION['flash'] = $m; }
function admin_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function admin_csrf_ok(): bool { return hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? '')); }
function h($s): string { return e($s); }

try { $pdo = db(); $configOk = true; } catch (Throwable $ex) { $configOk = false; $pdo = null; }

$adminCount = 0;
if ($configOk) { $adminCount = (int)$pdo->query("SELECT COUNT(*) FROM admins")->fetchColumn(); }
$isAdmin = !empty($_SESSION['admin_id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'setup') {
        $cfg = learnly_config();
        $key = (string)($_POST['setup_key'] ?? '');
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pw = (string)($_POST['password'] ?? '');
        $pw2 = (string)($_POST['password2'] ?? '');
        if ($adminCount > 0) { flash('Already set up.'); ahead(); }
        if (empty($cfg['setup_key']) || !hash_equals((string)$cfg['setup_key'], $key)) { flash('Setup key wrong.'); ahead(); }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pw) < 10 || $pw !== $pw2) { flash('Check email and password (min 10 chars, must match).'); ahead(); }
        $st = $pdo->prepare("INSERT INTO admins (email,pass_hash) VALUES (?,?)");
        $st->execute([$email, password_hash($pw, PASSWORD_BCRYPT, ['cost' => 12])]);
        flash('Admin created. Now log in.');
        ahead();
    }
    if ($do === 'login') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pw = (string)($_POST['password'] ?? '');
        if (!rate_allow('admin-login:' . $email, 10, 900) || !rate_allow('admin-login-ip:' . client_ip(), 30, 900)) { flash('Too many attempts. Try later.'); ahead(); }
        $st = $pdo->prepare("SELECT * FROM admins WHERE email=?"); $st->execute([$email]);
        $a = $st->fetch();
        $ok = $a ? password_verify($pw, $a['pass_hash']) : password_verify($pw, '$2y$12$dummyhashdummyhashdummyhashdummyhashdummyhashdummyha');
        if (!$a || !$ok) { flash('Invalid email or password.'); ahead(); }
        session_regenerate_id(true);
        if ((setting('twofa_enabled', '0') ?? '0') === '1') {
            $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $pdo->prepare("UPDATE admins SET otp_hash=?, otp_expires=DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id=?")
                ->execute([sha256hex($code), $a['id']]);
            send_mail($a['email'], 'Your Learnly admin login code', '<p>Your one-time code is:</p><p style="font-size:28px;font-weight:800;letter-spacing:4px">' . e($code) . '</p><p>Valid 10 minutes.</p>');
            $_SESSION['pending_admin'] = (int)$a['id'];
            $_SESSION['otp_tries'] = 0;
            ahead('tab=otp');
        }
        $_SESSION['admin_id'] = (int)$a['id'];
        ahead('tab=dashboard');
    }
    if ($do === 'otp') {
        $aid = (int)($_SESSION['pending_admin'] ?? 0);
        $code = trim((string)($_POST['code'] ?? ''));
        $_SESSION['otp_tries'] = (int)($_SESSION['otp_tries'] ?? 0) + 1;
        if ($_SESSION['otp_tries'] > 5) {
            $pdo->prepare("UPDATE admins SET otp_hash=NULL, otp_expires=NULL WHERE id=?")->execute([$aid]);
            unset($_SESSION['pending_admin'], $_SESSION['otp_tries']);
            flash('Too many wrong codes. Please log in again to get a new code.'); ahead();
        }
        $st = $pdo->prepare("SELECT * FROM admins WHERE id=?"); $st->execute([$aid]);
        $a = $st->fetch();
        if (!$a || empty($a['otp_hash']) || empty($a['otp_expires']) || strtotime($a['otp_expires']) < time() || !hash_equals($a['otp_hash'], sha256hex($code))) {
            flash('Wrong or expired code.'); ahead('tab=otp');
        }
        $pdo->prepare("UPDATE admins SET otp_hash=NULL, otp_expires=NULL WHERE id=?")->execute([$aid]);
        unset($_SESSION['pending_admin'], $_SESSION['otp_tries']);
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $aid;
        ahead('tab=dashboard');
    }
    if (!$isAdmin || !admin_csrf_ok()) { flash('Session/CSRF error.'); ahead(); }

    if ($do === 'logout') { session_destroy(); ahead(); }

    if ($do === 'product_save') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $slug = trim((string)($_POST['slug'] ?? ''));
        if ($slug === '') $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name)), '-');
        $slug = trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9\-]+/', '-', strtolower($slug))), '-');
        if ($slug === '') $slug = 'product-' . bin2hex(random_bytes(3));
        $descr = trim((string)($_POST['descr'] ?? ''));
        $inr = trim((string)($_POST['price_inr'] ?? '')); $usd = trim((string)($_POST['price_usd'] ?? ''));
        $status = (string)($_POST['status'] ?? 'draft');
        if (!in_array($status, ['draft', 'published', 'soon'], true)) $status = 'draft';
        $sort = (int)($_POST['sort'] ?? 0);
        if ($name === '' || $slug === '' || $descr === '') { flash('Name, slug and description required.'); ahead('tab=products' . ($id ? '&ed=' . $id : '')); }
        $stD = $pdo->prepare("SELECT id FROM products WHERE slug=? AND id<>?"); $stD->execute([$slug, $id]);
        if ($stD->fetch()) { flash('That slug is already used by another product. Choose a different slug.'); ahead('tab=products' . ($id ? '&ed=' . $id : '')); }
        $thumb = !empty($_FILES['thumb']) && ($_FILES['thumb']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK ? store_image_upload($_FILES['thumb'], 'media') : null;
        $full = !empty($_FILES['full']) && ($_FILES['full']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK ? store_image_upload($_FILES['full'], 'media') : null;
        $sample = null;
        if (!empty($_FILES['sample']) && ($_FILES['sample']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $sample = store_image_upload($_FILES['sample'], 'samples') ?: (store_doc_upload($_FILES['sample'], 'samples')['path'] ?? null);
        }
        $doc = !empty($_FILES['doc']) && ($_FILES['doc']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK ? store_doc_upload($_FILES['doc'], 'products') : null;
        $upErr = [];
        foreach (['thumb', 'full', 'sample', 'doc'] as $uf) {
            if (!empty($_FILES[$uf]) && isset($_FILES[$uf]['name']) && $_FILES[$uf]['name'] !== '' && ($_FILES[$uf]['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                $upErr[] = $uf . ' upload failed (server error code ' . (int)($_FILES[$uf]['error'] ?? 0) . ')';
            }
        }
        if (!empty($_FILES['thumb']['name']) && ($_FILES['thumb']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !$thumb) $upErr[] = 'thumbnail rejected (image only, max 5MB)';
        if (!empty($_FILES['full']['name']) && ($_FILES['full']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !$full) $upErr[] = 'full image rejected (image only, max 5MB)';
        if (!empty($_FILES['sample']['name']) && ($_FILES['sample']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !$sample) $upErr[] = 'sample rejected (image or pdf/zip/epub/txt)';
        if (!empty($_FILES['doc']['name']) && ($_FILES['doc']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !$doc) $upErr[] = 'download file rejected (allowed zip/pdf/epub/mobi/txt/md/docx/xlsx/pptx/csv/png/jpg/webp/mp3/mp4, max 64MB)';
        if ($upErr) { flash('Upload problem: ' . implode('; ', $upErr) . '. Product was NOT saved — please fix and try again.'); ahead('tab=products' . ($id ? '&ed=' . $id : '')); }
        if ($status === 'published') {
            $effFile = $doc['path'] ?? null;
            if ($effFile === null && $id > 0) { $stCh = $pdo->prepare("SELECT file_path FROM products WHERE id=?"); $stCh->execute([$id]); $effFile = $stCh->fetchColumn(); }
            if (empty($effFile)) { flash('Cannot publish without a download file. Upload the product file (Download file field) or set status to Draft/Soon.'); ahead('tab=products' . ($id ? '&ed=' . $id : '')); }
        }
        if ($id > 0) {
            $st = $pdo->prepare("SELECT * FROM products WHERE id=?"); $st->execute([$id]); $old = $st->fetch();
            $vals = [$slug, $name, $descr, $inr === '' ? null : $inr, $usd === '' ? null : $usd, $status, $sort,
                $thumb ?: ($old['thumb_path'] ?? null), $full ?: ($old['full_path'] ?? null), $sample ?: ($old['sample_path'] ?? null),
                $doc['path'] ?? ($old['file_path'] ?? null), $doc['name'] ?? ($old['file_name'] ?? null), $id];
            $pdo->prepare("UPDATE products SET slug=?,name=?,descr=?,price_inr=?,price_usd=?,status=?,sort=?,thumb_path=?,full_path=?,sample_path=?,file_path=?,file_name=? WHERE id=?")
                ->execute($vals);
            flash('Product updated.');
        } else {
            $pdo->prepare("INSERT INTO products (slug,name,descr,price_inr,price_usd,status,sort,thumb_path,full_path,sample_path,file_path,file_name) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([$slug, $name, $descr, $inr === '' ? null : $inr, $usd === '' ? null : $usd, $status, $sort, $thumb, $full, $sample, $doc['path'] ?? null, $doc['name'] ?? null]);
            flash('Product added.');
        }
        ahead('tab=products');
    }
    if ($do === 'product_delete') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("DELETE FROM products WHERE id=?")->execute([$id]);
        flash('Product deleted.'); ahead('tab=products');
    }
    if ($do === 'page_save') {
        $slug = (string)($_POST['slug'] ?? '');
        $title = trim((string)($_POST['title'] ?? ''));
        $body = (string)($_POST['body'] ?? '');
        $pdo->prepare("INSERT INTO pages (slug,title,body) VALUES (?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title), body=VALUES(body)")
            ->execute([$slug, $title, $body]);
        flash('Page saved.'); ahead('tab=pages');
    }
    if ($do === 'settings_save') {
        $get = fn($k) => trim((string)($_POST[$k] ?? ''));
        set_setting('brand', $get('brand') ?: 'Learnly');
        set_setting('pay_mode', $get('pay_mode') === 'live' ? 'live' : 'test');
        set_setting('payments_enabled', isset($_POST['payments_enabled']) ? '1' : '0');
        set_setting('upi_enabled', isset($_POST['upi_enabled']) ? '1' : '0');
        set_setting('razorpay_enabled', isset($_POST['razorpay_enabled']) ? '1' : '0');
        set_setting('paypal_enabled', isset($_POST['paypal_enabled']) ? '1' : '0');
        set_setting('upi_id', $get('upi_id'));
        set_setting('dl_days', (string)max(1, (int)$get('dl_days')));
        set_setting('dl_limit', (string)max(1, (int)$get('dl_limit')));
        set_setting('notify_email', $get('notify_email'));
        set_setting('mail_from', $get('mail_from'));
        set_setting('mail_from_name', $get('mail_from_name'));
        set_setting('smtp_host', $get('smtp_host'));
        set_setting('smtp_port', $get('smtp_port') ?: '465');
        set_setting('smtp_user', $get('smtp_user'));
        set_setting('smtp_secure', $get('smtp_secure') === 'tls' ? 'tls' : 'ssl');
        $badSecret = [];
        foreach (['razorpay_key_id', 'razorpay_key_secret', 'razorpay_webhook_secret', 'paypal_client_id', 'paypal_client_secret', 'paypal_webhook_id'] as $k) {
            $v = $get($k);
            if ($v !== '' && pay_looks_like_url($v)) $badSecret[] = $k;
        }
        if ($badSecret) {
            flash('Not saved secrets: ' . implode(', ', $badSecret) . ' looks like a URL, not a secret. Paste only the secret value (no https:// address). Other settings were saved.');
        }
        foreach (['razorpay_key_id', 'razorpay_key_secret', 'razorpay_webhook_secret', 'paypal_client_id', 'paypal_client_secret', 'paypal_webhook_id', 'smtp_pass'] as $k) {
            $v = $get($k);
            if ($v !== '' && !in_array($k, $badSecret, true)) set_setting($k, $v);
        }
        $qr = !empty($_FILES['qr']) && ($_FILES['qr']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK ? store_image_upload($_FILES['qr'], 'media') : null;
        if ($qr) set_setting('upi_qr_path', $qr);
        $hero = !empty($_FILES['hero']) && ($_FILES['hero']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK ? store_image_upload($_FILES['hero'], 'media') : null;
        if ($hero) set_setting('hero_path', $hero);
        $want2fa = isset($_POST['twofa_enabled']) ? '1' : '0';
        if ($want2fa === '1' && (setting('smtp_host', '') ?: '') === '' && (setting('mail_from', '') ?: '') === '') {
            flash('2FA not enabled: set SMTP / mail first, then enable.');
        } else {
            set_setting('twofa_enabled', $want2fa);
            flash('Settings saved.');
        }
        ahead('tab=settings');
    }
    if ($do === 'admin_password') {
        $cur = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $new2 = (string)($_POST['new_password2'] ?? '');
        $st = $pdo->prepare("SELECT pass_hash FROM admins WHERE id=?"); $st->execute([(int)$_SESSION['admin_id']]); $h = $st->fetchColumn();
        if (!$h || !password_verify($cur, (string)$h)) { flash('Current password is wrong.'); ahead('tab=settings'); }
        if (strlen($new) < 10 || $new !== $new2) { flash('New password must be 10+ characters and match the confirmation.'); ahead('tab=settings'); }
        $pdo->prepare("UPDATE admins SET pass_hash=? WHERE id=?")->execute([password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]), (int)$_SESSION['admin_id']]);
        flash('Password changed.'); ahead('tab=settings');
    }
    if ($do === 'orders_bulk_remove' || $do === 'orders_bulk_archive' || $do === 'order_archive' || $do === 'order_unarchive') {
        $isArchive = ($do === 'orders_bulk_archive');
        $rawIds = $_POST['order_ids'] ?? [];
        if (!is_array($rawIds)) $rawIds = [];
        $ids = [];
        foreach ($rawIds as $v) { $iv = (int)$v; if ($iv > 0) $ids[$iv] = $iv; }
        if ($do === 'order_archive' || $do === 'order_unarchive') {
            $one = (int)($_POST['id'] ?? 0);
            if ($one > 0) $ids = [$one];
        }
        $ids = array_values($ids);
        if (!$ids) { flash('No orders selected. Tick the checkbox beside each order first.'); ahead('tab=orders'); }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT id,order_no,status FROM orders WHERE id IN ($ph)");
        $st->execute($ids); $sel = $st->fetchAll();
        $foundIds = array_map(fn($r) => (int)$r['id'], $sel);
        if (!$foundIds) { flash('Orders not found.'); ahead('tab=orders'); }
        if ($do === 'order_unarchive') {
            $ph2 = implode(',', array_fill(0, count($foundIds), '?'));
            $pdo->prepare("UPDATE orders SET archived=0 WHERE id IN ($ph2)")->execute($foundIds);
            flash(count($foundIds) . ' order(s) restored from archive (' . implode(', ', array_map(fn($r) => $r['order_no'], $sel)) . ').');
            ahead('tab=orders&archived=1');
        }
        if ($do === 'order_archive') {
            $st1 = $pdo->prepare("UPDATE orders SET archived=1 WHERE id=? AND status<>'paid'");
            $st1->execute([$foundIds[0]]);
            if ($st1->rowCount() === 0) { flash('Cannot archive a paid order (revenue/download record must stay).'); ahead('tab=orders'); }
            flash('Order ' . $sel[0]['order_no'] . ' archived.');
            ahead('tab=orders');
        }
        $paidSel = array_values(array_filter($sel, fn($r) => ($r['status'] ?? '') === 'paid'));
        $nonPaidIds = array_values(array_filter($foundIds, function ($id) use ($sel) {
            foreach ($sel as $r) { if ((int)$r['id'] === $id) return ($r['status'] ?? '') !== 'paid'; }
            return false;
        }));
        $ph2 = implode(',', array_fill(0, count($nonPaidIds), '?'));
        if ($nonPaidIds) $pdo->prepare("UPDATE orders SET archived=1 WHERE id IN ($ph2)")->execute($nonPaidIds);
        $msg = count($nonPaidIds) . ' order(s) archived (' . implode(', ', array_map(fn($r) => $r['order_no'], array_values(array_filter($sel, fn($r) => ($r['status'] ?? '') !== 'paid')))) . ').';
        if ($paidSel) $msg .= ' ' . count($paidSel) . ' paid order(s) kept (cannot archive paid orders): ' . implode(', ', array_map(fn($r) => $r['order_no'], $paidSel)) . '.';
        flash($msg);
        ahead('tab=orders');
    }
    if ($do === 'order_approve' || $do === 'order_reject' || $do === 'order_resend') {
        $id = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM orders WHERE id=?"); $st->execute([$id]); $o = $st->fetch();
        if ($o) {
            if ($do === 'order_approve' && $o['status'] === 'utr_pending') { $okPaid = mark_paid($o); $mailCfg = ((setting('mail_from', '') ?: setting('smtp_user', '')) !== ''); flash($okPaid ? ($mailCfg ? 'Approved. Download email sent.' : 'Approved. BUT download email NOT sent — mail is not configured in Settings.') : 'Approve failed.'); }
            elseif ($do === 'order_reject' && in_array($o['status'], ['utr_pending', 'awaiting_utr'], true)) {
                $pdo->prepare("UPDATE orders SET status='rejected' WHERE id=?")->execute([$id]);
                send_order_mail($o, 'rejected'); flash('Order rejected.');
            } elseif ($do === 'order_resend' && $o['status'] === 'paid') { $sent = send_order_mail($o, 'paid'); flash($sent ? 'Download link resent.' : 'Resend FAILED — mail not configured or SMTP rejected it. Check Email/SMTP settings.'); }
            else flash('Action not allowed for this status.');
        }
        ahead('tab=orders');
    }
    flash('Unknown action.');
    ahead();
}

$tab = (string)($_GET['tab'] ?? 'dashboard');
$flashMsg = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Learnly Admin</title>
<style>
body{font:15px/1.55 system-ui,sans-serif;background:#f6f5ff;color:#1b1638;margin:0}
.w{max-width:1080px;margin:auto;padding:18px}
.card{background:#fff;border:1px solid #e3e0f5;border-radius:16px;padding:18px;margin:14px 0}
input,select,textarea{width:100%;padding:10px;margin:5px 0 12px;border:1px solid #e3e0f5;border-radius:10px;font:inherit;box-sizing:border-box}
label{font-weight:650}
.btn{background:#5b3df5;color:#fff;border:0;border-radius:24px;padding:10px 18px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-block}
.btn2{background:#fff;color:#1b1638;border:1px solid #e3e0f5}
.btn-danger{background:#b42318}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{border-bottom:1px solid #eeeafc;padding:8px;text-align:left;vertical-align:top}
.pill{background:#efeaff;border-radius:20px;padding:2px 10px;font-size:12px;font-weight:700}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px}
.big{font-size:28px;font-weight:800}
nav a{margin-right:14px;font-weight:700;color:#5b3df5;text-decoration:none}
.flash{background:#e7f8ef;border:1px solid #9adbb5;padding:12px;border-radius:12px;margin:12px 0}
.small{color:#5a5575;font-size:13px}
.two{display:grid;grid-template-columns:1fr 1fr;gap:18px}@media(max-width:760px){.two{grid-template-columns:1fr}}
</style></head><body><div class="w">
<?php if ($flashMsg !== '') echo '<div class="flash">' . h($flashMsg) . '</div>'; ?>
<?php if (!$configOk): ?>
  <div class="card"><h1>Setup needed</h1><p>Database config not found. Create <code>private/config.php</code> on the server (see the Bengali guide). Private config folder on this server: <code><?= h(learnly_private_dir()) ?></code></p></div>
<?php elseif ($adminCount === 0 && !$isAdmin): ?>
  <div class="card" style="max-width:460px;margin:40px auto"><h1>Create admin</h1>
  <p class="small">Enter the <strong>setup key</strong> from <code>private/config.php</code> in hPanel File Manager, then choose your admin email and password.</p>
  <form method="post"><input type="hidden" name="do" value="setup">
  <label>Setup key<input name="setup_key" required autocomplete="off"></label>
  <label>Admin email<input type="email" name="email" required></label>
  <label>Password (min 10)<input type="password" name="password" required></label>
  <label>Repeat password<input type="password" name="password2" required></label>
  <button class="btn">Create admin</button></form></div>
<?php elseif (!$isAdmin && $tab === 'otp'): ?>
  <div class="card" style="max-width:420px;margin:40px auto"><h1>Two-factor code</h1><p>Enter the 6-digit code sent to your email.</p>
  <form method="post"><input type="hidden" name="do" value="otp"><label>Code<input name="code" required inputmode="numeric" autocomplete="one-time-code"></label><button class="btn">Verify</button></form></div>
<?php elseif (!$isAdmin): ?>
  <div class="card" style="max-width:420px;margin:40px auto"><h1>Admin login</h1>
  <form method="post"><input type="hidden" name="do" value="login">
  <label>Email<input type="email" name="email" required></label>
  <label>Password<input type="password" name="password" required></label>
  <button class="btn">Log in</button></form></div>
<?php else: ?>
  <header><h1 style="margin:6px 0">Learnly Admin</h1>
  <nav><a href="?tab=dashboard">Dashboard</a><a href="?tab=products">Products</a><a href="?tab=orders">Orders</a><a href="?tab=pages">Pages</a><a href="?tab=settings">Settings</a><a href="../" target="_blank">View store</a></nav></header>

  <?php if ($tab === 'dashboard'): $S = settings_all(); ?>
    <div class="grid">
      <div class="card">Products<div class="big"><?= (int)$pdo->query("SELECT COUNT(*) FROM products")->fetchColumn() ?></div></div>
      <div class="card">Orders<div class="big"><?= (int)$pdo->query("SELECT COUNT(*) FROM orders")->fetchColumn() ?></div></div>
      <div class="card">Revenue INR<div class="big">₹<?= h($pdo->query("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status='paid' AND currency='INR'")->fetchColumn()) ?></div></div>
      <div class="card">Revenue USD<div class="big">$<?= h($pdo->query("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status='paid' AND currency='USD'")->fetchColumn()) ?></div></div>
      <div class="card">Pending UPI<div class="big"><?= (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE status='utr_pending'")->fetchColumn() ?></div><a href="?tab=orders&status=utr_pending">Review</a></div>
    </div>
    <div class="card"><h2>Recent orders</h2><table><tr><th>Order</th><th>Buyer</th><th>Product</th><th>Amount</th><th>Status</th><th>Date</th></tr>
    <?php foreach ($pdo->query("SELECT * FROM orders WHERE archived=0 ORDER BY id DESC LIMIT 8") as $o): ?>
      <tr><td><?= h($o['order_no']) ?></td><td><?= h($o['buyer_name']) ?><br><span class="small"><?= h($o['buyer_email']) ?></span></td><td><?= h($o['product_name']) ?></td><td><?= h($o['amount'] . ' ' . $o['currency']) ?></td><td><span class="pill"><?= h($o['status']) ?></span></td><td><?= h($o['created_at']) ?></td></tr>
    <?php endforeach; ?></table></div>
  <?php endif; ?>

  <?php if ($tab === 'products'): ?>
    <?php $ed = (int)($_GET['ed'] ?? 0); $p0 = null;
      if ($ed) { $st = $pdo->prepare("SELECT * FROM products WHERE id=?"); $st->execute([$ed]); $p0 = $st->fetch(); } ?>
    <div class="card"><h2><?= $p0 ? 'Edit product' : 'Add product' ?></h2>
    <form method="post" enctype="multipart/form-data"><input type="hidden" name="do" value="product_save"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>"><input type="hidden" name="id" value="<?= $ed ?>">
    <div class="two"><div><label>Name<input name="name" required value="<?= h($p0['name'] ?? '') ?>"></label>
    <label>Slug (blank = auto)<input name="slug" value="<?= h($p0['slug'] ?? '') ?>"></label>
    <label>Description<textarea name="descr" rows="4" required><?= h($p0['descr'] ?? '') ?></textarea></label></div>
    <div><label>Price INR<input name="price_inr" type="number" step="0.01" min="0" value="<?= h($p0['price_inr'] ?? '') ?>"></label>
    <label>Price USD<input name="price_usd" type="number" step="0.01" min="0" value="<?= h($p0['price_usd'] ?? '') ?>"></label>
    <label>Status<select name="status"><?php foreach (['draft', 'published', 'soon'] as $s): ?><option <?= (($p0['status'] ?? 'draft') === $s) ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></label>
    <label>Sort<input name="sort" type="number" value="<?= (int)($p0['sort'] ?? 0) ?>"></label></div></div>
    <label>Thumbnail 1:1<input type="file" name="thumb" accept="image/*"></label>
    <label>Full image 16:9<input type="file" name="full" accept="image/*"></label>
    <label>Free sample image/PDF/file<input type="file" name="sample" accept="image/*,.pdf,.zip,.epub,.txt"></label>
    <label>Download file (zip/pdf/...)<input type="file" name="doc"></label>
    <?php if ($p0 && !empty($p0['file_name'])) echo '<p class="small">Current file: ' . h($p0['file_name']) . '</p>'; ?>
    <button class="btn">Save product</button></form></div>
    <div class="card"><h2>All products</h2><table><tr><th>Name</th><th>Slug</th><th>INR</th><th>USD</th><th>Status</th><th></th></tr>
    <?php foreach ($pdo->query("SELECT * FROM products ORDER BY sort,id") as $p): ?>
      <tr><td><?= h($p['name']) ?></td><td><?= h($p['slug']) ?></td><td><?= h($p['price_inr'] ?? '—') ?></td><td><?= h($p['price_usd'] ?? '—') ?></td><td><span class="pill"><?= h($p['status']) ?></span><?php if (($p['status'] ?? '') === 'published' && empty($p['file_path'])) echo ' <span class="pill" style="background:#fde8e8;color:#a33">No file</span>'; ?></td>
      <td><a href="?tab=products&ed=<?= (int)$p['id'] ?>">Edit</a>
      <form method="post" style="display:inline" onsubmit="return confirm('Delete this product?')"><input type="hidden" name="do" value="product_delete"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn btn2 btn-danger" style="color:#fff">Delete</button></form></td></tr>
    <?php endforeach; ?></table></div>
  <?php endif; ?>

  <?php if ($tab === 'orders'): ?>
    <?php $q = trim((string)($_GET['q'] ?? '')); $fst = (string)($_GET['status'] ?? ''); $fm = (string)($_GET['method'] ?? '');
      $where = []; $args = [];
      $showArchived = (($_GET['archived'] ?? '') === '1');
      $where[] = $showArchived ? 'archived=1' : 'archived=0';
      if ($q !== '') { $like = '%' . str_replace(['%', '_'], '', $q) . '%'; $where[] = "(buyer_name LIKE ? OR buyer_email LIKE ? OR buyer_phone LIKE ? OR order_no LIKE ? OR COALESCE(utr,'') LIKE ?)"; $args = [$like, $like, $like, $like, $like]; }
      if ($fst !== '' && in_array($fst, ['created', 'awaiting_utr', 'utr_pending', 'paid', 'rejected', 'failed', 'expired'], true)) { $where[] = "status=?"; $args[] = $fst; }
      if ($fm !== '' && in_array($fm, ['upi', 'razorpay', 'paypal'], true)) { $where[] = "method=?"; $args[] = $fm; }
      $sql = "SELECT * FROM orders" . ($where ? (" WHERE " . implode(' AND ', $where)) : "") . " ORDER BY id DESC LIMIT 50";
      $st = $pdo->prepare($sql); $st->execute($args); ?>
    <div class="card"><h2>Orders</h2>
    <form method="get"><input type="hidden" name="tab" value="orders">
    <div class="two"><div><label>Search<input name="q" value="<?= h($q) ?>" placeholder="name, email, phone, order no, UTR"></label></div>
    <div><label>Status<select name="status"><option value="">All</option><?php foreach (['created', 'awaiting_utr', 'utr_pending', 'paid', 'rejected', 'failed'] as $s): ?><option <?= $fst === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></label>
    <label>Method<select name="method"><option value="">All</option><?php foreach (['upi', 'razorpay', 'paypal'] as $s): ?><option <?= $fm === $s ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select></label></div></div>
    <button class="btn">Filter</button></form></div>
    <form method="post" id="bulkRemoveForm" action="?tab=orders"><input type="hidden" name="do" value="orders_bulk_archive"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>">
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px"><span class="small" id="bulkSelCount">0 selected</span><button class="btn btn-danger" type="submit" style="color:#fff" id="bulkRemoveBtn" disabled>Archive selected</button></div>
    </form>
    <div class="card"><div style="margin-bottom:10px"><a href="?tab=orders" class="btn btn2">Current orders</a> <a href="?tab=orders&archived=1" class="btn btn2">Archived</a> <span class="small">Paid orders cannot be archived.</span></div><div style="overflow-x:auto"><table><tr><th><input type="checkbox" id="bulkAll" aria-label="Select all orders" style="width:auto"></th><th>Order / Date</th><th>Buyer</th><th>Product / Amount</th><th>Method / Txn</th><th>Status</th><th>Actions</th></tr>
    <?php foreach ($st as $o): ?>
      <tr><td><input type="checkbox" class="bulk-check" name="order_ids[]" value="<?= (int)$o['id'] ?>" aria-label="Select order <?= h($o['order_no']) ?>" style="width:auto"></td><td><strong><?= h($o['order_no']) ?></strong><br><span class="small"><?= h($o['created_at']) ?></span></td>
      <td><?= h($o['buyer_name']) ?><br><?= h($o['buyer_email']) ?><br><?= h($o['buyer_phone']) ?></td>
      <td><?= h($o['product_name']) ?><br><strong><?= h($o['amount'] . ' ' . $o['currency']) ?></strong> (<?= h($o['region']) ?>)</td>
      <td><?= h($o['method']) ?><br><span class="small"><?= h($o['utr'] ?: ($o['gateway_payment_id'] ?: ($o['gateway_order_id'] ?: ''))) ?></span><?php if (!empty($o['shot_path'])) echo '<br><a target="_blank" href="../media.php?type=shot&id=' . (int)$o['id'] . '">Screenshot</a>'; ?></td>
      <td><span class="pill"><?= h($o['status']) ?></span></td>
      <td>
      <?php if ($o['status'] === 'utr_pending'): ?>
        <form method="post" style="display:inline"><input type="hidden" name="do" value="order_approve"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn">Approve</button></form>
        <form method="post" style="display:inline" onsubmit="return confirm('Reject this UPI?')"><input type="hidden" name="do" value="order_reject"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn btn2">Reject</button></form>
      <?php endif; ?>
      <?php if ($o['status'] === 'paid'): ?>
        <form method="post" style="display:inline"><input type="hidden" name="do" value="order_resend"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn btn2">Resend link</button></form>
      <?php endif; ?>
        <?php if (($o['status'] ?? '') === 'paid'): ?><span class="small">Paid · kept</span><?php elseif (!empty($o['archived'])): ?><form method="post" style="display:inline"><input type="hidden" name="do" value="order_unarchive"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn btn2">Restore</button></form><?php else: ?><form method="post" class="confirm-remove" data-msg="Archive order <?= h($o['order_no']) ?>? It will move to Archived (paid orders cannot be archived)." style="display:inline"><input type="hidden" name="do" value="order_archive"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn btn2 btn-danger" style="color:#fff">Archive</button></form><?php endif; ?>
      </td></tr>
    <?php endforeach; ?></table></div></div>
    <script src="orders-bulk.js" defer></script>
  <?php endif; ?>

  <?php if ($tab === 'pages'): ?>
    <?php foreach ($pdo->query("SELECT * FROM pages ORDER BY slug") as $pg): ?>
    <div class="card"><h2><?= h($pg['title']) ?> <span class="small">(<?= h($pg['slug']) ?>)</span></h2>
    <form method="post"><input type="hidden" name="do" value="page_save"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>"><input type="hidden" name="slug" value="<?= h($pg['slug']) ?>">
    <label>Title<input name="title" value="<?= h($pg['title']) ?>"></label>
    <label>Text<textarea name="body" rows="7"><?= h($pg['body']) ?></textarea></label>
    <button class="btn">Save</button></form></div>
    <?php endforeach; ?>
  <?php endif; ?>

  <?php if ($tab === 'settings'): $S = settings_all(); $chk = fn($k) => (($S[$k] ?? '1') === '1') ? 'checked' : ''; ?>
    <form method="post" enctype="multipart/form-data"><input type="hidden" name="do" value="settings_save"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>">
    <div class="card"><h2>Brand &amp; payments</h2>
      <label>Brand name<input name="brand" value="<?= h($S['brand'] ?? 'Learnly') ?>"></label>
      <label>Hero illustration (replaces home hero image)<input type="file" name="hero" accept="image/*"></label>
      <label><input type="checkbox" name="payments_enabled" style="width:auto" <?= $chk('payments_enabled') ?>> Payments master on/off</label><br>
      <label>Mode<select name="pay_mode"><option value="test" <?= ($S['pay_mode'] ?? 'test') === 'test' ? 'selected' : '' ?>>Test</option><option value="live" <?= ($S['pay_mode'] ?? '') === 'live' ? 'selected' : '' ?>>Live</option></select></label>
      <label><input type="checkbox" name="upi_enabled" style="width:auto" <?= $chk('upi_enabled') ?>> Personal UPI on</label><br>
      <label><input type="checkbox" name="razorpay_enabled" style="width:auto" <?= $chk('razorpay_enabled') ?>> Razorpay on</label><br>
      <label><input type="checkbox" name="paypal_enabled" style="width:auto" <?= $chk('paypal_enabled') ?>> PayPal on</label></div>
    <div class="card"><h2>Personal UPI</h2>
      <label>UPI ID<input name="upi_id" value="<?= h($S['upi_id'] ?? '') ?>" placeholder="yourname@bank"></label>
      <label>QR image<input type="file" name="qr" accept="image/*"></label>
      <?php if (!empty($S['upi_qr_path'])) echo '<p class="small">QR uploaded: ' . h(basename($S['upi_qr_path'])) . '</p>'; ?></div>
    <div class="card"><h2>Razorpay keys <span class="small">(leave blank to keep saved)</span></h2>
      <label>Key ID<input name="razorpay_key_id" placeholder="<?= h($S['razorpay_key_id'] ?? '') ? 'saved' : 'rzp_test_...' ?>"></label>
      <label>Key Secret<input type="password" name="razorpay_key_secret" autocomplete="new-password" placeholder="<?= !empty($S['razorpay_key_secret']) ? 'saved' : '' ?>"></label>
      <label>Webhook secret<input type="password" name="razorpay_webhook_secret" autocomplete="new-password" placeholder="<?= !empty($S['razorpay_webhook_secret']) ? 'saved' : '' ?>"></label>
      <p class="small">Webhook URL: <?= h(site_base()) ?>/api.php?action=webhook-razorpay (event: payment.captured). Secret only — do NOT paste the webhook URL here.</p><?php if (pay_looks_like_url((string)($S['razorpay_webhook_secret'] ?? ''))) echo '<p class="small" style="color:#a33"><strong>Warning:</strong> the saved webhook secret looks like a URL. Replace it with the actual webhook secret from Razorpay Dashboard.</p>'; ?><?php if (($S['pay_mode'] ?? '') === 'live' && (razorpay_ready_live() !== null)) echo '<p class="small" style="color:#a33"><strong>Razorpay live check:</strong> ' . h(razorpay_ready_live()) . '</p>'; ?></div>
    <div class="card"><h2>PayPal keys <span class="small">(leave blank to keep saved)</span></h2>
      <label>Client ID<input name="paypal_client_id" placeholder="<?= !empty($S['paypal_client_id']) ? 'saved' : '' ?>"></label>
      <label>Client Secret<input type="password" name="paypal_client_secret" autocomplete="new-password" placeholder="<?= !empty($S['paypal_client_secret']) ? 'saved' : '' ?>"></label>
      <label>Webhook ID<input name="paypal_webhook_id" placeholder="<?= !empty($S['paypal_webhook_id']) ? 'saved' : '' ?>"></label>
      <p class="small">Webhook URL: <?= h(site_base()) ?>/api.php?action=webhook-paypal (event: PAYMENT.CAPTURE.COMPLETED). Webhook ID only — do NOT paste the URL here.</p><?php if (pay_looks_like_url((string)($S['paypal_webhook_id'] ?? ''))) echo '<p class="small" style="color:#a33"><strong>Warning:</strong> the saved webhook ID looks like a URL. Replace it with the actual Webhook ID from your PayPal app.</p>'; ?><?php if (($S['pay_mode'] ?? '') === 'live' && (paypal_ready_live() !== null)) echo '<p class="small" style="color:#a33"><strong>PayPal:</strong> ' . h(paypal_ready_live()) . ' (sandbox credentials do not work in live mode)</p>'; ?></div>
    <div class="card"><h2>Download &amp; security</h2>
      <label>Link valid days<input name="dl_days" type="number" value="<?= h($S['dl_days'] ?? '7') ?>"></label>
      <label>Max downloads<input name="dl_limit" type="number" value="<?= h($S['dl_limit'] ?? '5') ?>"></label>
      <label><input type="checkbox" name="twofa_enabled" style="width:auto" <?= (($S['twofa_enabled'] ?? '0') === '1') ? 'checked' : '' ?>> Email OTP 2FA (needs SMTP below)</label></div>
    <div class="card"><h2>Email / SMTP</h2>
      <label>From email<input name="mail_from" value="<?= h($S['mail_from'] ?? '') ?>"></label>
      <label>From name<input name="mail_from_name" value="<?= h($S['mail_from_name'] ?? 'Learnly') ?>"></label>
      <label>Owner notify email<input name="notify_email" value="<?= h($S['notify_email'] ?? '') ?>"></label>
      <div class="two"><div><label>SMTP host<input name="smtp_host" value="<?= h($S['smtp_host'] ?? '') ?>" placeholder="smtp.hostinger.com"></label>
      <label>SMTP user<input name="smtp_user" value="<?= h($S['smtp_user'] ?? '') ?>"></label></div>
      <div><label>Port<input name="smtp_port" value="<?= h($S['smtp_port'] ?? '465') ?>"></label>
      <label>Security<select name="smtp_secure"><option value="ssl" <?= ($S['smtp_secure'] ?? 'ssl') === 'ssl' ? 'selected' : '' ?>>SSL (465)</option><option value="tls" <?= ($S['smtp_secure'] ?? '') === 'tls' ? 'selected' : '' ?>>STARTTLS (587)</option></select></label>
      <label>SMTP password<input type="password" name="smtp_pass" autocomplete="new-password" placeholder="<?= !empty($S['smtp_pass']) ? 'saved' : '' ?>"></label></div></div></div>
    <button class="btn">Save settings</button></form>
    <div class="card"><h2>Change admin password</h2>
    <form method="post"><input type="hidden" name="do" value="admin_password"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>">
    <label>Current password<input type="password" name="current_password" required></label>
    <label>New password (min 10 chars)<input type="password" name="new_password" required></label>
    <label>Repeat new password<input type="password" name="new_password2" required></label>
    <button class="btn">Change password</button></form></div>
  <?php endif; ?>

  <form method="post" style="margin:18px 0"><input type="hidden" name="do" value="logout"><input type="hidden" name="csrf" value="<?= h(admin_token()) ?>"><button class="btn btn2">Log out</button></form>
<?php endif; ?>
</div></body></html>
