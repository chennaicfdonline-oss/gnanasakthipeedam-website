<?php
// Step 2: verify the Razorpay payment signature, then build the WhatsApp Click-to-Chat link.
// The receiving WhatsApp number comes from .env, so it is not in the page source.
require __DIR__ . '/lib.php';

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
if ($form['rasi'] !== '')     $lines[] = 'Rasi: ' . $form['rasi'];
if ($form['star'] !== '')     $lines[] = 'Nakshatra: ' . $form['star'];
if ($form['gotra'] !== '')    $lines[] = 'Gotra: ' . $form['gotra'];
if ($form['referrer'] !== '') $lines[] = 'Referred by: ' . $form['referrer'];
$lines[] = 'Language: ' . $lang;

$number = preg_replace('/\D/', '', env('WHATSAPP_NUMBER'));
if ($number === '') json_out(['error' => 'WhatsApp number is not configured on the server (.env).'], 500);

$result['wa_link'] = 'https://wa.me/' . $number . '?text=' . rawurlencode(implode("\n", $lines));
json_out($result);
