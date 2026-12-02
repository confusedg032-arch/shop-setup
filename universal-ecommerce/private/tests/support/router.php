<?php
declare(strict_types=1);

// Router for `php -S` used by catalog_http_test.php only. Not part of the site.
// Env: SHOP_TEST_ROOT (copy of the tree), SHOP_TEST_DB (sqlite file).
$root = (string) getenv('SHOP_TEST_ROOT');
$path = parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/uploads/')) {
    $f = $root . '/public_html' . $path;
    if (is_file($f)) {
        header('Content-Type: ' . mime_content_type($f));
        header('X-Content-Type-Options: nosniff');
        readfile($f);
        return true;
    }
    http_response_code(404);
    return true;
}
// The copied front controller (see catalog_http_test.php) already points App at the SQLite file.
$_SERVER['SCRIPT_FILENAME'] = $root . '/public_html/api/index.php';
require $root . '/public_html/api/index.php';
