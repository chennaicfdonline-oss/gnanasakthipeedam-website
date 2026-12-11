<?php
// Router for PHP's built-in server (LOCAL TESTING ONLY):
//   php -S 127.0.0.1:5577 dev-router.php
// It blocks hidden files (.env, .git) and backend/lib.php, mailer.php the same way .htaccess does on Hostinger.
// Open http://127.0.0.1:5577/  (same page as /frontend/index2.html)
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if (preg_match('#(^|/)\.#', $path) || preg_match('#/backend/(lib|mailer)\.php$#', $path)) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}
// Same as the rewrite rules in .htaccess: "/" shows frontend/index2.html, /assets/... comes from frontend/assets/
if ($path === '/') {
    readfile(__DIR__ . '/frontend/index2.html');
    return true;
}
if (str_starts_with($path, '/assets/')) {
    $f = realpath(__DIR__ . '/frontend' . $path);
    $base = realpath(__DIR__ . '/frontend/assets');
    if ($f && str_starts_with($f, $base . DIRECTORY_SEPARATOR) && is_file($f)) {
        $types = ['webp' => 'image/webp', 'mp3' => 'audio/mpeg', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'svg' => 'image/svg+xml'];
        header('Content-Type: ' . ($types[strtolower(pathinfo($f, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
        readfile($f);
        return true;
    }
}
return false; // let the built-in server handle the file normally
