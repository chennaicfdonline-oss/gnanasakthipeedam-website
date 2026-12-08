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

function amount_paise(): int
{
    return max(100, (int) env('AMOUNT_PAISE', '650000'));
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
    $raw = file_get_contents('php://input', false, null, 0, 20000);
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
               'date_type' => 20, 'special_date' => 10];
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
    return $form;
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
