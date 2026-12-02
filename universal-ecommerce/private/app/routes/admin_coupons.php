<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Coupons\Admin\CouponsController as Cp;
use App\Coupons\Wiring;
use App\Customers\Admin\CustomersController as Cu;
use App\Http\Router;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Task 06: coupons and customers. Every route needs login; POST/PUT/PATCH/DELETE also need the CSRF header.
return static function (Router $r): void {
    Bridge::useRouter($r);
    // Plug coupons and customers into the order hooks on every API request (checkout and admin order actions both need it).
    Wiring::register();

    $c = ['permission' => 'coupons.manage'];
    $v = ['permission' => 'customers.view'];
    $b = '/api/v1/admin';
    Guard::route('GET', "$b/coupons", $c, [Cp::class, 'index']);
    Guard::route('POST', "$b/coupons", $c, [Cp::class, 'create']);
    Guard::route('GET', "$b/coupons/{id:\\d+}", $c, [Cp::class, 'show']);
    Guard::route('PATCH', "$b/coupons/{id:\\d+}", $c, [Cp::class, 'update']);
    Guard::route('DELETE', "$b/coupons/{id:\\d+}", $c, [Cp::class, 'delete']);
    Guard::route('POST', "$b/coupons/{id:\\d+}/activate", $c, [Cp::class, 'activate']);
    Guard::route('POST', "$b/coupons/{id:\\d+}/deactivate", $c, [Cp::class, 'deactivate']);
    Guard::route('GET', "$b/coupons/{id:\\d+}/redemptions", $c, [Cp::class, 'redemptions']);

    Guard::route('GET', "$b/customers", $v, [Cu::class, 'index']);
    Guard::route('GET', "$b/customers/{id:\\d+}", $v, [Cu::class, 'show']);
};
