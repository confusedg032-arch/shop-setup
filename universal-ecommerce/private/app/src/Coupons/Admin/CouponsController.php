<?php
declare(strict_types=1);

namespace App\Coupons\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Coupons\Coupons;
use App\Core\App;

/** Admin coupon endpoints. Services throw ApiException (the front controller turns it into the standard error). */
final class CouponsController
{
    private static function svc(): Coupons
    {
        return new Coupons(App::db());
    }

    private static function id(array $p): int
    {
        $raw = (string) ($p['id'] ?? '');
        if (!ctype_digit($raw) || $raw === '0' || strlen($raw) > 18) {
            Http::fail(404, 'not_found', 'That coupon does not exist.');
        }
        return (int) $raw;
    }

    private static function uid(array $auth): int
    {
        return (int) $auth['user']['id'];
    }

    public static function index(array $p, array $auth): void
    {
        [$page, $per] = Http::paging();
        $f = [];
        foreach (['search', 'status'] as $k) {
            if (isset($_GET[$k]) && is_string($_GET[$k]) && $_GET[$k] !== '') {
                $f[$k] = $_GET[$k];
            }
        }
        if (!isset($f['search']) && isset($_GET['q']) && is_string($_GET['q']) && $_GET['q'] !== '') {
            $f['search'] = $_GET['q']; // the admin table sends its search box as q
        }
        Http::ok(self::svc()->list($f, $page, $per));
    }

    public static function show(array $p, array $auth): void
    {
        Http::ok(self::svc()->get(self::id($p)) ?? Http::fail(404, 'not_found', 'That coupon does not exist.'));
    }

    public static function create(array $p, array $auth): void
    {
        $c = self::svc()->create(Http::body());
        Audit::log(Audit::COUPON_CREATED, self::uid($auth), 'id ' . $c['id'] . ' ' . $c['code']);
        Http::ok($c, 201);
    }

    public static function update(array $p, array $auth): void
    {
        $id = self::id($p);
        $body = Http::body();
        $c = self::svc()->update($id, $body);
        Audit::log(Audit::COUPON_CHANGED, self::uid($auth), 'id ' . $id . ' fields ' . implode(',', array_slice(array_keys($body), 0, 10)));
        Http::ok($c);
    }

    public static function activate(array $p, array $auth): void
    {
        self::toggle($p, $auth, true);
    }

    public static function deactivate(array $p, array $auth): void
    {
        self::toggle($p, $auth, false);
    }

    private static function toggle(array $p, array $auth, bool $on): void
    {
        $id = self::id($p);
        $c = self::svc()->setActive($id, $on);
        Audit::log($on ? Audit::COUPON_ACTIVATED : Audit::COUPON_DEACTIVATED, self::uid($auth), 'id ' . $id . ' ' . $c['code']);
        Http::ok($c);
    }

    public static function delete(array $p, array $auth): void
    {
        $id = self::id($p);
        $code = self::svc()->delete($id);
        Audit::log(Audit::COUPON_DELETED, self::uid($auth), 'id ' . $id . ' ' . $code);
        Http::ok(['deleted' => true]);
    }

    public static function redemptions(array $p, array $auth): void
    {
        [$page, $per] = Http::paging();
        Http::ok(self::svc()->redemptions(self::id($p), $page, $per) ?? Http::fail(404, 'not_found', 'That coupon does not exist.'));
    }
}
