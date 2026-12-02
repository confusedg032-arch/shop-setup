<?php
declare(strict_types=1);

/**
 * Shared start-up for the web front controller, the installer and command-line scripts.
 * It only registers the class loader. Nothing here reads .env (see App::boot()).
 */

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    exit('This site needs PHP 8.1 or newer.');
}

define('PRIVATE_PATH', dirname(__DIR__));
define('APP_PATH', __DIR__);

// Classes in the App\ namespace live in app/src/, one class per file, folder = namespace.
spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) {
        return;
    }
    $file = APP_PATH . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

/** Find the private/ folder from a script inside public_html/<subfolder>/. */
function locate_private_path(string $scriptDir): ?string
{
    $candidates = [
        dirname($scriptDir, 2) . '/private',   // normal: private/ is next to public_html/
        dirname($scriptDir, 1) . '/private',   // fallback: private/ was put inside public_html/
    ];
    foreach ($candidates as $dir) {
        if (is_file($dir . '/app/bootstrap.php')) {
            return $dir;
        }
    }
    return null;
}
