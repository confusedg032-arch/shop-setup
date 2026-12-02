<?php
declare(strict_types=1);

namespace App\Content\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Catalog\Admin\Support;
use App\Content\HomeSections;
use App\Content\SectionSchema;

final class SectionsController
{
    public static function index(array $params, array $auth): void
    {
        $types = [];
        foreach (SectionSchema::TYPES as $key => $t) {
            $types[] = ['type' => $key, 'label' => $t['label'], 'help' => $t['help']];
        }
        Http::ok(['items' => HomeSections::make()->list(), 'types' => $types, 'max' => SectionSchema::MAX_SECTIONS, 'icons' => SectionSchema::ICONS]);
    }

    public static function create(array $params, array $auth): void
    {
        $s = HomeSections::make()->create(Http::body());
        Audit::log(Audit::CONTENT_SECTION_CHANGED, Support::userId($auth), 'id ' . $s['id'] . ' added ' . $s['type']);
        Http::ok($s, 201);
    }

    public static function update(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'section');
        $body = Http::body();
        $s = HomeSections::make()->update($id, $body);
        Audit::log(Audit::CONTENT_SECTION_CHANGED, Support::userId($auth), 'id ' . $id . ' ' . $s['type'] . ' fields ' . implode(',', array_slice(array_keys($body), 0, 4)));
        Http::ok($s);
    }

    public static function delete(array $params, array $auth): void
    {
        $id = Support::id($params, 'id', 'section');
        $gone = HomeSections::make()->delete($id);
        Audit::log(Audit::CONTENT_SECTION_CHANGED, Support::userId($auth), 'id ' . $id . ' deleted ' . $gone['type']);
        Http::ok(['deleted' => true]);
    }

    public static function reorder(array $params, array $auth): void
    {
        $body = Http::body();
        $items = HomeSections::make()->reorder($body['ids'] ?? null);
        Audit::log(Audit::CONTENT_SECTION_CHANGED, Support::userId($auth), 'reordered ' . count($items));
        Http::ok(['items' => $items]);
    }

    /** Adds the starter hero, featured products and category grid (all hidden) to an empty homepage. */
    public static function seed(array $params, array $auth): void
    {
        $items = HomeSections::make()->seedStarter();
        Audit::log(Audit::CONTENT_SECTION_CHANGED, Support::userId($auth), 'starter sections added');
        Http::ok(['items' => $items], 201);
    }
}
