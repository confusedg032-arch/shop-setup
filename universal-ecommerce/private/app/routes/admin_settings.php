<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Http\Router;
use App\Settings\Admin\SettingsController as S;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Task 07: settings. Every route needs login; unsafe methods also need the CSRF header (Guard does both).
// The group routes check the permission of the group inside the handler (it depends on the group in the path).
// The logo routes need settings.manage.
return static function (Router $r): void {
    Bridge::useRouter($r);
    $b = '/api/v1/admin';

    Guard::route('GET', "$b/config", [], [S::class, 'config']);
    Guard::route('GET', "$b/settings", [], [S::class, 'index']);
    Guard::route('GET', "$b/settings/{group:[a-z]+}", [], [S::class, 'show']);
    Guard::route('PUT', "$b/settings/{group:[a-z]+}", [], [S::class, 'update']);
    Guard::route('POST', "$b/settings/shop/logo", ['permission' => 'settings.manage'], [S::class, 'logoUpload']);
    Guard::route('DELETE', "$b/settings/shop/logo", ['permission' => 'settings.manage'], [S::class, 'logoDelete']);
};
