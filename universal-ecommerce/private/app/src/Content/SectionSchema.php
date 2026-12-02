<?php
declare(strict_types=1);

namespace App\Content;

use App\Appearance\Address;

/**
 * Homepage section types and the checks for each one. Pure: no database. The callers pass two lookups:
 *   $categories(int[] $ids): array<int,true>   the category ids that exist
 *   $images(int[] $ids): array<int,true>       the content image ids that exist
 * Unknown keys, wrong lengths, bad links, icons outside the list and ids that do not exist are errors.
 * Errors are keyed like "config.headline" or "config.items.1.text".
 */
final class SectionSchema
{
    public const MAX_SECTIONS = 12;
    public const MAX_CONFIG_BYTES = 16384;
    public const ICONS = ['truck', 'shield', 'refresh', 'phone', 'wallet', 'clock'];
    public const SOURCES = ['featured', 'newest', 'category'];
    public const TYPES = [
        'hero' => ['label' => 'Hero banner', 'help' => 'The big banner at the top: a headline, one sentence, a button and an optional picture.'],
        'featured_products' => ['label' => 'Featured products', 'help' => 'A row of products: the ones you marked as featured, the newest, or one category.'],
        'category_grid' => ['label' => 'Category grid', 'help' => 'Pick 2 to 8 categories to show as picture tiles.'],
        'promo_banner' => ['label' => 'Promo banner', 'help' => 'A strip with one short message and a link, for a sale or an announcement.'],
        'text_block' => ['label' => 'Text block', 'help' => 'A title and a short text you write yourself, for example a few words about your shop.'],
        'trust_row' => ['label' => 'Trust row', 'help' => 'Up to 4 short points with an icon (delivery, payment, returns...). You write every point.'],
    ];

    /** @return array{0:array<string,mixed>,1:array<string,string>} clean config, errors (the clean config is [] when there are errors) */
    public static function check(string $type, mixed $cfg, callable $categories, callable $images): array
    {
        if (!isset(self::TYPES[$type])) {
            return [[], ['type' => 'Choose one of the six section types.']];
        }
        if (!is_array($cfg) || ($cfg !== [] && array_is_list($cfg))) {
            return [[], ['config' => 'Send the section settings as an object.']];
        }
        $e = [];
        $clean = match ($type) {
            'hero' => self::hero($cfg, $images, $e),
            'featured_products' => self::featured($cfg, $categories, $e),
            'category_grid' => self::grid($cfg, $categories, $e),
            'promo_banner' => self::promo($cfg, $images, $e),
            'text_block' => self::text($cfg, $images, $e),
            'trust_row' => self::trust($cfg, $e),
        };
        if (!$e && strlen((string) json_encode($clean, JSON_UNESCAPED_UNICODE)) > self::MAX_CONFIG_BYTES) {
            $e['config'] = 'This section holds too much text (the limit is 16 KB).';
        }
        return [$e ? [] : $clean, $e];
    }

    /** @return int[] content image ids a saved config uses */
    public static function imageIdsIn(string $type, array $cfg): array
    {
        if ($type === 'hero' || $type === 'promo_banner') {
            return isset($cfg['image_id']) && is_int($cfg['image_id']) ? [$cfg['image_id']] : [];
        }
        if ($type === 'text_block') {
            return Markup::imageIds((string) ($cfg['body'] ?? ''));
        }
        return [];
    }

    /** @return string[] every [NEED: ...] blank in the config's text */
    public static function blanksIn(array $cfg): array
    {
        $found = [];
        array_walk_recursive($cfg, function ($v) use (&$found): void {
            if (is_string($v) && $v !== '') {
                foreach (Markup::blanks($v) as $b) {
                    $found[$b] = true;
                }
            }
        });
        return array_keys($found);
    }

    // ---- types ---------------------------------------------------------------------------------------------------

