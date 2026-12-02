<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Http\Router;
use App\Providers\Admin\ProvidersController as C;
use App\Providers\Wiring;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Foundation F3. The front controller loads this file on every API request, so the providers are
// registered for any request that might need to book a parcel or send a text.
return static function (Router $r): void {
    Bridge::useRouter($r);
    Wiring::register();
    $b = '/api/v1/admin';
    $owner = ['permission' => 'settings.manage'];

    Guard::route('GET', "$b/providers", $owner, [C::class, 'index']);
    Guard::route('POST', "$b/providers/{kind:[a-z]+}/test", $owner, [C::class, 'test']);
};
