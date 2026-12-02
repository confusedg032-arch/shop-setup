<?php
declare(strict_types=1);

/**
 * Command line, for a real cron job: sends every notification that is due (retries) and exits.
 *   php /home/YOURUSER/private/bin/notify-run.php
 * Cron example, every 10 minutes (cPanel / hPanel > Cron Jobs):
 *   0,10,20,30,40,50 * * * * /usr/bin/php /home/YOURUSER/private/bin/notify-run.php >/dev/null 2>&1
 * Safe to run at the same time as the website: a lock and a per-message claim stop double sends.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\App;
use App\Core\ConfigException;
use App\Notifications\Runner;

try {
    App::boot();
    $n = Runner::service()->runDue(50);
    echo "Notifications attempted: $n\n";
    exit(0);
} catch (ConfigException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Notification run failed: ' . get_class($e) . "\n");
    exit(1);
}