    private static function hero(array $c, callable $images, array &$e): array
    {
        self::only($c, ['headline', 'subtitle', 'button_label', 'button_link', 'image_id'], 'config', $e);
        $out = [
            'headline' => self::line($c, 'headline', 60, true, 'config.headline', 'The headline', $e),
            'subtitle' => self::line($c, 'subtitle', 120, false, 'config.subtitle', 'The sentence', $e),
            'button_label' => self::line($c, 'button_label', 30, false, 'config.button_label', 'The button label', $e),
            'button_link' => self::link($c, 'button_link', false, 'config.button_link', $e),
            'image_id' => self::image($c, 'image_id', 'config.image_id', $images, $e),
        ];
        if ($out['button_label'] !== '' && $out['button_link'] === '' && !isset($e['config.button_link'])) {
            $e['config.button_link'] = 'Add the link the button opens, or clear the button label.';
        }
        if ($out['button_label'] === '' && $out['button_link'] !== '') {
            $e['config.button_label'] = 'Write the button label, or clear the link.';
        }
        return $out;
    }

    private static function featured(array $c, callable $categories, array &$e): array
    {
        self::only($c, ['title', 'source', 'category_id', 'count'], 'config', $e);
        $source = $c['source'] ?? null;
        if (!is_string($source) || !in_array($source, self::SOURCES, true)) {
            $e['config.source'] = 'Choose featured, newest or one category.';
            $source = 'featured';
        }
        $cat = null;
        $raw = $c['category_id'] ?? null;
        if ($source === 'category') {
            $id = self::id($raw);
            if ($id === null) {
                $e['config.category_id'] = 'Choose a category.';
            } elseif (!isset($categories([$id])[$id])) {
                $e['config.category_id'] = 'That category does not exist.';
            } else {
                $cat = $id;
            }
        } elseif ($raw !== null && $raw !== '') {
            $e['config.category_id'] = 'A category is only used when the source is "one category".';
        }
        $n = self::id($c['count'] ?? null);
        if ($n === null || $n < 4 || $n > 12) {
            $e['config.count'] = 'Choose how many products to show: 4 to 12.';
            $n = 4;
        }
        return [
            'title' => self::line($c, 'title', 60, true, 'config.title', 'The title', $e),
            'source' => $source,
            'category_id' => $cat,
            'count' => $n,
        ];
    }

    private static function grid(array $c, callable $categories, array &$e): array
    {
        self::only($c, ['title', 'category_ids'], 'config', $e);
        $ids = [];
        $raw = $c['category_ids'] ?? null;
        if (!is_array($raw) || !array_is_list($raw)) {
            $e['config.category_ids'] = 'Choose 2 to 8 categories.';
        } else {
            foreach ($raw as $i => $v) {
                $id = self::id($v);
                if ($id === null) {
                    $e["config.category_ids.$i"] = 'Choose a category.';
                } elseif (in_array($id, $ids, true)) {
                    $e["config.category_ids.$i"] = 'This category is chosen twice.';
                } else {
                    $ids[] = $id;
                }
            }
            if (!isset($e['config.category_ids']) && (count($raw) < 2 || count($raw) > 8)) {
                $e['config.category_ids'] = 'Choose 2 to 8 categories.';
            }
            $have = $ids ? $categories($ids) : [];
            foreach ($raw as $i => $v) {
                $id = self::id($v);
                if ($id !== null && !isset($have[$id]) && !isset($e["config.category_ids.$i"])) {
                    $e["config.category_ids.$i"] = 'That category does not exist.';
                }
            }
        }
        return ['title' => self::line($c, 'title', 60, false, 'config.title', 'The title', $e), 'category_ids' => $ids];
    }

    private static function promo(array $c, callable $images, array &$e): array
    {
        self::only($c, ['text', 'link', 'image_id'], 'config', $e);
        return [
            'text' => self::line($c, 'text', 120, true, 'config.text', 'The message', $e),
            'link' => self::link($c, 'link', true, 'config.link', $e),
            'image_id' => self::image($c, 'image_id', 'config.image_id', $images, $e),
        ];
    }

