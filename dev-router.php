<?php
// Router for PHP's built-in server (LOCAL TESTING ONLY):
//   php -S 127.0.0.1:5577 dev-router.php
// It blocks hidden files (.env, .git) and backend/lib.php, mailer.php the same way .htaccess does on Hostinger.
// Open http://127.0.0.1:5577/frontend/index2.html
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if (preg_match('#(^|/)\.#', $path) || preg_match('#/backend/(lib|mailer)\.php$#', $path)) {
    http_response_code(403);
    echo 'Forbidden';
    return true;
}
return false; // let the built-in server handle the file normally
