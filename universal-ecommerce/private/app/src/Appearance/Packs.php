<?php
declare(strict_types=1);

namespace App\Appearance;

use App\Core\Logger;

/**
 * Style packs are JSON files in config/style_packs/. Every file is checked when loaded; a bad file is skipped and logged,
 * so one broken file can never break the shop. If no file is usable, a built-in pack is used.
 */
final class Packs
{
    public const MAX_FILE_BYTES = 20000;
    public const TOKEN_KEYS = ['colors', 'heading_font', 'body_font', 'radius', 'density', 'shadow', 'button_style', 'card_style', 'header_style'];
    public const FALLBACK_ID = 'clean-light';

    /** @var array<string,array> */
    private static array $cache = [];

    public static function reset(): void
    {
        self::$cache = [];
    }

    public static function defaultDir(): string
    {
        return APP_PATH . '/config/style_packs';
    }

    /**
     * @return array{packs:array<string,array>,errors:array<string,string>} packs by id (file order), errors by file name
     * shortcut: a bad file is logged every time the packs are loaded (once per request); add a once-an-hour guard if a bad file is left in place.
     */
    public static function load(?string $dir = null): array
    {
        $dir ??= self::defaultDir();
        if (isset(self::$cache[$dir])) {
            return self::$cache[$dir];
        }
        $packs = [];
        $errors = [];
        $files = glob($dir . '/*.json') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $name = basename($file);
            $problem = null;
            $pack = null;
            $size = @filesize($file);
            if ($size === false || $size > self::MAX_FILE_BYTES) {
                $problem = 'The file is missing or larger than ' . self::MAX_FILE_BYTES . ' bytes.';
            } else {
                $raw = @file_get_contents($file);
                $data = is_string($raw) ? json_decode($raw, true, 8) : null;
                if (!is_array($data)) {
                    $problem = 'The file is not valid JSON.';
                } else {
                    [$pack, $problem] = self::validate($data, pathinfo($name, PATHINFO_FILENAME));
                }
            }
            if ($pack !== null && isset($packs[$pack['id']])) {
                $pack = null;
                $problem = 'Another file already uses this pack id.';
            }
            if ($pack === null) {
                $errors[$name] = (string) $problem;
                Logger::warning('Style pack file skipped: ' . $name . ': ' . $problem);
                continue;
            }
            $packs[$pack['id']] = $pack;
        }
        return self::$cache[$dir] = ['packs' => $packs, 'errors' => $errors];
    }

    /** id => name for the settings choice. Never empty (falls back to the built-in pack). */
    public static function choices(?string $dir = null): array
    {
        $out = [];
        foreach (self::load($dir)['packs'] as $id => $p) {
            $out[$id] = $p['name'];
        }
        if ($out === []) {
            $fb = self::fallbackPack();
            $out[$fb['id']] = $fb['name'];
        }
        return $out;
    }

    /** The pack to use for an id; an unknown id (file deleted or invalid) gives the first loaded pack, else the built-in one. */
    public static function get(string $id, ?string $dir = null): array
    {
        $packs = self::load($dir)['packs'];
        if (isset($packs[$id])) {
            return $packs[$id];
        }
        return $packs[self::FALLBACK_ID] ?? ($packs !== [] ? reset($packs) : self::fallbackPack());
    }

    public static function fallbackPack(): array
    {
        return [
            'id' => self::FALLBACK_ID, 'name' => 'Clean light', 'description' => 'Built-in safe look.', 'reference_note' => '',
            'tokens' => [
                'colors' => ['background' => '#ffffff', 'surface' => '#f6f7f9', 'text' => '#1a1d23', 'muted' => '#525a66', 'primary' => '#1d4ed8',
                    'on_primary' => '#ffffff', 'accent' => '#b4232a', 'border' => '#d9dde3', 'success' => '#1a7f4b', 'warning' => '#a15c00', 'danger' => '#b4232a'],
                'heading_font' => 'dm-sans', 'body_font' => 'dm-sans', 'radius' => 'soft', 'density' => 'comfortable', 'shadow' => 'soft',
                'button_style' => 'solid', 'card_style' => 'bordered', 'header_style' => 'simple',
            ],
        ];
    }

    /**
     * Checks one decoded pack file. Returns [pack, null] (colours lower-cased) or [null, message].
     * Every token must be present and legal; unknown keys are refused; text and accent colours must be readable.
     * @return array{0:?array,1:?string}
     */
    public static function validate(array $d, string $fileStem): array
    {
        $top = ['id', 'name', 'description', 'reference_note', 'tokens'];
        if (array_is_list($d) || array_diff(array_keys($d), $top) || array_diff($top, array_keys($d))) {
            return [null, 'The file must hold exactly: ' . implode(', ', $top) . '.'];
        }
        $id = $d['id'];
        if (!is_string($id) || preg_match('/^[a-z0-9-]{1,40}$/D', $id) !== 1) {
            return [null, 'id must be 1 to 40 lower-case letters, digits or hyphens.'];
        }
        if ($id !== $fileStem) {
            return [null, 'id must match the file name.'];
        }
        foreach (['name' => [1, 40], 'description' => [0, 160], 'reference_note' => [0, 300]] as $k => [$min, $max]) {
            $v = $d[$k];
            if (!is_string($v) || preg_match('//u', $v) !== 1 || preg_match('/[\x00-\x1F\x7F<>]/', $v) === 1 || mb_strlen($v) < $min || mb_strlen($v) > $max) {
                return [null, "$k must be plain text of $min to $max characters."];
            }
        }
        $t = $d['tokens'];
        if (!is_array($t) || array_is_list($t) || array_diff(array_keys($t), self::TOKEN_KEYS) || array_diff(self::TOKEN_KEYS, array_keys($t))) {
            return [null, 'tokens must hold exactly: ' . implode(', ', self::TOKEN_KEYS) . '.'];
        }
        $colorKeys = array_keys(Config::all()['colors']);
        $c = $t['colors'];
        if (!is_array($c) || array_is_list($c) || array_diff(array_keys($c), $colorKeys) || array_diff($colorKeys, array_keys($c))) {
            return [null, 'colors must hold exactly: ' . implode(', ', $colorKeys) . '.'];
        }
        $colors = [];
        foreach ($colorKeys as $k) {
            if (!Contrast::isHex($c[$k])) {
                return [null, "colors.$k must be a colour like #1a2b3c."];
            }
            $colors[$k] = strtolower($c[$k]);
        }
        foreach (['heading_font', 'body_font'] as $k) {
            if (!is_string($t[$k]) || !isset(Config::fonts()[$t[$k]])) {
                return [null, "$k must be one of the allowed fonts."];
            }
        }
        foreach (Config::CHOICE_TOKENS as $k) {
            if (!is_string($t[$k]) || !isset(Config::choices($k)[$t[$k]])) {
                return [null, "$k must be one of: " . implode(', ', array_keys(Config::choices($k))) . '.'];
            }
        }
        $min = Config::minContrast();
        foreach ([['text', 'background'], ['text', 'surface'], ['muted', 'background'], ['muted', 'surface'], ['on_primary', 'primary'], ['accent', 'background'], ['accent', 'surface']] as [$fg, $bg]) {
            if (Contrast::ratio($colors[$fg], $colors[$bg]) < $min) {
                return [null, "colors.$fg on colors.$bg is below the readable minimum of $min to 1."];
            }
        }
        $tokens = ['colors' => $colors];
        foreach (self::TOKEN_KEYS as $k) {
            if ($k !== 'colors') {
                $tokens[$k] = $t[$k];
            }
        }
        return [['id' => $id, 'name' => trim($d['name']), 'description' => trim($d['description']), 'reference_note' => $d['reference_note'], 'tokens' => $tokens], null];
    }
}
