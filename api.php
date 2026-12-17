<?php
require __DIR__ . '/lib.php';
header('X-Frame-Options: DENY');

$action = $_GET['action'] ?? '';
try { $pdo = db(); } catch (Throwable $e) { json_out(['error' => 'setup'], 500); }

function public_product(array $p): array {
    $thumb = !empty($p['thumb_path']) ? '/media.php?type=thumb&id=' . $p['id'] : '';
    $full = !empty($p['full_path']) ? '/media.php?type=full&id=' . $p['id'] : '';
    return [
        'id' => (int)$p['id'], 'slug' => $p['slug'], 'name' => $p['name'], 'desc' => $p['descr'],
        'inr' => $p['price_inr'] !== null ? (float)$p['price_inr'] : null,
        'usd' => $p['price_usd'] !== null ? (float)$p['price_usd'] : null,
        'soon' => $p['status'] === 'soon', 'thumb' => $thumb, 'full' => $full,
        'sample' => !empty($p['sample_path']),
    ];
}
function find_order_by_access(string $orderNo, string $access): ?array {
    $st = db()->prepare("SELECT * FROM orders WHERE order_no=?");
    $st->execute([$orderNo]);
    $o = $st->fetch();
    if (!$o) return null;
    if (!access_matches($o, $access)) return null;
    return $o;
}
function require_csrf(): void { if (!csrf_check()) json_out(['error' => 'csrf'], 403); }

if ($action === 'csrf') { json_out(['csrf' => csrf_cookie_token()]); }

if ($action === 'site') {
    $hero = setting('hero_path', '');
    json_out([
        'brand' => setting('brand', 'Learnly'),
        'hero_image' => $hero ? '/media.php?type=illus' : '',
    ]);
}

if ($action === 'products') {
    $rows = $pdo->query("SELECT * FROM products WHERE status IN ('published','soon') ORDER BY sort ASC, id ASC")->fetchAll();
    json_out(array_map('public_product', $rows));
}

if ($action === 'methods') {
    $region = $_GET['region'] ?? 'IN';
    $out = [];
    if ((setting('payments_enabled', '1') ?? '1') !== '1') json_out([]);
    if ($region === 'IN') {
        if ((setting('upi_enabled', '1') ?? '1') === '1' && (setting('upi_id', '') ?: '') !== '') $out[] = ['id' => 'upi', 'label' => 'UPI (personal)'];
        if ((setting('razorpay_enabled', '1') ?? '1') === '1' && (setting('razorpay_key_id', '') ?: '') !== '') $out[] = ['id' => 'razorpay', 'label' => 'Razorpay (card / UPI / netbanking)'];
    } elseif ($region === 'INTL') {
        if ((setting('paypal_enabled', '1') ?? '1') === '1' && (setting('paypal_client_id', '') ?: '') !== '' && paypal_ready_live() === null) $out[] = ['id' => 'paypal', 'label' => 'PayPal (USD)'];
    } else { json_out(['error' => 'region'], 422); }
    json_out($out);
}

if ($action === 'page') {
    $slug = preg_replace('/[^a-z0-9\-]/', '', (string)($_GET['slug'] ?? ''));
    $st = $pdo->prepare("SELECT title, body FROM pages WHERE slug=?");
    $st->execute([$slug]);
    $r = $st->fetch();
    if (!$r) json_out(['error' => 'not_found'], 404);
    json_out(['title' => $r['title'], 'body' => $r['body']]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['order', 'utr', 'notify', 'razorpay-verify', 'paypal-capture'], true)) {
    require_csrf();
}

