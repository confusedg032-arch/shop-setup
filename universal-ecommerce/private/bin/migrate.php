<?php
declare(strict_types=1);

/** Command line: php private/bin/migrate.php   (applies pending migrations, safe to run again) */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\ConfigException;
use App\Core\MigrationException;

try {
    App::boot();
    $done = App::migrator()->run();
    echo $done ? "Applied:\n  " . implode("\n  ", $done) . "\n" : "Nothing to do. Database is up to date.\n";
    exit(0);
} catch (ConfigException | MigrationException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Could not run migrations: ' . $e->getMessage() . "\n");
    exit(1);
}
