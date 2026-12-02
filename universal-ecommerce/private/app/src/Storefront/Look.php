<?php
declare(strict_types=1);

namespace App\Storefront;

use App\Appearance\Contrast;
use App\Core\Logger;
use App\Core\App;

/**
 * The storefront look: eleven independent axis values plus optional per-token colour overrides,
 * resolved in this one class. Effective look = catalogue defaults <- palette <- colour overrides.
 *
 * A look is data, never a template branch: every axis value is printed as one data- attribute on
 * <html> and every option is a CSS rule keyed off that attribute. A palette may only produce colour
 * tokens; a layout axis may only produce geometry. Nothing here writes a value it did not validate.
 *
 * Stored in the settings table as two JSON values (storefront_axes and storefront_colors, group appearance).
 * An older private/storage/storefront-look.json is still read while those are empty, so an installation that already
 * has a look file keeps its look. The JSON file is kept in step as a copy when the look is saved.
 */
final class Look
{
    private static ?array $config = null;
    private static ?array $state = null;

    /** The catalogue from config/storefront.php. */
    public static function catalogue(): array
    {
        return self::$config ??= require APP_PATH . '/config/storefront.php';
    }

    public static function axes(): array
    {
        return self::catalogue()['axes'];
    }

    public static function defaults(): array
    {
        return self::catalogue()['defaults'];
    }

    public static function presets(): array
    {
        return self::catalogue()['presets'];
    }

    public static function palettes(): array
    {
        return self::catalogue()['palettes'];
    }

    public static function overrideTokens(): array
    {
        return self::catalogue()['overrides'];
    }

    public static function storePath(): string
    {
        return PRIVATE_PATH . '/storage/storefront-look.json';
    }

    /**
     * Tests only: point at another file and forget the cached state. A path forces the JSON file (settings are not read);
     * null goes back to the normal order: the settings first, then the file.
     */
    public static function useFileForTesting(?string $path): void
    {
        self::$storePathOverride = $path;
        self::$forceFile = $path !== null;
        self::$state = null;
    }

    /** Tests only: move the JSON copy without changing where the look is read from (settings stay the source). */
    public static function useStorePathForTesting(?string $path): void
    {
        self::$storePathOverride = $path;
        self::$state = null;
    }

    private static ?string $storePathOverride = null;
    private static bool $forceFile = false;

    private static function path(): string
    {
        return self::$storePathOverride ?? self::storePath();
    }