if ($action === 'notify') {
    if (!rate_allow('notify:' . client_ip(), 20, 3600)) json_out(['error' => 'slow'], 429);
    $slug = (string)($_POST['slug'] ?? '');
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) json_out(['error' => 'email'], 422);
    $st = $pdo->prepare("SELECT id FROM products WHERE slug=? AND status='soon'");
    $st->execute([$slug]); $p = $st->fetch();
    if (!$p) json_out(['error' => 'not_found'], 404);
    $st = $pdo->prepare("INSERT IGNORE INTO notify_emails (product_id,email) VALUES (?,?)");
    $st->execute([$p['id'], $email]);
    json_out(['ok' => true]);
}

if ($action === 'order') {
    if (!rate_allow('order:' . client_ip(), 10, 3600)) json_out(['error' => 'slow'], 429);
    if ((setting('payments_enabled', '1') ?? '1') !== '1') json_out(['error' => 'payments_off'], 422);
    $slug = (string)($_POST['slug'] ?? '');
    $region = (string)($_POST['region'] ?? '');
    $method = (string)($_POST['method'] ?? '');
    $name = trim((string)($_POST['name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $phone = trim((string)($_POST['phone'] ?? ''));
    if ($name === '' || mb_strlen($name) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || $phone === '' || mb_strlen($phone) > 40) json_out(['error' => 'invalid'], 422);

    // Server decides currency + allowed methods from region. Client values are never trusted for price.
    if ($region === 'IN') { $currency = 'INR'; $allowed = ['upi', 'razorpay']; }
    elseif ($region === 'INTL') { $currency = 'USD'; $allowed = ['paypal']; }
    else json_out(['error' => 'region'], 422);
    if (!in_array($method, $allowed, true)) json_out(['error' => 'method_region_mismatch'], 422);

    $st = $pdo->prepare("SELECT * FROM products WHERE slug=? AND status='published'");
    $st->execute([$slug]); $p = $st->fetch();
    if (!$p) json_out(['error' => 'not_found'], 404);
    $price = $currency === 'INR' ? $p['price_inr'] : $p['price_usd'];
    if ($price === null || (float)$price <= 0) json_out(['error' => 'price_unavailable'], 422);
    if (empty($p['file_path'])) json_out(['error' => 'file_not_ready'], 422);

    if ($method === 'upi' && (((setting('upi_enabled', '1') ?? '1') !== '1') || (setting('upi_id', '') ?: '') === '')) json_out(['error' => 'method_unavailable'], 422);
    if ($method === 'razorpay' && (((setting('razorpay_enabled', '1') ?? '1') !== '1') || (setting('razorpay_key_id', '') ?: '') === '' || (setting('razorpay_key_secret', '') ?: '') === '')) json_out(['error' => 'method_unavailable'], 422);
    if ($method === 'razorpay' && razorpay_ready_live() !== null) json_out(['error' => razorpay_ready_live()], 422);
    if ($method === 'paypal' && (((setting('paypal_enabled', '1') ?? '1') !== '1') || (setting('paypal_client_id', '') ?: '') === '' || paypal_ready_live() !== null)) json_out(['error' => 'method_unavailable'], 422);

    $orderNo = 'LRN' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $access = bin2hex(random_bytes(24));
    $status = $method === 'upi' ? 'awaiting_utr' : 'created';
    $st = $pdo->prepare("INSERT INTO orders (order_no,product_id,product_name,amount,currency,region,method,buyer_name,buyer_email,buyer_phone,status,access_hash)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
    $st->execute([$orderNo, $p['id'], $p['name'], $price, $currency, $region, $method, $name, $email, $phone, $status, sha256hex($access)]);
    try { $pdo->prepare("UPDATE orders SET access_plain=? WHERE order_no=?")->execute([$access, $orderNo]); } catch (Throwable $e) { }
    $oid = (int)$pdo->lastInsertId();

    if ($method === 'upi') {
        $rowO = $pdo->prepare("SELECT * FROM orders WHERE id=?"); $rowO->execute([$oid]);
        $rowOF = $rowO->fetch();
        if ($rowOF) send_order_mail($rowOF, 'awaiting_utr', $access);
        json_out(['status' => 'awaiting_utr', 'order_no' => $orderNo, 'access' => $access, 'amount' => $price, 'currency' => $currency,
            'upi' => ['id' => setting('upi_id', ''), 'qr' => (setting('upi_qr_path', '') ? ('/media.php?type=qr&order=' . $orderNo . '&t=' . $access) : '')]]);
    }
    if ($method === 'razorpay') {
        $amountPaise = (int)round((float)$price * 100);
        $r = razorpay_api('POST', '/orders', ['amount' => $amountPaise, 'currency' => 'INR', 'receipt' => $orderNo, 'payment_capture' => 1]);
        $rz = $r['json'] ?? [];
        if (($r['code'] ?? 0) >= 400 || empty($rz['id'])) {
            $pdo->prepare("UPDATE orders SET status='failed' WHERE id=?")->execute([$oid]);
            json_out(['error' => 'gateway'], 502);
        }
        $pdo->prepare("UPDATE orders SET gateway_order_id=? WHERE id=?")->execute([$rz['id'], $oid]);
        json_out(['status' => 'razorpay', 'order_no' => $orderNo, 'access' => $access,
            'key_id' => setting('razorpay_key_id', ''), 'razorpay_order_id' => $rz['id'],
            'amount_paise' => $amountPaise, 'currency' => 'INR', 'product_name' => $p['name'], 'brand' => setting('brand', 'Learnly')]);
    }
    // PayPal
    $tok = paypal_access_token();
    if (!$tok) { $pdo->prepare("UPDATE orders SET status='failed' WHERE id=?")->execute([$oid]); json_out(['error' => 'gateway'], 502); }
    $body = ['intent' => 'CAPTURE', 'application_context' => ['return_url' => site_base() . '/order/' . $orderNo, 'cancel_url' => site_base() . '/order/' . $orderNo, 'user_action' => 'PAY_NOW'], 'purchase_units' => [[
        'reference_id' => $orderNo,
        'description' => $p['name'],
        'amount' => ['currency_code' => 'USD', 'value' => number_format((float)$price, 2, '.', '')],
    ]]];
    $r = curl_json('POST', paypal_base() . '/v2/checkout/orders', json_encode($body), ['Content-Type: application/json', 'Authorization: Bearer ' . $tok]);
    $pp = $r['json'] ?? [];
    $approve = '';
    foreach (($pp['links'] ?? []) as $l) if (($l['rel'] ?? '') === 'approve') $approve = $l['href'] ?? '';
    if (($r['code'] ?? 0) >= 400 || empty($pp['id']) || $approve === '') {
        $pdo->prepare("UPDATE orders SET status='failed' WHERE id=?")->execute([$oid]);
        json_out(['error' => 'gateway'], 502);
    }
    $pdo->prepare("UPDATE orders SET paypal_order_id=? WHERE id=?")->execute([$pp['id'], $oid]);
    json_out(['status' => 'paypal', 'order_no' => $orderNo, 'access' => $access, 'approve_url' => $approve, 'paypal_order_id' => $pp['id']]);
}

if ($action === 'utr') {
    if (!rate_allow('utr:' . client_ip(), 10, 3600)) json_out(['error' => 'slow'], 429);
    $orderNo = (string)($_POST['order_no'] ?? '');
    $access = (string)($_POST['access'] ?? '');
    $utr = trim((string)($_POST['utr'] ?? ''));
    $o = find_order_by_access($orderNo, $access);
    if (!$o || $o['method'] !== 'upi') json_out(['error' => 'order'], 404);
    if ($o['status'] !== 'awaiting_utr') json_out(['error' => 'order_status'], 409);
    if (!preg_match('/^[A-Za-z0-9]{8,32}$/', $utr)) json_out(['error' => 'utr_format'], 422);
    $shotPath = null;
    if (!empty($_FILES['shot']) && ($_FILES['shot']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $shotPath = store_image_upload($_FILES['shot'], 'shots');
        if (!$shotPath) json_out(['error' => 'shot_type'], 422);
    }
    try {
        $st = $pdo->prepare("UPDATE orders SET utr=?, shot_path=?, status='utr_pending' WHERE id=? AND status='awaiting_utr'");
        $st->execute([$utr, $shotPath, $o['id']]);
    } catch (Throwable $e) { json_out(['error' => 'utr_duplicate'], 409); }
    if ($st->rowCount() === 0) json_out(['error' => 'order_status'], 409);
    $fresh = $pdo->prepare("SELECT * FROM orders WHERE id=?"); $fresh->execute([$o['id']]);
    send_order_mail($fresh->fetch(), 'utr_received', $access);
    json_out(['status' => 'pending', 'order_no' => $orderNo]);
}

if ($action === 'razorpay-verify') {
    $orderNo = (string)($_POST['order_no'] ?? '');
    $access = (string)($_POST['access'] ?? '');
    $o = find_order_by_access($orderNo, $access);
    if (!$o || $o['method'] !== 'razorpay') json_out(['error' => 'order'], 404);
    $rzOrder = (string)($_POST['razorpay_order_id'] ?? '');
    $rzPay = (string)($_POST['razorpay_payment_id'] ?? '');
    $sig = (string)($_POST['razorpay_signature'] ?? '');
    $secret = (string)setting('razorpay_key_secret', '');
    $expected = hash_hmac('sha256', $rzOrder . '|' . $rzPay, $secret);
    if ($rzOrder === '' || $rzPay === '' || !hash_equals($expected, $sig)) json_out(['error' => 'verify_failed'], 422);
    if (!hash_equals((string)$o['gateway_order_id'], $rzOrder)) json_out(['error' => 'verify_failed'], 422);
    // Confirm with Razorpay server-side (amount + order + captured).
    $chk = razorpay_api('GET', '/payments/' . urlencode($rzPay));
    $pay = $chk['json'] ?? [];
    if (($chk['code'] ?? 0) >= 400 || ($pay['order_id'] ?? '') !== $rzOrder || (int)($pay['amount'] ?? -1) !== (int)round((float)$o['amount'] * 100) || ($pay['currency'] ?? '') !== 'INR' || ($pay['status'] ?? '') !== 'captured') {
        json_out(['error' => 'verify_failed_server'], 422);
    }
    $pdo->prepare("UPDATE orders SET gateway_payment_id=? WHERE id=?")->execute([$rzPay, $o['id']]);
    $fresh = $pdo->prepare("SELECT * FROM orders WHERE id=?"); $fresh->execute([$o['id']]);
    $row = $fresh->fetch();
    mark_paid($row);
    $fresh->execute([$o['id']]); $row = $fresh->fetch();
    json_out(['status' => 'paid', 'url' => dl_url($row), 'order_no' => $orderNo]);
}

if ($action === 'paypal-capture') {
    $orderNo = (string)($_POST['order_no'] ?? '');
    $access = (string)($_POST['access'] ?? '');
    $o = find_order_by_access($orderNo, $access);
    if (!$o || $o['method'] !== 'paypal') json_out(['error' => 'order'], 404);
    if (($o['status'] ?? '') === 'paid') json_out(['status' => 'paid', 'url' => dl_url($o)]);
    $tok = paypal_access_token();
    if (!$tok || empty($o['paypal_order_id'])) json_out(['error' => 'gateway'], 502);
    $r = curl_json('POST', paypal_base() . '/v2/checkout/orders/' . urlencode($o['paypal_order_id']) . '/capture', '', ['Content-Type: application/json', 'Authorization: Bearer ' . $tok]);
    $j = $r['json'] ?? [];
    if (($j['status'] ?? '') !== 'COMPLETED') json_out(['error' => 'capture_failed'], 422);
    $capStatus = $j['purchase_units'][0]['payments']['captures'][0]['status'] ?? '';
    if ($capStatus !== 'COMPLETED') json_out(['error' => 'capture_failed'], 422);
    $capId = $j['purchase_units'][0]['payments']['captures'][0]['id'] ?? $o['paypal_order_id'];
    $pdo->prepare("UPDATE orders SET gateway_payment_id=? WHERE id=?")->execute([$capId, $o['id']]);
    mark_paid($o);
    $fresh = $pdo->prepare("SELECT * FROM orders WHERE id=?"); $fresh->execute([$o['id']]);
    $row = $fresh->fetch();
    json_out(['status' => 'paid', 'url' => dl_url($row), 'order_no' => $orderNo]);
}

if ($action === 'order-lookup') {
    if (!rate_allow('lookup:' . client_ip(), 10, 3600)) json_out(['error' => 'slow'], 429);
    $orderNo = strtoupper(trim((string)($_POST['order_no'] ?? '')));
    $proof = strtolower(trim((string)($_POST['proof'] ?? '')));
    if ($orderNo === '' || $proof === '') json_out(['error' => 'invalid'], 422);
    $st = $pdo->prepare("SELECT * FROM orders WHERE order_no=?");
    $st->execute([$orderNo]); $o = $st->fetch();
    if (!$o) json_out(['error' => 'not_found'], 404);
    $proofNorm = $proof;
    $emailMatch = ($proofNorm === strtolower((string)$o['buyer_email']));
    $phoneDigits = preg_replace('/\D/', '', $proofNorm);
    $phoneStored = preg_replace('/\D/', '', (string)$o['buyer_phone']);
    $phoneMatch = $phoneDigits !== '' && $phoneStored !== '' && (substr($phoneDigits, -10) === substr($phoneStored, -10));
    if (!$emailMatch && !$phoneMatch) json_out(['error' => 'not_found'], 404);
    $access = $o['access_plain'] ?? '';
    if ($access === '') {
        $access = bin2hex(random_bytes(24));
        $pdo->prepare("UPDATE orders SET access_plain=? WHERE id=?")->execute([$access, $o['id']]);
    }
    $out = ['order_no' => $o['order_no'], 'status' => $o['status'], 'access' => $access,
        'product_name' => $o['product_name'], 'amount' => (float)$o['amount'], 'currency' => $o['currency'], 'method' => $o['method']];
    if ($o['status'] === 'paid') $out['url'] = dl_url($o);
    if ($o['status'] === 'awaiting_utr') $out['upi'] = ['id' => setting('upi_id', ''), 'qr' => (setting('upi_qr_path', '') ? ('/media.php?type=qr&order=' . $o['order_no'] . '&t=' . $access) : '')];
    json_out($out);
}

if ($action === 'status') {
    $orderNo = (string)($_GET['order'] ?? '');
    $access = (string)($_GET['t'] ?? '');
    $o = find_order_by_access($orderNo, $access);
    if (!$o) json_out(['error' => 'order'], 404);
    $out = ['status' => $o['status'] === 'paid' ? 'paid' : $o['status'], 'order_no' => $o['order_no'], 'archived' => !empty($o['archived']),
        'method' => $o['method'], 'amount' => (float)$o['amount'], 'currency' => $o['currency'], 'product_name' => $o['product_name'],
        'dl_expires' => $o['dl_expires'] ?? null, 'dl_limit' => (int)($o['dl_limit'] ?? 0), 'dl_count' => (int)($o['dl_count'] ?? 0)];
    if ($o['status'] === 'paid') $out['url'] = dl_url($o);
    if ($o['status'] === 'awaiting_utr') $out['upi'] = ['id' => setting('upi_id', ''), 'qr' => (setting('upi_qr_path', '') ? ('/media.php?type=qr&order=' . $o['order_no'] . '&t=' . $access) : '')];
    json_out($out);
}

if ($action === 'sample') {
    $slug = (string)($_GET['slug'] ?? '');
    $st = $pdo->prepare("SELECT id, sample_path FROM products WHERE slug=? AND status='published'");
    $st->execute([$slug]); $p = $st->fetch();
    if (!$p || empty($p['sample_path'])) json_out(['error' => 'no_sample'], 404);
    json_out(['url' => '/media.php?type=sample&id=' . $p['id']]);
}

if ($action === 'webhook-razorpay') {
    $raw = file_get_contents('php://input') ?: '';
    $sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';
    $wsec = (string)setting('razorpay_webhook_secret', '');
    if ($wsec === '' || !hash_equals(hash_hmac('sha256', $raw, $wsec), (string)$sig)) { http_response_code(403); exit; }
    $j = json_decode($raw, true) ?: [];
    $event = $j['event'] ?? '';
    if (in_array($event, ['payment.captured', 'order.paid'], true)) {
        $pay = $j['payload']['payment']['entity'] ?? [];
        $rzOrder = (string)($pay['order_id'] ?? '');
        $st = $pdo->prepare("SELECT * FROM orders WHERE gateway_order_id=?");
        $st->execute([$rzOrder]); $o = $st->fetch();
        if ($o && (int)($pay['amount'] ?? -1) === (int)round((float)$o['amount'] * 100) && ($pay['currency'] ?? '') === 'INR') {
            if (!empty($pay['id'])) $pdo->prepare("UPDATE orders SET gateway_payment_id=? WHERE id=?")->execute([$pay['id'], $o['id']]);
            mark_paid($o);
        }
    }
    http_response_code(200); exit;
}

if ($action === 'webhook-paypal') {
    $raw = file_get_contents('php://input') ?: '';
    $j = json_decode($raw, true) ?: [];
    $tok = paypal_access_token();
    $wid = (string)setting('paypal_webhook_id', '');
    if (!$tok || $wid === '') { http_response_code(403); exit; }
    $body = [
        'transmission_id' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_ID'] ?? '',
        'transmission_time' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_TIME'] ?? '',
        'cert_url' => $_SERVER['HTTP_PAYPAL_CERT_URL'] ?? '',
        'auth_algo' => $_SERVER['HTTP_PAYPAL_AUTH_ALGO'] ?? '',
        'transmission_sig' => $_SERVER['HTTP_PAYPAL_TRANSMISSION_SIG'] ?? '',
        'webhook_id' => $wid,
        'webhook_event' => $j,
    ];
    $r = curl_json('POST', paypal_base() . '/v1/notifications/verify-webhook-signature', json_encode($body), ['Content-Type: application/json', 'Authorization: Bearer ' . $tok]);
    if (($r['json']['verification_status'] ?? '') !== 'SUCCESS') { http_response_code(403); exit; }
    $event = $j['event_type'] ?? '';
    if ($event === 'PAYMENT.CAPTURE.COMPLETED') {
        $res = $j['resource'] ?? [];
        $ppOrder = (string)($res['supplementary_data']['related_ids']['order_id'] ?? '');
        if ($ppOrder === '') {
            $st = $pdo->prepare("SELECT * FROM orders WHERE gateway_payment_id=?");
            $st->execute([($res['id'] ?? '')]); $o0 = $st->fetch();
            if ($o0) $ppOrder = (string)$o0['paypal_order_id'];
        }
        if ($ppOrder !== '') {
            $st = $pdo->prepare("SELECT * FROM orders WHERE paypal_order_id=?");
            $st->execute([$ppOrder]); $o = $st->fetch();
            if ($o && (($res['status'] ?? '') === 'COMPLETED')) {
                if (!empty($res['id'])) $pdo->prepare("UPDATE orders SET gateway_payment_id=? WHERE id=?")->execute([$res['id'], $o['id']]);
                mark_paid($o);
            }
        }
    }
    http_response_code(200); exit;
}

json_out(['error' => 'unknown_action'], 404);
