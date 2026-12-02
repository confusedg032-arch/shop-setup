<?php
declare(strict_types=1);

namespace App\Customers\Admin;

use App\Auth\Http;
use App\Core\App;
use App\Customers\Customers;

/** View-only customer endpoints (permission customers.view). */
final class CustomersController
{
    public static function index(array $p, array $auth): void
    {
        [$page, $per] = Http::paging();
        $f = [];
        foreach (['search', 'sort'] as $k) {
            if (isset($_GET[$k]) && is_string($_GET[$k]) && $_GET[$k] !== '') {
                $f[$k] = $_GET[$k];
            }
        }
        if (!isset($f['search']) && isset($_GET['q']) && is_string($_GET['q']) && $_GET['q'] !== '') {
            $f['search'] = $_GET['q']; // the admin table sends its search box as q
        }
        Http::ok(Customers::list(App::db(), $f, $page, $per));
    }

    public static function show(array $p, array $auth): void
    {
        $raw = (string) ($p['id'] ?? '');
        if (!ctype_digit($raw) || $raw === '0' || strlen($raw) > 18) {
            Http::fail(404, 'not_found', 'That customer does not exist.');
        }
        [$page, $per] = Http::paging();
        Http::ok(Customers::detail(App::db(), (int) $raw, $page, $per) ?? Http::fail(404, 'not_found', 'That customer does not exist.'));
    }
}