    private static function text(array $c, callable $images, array &$e): array
    {
        self::only($c, ['title', 'body'], 'config', $e);
        $body = $c['body'] ?? null;
        $clean = '';
        if (!is_string($body) || trim($body) === '') {
            $e['config.body'] = 'Write the text.';
        } else {
            $clean = trim(str_replace(["\r\n", "\r"], "\n", $body));
            if (mb_strlen($clean) > 1000) {
                $e['config.body'] = 'The text can be at most 1,000 characters (now ' . mb_strlen($clean) . ').';
            } elseif (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $clean) === 1) {
                $e['config.body'] = 'The text contains characters that are not allowed.';
            } else {
                $ids = Markup::imageIds($clean);
                $have = $ids ? $images($ids) : [];
                foreach ($ids as $id) {
                    if (!isset($have[$id])) {
                        $e['config.body'] = 'The picture number ' . $id . ' does not exist.';
                        break;
                    }
                }
            }
        }
        return ['title' => self::line($c, 'title', 80, false, 'config.title', 'The title', $e), 'body' => $clean];
    }

    private static function trust(array $c, array &$e): array
    {
        self::only($c, ['items'], 'config', $e);
        $items = $c['items'] ?? null;
        $out = [];
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 4) {
            $e['config.items'] = 'Add 1 to 4 points.';
            return ['items' => []];
        }
        foreach ($items as $i => $it) {
            if (!is_array($it) || array_is_list($it)) {
                $e["config.items.$i"] = 'This point is not valid.';
                continue;
            }
            self::only($it, ['icon', 'text'], "config.items.$i", $e);
            $icon = $it['icon'] ?? null;
            if (!is_string($icon) || !in_array($icon, self::ICONS, true)) {
                $e["config.items.$i.icon"] = 'Choose an icon from the list.';
                $icon = '';
            }
            $out[] = ['icon' => $icon, 'text' => self::line($it, 'text', 60, true, "config.items.$i.text", 'The text', $e)];
        }
        return ['items' => $out];
    }

    // ---- fields --------------------------------------------------------------------------------------------------

    private static function only(array $c, array $allowed, string $path, array &$e): void
    {
        foreach (array_keys($c) as $k) {
            if (!in_array($k, $allowed, true)) {
                $e[$path . '.' . (is_string($k) ? $k : (string) $k)] = 'This setting is not recognised.';
            }
        }
    }

    /** One line of plain text. '' when absent and not required. */
    private static function line(array $c, string $key, int $max, bool $required, string $path, string $label, array &$e): string
    {
        $v = $c[$key] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $e[$path] = "$label is required.";
            }
            return '';
        }
        if (!is_string($v)) {
            $e[$path] = "$label must be text.";
            return '';
        }
        $v = trim($v);
        if (preg_match('/[\x00-\x1F\x7F<>]/', $v) === 1) {
            $e[$path] = "$label must be plain text on one line (no < or > characters).";
            return '';
        }
        if ($v === '' && $required) {
            $e[$path] = "$label is required.";
            return '';
        }
        if (mb_strlen($v) > $max) {
            $e[$path] = "$label can be at most $max characters (now " . mb_strlen($v) . ').';
            return '';
        }
        return $v;
    }

    private static function link(array $c, string $key, bool $required, string $path, array &$e): string
    {
        $v = $c[$key] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $e[$path] = 'Enter a link.';
            }
            return '';
        }
        $msg = Address::check(is_string($v) ? trim($v) : $v);
        if ($msg !== null) {
            $e[$path] = $msg;
            return '';
        }
        return trim((string) $v);
    }

    private static function image(array $c, string $key, string $path, callable $images, array &$e): ?int
    {
        $v = $c[$key] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        $id = self::id($v);
        if ($id === null) {
            $e[$path] = 'Choose a picture from the list.';
            return null;
        }
        if (!isset($images([$id])[$id])) {
            $e[$path] = 'That picture does not exist.';
            return null;
        }
        return $id;
    }

    /** A positive whole number from an int or a digit string. */
    private static function id(mixed $v): ?int
    {
        if (is_string($v) && preg_match('/^[1-9][0-9]{0,17}$/D', $v) === 1) {
            return (int) $v;
        }
        return is_int($v) && $v > 0 ? $v : null;
    }
}
