<?php
declare(strict_types=1);

/**
 * Router for PHP's built-in server, emulating public_html/.htaccess for local use:
 *  - /install/  -> installer
 *  - /api/      -> API front controller
 *  - /admin/    -> built React files, SPA fallback to admin/index.html
 *  - everything else -> storefront front controller, real files served as-is
 * Start with: php -S 0.0.0.0:3001 -t universal-ecommerce/public_html tools/router.php
 */

$docroot = __DIR__ . '/../universal-ecommerce/public_html';
$path = rawurldecode((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH));

// private/ must never be reachable.
if (preg_match('~^/(private|\.git)(/|$)~', $path)) {
    http_response_code(404);
    echo 'Not found';
    return true;
}

// Admin: real files, otherwise the SPA entry point.
if (preg_match('~^/admin(/|$)~', $path)) {
    $file = $docroot . $path;
    if (is_file($file) && basename($file) !== 'index.html') {
        return false;
    }
    header('Content-Type: text/html; charset=utf-8');
    readfile($docroot . '/admin/index.html');
    return true;
}

if (preg_match('~^/install(/|$)~', $path)) {
    require $docroot . '/install/index.php';
    return true;
}

if (preg_match('~^/api(/|$)~', $path)) {
    require $docroot . '/api/index.php';
    return true;
}

// Existing asset/upload file: let the built-in server serve it.
if ($path !== '/' && is_file($docroot . $path)) {
    return false;
}

require $docroot . '/index.php';
return true;
