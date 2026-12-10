<?php
// Step 2: verify the Razorpay payment signature, give the receipt number(s),
// then build the WhatsApp Click-to-Chat link. (Step 3, send-receipt.php, mails the receipt PDF.)
// The WhatsApp number and mail settings come from .env, so they are not in the page source.
require __DIR__ . '/lib.php';
require __DIR__ . '/mailer.php';
date_default_timezone_set('Asia/Kolkata');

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
    $amount = (int) ($p['amount'] ?? price_for($form['count'])['total']);
    $method = (string) ($p['method'] ?? 'razorpay');
    $test   = strpos(env('RAZORPAY_KEY_ID'), 'rzp_test_') === 0;

    // Number of Lingams: taken from the amount really paid (the form value is used only if it matches).
    $count = $form['count'];
    if (price_for($count)['total'] !== $amount) {
        $guess = (int) round($amount / max(1, price_for(1)['total']));
        if ($guess >= 1 && price_for(lingam_count($guess))['total'] === $amount) $count = lingam_count($guess);
    }
    $price = price_for($count);
    $price['fees'] = fee_breakdown($amount, is_array($p) ? $p : []);
    $fz  = $price['fees'];
    $rs  = fn(int $paise) => 'Rs. ' . number_format($paise / 100, 2);
    $pc  = fn($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.') . '%';

    // Receipt numbers for this payment (00001, or 00001-00005 for five Lingams), given once per payment.
    $rec = receipt_allocate($paymentId, $count, []);
    $rno = $rec ? receipt_no((int) $rec['from'], (int) $rec['to']) : '';

    if ($rno !== '') $lines[] = 'Receipt No: ' . $rno;
    $lines[] = 'Lingams: ' . $count;
    $lines[] = 'Price: Rs. ' . number_format($price['unit'] / 100) . ' x ' . $count . ' = Rs. ' . number_format($price['subtotal'] / 100);
    if ($price['gst'] > 0) $lines[] = 'GST (' . $price['gst_rate'] . '%): ' . $rs($price['gst']);
    $lines[] = 'Total paid (incl. GST & Razorpay charges): ' . $rs($amount) . ' PAID' . ($test ? ' (TEST)' : '');
    $lines[] = '';
    $lines[] = '*Razorpay transaction - charges*';
    $lines[] = 'Transaction amount: ' . $rs($amount);
    $lines[] = '1. Razorpay fee (' . $pc($fz['fee_pct']) . '): ' . $rs($fz['fee']);
    $lines[] = '2. GST on the Razorpay fee (' . $pc($fz['fee_gst_pct']) . '): ' . $rs($fz['fee_gst']);
    $lines[] = '3. CGST (' . $pc($fz['fee_gst_pct'] / 2) . '): ' . $rs($fz['cgst']);
    $lines[] = '4. SGST (' . $pc($fz['fee_gst_pct'] / 2) . '): ' . $rs($fz['sgst']);
    $lines[] = 'Total charges (1 + 2): ' . $rs($fz['fee_total']);
    $lines[] = 'Net amount after charges: ' . $rs($fz['net']);
    $lines[] = 'Note: GST is only on the Razorpay fee (' . $rs($fz['fee']) . '), not on ' . $rs($amount)
             . '. GST and all charges are included in ' . $rs($amount) . '; nothing extra is collected.';
    $lines[] = '';
    $lines[] = 'Payment ID: ' . $paymentId;
    $lines[] = 'Method: ' . $method;
    $result  = ['paid' => true, 'payment_id' => $paymentId, 'amount' => $amount, 'test' => $test,
                'count' => $count, 'receipt_no' => $rno, 'price' => $price, 'date' => date('d-m-Y'), 'method' => $method];
} else {
    $lines[] = 'New registration (payment pending)';
}

$lines[] = 'Date: ' . date('d/m/Y, h:i a');
$lines[] = '';
$lines[] = 'Name: ' . $form['name'];
$lines[] = 'Phone: ' . $form['phone'];
if ($form['email'] !== '')    $lines[] = 'Email: ' . $form['email'];
$lines[] = 'Address: ' . $form['address'];
if ($form['aadhaar'] !== '')  $lines[] = 'Aadhaar: ' . $form['aadhaar'];
if ($form['special_date'] !== '') $lines[] = $form['date_type'] . ': ' . $form['special_date'];
if ($form['rasi'] !== '')     $lines[] = 'Rasi: ' . $form['rasi'];
if ($form['star'] !== '')     $lines[] = 'Nakshatra: ' . $form['star'];
if ($form['gotra'] !== '')    $lines[] = 'Gotra: ' . $form['gotra'];
if ($form['referrer'] !== '') $lines[] = 'Referred by: ' . $form['referrer'];
$lines[] = 'Language: ' . $lang;

$number = preg_replace('/\D/', '', env('WHATSAPP_NUMBER'));
if ($number === '') json_out(['error' => 'WhatsApp number is not configured on the server (.env).'], 500);

// ---------- E-mail ----------
// For a paid registration the mails go from send-receipt.php, right after the browser has made the receipt PDF
// with this receipt number. Without payment (PAYMENT_ENABLED=false) they go now, without a receipt.
if (!empty($result['paid'])) {
    // Keep what send-receipt.php needs (only until the mails are sent; then it is removed).
    $rec = receipts_update(function (array &$db) use ($paymentId, $lines, $form, $result) {
        if (!isset($db['payments'][$paymentId])) return null;
        if (empty($db['payments'][$paymentId]['mailed'])) {
            $db['payments'][$paymentId]['record'] = ['lines' => $lines, 'form' => $form, 'result' => $result];
        }
        return $db['payments'][$paymentId];
    });
    if ($rec === null) {
        error_log('[receipts] cannot use the receipts file - mailing now without a receipt');
        $result += send_registration_mails($lines, $form, $result);
    } else {
        $result['mail_pending'] = env_bool('MAIL_ENABLED', false) && empty($rec['mailed']);
    }
} else {
    $result += send_registration_mails($lines, $form, $result);
}

$result['wa_link'] ='https://wa.me/' . $number . '?text=' . rawurlencode(implode("\n", $lines));
json_out($result);
