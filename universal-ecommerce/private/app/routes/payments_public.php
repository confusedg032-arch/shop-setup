<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Http\Router;
use App\Payments\PublicController as P;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Task 10: the customer-facing payment routes. Public on purpose (the customer's browser and bKash call them, not a signed-in admin).
// The callback needs no CSRF token because bKash sends the browser there; it is safe because it re-checks everything with bKash.
return static function (Router $r): void {
    Bridge::useRouter($r);
    Guard::route('GET', '/api/v1/payments/methods', ['public' => true], [P::class, 'methods']);
    Guard::route('POST', '/api/v1/payments/bkash/start', ['public' => true, 'csrf' => false], [P::class, 'start']);
    Guard::route('GET', '/api/v1/payments/bkash/callback', ['public' => true, 'csrf' => false], [P::class, 'callback']);
    Guard::route('POST', '/api/v1/payments/nagad/start', ['public' => true, 'csrf' => false], [P::class, 'nagadStart']);
    Guard::route('GET', '/api/v1/payments/nagad/callback', ['public' => true, 'csrf' => false], [P::class, 'nagadCallback']);
};
