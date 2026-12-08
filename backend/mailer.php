<?php
// Minimal SMTP mailer (no Composer needed). Works with Gmail (App Password) and Hostinger email.
// Settings come from backend/.env: SMTP_HOST, SMTP_PORT, SMTP_SECURE, SMTP_USER, SMTP_PASS, MAIL_FROM_NAME.
// This file is a helper only: .htaccess and dev-router.php block direct browser access.
declare(strict_types=1);

/** Encode a header value (subject / name) as UTF-8 so Tamil and other scripts show correctly. */
function mail_hdr(string $s): string
{
    return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
}

/**
 * Append one line to backend/.mail.log (a dotfile, so .htaccess / dev-router block it from the web;
 * *.log is git-ignored). Records who, what and the server's reply, never the password.
 */
function mail_log(string $what, array $to, string $err): void
{
    $line = date('Y-m-d H:i:s') . " | $what | to=" . implode(',', $to) . ' | '
          . ($err === '' ? 'SENT: ' . ($GLOBALS['MAIL_LAST_REPLY'] ?? '') : 'FAILED: ' . $err);
    @file_put_contents(__DIR__ . '/.mail.log', str_replace(["\r", "\n"], ' ', $line) . "\n", FILE_APPEND | LOCK_EX);
}

/** Keep only valid e-mail addresses from a comma-separated list. */
function mail_list(string $csv): array
{
    $out = [];
    foreach (explode(',', $csv) as $a) {
        $a = trim($a);
        if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) $out[] = $a;
    }
    return array_values(array_unique($out));
}

/**
 * Send one e-mail over SMTP. Returns '' on success, or an error message (never throws).
 * $to: list of addresses. $text: plain-text body. $html: optional HTML body.
 */
function smtp_send(array $to, string $subject, string $text, string $html = '', string $replyTo = ''): string
{
    $host   = env('SMTP_HOST', 'smtp.gmail.com');
    $port   = (int) env('SMTP_PORT', '465');
    $secure = strtolower(env('SMTP_SECURE', $port === 587 ? 'tls' : 'ssl')); // ssl = 465, tls = 587 STARTTLS
    $user   = env('SMTP_USER');
    $pass   = str_replace(' ', '', env('SMTP_PASS'));                       // Gmail shows App Passwords with spaces
    $from   = env('MAIL_FROM', $user);
    $fromNm = env('MAIL_FROM_NAME', env('TRUST_NAME', 'Gnana Sakthi Peedam'));

    if ($user === '' || $pass === '') return 'SMTP_USER / SMTP_PASS not set in .env';
    if (!$to) return 'No valid recipient';
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) return 'MAIL_FROM is not a valid address';

    $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host];
    if (env('CA_BUNDLE') !== '') $ssl['cafile'] = env('CA_BUNDLE');
    $ctx = stream_context_create(['ssl' => $ssl]);

    $target = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $fp = @stream_socket_client($target, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return "Cannot connect to $host:$port ($errstr)";
    stream_set_timeout($fp, 15);

    // Read one SMTP reply (may be multi-line) and check its code.
    $read = function () use ($fp): array {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return [(int) substr($data, 0, 3), trim($data)];
    };
    $cmd = function (string $c, array $ok) use ($fp, $read): string {
        if ($c !== '') fwrite($fp, $c . "\r\n");
        [$code, $msg] = $read();
        $GLOBALS['MAIL_LAST_REPLY'] = $msg;   // last server reply, e.g. Gmail's "250 2.0.0 OK ... gsmtp"
        return in_array($code, $ok, true) ? '' : ($msg !== '' ? $msg : 'No reply from server');
    };

    $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', $_SERVER['SERVER_NAME'] ?? '') ?: 'localhost');
    $err = $cmd('', [220]) ?: $cmd($ehlo, [250]);
    if ($err === '' && $secure === 'tls') {
        $err = $cmd('STARTTLS', [220]);
        if ($err === '' && !stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) $err = 'STARTTLS failed';
        if ($err === '') $err = $cmd($ehlo, [250]);
    }
    if ($err === '') $err = $cmd('AUTH LOGIN', [334]) ?: $cmd(base64_encode($user), [334]) ?: $cmd(base64_encode($pass), [235]);
    if ($err !== '') { fclose($fp); return 'SMTP: ' . $err; }

    $err = $cmd("MAIL FROM:<$from>", [250]);
    foreach ($to as $rcpt) $err = $err ?: $cmd("RCPT TO:<$rcpt>", [250, 251]);
    $err = $err ?: $cmd('DATA', [354]);
    if ($err !== '') { fclose($fp); return 'SMTP: ' . $err; }

    // Build the message: plain text, plus HTML when given.
    // Date and Message-ID are left to the mail server (Gmail / Hostinger add their own).
    // A self-made Message-ID with @gmail.com made Gmail accept the mail but never deliver it.
    $headers = [
        'From: ' . mail_hdr($fromNm) . " <$from>",
        'To: ' . implode(', ', $to),
        'Subject: ' . mail_hdr($subject),
        'MIME-Version: 1.0',
    ];
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = "Reply-To: <$replyTo>";

    $part = fn(string $type, string $body) =>
        "Content-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . rtrim(chunk_split(base64_encode($body), 76, "\r\n"));

    if ($html !== '') {
        $b = 'b' . bin2hex(random_bytes(8));
        $headers[] = "Content-Type: multipart/alternative; boundary=\"$b\"";
        $body = "--$b\r\n" . $part('text/plain', $text) . "\r\n--$b\r\n" . $part('text/html', $html) . "\r\n--$b--";
    } else {
        $parts = explode("\r\n\r\n", $part('text/plain', $text), 2);
        $headers = array_merge($headers, explode("\r\n", $parts[0]));
        $body = $parts[1];
    }

    $err = $cmd(implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.", [250]);
    $accepted = $GLOBALS['MAIL_LAST_REPLY'] ?? '';
    fwrite($fp, "QUIT\r\n");
    $GLOBALS['MAIL_LAST_REPLY'] = $accepted;
    fclose($fp);
    return $err === '' ? '' : 'SMTP: ' . $err;
}
