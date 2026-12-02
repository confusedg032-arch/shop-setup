<?php
declare(strict_types=1);

namespace App\Appearance;

/**
 * Checks a whole menu location sent from the admin. Pure (no database). Items are a list; the header may give an item a "children" list
 * (one level only). Errors are keyed like "items.2.label" or "items.0.children.1.target".
 */
final class MenuValidator
{
    public const LOCATIONS = ['header' => 'Header', 'footer_1' => 'Footer column 1', 'footer_2' => 'Footer column 2'];
    public const TYPES = ['home' => 'Home page', 'category' => 'Category', 'page' => 'Page', 'link' => 'Link'];
    public const MAX_TOP = 12;
    public const MAX_CHILDREN = 12;

    /** @return array{0:array<int,array>,1:array<string,string>} clean items (with "children"), errors */
    public static function check(mixed $location, mixed $items): array
    {
        if (!is_string($location) || !isset(self::LOCATIONS[$location])) {
            return [[], ['location' => 'Choose header, footer_1 or footer_2.']];
        }
        if (!is_array($items) || ($items !== [] && !array_is_list($items))) {
            return [[], ['items' => 'Send the menu items as a list.']];
        }
        if (count($items) > self::MAX_TOP) {
            return [[], ['items' => 'A menu can have at most ' . self::MAX_TOP . ' items at the top level. Remove ' . (count($items) - self::MAX_TOP) . ' to save.']];
        }
        $errors = [];
        $clean = [];
        foreach ($items as $i => $it) {
            $c = self::item($it, "items.$i", $location === 'header', $errors);
            if ($c !== null) {
                $clean[] = $c;
            }
        }
        return [$errors ? [] : $clean, $errors];
    }

    private static function item(mixed $it, string $path, bool $allowChildren, array &$errors): ?array
    {
        if (!is_array($it) || array_is_list($it)) {
            $errors[$path] = 'This item is not valid.';
            return null;
        }
        $before = count($errors);
        $label = self::label($it['label'] ?? null, $err);
        if ($err !== null) {
            $errors["$path.label"] = $err;
        }
        $type = $it['type'] ?? null;
        $target = '';
        if (!is_string($type) || !isset(self::TYPES[$type])) {
            $errors["$path.type"] = 'Choose what this item opens: home, category, page or link.';
        } else {
            $raw = $it['target'] ?? '';
            $raw = is_string($raw) ? trim($raw) : (is_int($raw) ? (string) $raw : null);
            if ($type === 'category') {
                if ($raw === null || preg_match('/^[1-9][0-9]{0,17}$/D', $raw) !== 1) {
                    $errors["$path.target"] = 'Choose a category.';
                } else {
                    $target = $raw;
                }
            } elseif ($type === 'page') {
                if ($raw === null || preg_match('/^[a-z0-9-]{1,100}$/D', $raw) !== 1) {
                    $errors["$path.target"] = 'Choose a page.';
                } else {
                    $target = $raw;
                }
            } elseif ($type === 'link') {
                $msg = $raw === null ? 'Enter a link.' : Address::check($raw);
                if ($msg !== null) {
                    $errors["$path.target"] = $msg;
                } else {
                    $target = (string) $raw;
                }
            }
        }
        $visible = self::flag($it, 'visible', true, "$path.visible", $errors);
        $newTab = self::flag($it, 'new_tab', false, "$path.new_tab", $errors);

        $children = [];
        $given = $it['children'] ?? [];
        if ($given !== [] && $given !== null) {
            if (!$allowChildren) {
                $errors["$path.children"] = substr_count($path, '.') > 1
                    ? 'Sub-items cannot have their own sub-items.'
                    : 'Only the header menu can have sub-items.';
            } elseif (!is_array($given) || !array_is_list($given)) {
                $errors["$path.children"] = 'Send the sub-items as a list.';
            } elseif (count($given) > self::MAX_CHILDREN) {
                $errors["$path.children"] = 'An item can have at most ' . self::MAX_CHILDREN . ' sub-items.';
            } else {
                foreach ($given as $j => $child) {
                    $c = self::item($child, "$path.children.$j", false, $errors);
                    if ($c !== null) {
                        $children[] = $c;
                    }
                }
            }
        }
        if (count($errors) > $before) {
            return null;
        }
        return ['label' => $label, 'type' => $type, 'target' => $target, 'visible' => $visible, 'new_tab' => $newTab, 'children' => $children];
    }

    private static function label(mixed $v, ?string &$err): string
    {
        $err = null;
        if (!is_string($v) || preg_match('//u', $v) !== 1) {
            $err = 'Enter a label.';
            return '';
        }
        $s = trim((string) preg_replace('/\s+/u', ' ', $v));
        $len = mb_strlen($s);
        if ($len < 1 || $len > 40) {
            $err = $len < 1 ? 'Enter a label (1 to 40 characters).' : "Use at most 40 characters (now $len).";
        } elseif (preg_match('/[\x00-\x1F\x7F<>]/', $s) === 1) {
            $err = 'Remove the < and > characters and any control characters.';
        }
        return $s;
    }

    private static function flag(array $it, string $key, bool $default, string $path, array &$errors): bool
    {
        if (!array_key_exists($key, $it) || $it[$key] === null) {
            return $default;
        }
        $v = $it[$key];
        if ($v === true || $v === 1 || $v === '1') {
            return true;
        }
        if ($v === false || $v === 0 || $v === '0') {
            return false;
        }
        $errors[$path] = 'Choose on or off.';
        return $default;
    }
}
