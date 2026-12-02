<?php
declare(strict_types=1);
// Router script for PHP's built-in server, used only by orders_live_test.php.
// Runs the real front controller (Kernel, routes, Guard, sessions) against a SQLite file instead of MySQL.
require dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Auth/bootstrap.php';
$pdo = new PDO('sqlite:' . getenv('LIVE_DB'), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('PRAGMA busy_timeout = 10000');
\App\Core\App::useForTesting($pdo);
\App\Auth\Http::headers();
\App\Http\Kernel::handle();
