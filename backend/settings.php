<?php
// Public, non-secret settings the page needs at load time.
require __DIR__ . '/lib.php';

json_out([
    'payment_enabled' => env_bool('PAYMENT_ENABLED', true),
    'test_prefill'    => env_bool('TEST_PREFILL', false),
]);
