<?php
declare(strict_types=1);

namespace App\Content;

use App\Core\App;
use PDO;

/**
 * What the storefront may read (no HTTP here). Drafts, deleted pages and hidden sections never come out of these functions,
 * and nothing private is returned. Product and category lists are fetched by the storefront through the catalog read service;
 * these functions only return the settings and picture addresses.
 */
final class Content
{
    /**
     * @return array{title:string,slug:string,html:string,seo_title:string,seo_description:string,show_in_footer:bool}|null null = not found
     */
    public static function page(string $slug, ?PDO $pdo = null): ?array
    {
        $pdo ??= App::db();
        if (preg_match(Pages::SLUG_RE, $slug) !== 1 || strlen($slug) > 100) {
            return null;
        }
        $st = $pdo->prepare("SELECT * FROM pages WHERE slug = ? AND status = 'published' AND deleted_at IS NULL");
        $st->execute([$slug]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $images = new ContentImages($pdo, \App\Catalog\ImageStore::make());
        $body = (string) $r['body'];
        $plain = Markup::plainText($body, 160);
        return [
            'title' => (string) $r['title'],
            'slug' => (string) $r['slug'],
            'html' => Markup::render($body, $images->resolver()),
            'seo_title' => (string) ($r['seo_title'] !== '' ? $r['seo_title'] : $r['title']),
            'seo_description' => (string) ($r['seo_description'] !== '' ? $r['seo_description'] : $plain),
            'show_in_footer' => (int) $r['show_in_footer'] === 1,
        ];
    }

    /** True when a published, not deleted page has this address. */
    public static function pageExists(string $slug, ?PDO $pdo = null): bool
    {
        try {
            return self::page($slug, $pdo) !== null;
        } catch (\PDOException) {
            return false;
        }
    }

    /**
     * The visible sections in order. Each: id, type, and "data" with the settings (text as given, picture ids replaced by
     * {src, alt, width, height}, text_block body rendered to safe HTML). A section that still holds a [NEED: ...] blank, or that no
     * longer passes its own checks, is left out.
     * @return list<array{id:int,type:string,data:array<string,mixed>}>
     */
    public static function home(?PDO $pdo = null): array
    {
        $pdo ??= App::db();
        $images = new ContentImages($pdo, \App\Catalog\ImageStore::make());
        $resolve = $images->resolver();
        $out = [];
        foreach ($pdo->query('SELECT * FROM home_sections WHERE is_visible = 1 ORDER BY sort_order, id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cfg = json_decode((string) $r['config'], true);
            $type = (string) $r['type'];
            if (!is_array($cfg) || !isset(SectionSchema::TYPES[$type]) || SectionSchema::blanksIn($cfg) !== []) {
                continue;
            }
            $data = $cfg;
            if (array_key_exists('image_id', $data)) {
                $img = is_int($data['image_id']) ? $resolve($data['image_id']) : null;
                unset($data['image_id']);
                $data['image'] = $img === null ? null : ['src' => $img['src'], 'alt' => $img['alt'], 'width' => $img['width'], 'height' => $img['height']];
            }
            if ($type === 'text_block') {
                $data['html'] = Markup::render((string) ($cfg['body'] ?? ''), $resolve);
                unset($data['body']);
            }
            $out[] = ['id' => (int) $r['id'], 'type' => $type, 'data' => $data];
        }
        return $out;
    }
}
