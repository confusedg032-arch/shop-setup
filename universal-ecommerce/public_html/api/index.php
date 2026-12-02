<?php
declare(strict_types=1);

// Front controller: every /api/v1/* request arrives here (see .htaccess).
$private = null;
foreach ([dirname(__DIR__, 2) . '/private', dirname(__DIR__) . '/private'] as $dir) {
    if (is_file($dir . '/app/bootstrap.php')) {
        $private = $dir;
        break;
    }
}
if ($private === null) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo '{"ok":false,"error":{"code":"not_configured","message":"The private folder was not found. Check the upload."}}';
    exit;
}
require $private . '/app/bootstrap.php';
// Security headers (no framing, noindex, no-store) on every API answer, including 404, 405 and health.
require_once $private . '/app/Auth/bootstrap.php';
\App\Auth\Http::headers();
\App\Http\Kernel::handle();
