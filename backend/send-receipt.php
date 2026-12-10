<?php
// Step 3: after complete.php, the browser makes the receipt PDF (with the receipt number it got) and sends it here.
// The payment signature is checked again; the mails go out ONCE per payment, then the stored details are removed.
require __DIR__ . '/lib.php';
require __DIR__ . '/mailer.php';
date_default_timezone_set('Asia/Kolkata');

$d = read_json();
$orderId   = (string) ($d['razorpay_order_id'] ?? '');
$paymentId = (string) ($d['razorpay_payment_id'] ?? '');
$signature = (string) ($d['razorpay_signature'] ?? '');
if ($orderId === '' || $paymentId === '' || $signature === '') json_out(['error' => 'Missing payment details.'], 400);
if (!hash_equals(hash_hmac('sha256', $orderId . '|' . $paymentId, env('RAZORPAY_KEY_SECRET')), $signature)) {
    json_out(['error' => 'Payment verification failed.'], 400);
}

// Take the stored registration and mark it as mailed in one locked step, so two calls cannot both send.
$rec = receipts_update(function (array &$db) use ($paymentId) {
    $r = $db['payments'][$paymentId] ?? null;
    if ($r === null || !empty($r['mailed']) || empty($r['record'])) return ['skip' => true, 'entry' => $r];
    $db['payments'][$paymentId]['mailed'] = true;
    unset($db['payments'][$paymentId]['record']);           // personal details are not kept after mailing
    return ['skip' => false, 'entry' => $r];
});
if ($rec === null) json_out(['error' => 'Receipt store is not available.'], 500);
if ($rec['skip']) json_out(['already' => true]);

$r = $rec['entry']['record'];

// The PDF: only if it really is a PDF and at most 2 MB. Without it the mails still go (no attachment).
$files = [];
$pdf = base64_decode((string) ($d['receipt_pdf'] ?? ''), true);
if (is_string($pdf) && strlen($pdf) <= 2000000 && strncmp($pdf, '%PDF-', 5) === 0) {
    $name  = 'GSP-Receipt-' . preg_replace('/[^0-9-]/', '', (string) ($r['result']['receipt_no'] ?? '')) . '.pdf';
    $files = [['name' => $name, 'type' => 'application/pdf', 'data' => $pdf]];
}

json_out(send_registration_mails($r['lines'], $r['form'], $r['result'], $files));
