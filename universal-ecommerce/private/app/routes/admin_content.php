<?php
declare(strict_types=1);

use App\Appearance\Menus;
use App\Auth\Bridge;
use App\Auth\Guard;
use App\Content\Admin\ImagesController as Img;
use App\Content\Admin\PagesController as Pg;
use App\Content\Admin\SectionsController as Sec;
use App\Content\Content;
use App\Http\Router;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Task 14: pages and homepage sections. Every route needs login and content.manage; unsafe methods also need the CSRF header.
return static function (Router $r): void {
    Bridge::useRouter($r);
    // menus: a "page" target is fine only while a published page has that address
    Menus::setPageResolver(static fn(string $slug): bool => Content::pageExists($slug));
    $perm = ['permission' => 'content.manage'];
    $b = '/api/v1/admin/content';

    Guard::route('GET', "$b/pages", $perm, [Pg::class, 'index']);
    Guard::route('POST', "$b/pages", $perm, [Pg::class, 'create']);
    Guard::route('POST', "$b/pages/seed", $perm, [Pg::class, 'seed']);
    Guard::route('POST', "$b/preview", $perm, [Pg::class, 'preview']);
    Guard::route('GET', "$b/pages/{id:\\d+}", $perm, [Pg::class, 'show']);
    Guard::route('PATCH', "$b/pages/{id:\\d+}", $perm, [Pg::class, 'update']);
    Guard::route('DELETE', "$b/pages/{id:\\d+}", $perm, [Pg::class, 'delete']);
    Guard::route('POST', "$b/pages/{id:\\d+}/publish", $perm, [Pg::class, 'publish']);
    Guard::route('POST', "$b/pages/{id:\\d+}/unpublish", $perm, [Pg::class, 'unpublish']);

    Guard::route('GET', "$b/sections", $perm, [Sec::class, 'index']);
    Guard::route('POST', "$b/sections", $perm, [Sec::class, 'create']);
    Guard::route('POST', "$b/sections/seed", $perm, [Sec::class, 'seed']);
    Guard::route('POST', "$b/sections/reorder", $perm, [Sec::class, 'reorder']);
    Guard::route('PATCH', "$b/sections/{id:\\d+}", $perm, [Sec::class, 'update']);
    Guard::route('DELETE', "$b/sections/{id:\\d+}", $perm, [Sec::class, 'delete']);

    Guard::route('GET', "$b/images", $perm, [Img::class, 'index']);
    Guard::route('POST', "$b/images", $perm, [Img::class, 'upload']);
    Guard::route('PATCH', "$b/images/{id:\\d+}", $perm, [Img::class, 'update']);
    Guard::route('DELETE', "$b/images/{id:\\d+}", $perm, [Img::class, 'delete']);
};
