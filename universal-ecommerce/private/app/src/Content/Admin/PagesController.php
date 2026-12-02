<?php
declare(strict_types=1);

namespace App\Content\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Catalog\Admin\Support;
use App\Content\Pages;

/** Pages: every route needs login and content.manage (set in routes/admin_content.php). */
final class PagesController
{
    public static function index(array $params, array $auth): void
    {
        $q = ['status' => $_GET['status'] ?? '', 'search' => $_GET['search'] ?? ''];
        Http::ok(Pages::make()->list($q));
    }

    public static function show(array $params, array $auth): void
    {
        Http::ok(Pages::make()->get(Support::id($params, 'id', 'page')));
    }

    public static function create(array $params, array $auth): void
    {
        $page = Pages::make()->create(Http::body());
        Audit::log(Audit::CONTENT_PAGE_CHANGED, Support::userId($auth), 'id ' . $page['id'] . ' created ' . $page['slug']);
        Http::ok($page, 201);
    }

    public static function update(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'page');
        $body = Http::body();
        $page = Pages::make()->update($id, $body);
        Audit::log(Audit::CONTENT_PAGE_CHANGED, Support::userId($auth), 'id ' . $id . ' fields ' . implode(',', array_slice(array_keys($body), 0, 8)));
        Http::ok($page);
    }

    public static function delete(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'page');
        $gone = Pages::make()->delete($id);
        Audit::log(Audit::CONTENT_PAGE_CHANGED, Support::userId($auth), 'id ' . $id . ' deleted ' . Support::label((string) $gone['slug']));
        Http::ok(['deleted' => true]);
    }

    /** Body: { "confirm_blanks": true } to publish a page that still has [NEED: ...] blanks. */
    public static function publish(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'page');
        $body = Http::body();
        $page = Pages::make()->setStatus($id, 'published', ($body['confirm_blanks'] ?? false) === true);
        Audit::log(Audit::CONTENT_PAGE_CHANGED, Support::userId($auth), 'id ' . $id . ' published');
        Http::ok($page);
    }

    public static function unpublish(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'page');
        $page = Pages::make()->setStatus($id, 'draft');
        Audit::log(Audit::CONTENT_PAGE_CHANGED, Support::userId($auth), 'id ' . $id . ' unpublished');
        Http::ok($page);
    }

    public static function seed(array $params, array $auth): void
    {
        $res = Pages::make()->seedStarters();
        Audit::log(Audit::CONTENT_PAGE_CHANGED, Support::userId($auth), 'starter pages created ' . count($res['created']));
        Http::ok($res, 201);
    }

    /** Body: { "body": "..." }. Renders without saving. */
    public static function preview(array $params, array $auth): void
    {
        $b = Http::body();
        Http::ok(Pages::make()->preview($b['body'] ?? null));
    }
}
