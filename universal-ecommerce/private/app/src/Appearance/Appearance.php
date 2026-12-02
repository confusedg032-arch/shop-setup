<?php
declare(strict_types=1);

namespace App\Appearance;

use App\Core\App;
use App\Core\Db;
use App\Core\Logger;
use App\Settings\FieldValidator;
use App\Settings\SettingsService;

/**
 * The one entry point for appearance: what the storefront reads (storefront(), publicData()), what the admin screens read
 * (describe(), preview()) and the save that keeps the settings and public_html/assets/theme.css in step.
 */
final class Appearance
{
    /** setting key => short override name used by Theme */
    public const OVERRIDES = [
        'appearance_primary_color' => 'primary_color',
        'appearance_accent_color' => 'accent_color',
        'appearance_heading_font' => 'heading_font',
        'appearance_body_font' => 'body_font',
        'appearance_radius' => 'radius',
        'appearance_density' => 'density',
        'appearance_button_style' => 'button_style',
    ];
    public const SOCIAL = ['social_facebook' => 'facebook', 'social_instagram' => 'instagram', 'social_youtube' => 'youtube', 'social_tiktok' => 'tiktok'];

    public function __construct(private SettingsService $svc, private ThemeFile $file, private ?string $packsDir = null)
    {
    }

    private static ?ThemeFile $testFile = null;

    public static function make(): self
    {
        return new self(SettingsService::make(), self::$testFile ?? ThemeFile::make());
    }

    /** Tests only: write theme.css somewhere else than public_html/assets. */
    public static function useFileForTesting(?ThemeFile $file): void
    {
        self::$testFile = $file;
    }

    /** Settings keys that decide the look (the pack and the overrides). */
    public static function lookKeys(): array
    {
        return array_merge(['appearance_pack'], array_keys(self::OVERRIDES));
    }

    // ---- what is saved ----------------------------------------------------------------------------------------

    /** @return array<string,string> setting key => stored text, for the pack and every override */
    public function stored(): array
    {
        $out = [];
        foreach (self::lookKeys() as $k) {
            $out[$k] = $this->svc->raw($k);
        }
        return $out;
    }

    // ---- resolving --------------------------------------------------------------------------------------------

    /**
     * Pack and overrides (as setting keys) to final tokens. Errors are keyed by setting key ('' = the whole request).
     * @param array<string,string> $values
     * @return array{pack:array,tokens:array,notices:string[],errors:array<string,string>}
     */
    public function resolve(array $values): array
    {
        $packs = Packs::load($this->packsDir)['packs'];
        $id = (string) ($values['appearance_pack'] ?? '');
        $errors = [];
        if ($id !== '' && $packs !== [] && !isset($packs[$id])) {
            $errors['appearance_pack'] = 'This style pack is not available. Choose one from the list.';
        }
        $pack = Packs::get($id, $this->packsDir);
        $over = [];
        foreach (self::OVERRIDES as $key => $short) {
            $over[$short] = (string) ($values[$key] ?? '');
        }
        $r = Theme::resolve($pack, $over);
        $back = array_flip(self::OVERRIDES);
        foreach ($r['errors'] as $short => $msg) {
            $errors[$back[$short] ?? ''] = $msg;
        }
        return ['pack' => $pack, 'tokens' => $r['tokens'], 'notices' => $r['notices'], 'errors' => $errors];
    }

    /** What the shop looks like now. Never fails: a pack that disappeared or an override that no longer fits is dropped. */
    public function current(): array
    {
        $r = $this->resolve($this->stored());
        if ($r['errors']) {
            $safe = ['appearance_pack' => $r['pack']['id']];
            $r = $this->resolve($safe);
        }
        return $r;
    }

