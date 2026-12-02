<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Auth\Http;
use App\Auth\Permissions;
use App\Dashboard\Dashboard;
use App\Dashboard\Range;
use App\Http\Router;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

/**
 * Task 13: the dashboard. One read-only route, through Guard::route (login, permission dashboard.view; owner and staff both have it).
 * GET /api/v1/admin/dashboard?range=today|7d|30d   (default today)
 * No cache: every request is a fresh, bounded set of reads (see CONVENTIONS.md, "Dashboard (task 13)").
 */
return static function (Router $r): void {
    Bridge::useRouter($r);

    Guard::route('GET', '/api/v1/admin/dashboard', ['permission' => 'dashboard.view'], function (array $p, array $auth): void {
        $range = trim((string) ($_GET['range'] ?? 'today'));
        if (!in_array($range, Range::KEYS, true)) {
            Http::fail(422, 'validation_failed', 'Please fix the range.', ['range' => 'Choose today, 7d or 30d.']);
        }
        Http::ok(Dashboard::make()->build($range, Permissions::forRole((string) $auth['user']['role'])));
    });
};
