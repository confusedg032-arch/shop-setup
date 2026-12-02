<?php
declare(strict_types=1);

// Storefront front controller: every public page arrives here (see .htaccess).
// /api/, /admin/, /assets/, /uploads/ and /install/ are separate and are never handled by this file.
$private = null;
foreach ([dirname(__DIR__) . '/private', __DIR__ . '/private'] as $dir) {
    if (is_file($dir . '/app/bootstrap.php')) {
        $private = $dir;
        break;
    }
}
if ($private === null) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Not configured</title></head>'
        . '<body style="font:16px/1.6 system-ui,sans-serif;padding:40px"><h1>The shop is not set up yet</h1>'
        . '<p>The private folder was not found. Check the upload, or run the installer at /install/.</p></body></html>';
    exit;
}
require $private . '/app/bootstrap.php';
\App\Storefront\Web::handle();