    /**
     * Preview without saving. Body: pack id and overrides (setting keys). Every value is checked with the same rules as a save.
     * @return array{ok:bool,errors?:array<string,string>,data?:array}
     */
    public function preview(mixed $pack, mixed $overrides): array
    {
        if ($overrides === null) {
            $overrides = [];
        }
        if (!is_string($pack) || !is_array($overrides) || ($overrides !== [] && array_is_list($overrides))) {
            return ['ok' => false, 'errors' => ['' => 'Send a pack id and an object of overrides.']];
        }
        $values = ['appearance_pack' => $pack];
        $errors = [];
        foreach ($overrides as $key => $v) {
            if (!isset(self::OVERRIDES[(string) $key])) {
                $errors[(string) $key] = 'This override does not exist.';
            } else {
                $values[(string) $key] = $v;
            }
        }
        $clean = [];
        $reg = $this->svc->registry();
        foreach ($values as $key => $v) {
            [$stored, $e] = FieldValidator::check($reg->field($key), $v);
            if ($e) {
                $errors[$key] = $e[''] ?? 'This value is not allowed.';
            } else {
                $clean[$key] = $stored;
            }
        }
        if ($errors) {
            return ['ok' => false, 'errors' => $errors];
        }
        $r = $this->resolve($clean);
        if ($r['errors']) {
            return ['ok' => false, 'errors' => $r['errors']];
        }
        return ['ok' => true, 'data' => $this->view($r)];
    }

    /** @return array{pack:string,tokens:array,vars:array<string,string>,notices:string[]} */
    private function view(array $r): array
    {
        return ['pack' => $r['pack']['id'], 'tokens' => $r['tokens'], 'vars' => Theme::vars($r['tokens']), 'notices' => $r['notices']];
    }

    // ---- saving -----------------------------------------------------------------------------------------------

    /**
     * Called by the settings save for the appearance group, AFTER the values passed the registry checks.
     * Checks the final look (contrast), then writes the settings and theme.css in one go: if the file cannot be written the settings
     * are rolled back and ThemeWriteException is thrown (the old file is untouched).
     * @param array<string,string> $clean key => stored text
     * @return array{ok:bool,errors?:array<string,string>,changed?:string[],notices?:string[],version?:string,before?:array}
     */
    public function save(array $clean, ?int $userId): array
    {
        $before = $this->stored();
        $r = $this->resolve(array_merge($before, array_intersect_key($clean, $before)));
        if ($r['errors']) {
            return ['ok' => false, 'errors' => $r['errors']];
        }
        [$changed, $version] = Db::transaction(App::db(), function () use ($clean, $r, $userId): array {
            $changed = $this->svc->apply('appearance', $clean, [], $userId);
            return [$changed, $this->file->write($r['tokens'])];
        });
        return ['ok' => true, 'changed' => $changed, 'notices' => $r['notices'], 'version' => $version, 'before' => $before];
    }

    // ---- for the storefront (a later task calls these) ---------------------------------------------------------

    /**
     * Everything the storefront needs to draw the look: final tokens, CSS variables, the theme file address with its version,
     * the fonts to preload and the variant flags. If theme.css is missing or out of date it is written again (best effort), and
     * "file_ready" says whether the file is there; when it is false the storefront must keep its built-in safe defaults.
     */
    public function storefront(): array
    {
        $r = $this->current();
        $css = ThemeFile::css($r['tokens']);
        $version = ThemeFile::version($css);
        if ($this->file->contents() !== $css) {
            try {
                $this->file->write($r['tokens']);
            } catch (ThemeWriteException $e) {
                Logger::warning('theme.css could not be refreshed: ' . $e->getMessage());
            }
        }
        $fonts = Config::fonts();
        $preload = [];
        foreach (array_unique([$r['tokens']['heading_font'], $r['tokens']['body_font']]) as $id) {
            $preload[] = ['href' => '/assets/fonts/' . $fonts[$id]['file'], 'as' => 'font', 'type' => 'font/woff2', 'crossorigin' => 'anonymous'];
        }
        $t = $r['tokens'];
        return [
            'tokens' => $t,
            'vars' => Theme::vars($t),
            'css_url' => '/assets/' . ThemeFile::NAME . '?v=' . $version,
            'version' => $version,
            'file_ready' => $this->file->contents() === $css,
            'preload' => $preload,
            'variants' => ['header_style' => $t['header_style'], 'card_style' => $t['card_style'], 'button_style' => $t['button_style']],
            'notices' => $r['notices'],
        ];
    }

