<?php
declare(strict_types=1);

/**
 * Test helper: runs tools/seed.php against a throwaway SQLite database.
 * The caller builds the schema; argv[1] is that database file.
 *   php private/tests/support/seed_runner.php /tmp/shop-seed.sqlite
 *
 * .env still has to exist (App::boot loads it) but no MySQL server is touched: the
 * connection is replaced before the seeder asks App::db() for one.
 */

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') === '') {
    fwrite(STDERR, "Usage: seed_runner.php <sqlite-file>\n");
    exit(2);
}

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once __DIR__ . '/TestDb.php';

App\Core\App::useForTesting(TestDb::open($argv[1]));

require dirname(__DIR__, 4) . '/tools/seed.php';
