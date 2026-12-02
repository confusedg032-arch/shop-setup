<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Http\Router;
use App\Payments\Admin\PaymentsController as C;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Task 10. Settings for the payments group go through the settings registry (permission payments.settings), not through this file.
return static function (Router $r): void {
    Bridge::useRouter($r);
    $b = '/api/v1/admin';
    $staff = ['permission' => 'orders.manage'];
    $owner = ['permission' => 'payments.settings'];

    Guard::route('GET', "$b/orders/{id:\\d+}/payments", $staff, [C::class, 'listForOrder']);
    Guard::route('POST', "$b/orders/{id:\\d+}/payment/check", $staff, [C::class, 'check']);
    Guard::route('POST', "$b/orders/{id:\\d+}/payment/refund", $owner, [C::class, 'refund']);
    Guard::route('POST', "$b/payments/bkash/test", $owner, [C::class, 'test']);
    Guard::route('POST', "$b/payments/nagad/test", $owner, [C::class, 'nagadTest']);
};
