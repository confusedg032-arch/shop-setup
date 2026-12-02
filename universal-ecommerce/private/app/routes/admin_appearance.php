<?php
declare(strict_types=1);

use App\Appearance\Admin\AppearanceController as A;
use App\Auth\Bridge;
use App\Auth\Guard;
use App\Http\Router;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Task 12: appearance. Every route needs login and the permission appearance.manage; unsafe methods also need the CSRF header (Guard does all three).
// The look itself (pack, colours, fonts, announcement, social links, footer text) is saved through the settings routes of task 07:
// PUT /api/v1/admin/settings/appearance, which hands over to AppearanceController::saveSettings.
return static function (Router $r): void {
    Bridge::useRouter($r);
    $b = '/api/v1/admin/appearance';
    $perm = ['permission' => 'appearance.manage'];

    Guard::route('GET', $b, $perm, [A::class, 'overview']);
    Guard::route('POST', "$b/preview", $perm, [A::class, 'preview']);
    // Task 16: the 11-axis storefront look. The tab in the admin is the only place that saves it.
    Guard::route('GET', "$b/storefront", $perm, [A::class, 'storefrontShow']);
    Guard::route('POST', "$b/storefront/preview", $perm, [A::class, 'storefrontPreview']);
    Guard::route('PUT', "$b/storefront", $perm, [A::class, 'storefrontSave']);
    Guard::route('GET', "$b/menus/{location:[a-z0-9_]+}", $perm, [A::class, 'menusShow']);
    Guard::route('PUT', "$b/menus/{location:[a-z0-9_]+}", $perm, [A::class, 'menusSave']);
};
