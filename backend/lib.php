<?php
// Shared helpers for the backend. Settings and secrets come from backend/.env (never committed).
declare(strict_types=1);

function env_load(string $file): array
{
    $vars = [];
    if (!is_file($file)) return $vars;
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = substr($v, 1, -1);
        $vars[$k] = $v;
    }
    return $vars;
}

$GLOBALS['ENV'] = env_load(__DIR__ . '/.env');

function env(string $key, string $default = ''): string
{
    if (isset($GLOBALS['ENV'][$key])) return $GLOBALS['ENV'][$key];
    $v = getenv($key);
    return $v === false ? $default : $v;
}

function env_bool(string $key, bool $default): bool
{
    $v = strtolower(env($key, $default ? 'true' : 'false'));
    return in_array($v, ['1', 'true', 'yes', 'on'], true);
}

/** Price of ONE Lingam in paise (AMOUNT_PAISE in .env). */
function amount_paise(): int
{
    return max(100, (int) env('AMOUNT_PAISE', '650000'));
}

/** GST % added on top of the price. 0 = not GST-registered (no GST shown as charged). */
function gst_rate(): float
{
    return max(0.0, min(28.0, (float) env('GST_RATE', '0')));
}

function max_lingams(): int
{
    return max(1, min(1000, (int) env('MAX_LINGAMS', '108')));
}

/** Number of Lingams from the form: a whole number between 1 and MAX_LINGAMS. */
function lingam_count($v): int
{
    return max(1, min(max_lingams(), (int) $v));
}

/** Price breakdown for $count Lingams, all in paise. */
function price_for(int $count): array
{
    $sub = $count * amount_paise();
    $gst = (int) round($sub * gst_rate() / 100);
    return ['count' => $count, 'unit' => amount_paise(), 'subtotal' => $sub, 'gst_rate' => gst_rate(), 'gst' => $gst,
            'total' => $sub + $gst, 'fees' => fee_breakdown($sub + $gst)];
}

/**
 * Razorpay charges on a payment (all in paise): the fee (RZP_FEE_PCT, default 2%) and 18% GST on that fee only
 * (CGST 9% + SGST 9%). Razorpay deducts them from the Trust's settlement; the donor pays only the total.
 * When a captured payment from Razorpay is given, its real fee and tax are used instead of the estimate.
 */
function fee_breakdown(int $total, array $payment = []): array
{
    $pct    = max(0.0, (float) env('RZP_FEE_PCT', '2'));
    $gstPct = max(0.0, (float) env('RZP_FEE_GST_PCT', '18'));
    $actual = isset($payment['fee']) && is_numeric($payment['fee']) && ($payment['status'] ?? '') === 'captured';
    if ($actual) {
        $tax = (int) ($payment['tax'] ?? 0);
        $fee = max(0, (int) $payment['fee'] - $tax);          // Razorpay's "fee" includes the GST ("tax")
        $pct = $total > 0 ? round($fee * 100 / $total, 2) : 0.0;
    } else {
        $fee = (int) round($total * $pct / 100);
        $tax = (int) round($fee * $gstPct / 100);
    }
    $cgst = intdiv($tax, 2);
    return ['fee_pct' => $pct, 'fee' => $fee, 'fee_gst_pct' => $gstPct, 'fee_gst' => $tax, 'cgst' => $cgst, 'sgst' => $tax - $cgst,
            'fee_total' => $fee + $tax, 'net' => $total - $fee - $tax, 'actual' => $actual];
}

/** Receipt number text: 00001, or 00001-00005 for five Lingams. */
function receipt_no(int $from, int $to): string
{
    $f = str_pad((string) $from, 5, '0', STR_PAD_LEFT);
    return $from === $to ? $f : $f . '-' . str_pad((string) $to, 5, '0', STR_PAD_LEFT);
}

/**
 * Receipt store: a small JSON file, locked while it is changed, so numbers never repeat.
 * Default backend/.receipts.json (a dotfile: blocked from the web). On Hostinger set RECEIPTS_FILE to a path
 * OUTSIDE public_html, so a Git redeploy can never reset the numbering.
 */
