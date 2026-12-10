<?php
// Public, non-secret settings the page needs at load time.
require __DIR__ . '/lib.php';

json_out([
    'payment_enabled' => env_bool('PAYMENT_ENABLED', true),
    'test_prefill'    => env_bool('TEST_PREFILL', false),
    'unit_paise'      => amount_paise(),          // price of one Lingam
    'gst_rate'        => gst_rate(),              // 0 = no GST
    'gstin'           => preg_replace('/[^A-Z0-9]/', '', strtoupper(env('GSTIN'))),
    'max_lingams'     => max_lingams(),
]);
