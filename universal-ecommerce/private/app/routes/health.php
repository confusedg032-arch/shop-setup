<?php
declare(strict_types=1);

use App\Core\App;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;

/** Route files return a function that receives the router. See CONVENTIONS.md. */
return static function (Router $r): void {
    // Public. Safe to expose: no secrets, no server software versions.
    $r->get('/health', static function (Request $req): Response {
        $dbOk = false;
        $latest = null;
        try {
            $latest = App::migrator()->latestNumber();
            $dbOk = true;
        } catch (\Throwable $e) {
            \App\Core\Logger::warning('Health check: database not reachable', ['error' => $e->getMessage()]);
        }
        $data = ['status' => $dbOk ? 'ok' : 'degraded', 'database' => $dbOk, 'latest_migration' => $latest];
        return Response::ok($data, $dbOk ? 200 : 503);
    });
};
