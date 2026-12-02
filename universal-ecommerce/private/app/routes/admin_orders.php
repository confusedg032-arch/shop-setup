<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Auth\Http;
use App\Http\Router;
use App\Orders\CsvExport;
use App\Orders\OrderActions;
use App\Orders\OrderException;
use App\Orders\OrderRepository;
use App\Orders\OrderSettings;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

/** Task 05: admin order API. Every route goes through Guard::route (login, CSRF on writes, permission orders.manage). */
return static function (Router $r): void {
    Bridge::useRouter($r);
    $perm = ['permission' => 'orders.manage'];

    // Runs $fn, sends its result in the standard envelope, turns OrderException into the standard error.
    $run = static function (callable $fn, int $status = 200): void {
        try {
            $data = $fn();
        } catch (OrderException $e) {
            Http::fail($e->status, $e->errorCode, $e->getMessage(), $e->fields ?: null);
        }
        Http::ok($data, $status);
    };
    $id = static fn(array $p): int => (int) ($p['id'] ?? 0);

    Guard::route('GET', '/api/v1/admin/orders', $perm, function (array $p, array $auth) use ($run): void {
        \App\Notifications\Runner::opportunistic(); // task 08: run due notification retries after this response (at most once a minute)
        $run(function (): array {
            [$page, $per] = Http::paging();
            return OrderActions::default()->repo()->list(OrderRepository::filters($_GET), $page, $per);
        });
    });

    // CSV of the current filters. Streamed in chunks, not built in memory.
    Guard::route('GET', '/api/v1/admin/orders/export', $perm, function (array $p, array $auth): void {
        try {
            $filters = OrderRepository::filters($_GET);
        } catch (OrderException $e) {
            Http::fail($e->status, $e->errorCode, $e->getMessage(), $e->fields ?: null);
        }
        $export = new CsvExport(\App\Core\App::db());
        $total = $export->count($filters);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . CsvExport::filename() . '"');
        header('Cache-Control: no-store');
        header('X-Export-Rows: ' . $total);
        $out = fopen('php://output', 'wb');
        $export->stream($filters, static function (string $chunk) use ($out): void {
            fwrite($out, $chunk);
        });
        fclose($out);
        exit; // the body is already sent; nothing may follow it
    });

    Guard::route('GET', '/api/v1/admin/orders/{id:\d+}', $perm, function (array $p, array $auth) use ($run, $id): void {
        $run(fn() => OrderActions::default()->repo()->view($id($p)) ?? throw new OrderException(404, 'not_found', 'Order not found.'));
    });

    Guard::route('GET', '/api/v1/admin/orders/{id:\d+}/slip', $perm, function (array $p, array $auth) use ($run, $id): void {
        $run(fn() => OrderActions::default()->repo()->slip($id($p), (new OrderSettings())->shopName())
            ?? throw new OrderException(404, 'not_found', 'Order not found.'));
    });

    Guard::route('POST', '/api/v1/admin/orders/{id:\d+}/status', $perm, function (array $p, array $auth) use ($run, $id): void {
        $b = Http::body();
        $run(fn() => OrderActions::default()->changeStatus(
            $id($p), Http::str($b, 'status'), Http::str($b, 'note') ?: null, ($b['confirm_paid'] ?? false) === true, (int) $auth['user']['id']
        ));
    });

    Guard::route('POST', '/api/v1/admin/orders/{id:\d+}/payment', $perm, function (array $p, array $auth) use ($run, $id): void {
        $b = Http::body();
        $run(fn() => OrderActions::default()->updatePayment(
            $id($p), Http::str($b, 'payment_status'), Http::str($b, 'reference') ?: null, Http::str($b, 'note') ?: null, (int) $auth['user']['id']
        ));
    });

    Guard::route('POST', '/api/v1/admin/orders/{id:\d+}/note', $perm, function (array $p, array $auth) use ($run, $id): void {
        $b = Http::body();
        $run(fn() => OrderActions::default()->setNote($id($p), Http::str($b, 'note') ?: null, (int) $auth['user']['id']));
    });

    // Customer and address text only, before the order ships. Money, items and status cannot be sent here.
    Guard::route('PATCH', '/api/v1/admin/orders/{id:\d+}', $perm, function (array $p, array $auth) use ($run, $id): void {
        $b = Http::body();
        $run(fn() => OrderActions::default()->editDetails($id($p), $b, (int) $auth['user']['id']));
    });
};
