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
 * $files: optional attachments, each ['name' => 'x.pdf', 'type' => 'application/pdf', 'data' => raw bytes].
 */
function smtp_send(array $to, string $subject, string $text, string $html = '', string $replyTo = '', array $files = []): string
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
    // Write everything: on TLS sockets one fwrite() can send only part of a big message (e.g. with a PDF).
    $write = function (string $s) use ($fp): void {
        while ($s !== '') {
            $n = fwrite($fp, $s);
            if ($n === false || $n === 0) return;
            $s = substr($s, $n);
        }
    };
    $cmd = function (string $c, array $ok) use ($write, $read): string {
        if ($c !== '') $write($c . "\r\n");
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
        $content = "Content-Type: multipart/alternative; boundary=\"$b\"\r\n\r\n"
                 . "--$b\r\n" . $part('text/plain', $text) . "\r\n--$b\r\n" . $part('text/html', $html) . "\r\n--$b--";
    } else {
        $content = $part('text/plain', $text);
    }
    // Attachments: wrap the text/HTML in multipart/mixed and add each file as base64.
    if ($files) {
        $m = 'm' . bin2hex(random_bytes(8));
        $mixed = "--$m\r\n" . $content;
        foreach ($files as $f) {
            $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($f['name'] ?? 'file.bin'));
            $type = preg_match('#^[a-z]+/[a-z0-9.+-]+$#', (string) ($f['type'] ?? '')) ? $f['type'] : 'application/octet-stream';
            $mixed .= "\r\n--$m\r\nContent-Type: $type; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n"
                    . "Content-Disposition: attachment; filename=\"$name\"\r\n\r\n"
                    . rtrim(chunk_split(base64_encode((string) ($f['data'] ?? '')), 76, "\r\n"));
        }
        $content = "Content-Type: multipart/mixed; boundary=\"$m\"\r\n\r\n" . $mixed . "\r\n--$m--";
    }
    [$partHead, $body] = explode("\r\n\r\n", $content, 2);
    $headers = array_merge($headers, explode("\r\n", $partHead));

    $err = $cmd(implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.", [250]);
    $accepted = $GLOBALS['MAIL_LAST_REPLY'] ?? '';
    $write("QUIT\r\n");
    $GLOBALS['MAIL_LAST_REPLY'] = $accepted;
    fclose($fp);
    return $err === '' ? '' : 'SMTP: ' . $err;
}

/**
 * Registration mails: the details to the Trust (MAIL_TO) and a thank-you copy to the customer.
 * $lines: the registration lines (same as the WhatsApp text). $files: optional attachments (the receipt PDF).
 * Returns mail_sent / customer_mail_sent flags. Never throws: problems are logged.
 */
function send_registration_mails(array $lines, array $form, array $result, array $files = []): array
{
    if (!env_bool('MAIL_ENABLED', false)) return [];
    $out = ['receipt_pdf' => (bool) $files];
    $trust  = env('TRUST_NAME', 'Gnana Sakthi Peedam');
    $isTest = !empty($result['test']);

    $text   = str_replace('*', '', implode("\n", $lines));
    $rows   = '';
    foreach ($lines as $i => $l) {
        if ($i > 0 && preg_match('/^\*(.+)\*$/', $l, $h)) {   // a section heading, e.g. the Razorpay charges
            $rows .= '<tr><td colspan="2" style="padding:14px 12px 6px;color:#7a1b22;font-weight:bold;border-bottom:2px solid #7a1b22">'
                   . htmlspecialchars($h[1]) . '</td></tr>';
            continue;
        }
        if (strpos($l, ': ') === false) continue;
        [$k, $v] = explode(': ', $l, 2);
        $pad = strlen($k) - strlen(ltrim($k)) > 0 ? '28px' : '12px';   // indented sub-rows (CGST / SGST)
        if ($k === 'Note') { $rows .= '<tr><td colspan="2" style="padding:8px 12px;color:#666;font-size:12px">Note: ' . htmlspecialchars($v) . '</td></tr>'; continue; }
        $rows .= '<tr><td style="padding:6px 12px 6px ' . $pad . ';color:#666;border-bottom:1px solid #eee">' . htmlspecialchars(ltrim($k))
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
    $err = smtp_send($adminTo, $subject, $text, $html, $form['email'], $files);
    mail_log('admin', $adminTo, $err);
    if ($err !== '') error_log('[mail admin] ' . $err);
    $out['mail_sent'] = ($err === '');

    // 2) Confirmation + receipt PDF to the customer (when MAIL_CUSTOMER is on and they gave an e-mail)
    if (env_bool('MAIL_CUSTOMER', true) && $form['email'] !== '') {
        // The customer's copy shows only the last 4 Aadhaar digits.
        if ($form['aadhaar'] !== '') {
            $masked = 'XXXX XXXX ' . substr($form['aadhaar'], -4);
            $text = str_replace($form['aadhaar'], $masked, $text);
            $html = str_replace($form['aadhaar'], $masked, $html);
        }
        $pdfNote = $files ? "Your receipt is attached as a PDF. / உங்கள் ரசீது PDF ஆக இணைக்கப்பட்டுள்ளது.\n\n" : '';
        $cText = "வணக்கம் {$form['name']},\n\nசிவத்தொண்டில் தாங்கள் பங்களித்ததற்கு மனமார்ந்த நன்றி!\n"
               . "Thank you. Your Dhyanalingam registration with $trust has been received.\n\n" . $pdfNote
               . $text . "\n\nFor any help, reply to this mail.\n\nஓம் நமசிவாய\n- $trust";
        $cHtml = '<div style="font-family:Arial,sans-serif;max-width:560px"><p>வணக்கம் ' . htmlspecialchars($form['name']) . ',</p>'
               . '<p><b style="color:#8a1c1c">சிவத்தொண்டில் தாங்கள் பங்களித்ததற்கு மனமார்ந்த நன்றி!</b><br>'
               . 'Thank you. Your Dhyanalingam registration with <b>' . htmlspecialchars($trust) . '</b> has been received.</p>'
               . ($files ? '<p>📎 Your receipt is attached as a PDF. / உங்கள் ரசீது PDF ஆக இணைக்கப்பட்டுள்ளது.</p>' : '')
               . $html . '<p style="color:#666">For any help, reply to this mail.</p><p style="color:#8a1c1c">ஓம் நமசிவாய</p></div>';
        $cErr = smtp_send([$form['email']], ($isTest ? '[TEST] ' : '') . 'Receipt - Dhyanalingam registration - ' . $trust,
                          $cText, $cHtml, '', $files);
        mail_log('customer', [$form['email']], $cErr);
        if ($cErr !== '') error_log('[mail customer] ' . $cErr);
        $out['customer_mail_sent'] = ($cErr === '');
    }
    return $out;
}