function receipts_update(callable $fn)
{
    $path = env('RECEIPTS_FILE') ?: __DIR__ . '/.receipts.json';   // empty in .env = default
    $fp = @fopen($path, 'c+');
    if (!$fp) return null;
    flock($fp, LOCK_EX);
    $db = json_decode((string) stream_get_contents($fp), true);
    if (!is_array($db)) $db = ['next' => max(1, (int) env('RECEIPT_START', '1')), 'payments' => []];
    $out = $fn($db);
    ftruncate($fp, 0); rewind($fp);
    fwrite($fp, json_encode($db, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    fflush($fp); flock($fp, LOCK_UN); fclose($fp);
    return $out;
}

/** Give a payment its receipt range once (a repeated call for the same payment gets the same numbers). */
function receipt_allocate(string $paymentId, int $count, array $record): ?array
{
    return receipts_update(function (array &$db) use ($paymentId, $count, $record) {
        if (!isset($db['payments'][$paymentId])) {
            $from = (int) $db['next'];
            $to   = $from + $count - 1;
            $db['next'] = $to + 1;
            $db['payments'][$paymentId] = ['from' => $from, 'to' => $to, 'count' => $count, 'at' => date('c'),
                                           'mailed' => false, 'record' => $record];
        }
        return $db['payments'][$paymentId];
    });
}

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_json(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_out(['error' => 'POST only'], 405);
    $raw = file_get_contents('php://input', false, null, 0, 3000000);   // up to ~3 MB: room for the receipt PDF
    $d = json_decode($raw ?: '', true);
    if (!is_array($d)) json_out(['error' => 'Invalid JSON'], 400);
    return $d;
}

/** Trim, remove control characters (incl. newlines) and cut each field to a safe UTF-8 length. */
function clean_form($f): array
{
    $f = is_array($f) ? $f : [];
    $limits = ['name' => 120, 'phone' => 15, 'address' => 400, 'email' => 120,
               'rasi' => 60, 'star' => 60, 'gotra' => 60, 'referrer' => 120,
               'date_type' => 20, 'special_date' => 10, 'aadhaar' => 20, 'count' => 5];
    $out = [];
    foreach ($limits as $k => $max) {
        $v = trim((string) ($f[$k] ?? ''));
        $v = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v);
        preg_match('/^.{0,' . $max . '}/us', $v, $m);
        $out[$k] = trim($m[0] ?? '');
    }
    return $out;
}

function validate_form($f): array
{
    $form = clean_form($f);
    $digits = preg_replace('/\D/', '', $form['phone']);
    if ($form['name'] === '' || $form['address'] === '' || strlen($digits) < 10) {
        json_out(['error' => 'Please fill name, phone (10 digits) and address.'], 422);
    }
    if ($form['email'] !== '' && !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) $form['email'] = '';
    // Date of birth / wedding date: only a real YYYY-MM-DD date and one of the two labels are kept.
    if (!in_array($form['date_type'], ['Date of birth', 'Wedding date'], true)) $form['date_type'] = 'Date of birth';
    $dt = DateTime::createFromFormat('!Y-m-d', $form['special_date']);
    $form['special_date'] = ($dt && $dt->format('Y-m-d') === $form['special_date']) ? $dt->format('d/m/Y') : '';
    // Aadhaar (optional): keep only a real 12-digit number (first digit 2-9, Verhoeff checksum), shown as XXXX XXXX XXXX.
    $a = preg_replace('/\D/', '', $form['aadhaar']);
    $form['aadhaar'] = aadhaar_valid($a) ? implode(' ', str_split($a, 4)) : '';
    $form['count'] = lingam_count($form['count']);
    return $form;
}

/** Aadhaar check: 12 digits, does not start with 0 or 1, and passes the Verhoeff checksum. */
function aadhaar_valid(string $n): bool
{
    if (!preg_match('/^[2-9]\d{11}$/', $n)) return false;
    static $d = [[0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],[4,0,1,2,3,9,5,6,7,8],
                 [5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],[8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]];
    static $p = [[0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],
                 [9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]];
    $c = 0;
    foreach (array_reverse(str_split($n)) as $i => $ch) $c = $d[$c][$p[$i % 8][(int) $ch]];
    return $c === 0;
}

/** Call the Razorpay REST API with Basic auth (Key ID + Key Secret). */
function rzp_request(string $method, string $path, ?array $body = null): array
{
    $ch = curl_init('https://api.razorpay.com/v1' . $path);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => env('RAZORPAY_KEY_ID') . ':' . env('RAZORPAY_KEY_SECRET'),
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 20,
    ];
    if (env('CA_BUNDLE') !== '') $opts[CURLOPT_CAINFO] = env('CA_BUNDLE');
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    curl_setopt_array($ch, $opts);
    $res  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($res === false) return ['_http' => 0, '_error' => $err];
    $d = json_decode((string) $res, true);
    $d = is_array($d) ? $d : [];
    $d['_http'] = $code;
    return $d;
}