    /** Raw stored state: axes and colours exactly as written (not validated). Settings first, then the old JSON file. */
    public static function stored(): array
    {
        if (self::$state !== null) {
            return self::$state;
        }
        if (!self::$forceFile) {
            $fromSettings = self::fromSettings();
            if ($fromSettings !== null) {
                return self::$state = $fromSettings;
            }
        }
        $file = self::path();
        if (!is_file($file)) {
            return self::$state = ['axes' => [], 'colors' => []];
        }
        $raw = @file_get_contents($file);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($json)) {
            Logger::warning('storefront-look.json is not readable JSON; the base look is used.');
            return self::$state = ['axes' => [], 'colors' => []];
        }
        return self::$state = [
            'axes' => is_array($json['axes'] ?? null) ? $json['axes'] : [],
            'colors' => is_array($json['colors'] ?? null) ? $json['colors'] : [],
        ];
    }

    /**
     * The look saved in the settings table, or null while neither value has been saved yet (then the old file is used).
     * Any database trouble also gives null, so the shop still renders its default look instead of an error page.
     */
    private static function fromSettings(): ?array
    {
        try {
            $svc = \App\Settings\SettingsService::make();
            $rawAxes = $svc->raw('storefront_axes');
            $rawColors = $svc->raw('storefront_colors');
        } catch (\Throwable $e) {
            Logger::warning('storefront look: the settings could not be read; the look file is used instead.');
            return null;
        }
        $axes = $rawAxes === '' ? null : json_decode($rawAxes, true);
        $colors = $rawColors === '' ? null : json_decode($rawColors, true);
        if (!is_array($axes) && !is_array($colors)) {
            return null;
        }
        return [
            'axes' => is_array($axes) && !array_is_list($axes) ? $axes : [],
            'colors' => is_array($colors) && !array_is_list($colors) ? $colors : [],
        ];
    }

    /**
     * Unknown axis, unknown option or a colour outside #rrggbb is dropped. In strict mode every
     * problem is returned instead of being logged, so a save can refuse the whole look.
     * Values are returned in catalogue order, so the same look always encodes to the same JSON.
     * @return array{0:array,1:string[]}
     */
    public static function validateAxes(mixed $raw, bool $strict = false): array
    {
        $axes = [];
        $errors = [];
        if (!is_array($raw)) {
            return [$strict ? [] : self::defaults(), ['The axes must be an object.']];
        }
        $catalogue = self::axes();
        foreach ($raw as $axis => $value) {
            $axis = (string) $axis;
            if (!isset($catalogue[$axis])) {
                $errors[] = "Unknown axis \"$axis\" was dropped.";
                continue;
            }
            if (!is_string($value) || !isset($catalogue[$axis]['options'][$value])) {
                $errors[] = sprintf('Unknown value for %s: %s.', $catalogue[$axis]['label'], is_scalar($value) ? (string) $value : gettype($value));
                continue;
            }
            $axes[$axis] = $value;
        }
        $ordered = [];
        foreach ($catalogue as $axis => $_) {
            $ordered[$axis] = $axes[$axis] ?? self::defaults()[$axis];
        }
        $axes = $ordered;
        if (!$strict) {
            foreach ($errors as $error) {
                Logger::warning('storefront look: ' . $error);
            }
            return [$axes, []];
        }
        return [$axes, $errors];
    }

    /** @return array{0:array<string,string>,1:string[]} */
    public static function validateColors(mixed $raw, bool $strict = false): array
    {
        $allowed = self::overrideTokens();
        $colors = [];
        $errors = [];
        if (!is_array($raw)) {
            return [$colors, $strict ? ['The colours must be an object.'] : []];
        }
        foreach ($raw as $token => $value) {
            $token = (string) $token;
            if (!isset($allowed[$token])) {
                $errors[] = "Unknown colour token \"$token\" was dropped.";
                continue;
            }
            if (!is_string($value) || trim($value) === '') {
                continue;
            }
            $hex = strtolower(trim($value));
            if (!Contrast::isHex($hex)) {
                $errors[] = sprintf('%s must be #rrggbb, not "%s".', $allowed[$token], $value);
                continue;
            }
            $colors[$token] = $hex;
        }
        $ordered = [];
        foreach ($allowed as $token => $_) {
            if (isset($colors[$token])) {
                $ordered[$token] = $colors[$token];
            }
        }
        $colors = $ordered;
        if (!$strict) {
            foreach ($errors as $error) {
                Logger::warning('storefront look: ' . $error);
            }
            return [$colors, []];
        }
        return [$colors, $errors];
    }

    /** The look a request renders with. Never fails: bad stored values fall back to the defaults. */
    public static function current(): array
    {
        $state = self::stored();
        [$axes] = self::validateAxes($state['axes']);
        [$colors] = self::validateColors($state['colors']);
        return ['axes' => $axes, 'colors' => $colors, 'tokens' => self::tokens($axes, $colors)];
    }

    /** Palette tokens, then the owner's overrides. Axis values never touch this. */
    public static function tokens(array $axes, array $colors = []): array
    {
        $palettes = self::palettes();
        $key = $axes['palette'] ?? 'atelier';
        if (!isset($palettes[$key])) {
            Logger::warning('storefront look: unknown palette "' . $key . '"; atelier used.');
            $key = 'atelier';
        }
        $tokens = $palettes[$key];
        foreach ($colors as $token => $value) {
            if (isset($tokens[$token])) {
                $tokens[$token] = $value;
            }
        }
        return $tokens;
    }

    /** The data- attributes for <html>, one per axis, escaped. */
    public static function attributes(array $axes): string
    {
        $out = [];
        foreach (self::axes() as $key => $axis) {
            $value = $axes[$key] ?? self::defaults()[$key];
            $out[] = $axis['attribute'] . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
        }
        return implode(' ', $out);
    }

    /** The :root colour block as CSS. Only checked hex values and fixed property names reach it. */
    public static function css(array $tokens): string
    {
        $map = [
            'primary' => '--c-primary', 'primary-ink' => '--c-primary-ink', 'accent' => '--c-accent', 'sale' => '--c-sale',
            'bg' => '--c-bg', 'surface' => '--c-surface', 'soft' => '--c-soft', 'band' => '--c-band', 'ink' => '--c-ink',
            'muted' => '--c-muted', 'line' => '--c-line', 'focus' => '--c-focus', 'price' => '--c-price',
            'nav' => '--c-nav', 'nav-ink' => '--c-nav-ink', 'footer-bg' => '--c-footer-bg', 'footer-ink' => '--c-footer-ink',
            'slide' => '--c-slide', 'slide-ink' => '--c-slide-ink', 'util-bg' => '--c-util-bg', 'util-ink' => '--c-util-ink',
        ];
        $lines = [];
        foreach ($map as $key => $prop) {
            if (isset($tokens[$key])) {
                $lines[] = '  ' . $prop . ': ' . $tokens[$key] . ';';
            }
        }
        return "/* Generated by the shop's look resolver. Do not edit. */\n:root {\n" . implode("\n", $lines) . "\n}\n";
    }

    public static function version(array $axes, array $colors): string
    {
        return substr(hash('sha256', json_encode([$axes, $colors]) . 'v1'), 0, 8);
    }

    /** Where generated look files live: public_html/assets/site/. */
    public static function assetsDir(): string
    {
        $base = dirname(PRIVATE_PATH);
        return (basename($base) === 'public_html' ? $base : $base . '/public_html') . '/assets/site';
    }

    /**
     * The stylesheet links for the head: the fixed fallback first, then the generated colour block,
     * or the block inline when the folder cannot be written. A stale or missing file still renders
     * the base look because themes.css carries every palette.
     * @return array{html:string,inline:bool,file:?string}
     */
    public static function head(): array
    {
        $look = self::current();
        $version = self::version($look['axes'], $look['colors']);
        $name = 'theme.' . $version . '.css';
        $dir = self::assetsDir();
        $target = $dir . '/' . $name;
        $html = '<link rel="stylesheet" href="/assets/site/themes.css">' . "\n";
        if (!is_file($target)) {
            self::write($look['tokens'], $name, $dir, $target);
        }
        if (is_file($target)) {
            return ['html' => $html . '<link rel="stylesheet" href="/assets/site/' . $name . '?v=' . $version . '">', 'inline' => false, 'file' => $name];
        }
        return ['html' => $html . '<style>' . self::css($look['tokens']) . '</style>', 'inline' => true, 'file' => null];
    }

    private static function write(array $tokens, string $name, string $dir, string $target): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            Logger::warning('storefront look: assets/site could not be created; colours are printed inline.');
            return false;
        }
        if (!is_writable($dir)) {
            Logger::warning('storefront look: assets/site is not writable; colours are printed inline.');
            return false;
        }
        $css = self::css($tokens);
        $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $css, LOCK_EX) !== strlen($css)) {
            @unlink($tmp);
            Logger::warning('storefront look: the colour file could not be written.');
            return false;
        }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            return false;
        }
        foreach (glob($dir . '/theme.*.css') ?: [] as $old) {
            if (basename($old) !== $name && preg_match('/^theme\.[a-f0-9]{8}\.css$/', basename($old))) {
                @unlink($old);
            }
        }
        return true;
    }

    /**
     * Save a look: strict validation first, then the two settings values in one transaction, then the JSON copy.
     * Nothing is written on any error. Returns the settings keys that really changed (for the audit log).
     * @return array{ok:bool,errors:string[],axes?:array,colors?:array,changed?:string[]}
     */
    public static function save(mixed $axesInput, mixed $colorsInput, ?int $userId = null): array
    {
        [$axes, $axisErrors] = self::validateAxes($axesInput, true);
        [$colors, $colorErrors] = self::validateColors($colorsInput, true);
        $errors = array_merge($axisErrors, $colorErrors);
        if ($errors) {
            return ['ok' => false, 'errors' => $errors];
        }
        $changed = [];
        if (!self::$forceFile) {
            try {
                $changed = \App\Settings\SettingsService::make()->apply('appearance', [
                    'storefront_axes' => (string) json_encode($axes, JSON_UNESCAPED_SLASHES),
                    'storefront_colors' => (string) json_encode((object) $colors, JSON_UNESCAPED_SLASHES),
                ], [], $userId);
            } catch (\Throwable $e) {
                Logger::error('storefront look could not be saved in the settings table: ' . $e->getMessage());
                return ['ok' => false, 'errors' => ['The look could not be saved in the database. Nothing was changed.']];
            }
        }
        // Keep the JSON file in step as a copy that older versions can still read.
        $payload = json_encode(['axes' => $axes, 'colors' => (object) $colors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return ['ok' => false, 'errors' => ['The look could not be encoded.']];
        }
        $file = self::path();
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            Logger::warning('storefront look: the JSON copy could not be written; the settings are saved.');
        } else {
            $tmp = $file . '.tmp' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $payload, LOCK_EX) === false || !@rename($tmp, $file)) {
                @unlink($tmp);
                Logger::warning('storefront look: the JSON copy could not be written; the settings are saved.');
            }
        }
        self::$state = ['axes' => $axes, 'colors' => $colors];
        return ['ok' => true, 'errors' => [], 'axes' => $axes, 'colors' => $colors, 'changed' => $changed];
    }

    /** Whether the hashed colour file can be written (the admin shows a note when it cannot). */
    public static function fileReady(): bool
    {
        $dir = self::assetsDir();
        if (is_dir($dir)) {
            return is_writable($dir);
        }
        $parent = dirname($dir);
        return is_dir($parent) && is_writable($parent);
    }

    /** Write the hashed colour file for the saved look again (best effort). False = printed inline. */
    public static function refreshTheme(): bool
    {
        self::$state = null;
        return self::head()['inline'] === false;
    }

    public static function minContrast(): float
    {
        return (float) (self::catalogue()['min_contrast'] ?? 4.5);
    }

    /** Pairs below the readable minimum. The admin warns with these; it never refuses a deliberate save. */
    public static function contrastWarnings(array $tokens): array
    {
        $out = [];
        foreach (self::contrastPairs($tokens) as $pair) {
            if (!$pair['pass']) {
                $out[] = ['name' => $pair['name'], 'fg' => $pair['fg'], 'bg' => $pair['bg'], 'ratio' => round($pair['ratio'], 2)];
            }
        }
        return $out;
    }

    /** Contrast pairs for a future Appearance screen: names, both colours and the ratio. */
    public static function contrastPairs(array $tokens): array
    {
        $pairs = [
            ['page text', 'ink', 'bg'], ['text on cards', 'ink', 'surface'], ['muted text', 'muted', 'bg'],
            ['button text', 'primary-ink', 'primary'], ['price text', 'price', 'bg'], ['navigation', 'nav-ink', 'nav'],
            ['footer', 'footer-ink', 'footer-bg'], ['banner text', 'slide-ink', 'slide'],
        ];
        $out = [];
        foreach ($pairs as [$name, $fg, $bg]) {
            $ratio = Contrast::ratio($tokens[$fg] ?? '#000000', $tokens[$bg] ?? '#ffffff');
            $out[] = ['name' => $name, 'fg' => $tokens[$fg] ?? '', 'bg' => $tokens[$bg] ?? '', 'ratio' => $ratio, 'pass' => $ratio >= self::catalogue()['min_contrast']];
        }
        return $out;
    }
}
