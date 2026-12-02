<?php
declare(strict_types=1);

namespace App\Appearance\Admin;

use App\Appearance\Appearance;
use App\Appearance\MenuValidator;
use App\Appearance\Menus;
use App\Appearance\ThemeWriteException;
use App\Auth\Audit;
use App\Auth\Http;
use App\Core\Logger;
use App\Settings\SettingsService;
use App\Storefront\Look;

/** Admin API for the Appearance page. Every route is registered with permission appearance.manage (see routes/admin_appearance.php). */
final class AppearanceController
{
    /** GET /admin/appearance: packs, fonts, options, what is saved and the resulting look. */
    public static function overview(array $params, array $auth): void
    {
        Http::ok(Appearance::make()->describe());
    }

    /** POST /admin/appearance/preview   body: { "pack": "warm-light", "overrides": { "appearance_primary_color": "#ff0000" } }  Nothing is saved. */
    public static function preview(array $params, array $auth): void
    {
        $body = Http::body();
        $r = Appearance::make()->preview($body['pack'] ?? null, $body['overrides'] ?? []);
        if (!$r['ok']) {
            Http::fail(422, 'validation_failed', 'This look cannot be used. Nothing was changed.', self::fields($r['errors']));
        }
        Http::ok($r['data']);
    }

    /** GET /admin/appearance/storefront: everything the Storefront tab draws (catalogue, current look, contrast warnings). */
    public static function storefrontShow(array $params, array $auth): void
    {
        Http::ok(self::storefrontAnswer());
    }

    /** POST /admin/appearance/storefront/preview   body: { "axes": {...}, "colors": {...} }   Nothing is saved. */
    public static function storefrontPreview(array $params, array $auth): void
    {
        $body = Http::body();
        [$axes, $axisErrors] = Look::validateAxes($body['axes'] ?? null, true);
        [$colors, $colorErrors] = Look::validateColors($body['colors'] ?? [], true);
        if ($axisErrors || $colorErrors) {
            Http::fail(422, 'validation_failed', 'This look cannot be used. Nothing was changed.', self::lookFields($axisErrors, $colorErrors));
        }
        $tokens = Look::tokens($axes, $colors);
        Http::ok(self::lookAnswer($axes, $colors, $tokens));
    }

