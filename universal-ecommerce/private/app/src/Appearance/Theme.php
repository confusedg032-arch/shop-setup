<?php
declare(strict_types=1);

namespace App\Appearance;

/**
 * Pack + owner overrides = final tokens. Pure (no database, no files).
 * Overrides use short names: primary_color, accent_color, heading_font, body_font, radius, density, button_style. '' = use the pack's value.
 */
final class Theme
{
    public const OVERRIDE_KEYS = ['primary_color', 'accent_color', 'heading_font', 'body_font', 'radius', 'density', 'button_style'];

    /**
     * @param array<string,mixed> $over
     * @return array{tokens:array,notices:string[],errors:array<string,string>} errors are keyed by the override's short name
     */
    public static function resolve(array $pack, array $over): array
    {
        $t = $pack['tokens'];
        $colors = $t['colors'];
        $notices = [];
        $errors = [];

        foreach ($over as $k => $v) {
            if (!in_array($k, self::OVERRIDE_KEYS, true)) {
                $errors[(string) $k] = 'This override does not exist.';
            }
        }
        foreach (['primary_color' => 'primary', 'accent_color' => 'accent'] as $k => $slot) {
            $v = $over[$k] ?? '';
            if ($v === '' || $v === null) {
                continue;
            }
            if (!Contrast::isHex($v)) {
                $errors[$k] = 'Use a colour like #1a2b3c (a # and six letters or digits).';
                continue;
            }
            $colors[$slot] = strtolower($v);
        }
        foreach (['heading_font', 'body_font'] as $k) {
            $v = $over[$k] ?? '';
            if ($v === '' || $v === null) {
                continue;
            }
            if (!is_string($v) || !isset(Config::fonts()[$v])) {
                $errors[$k] = 'Choose one of the fonts in the list.';
                continue;
            }
            $t[$k] = $v;
        }
        foreach (['radius' => 'radius', 'density' => 'density', 'button_style' => 'button_style'] as $k => $token) {
            $v = $over[$k] ?? '';
            if ($v === '' || $v === null) {
                continue;
            }
            if (!is_string($v) || !isset(Config::choices($token)[$v])) {
                $errors[$k] = 'Choose one of the options in the list.';
                continue;
            }
            $t[$token] = $v;
        }

        $min = Config::minContrast();
        // Text on the primary colour: keep the pack's colour if it is readable, else black or white (and say so).
        if (Contrast::ratio($colors['on_primary'], $colors['primary']) < $min) {
            $colors['on_primary'] = Contrast::readableOn($colors['primary']);
            $name = $colors['on_primary'] === '#000000' ? 'black' : 'white';
            $notices[] = "The text on buttons and other primary-coloured areas was changed to $name so it stays easy to read on your primary colour.";
        }
        // Body text must always be readable on the page and on cards. Overrides cannot touch these colours, so this guards a bad pack.
        foreach (['text', 'muted'] as $fg) {
            foreach (['background', 'surface'] as $bg) {
                if (Contrast::ratio($colors[$fg], $colors[$bg]) < $min) {
                    $errors['_text'] = 'Body text would not be readable (contrast below ' . $min . ' to 1). Nothing was changed.';
                }
            }
        }
        // The accent colour is used for small text (prices, labels, links), so it must be readable on the page and on cards.
        foreach (['background', 'surface'] as $bg) {
            if (Contrast::ratio($colors['accent'], $colors[$bg]) < $min && !isset($errors['accent_color'])) {
                $errors['accent_color'] = 'Text in this colour would be hard to read on your page background (contrast ' . number_format(Contrast::ratio($colors['accent'], $colors[$bg]), 1) . ' to 1, at least ' . $min . ' needed). Choose a darker or lighter colour.';
            }
        }
        // Primary used as text (links, outline buttons): when it is too close to the background, use the normal text colour for those.
        $primaryText = $colors['primary'];
        if (Contrast::ratio($colors['primary'], $colors['background']) < $min || Contrast::ratio($colors['primary'], $colors['surface']) < $min) {
            $primaryText = $colors['text'];
            if (($over['primary_color'] ?? '') !== '') {
                $notices[] = 'Your primary colour is too light (or too dark) to use for links and outline buttons on this page, so those use the normal text colour. Filled buttons still use your primary colour.';
            }
        }
        $colors['primary_text'] = $primaryText;
        $t['colors'] = $colors;
        return ['tokens' => $t, 'notices' => $notices, 'errors' => $errors];
    }

    /**
     * Every CSS custom property for the tokens. Values come only from the fixed lists in config/appearance.php or from checked #rrggbb colours.
     * @return array<string,string> property => value
     */
    public static function vars(array $tokens): array
    {
        $cfg = Config::all();
        $v = [];
        foreach ($cfg['colors'] as $key => $prop) {
            $v[$prop] = $tokens['colors'][$key];
        }
        $v['--color-primary-text'] = $tokens['colors']['primary_text'];
        $fonts = Config::fonts();
        foreach (['heading' => 'heading_font', 'body' => 'body_font'] as $name => $tk) {
            $f = $fonts[$tokens[$tk]];
            $v['--font-' . $name] = '"' . $f['family'] . '", ' . $f['fallback'];
        }
        [$sm, $md, $lg] = $cfg['css']['radius'][$tokens['radius']];
        $v['--radius-sm'] = $sm;
        $v['--radius-md'] = $md;
        $v['--radius-lg'] = $lg;
        $v['--button-radius'] = $tokens['button_style'] === 'pill' ? '9999px' : $md;
        $v['--space-unit'] = $cfg['css']['density'][$tokens['density']];
        [$card, $pop] = $cfg['css']['shadow'][$tokens['shadow']];
        $v['--shadow-card'] = $card;
        $v['--shadow-pop'] = $pop;
        return $v;
    }
}
