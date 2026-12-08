<?php
// Step 2: verify the Razorpay payment signature, e-mail the details (Gmail SMTP),
// then build the WhatsApp Click-to-Chat link.
// The WhatsApp number and mail settings come from .env, so they are not in the page source.
require __DIR__ . '/lib.php';
require __DIR__ . '/mailer.php';

$d = read_json();
$form = validate_form($d['form'] ?? []);
$lang = substr((string) preg_replace('/[^A-Za-z]/', '', (string) ($d['lang'] ?? '')), 0, 20) ?: 'Tamil';

$lines  = ['*Gnana Sakthi Peedam - Dhyanalingam Registration*'];
$result = ['paid' => false];

if (env_bool('PAYMENT_ENABLED', true)) {
    $orderId   = (string) ($d['razorpay_order_id'] ?? '');
    $paymentId = (string) ($d['razorpay_payment_id'] ?? '');
    $signature = (string) ($d['razorpay_signature'] ?? '');
    if ($orderId === '' || $paymentId === '' || $signature === '') {
        json_out(['error' => 'Missing payment details.'], 400);
    }
    $expected = hash_hmac('sha256', $orderId . '|' . $paymentId, env('RAZORPAY_KEY_SECRET'));
    if (!hash_equals($expected, $signature)) {
        json_out(['error' => 'Payment verification failed.'], 400);
    }

    // Read the verified payment for its real amount and method.
    $p      = rzp_request('GET', '/payments/' . rawurlencode($paymentId));
    $amount = (int) ($p['amount'] ?? amount_paise());
    $method = (string) ($p['method'] ?? 'razorpay');
    $test   = strpos(env('RAZORPAY_KEY_ID'), 'rzp_test_') === 0;

    $lines[] = 'Payment: Rs. ' . number_format($amount / 100) . ' PAID' . ($test ? ' (TEST)' : '');
    $lines[] = 'Payment ID: ' . $paymentId;
    $lines[] = 'Method: ' . $method;
    $result  = ['paid' => true, 'payment_id' => $paymentId, 'amount' => $amount, 'test' => $test];
} else {
    $lines[] = 'New registration (payment pending)';
}

date_default_timezone_set('Asia/Kolkata');
$lines[] = 'Date: ' . date('d/m/Y, h:i a');
$lines[] = '';
$lines[] = 'Name: ' . $form['name'];
$lines[] = 'Phone: ' . $form['phone'];
if ($form['email'] !== '')    $lines[] = 'Email: ' . $form['email'];
$lines[] = 'Address: ' . $form['address'];
if ($form['special_date'] !== '') $lines[] = $form['date_type'] . ': ' . $form['special_date'];
if ($form['rasi'] !== '')     $lines[] = 'Rasi: ' . $form['rasi'];
if ($form['star'] !== '')     $lines[] = 'Nakshatra: ' . $form['star'];
if ($form['gotra'] !== '')    $lines[] = 'Gotra: ' . $form['gotra'];
if ($form['referrer'] !== '') $lines[] = 'Referred by: ' . $form['referrer'];
$lines[] = 'Language: ' . $lang;

$number = preg_replace('/\D/', '', env('WHATSAPP_NUMBER'));
if ($number === '') json_out(['error' => 'WhatsApp number is not configured on the server (.env).'], 500);

// ---------- E-mail (free: Gmail SMTP with an App Password) ----------
// A mail problem never blocks the WhatsApp step: it is logged and reported as mail_sent=false.
if (env_bool('MAIL_ENABLED', false)) {
    $trust  = env('TRUST_NAME', 'Gnana Sakthi Peedam');
    $isTest = !empty($result['test']);
    $text   = str_replace('*', '', implode("\n", $lines));
    $rows   = '';
    foreach ($lines as $l) {
        if (strpos($l, ': ') === false) continue;
        [$k, $v] = explode(': ', $l, 2);
        $rows .= '<tr><td style="padding:6px 12px;color:#666;border-bottom:1px solid #eee">' . htmlspecialchars($k)
               . '</td><td style="padding:6px 12px;border-bottom:1px solid #eee"><b>' . htmlspecialchars($v) . '</b></td></tr>';
    }
    $html = '<div style="font-family:Arial,sans-serif;max-width:560px">'
          . '<h2 style="color:#8a1c1c;margin:0 0 4px">' . htmlspecialchars($trust) . '</h2>'
          . '<p style="margin:0 0 14px;color:#444">Dhyanalingam Registration' . ($isTest ? ' <b style="color:#c60">(TEST)</b>' : '') . '</p>'
          . '<table style="border-collapse:collapse;width:100%;font-size:14px">' . $rows . '</table></div>';

    // 1) Notification to the Trust / admin (MAIL_TO)
    $subject = ($isTest ? '[TEST] ' : '') . 'New registration - ' . $form['name']
             . (!empty($result['paid']) ? ' - Rs. ' . number_format($result['amount'] / 100) . ' paid' : '');
    $adminTo = mail_list(env('MAIL_TO'));
    $err = smtp_send($adminTo, $subject, $text, $html, $form['email']);
    mail_log('admin', $adminTo, $err);
    if ($err !== '') error_log('[mail admin] ' . $err);
    $result['mail_sent'] = ($err === '');

    // 2) Optional confirmation to the customer (only when MAIL_CUSTOMER=true and they gave an e-mail)
    if (env_bool('MAIL_CUSTOMER', false) && $form['email'] !== '') {
        $cText = "Dear {$form['name']},\n\nThank you. Your Dhyanalingam registration with $trust has been received.\n\n"
               . $text . "\n\nFor any help, reply to this mail.\n\n- $trust";
        $cHtml = '<div style="font-family:Arial,sans-serif;max-width:560px"><p>Dear ' . htmlspecialchars($form['name']) . ',</p>'
               . '<p>Thank you. Your Dhyanalingam registration with <b>' . htmlspecialchars($trust) . '</b> has been received.</p>'
               . $html . '<p style="color:#666">For any help, reply to this mail.</p></div>';
        $cErr = smtp_send([$form['email']], ($isTest ? '[TEST] ' : '') . 'Registration confirmed - ' . $trust, $cText, $cHtml);
        mail_log('customer', [$form['email']], $cErr);
        if ($cErr !== '') error_log('[mail customer] ' . $cErr);
    }
}

$result['wa_link'] ='https://wa.me/' . $number . '?text=' . rawurlencode(implode("\n", $lines));
json_out($result);