    /** Menus (visible items only, as trees), announcement bar, social links and footer text. Never throws: a menu problem gives empty menus. */
    public function publicData(): array
    {
        $menus = [];
        foreach (array_keys(MenuValidator::LOCATIONS) as $loc) {
            try {
                $menus[$loc] = Menus::make()->tree($loc, true);
            } catch (\Throwable $e) {
                Logger::warning('Menu could not be read for ' . $loc . ': ' . $e->getMessage());
                $menus[$loc] = [];
            }
        }
        $text = trim((string) $this->svc->typed('announcement_text'));
        $on = (bool) $this->svc->typed('announcement_enabled') && $text !== '';
        $social = [];
        foreach (self::SOCIAL as $key => $name) {
            $v = (string) $this->svc->typed($key);
            if ($v !== '') {
                $social[$name] = $v;
            }
        }
        return [
            'menus' => $menus,
            'announcement' => ['enabled' => $on, 'text' => $on ? $text : '', 'link' => $on ? (string) $this->svc->typed('announcement_link') : ''],
            'social' => $social,
            'footer' => ['about' => (string) $this->svc->typed('footer_about'), 'copyright' => (string) $this->svc->typed('footer_copyright')],
        ];
    }

    // ---- for the admin screens --------------------------------------------------------------------------------

    public function describe(): array
    {
        $loaded = Packs::load($this->packsDir);
        $packs = [];
        foreach ($loaded['packs'] as $p) {
            $c = $p['tokens']['colors'];
            $packs[] = [
                'id' => $p['id'], 'name' => $p['name'], 'description' => $p['description'],
                'swatches' => [$c['background'], $c['surface'], $c['text'], $c['primary'], $c['accent']],
                'variants' => array_intersect_key($p['tokens'], array_flip(['radius', 'density', 'shadow', 'button_style', 'card_style', 'header_style', 'heading_font', 'body_font'])),
            ];
        }
        if ($packs === []) {
            $fb = Packs::fallbackPack();
            $c = $fb['tokens']['colors'];
            $packs[] = ['id' => $fb['id'], 'name' => $fb['name'], 'description' => $fb['description'], 'swatches' => [$c['background'], $c['surface'], $c['text'], $c['primary'], $c['accent']], 'variants' => []];
        }
        $fonts = [];
        foreach (Config::fonts() as $id => $f) {
            $fonts[] = ['id' => $id, 'label' => $f['label'], 'family' => $f['family'], 'fallback' => $f['fallback'], 'url' => '/assets/fonts/' . $f['file']];
        }
        $options = [];
        foreach (['radius', 'density', 'button_style'] as $k) {
            $options[$k] = array_map(static fn($v, $l): array => ['value' => (string) $v, 'label' => (string) $l], array_keys(Config::choices($k)), array_values(Config::choices($k)));
        }
        $cur = $this->current();
        $stored = $this->stored();
        return [
            'packs' => $packs,
            'skipped_pack_files' => count($loaded['errors']),
            'fonts' => $fonts,
            'options' => $options,
            'selected' => ['pack' => $cur['pack']['id']] + array_diff_key($stored, ['appearance_pack' => 1]),
            'current' => $this->view($cur),
            'theme' => ['version' => ThemeFile::version(ThemeFile::css($cur['tokens'])), 'file_ready' => $this->file->contents() === ThemeFile::css($cur['tokens'])],
        ];
    }
}
