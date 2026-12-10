<?php
// Step 1: create a Razorpay order on the server. The amount comes from .env, never from the browser.
require __DIR__ . '/lib.php';

$d = read_json();
if (!env_bool('PAYMENT_ENABLED', true)) json_out(['error' => 'Payment is disabled.'], 400);
$form = validate_form($d['form'] ?? []);

if (env('RAZORPAY_KEY_ID') === '' || env('RAZORPAY_KEY_SECRET') === '') {
    json_out(['error' => 'Payment is not configured on the server (.env).'], 500);
}

$price  = price_for($form['count']);   // Lingams x price (+ GST if set), computed on the server
$amount = $price['total'];
$order = rzp_request('POST', '/orders', [
    'amount'   => $amount,
    'currency' => 'INR',
    'receipt'  => 'gsp_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)),
    'notes'    => ['name' => $form['name'], 'phone' => $form['phone'], 'lingams' => (string) $form['count']],
]);

if (($order['_http'] ?? 0) !== 200 || empty($order['id'])) {
    $detail = $order['error']['description'] ?? ($order['_error'] ?? 'HTTP ' . ($order['_http'] ?? 0));
    json_out(['error' => 'Could not create the payment order: ' . $detail], 502);
}

json_out([
    'order_id' => $order['id'],
    'amount'   => $amount,
    'count'    => $form['count'],
    'currency' => 'INR',
    'key_id'   => env('RAZORPAY_KEY_ID'),
    'name'     => env('TRUST_NAME', 'Gnana Sakthi Peedam'),
]);
