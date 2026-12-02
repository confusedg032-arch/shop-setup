<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Http\Router;
use App\Messages\Admin\MessagesController as C;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Foundation F4. The messages themselves are saved through PUT /admin/settings/messages; this route only
// shows each one as the customer would get it.
return static function (Router $r): void {
    Bridge::useRouter($r);
    $b = '/api/v1/admin';

    Guard::route('GET', "$b/message-templates", ['permission' => 'settings.manage'], [C::class, 'index']);
};
