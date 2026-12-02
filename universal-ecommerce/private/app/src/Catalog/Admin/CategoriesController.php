<?php
declare(strict_types=1);

namespace App\Catalog\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Catalog\Categories;

final class CategoriesController
{
    public static function index(array $params, array $auth): void
    {
        Http::ok(['items' => Categories::make()->tree()]);
    }

    public static function create(array $params, array $auth): void
    {
        $c = Categories::make()->create(Http::body());
        Audit::log(Audit::CATEGORY_CREATED, Support::userId($auth), 'id ' . $c['id'] . ' ' . Support::label($c['name']));
        Http::ok($c, 201);
    }

    public static function update(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'category');
        $body = Http::body();
        $c = Categories::make()->update($id, $body);
        Audit::log(Audit::CATEGORY_CHANGED, Support::userId($auth), 'id ' . $id . ' fields ' . implode(',', array_slice(array_keys($body), 0, 8)));
        Http::ok($c);
    }

    public static function delete(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'category');
        $gone = Categories::make()->delete($id);
        Audit::log(Audit::CATEGORY_DELETED, Support::userId($auth), 'id ' . $id . ' ' . Support::label($gone['name']));
        Http::ok(['deleted' => true]);
    }

    public static function reorder(array $params, array $auth): void
    {
        $body = Http::body();
        $parent = $body['parent_id'] ?? null;
        if ($parent !== null && Support::intOrNull($parent) === null) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields.', ['parent_id' => 'Send a category id or null.']);
        }
        $ids = $body['ids'] ?? null;
        if (!is_array($ids) || !array_is_list($ids)) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields.', ['ids' => 'Send a list of category ids.']);
        }
        $cats = Categories::make();
        $cats->reorder($parent === null ? null : (int) Support::intOrNull($parent), $ids);
        Audit::log(Audit::CATEGORY_CHANGED, Support::userId($auth), 'reordered ' . count($ids));
        Http::ok(['items' => $cats->tree()]);
    }
}