    /**
     * PUT /admin/appearance/storefront   body: { "axes": {...}, "colors": {...} }
     * Saves the two settings, writes the colour file for the saved look, then audits it (axis values and colour keys only).
     */
    public static function storefrontSave(array $params, array $auth): void
    {
        $body = Http::body();
        [$axes, $axisErrors] = Look::validateAxes($body['axes'] ?? null, true);
        [$colors, $colorErrors] = Look::validateColors($body['colors'] ?? [], true);
        if ($axisErrors || $colorErrors) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields. Nothing was saved.', self::lookFields($axisErrors, $colorErrors));
        }
        $uid = (int) $auth['user']['id'];
        $res = Look::save($axes, $colors, $uid);
        if (!$res['ok']) {
            Http::fail(422, 'validation_failed', 'The look could not be saved. Nothing was changed.', ['axes' => implode(' ', $res['errors'])]);
        }
        $changed = $res['changed'] ?? [];
        Look::refreshTheme(); // writes the colour file for the saved look; if it cannot, the storefront prints the colours inline
        if ($changed) {
            $values = [];
            foreach ($axes as $key => $value) {
                $values[] = $key . '=' . $value;
            }
            $detail = 'axes ' . implode(', ', $values);
            if ($colors) {
                $detail .= '; colours ' . implode(', ', array_keys($colors));
            }
            Audit::log(Audit::STOREFRONT_LOOK_CHANGED, $uid, $detail);
        }
        Http::ok(self::storefrontAnswer() + ['changed' => $changed]);
    }

    /** The catalogue and the saved look, in one answer. */
    private static function storefrontAnswer(): array
    {
        $cur = Look::current();
        $axes = [];
        foreach (Look::axes() as $key => $axis) {
            $axes[] = [
                'key' => (string) $key,
                'label' => (string) $axis['label'],
                'help' => (string) ($axis['help'] ?? ''),
                'options' => array_map(
                    static fn($value, $label): array => ['value' => (string) $value, 'label' => (string) $label],
                    array_keys($axis['options']),
                    array_values($axis['options'])
                ),
            ];
        }
        $paletteNames = Look::axes()['palette']['options'] ?? [];
        $palettes = [];
        foreach (Look::palettes() as $id => $tokens) {
            $palettes[] = [
                'id' => (string) $id,
                'name' => (string) ($paletteNames[$id] ?? $id),
                'swatches' => [$tokens['bg'], $tokens['ink'], $tokens['primary'], $tokens['accent']],
                'tokens' => $tokens,
            ];
        }
        $tokens = [];
        foreach (Look::overrideTokens() as $key => $label) {
            $tokens[] = ['key' => (string) $key, 'label' => (string) $label];
        }
        $presets = [];
        foreach (Look::presets() as $id => $preset) {
            $presets[] = [
                'id' => (string) $id,
                'label' => (string) $preset['label'],
                'note' => (string) ($preset['note'] ?? ''),
                'axes' => $preset['axes'],
            ];
        }
        return [
            'axes' => $axes,
            'palettes' => $palettes,
            'tokens' => $tokens,
            'defaults' => Look::defaults(),
            'presets' => $presets,
            'current' => self::lookAnswer($cur['axes'], $cur['colors'], $cur['tokens']),
            'theme' => ['file_ready' => Look::fileReady()],
        ];
    }

    /** The look as the tab shows it after a change: values, final tokens and the contrast warnings. */
    private static function lookAnswer(array $axes, array $colors, array $tokens): array
    {
        return [
            'axes' => $axes,
            'colors' => (object) $colors,
            'tokens' => $tokens,
            'contrast' => ['min' => Look::minContrast(), 'fails' => Look::contrastWarnings($tokens)],
        ];
    }

    /** Field errors the tab can place: one message for the axes and one for the colours. */
    private static function lookFields(array $axisErrors, array $colorErrors): array
    {
        $fields = [];
        if ($axisErrors) {
            $fields['axes'] = implode(' ', $axisErrors);
        }
        if ($colorErrors) {
            $fields['colors'] = implode(' ', $colorErrors);
        }
        return $fields;
    }

    /**
     * The save for the settings group "appearance" (called by SettingsController::update after the registry checks passed).
     * Checks the final look, then writes the settings and theme.css together. Never returns.
     * @param array<string,string> $clean
     */
    public static function saveSettings(SettingsService $svc, array $clean, array $auth): never
    {
        $uid = (int) $auth['user']['id'];
        $app = Appearance::make();
        $problem = null;
        $res = null;
        try {
            $res = $app->save($clean, $uid);
        } catch (ThemeWriteException $e) {
            $problem = $e->getMessage();
        }
        if ($problem !== null) {
            Logger::error('theme.css could not be written: ' . $problem);
            Http::fail(500, 'theme_write_failed', 'Nothing was saved, because the theme file could not be written. ' . $problem . ' Ask your host to make the folder public_html/assets writable, then try again.');
        }
        if (!$res['ok']) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields. Nothing was saved.', self::fields($res['errors']));
        }
        $changed = $res['changed'];
        $before = $res['before'];
        if (in_array('appearance_pack', $changed, true)) {
            Audit::log(Audit::APPEARANCE_PACK_CHANGED, $uid, $before['appearance_pack'] . ' -> ' . ($clean['appearance_pack'] ?? ''));
        }
        $over = array_values(array_intersect($changed, array_keys(Appearance::OVERRIDES)));
        if ($over) {
            Audit::log(Audit::APPEARANCE_OVERRIDES_CHANGED, $uid, implode(', ', $over)); // keys only
        }
        $other = array_values(array_diff($changed, Appearance::lookKeys()));
        if ($other) {
            Audit::log(Audit::SETTINGS_CHANGED, $uid, 'appearance: ' . implode(', ', $other));
        }
        Http::ok(['group' => $svc->describeGroup('appearance'), 'changed' => $changed, 'notices' => $res['notices'], 'appearance' => $app->describe()]);
    }

    /** GET /admin/appearance/menus/{location} */
    public static function menusShow(array $params, array $auth): void
    {
        $loc = self::location($params);
        Http::ok(self::menuAnswer($loc));
    }

    /** PUT /admin/appearance/menus/{location}   body: { "items": [ { label, type, target, visible, new_tab, children: [...] } ] }. All or nothing. */
    public static function menusSave(array $params, array $auth): void
    {
        $loc = self::location($params);
        $body = Http::body();
        [$clean, $errors] = MenuValidator::check($loc, $body['items'] ?? null);
        if ($errors) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted items. Nothing was saved.', self::fields($errors));
        }
        Menus::make()->save($loc, $clean);
        $n = count($clean);
        foreach ($clean as $it) {
            $n += count($it['children']);
        }
        Audit::log(Audit::MENUS_SAVED, (int) $auth['user']['id'], $loc . ': ' . $n . ' items');
        Http::ok(self::menuAnswer($loc));
    }

    private static function menuAnswer(string $loc): array
    {
        $m = Menus::make();
        return [
            'location' => $loc,
            'locations' => array_map(static fn($k, $l): array => ['key' => $k, 'label' => $l], array_keys(MenuValidator::LOCATIONS), array_values(MenuValidator::LOCATIONS)),
            'items' => $m->tree($loc, false),
            'targets' => $m->targets(),
            'types' => array_map(static fn($k, $l): array => ['key' => $k, 'label' => $l], array_keys(MenuValidator::TYPES), array_values(MenuValidator::TYPES)),
            'limits' => ['top' => MenuValidator::MAX_TOP, 'children' => MenuValidator::MAX_CHILDREN, 'label' => 40, 'sub_items' => $loc === 'header'],
        ];
    }

    private static function location(array $params): string
    {
        $loc = (string) ($params['location'] ?? '');
        if (!isset(MenuValidator::LOCATIONS[$loc])) {
            Http::fail(404, 'not_found', 'That menu does not exist. Use header, footer_1 or footer_2.');
        }
        return $loc;
    }

    /** The error map must not have an empty key. */
    private static function fields(array $errors): array
    {
        if (isset($errors[''])) {
            $errors['appearance_pack'] ??= $errors[''];
            unset($errors['']);
        }
        return $errors;
    }
}
