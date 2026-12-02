<?php
declare(strict_types=1);

namespace App\Appearance;

/** Reads config/appearance.php once: allowed fonts, legal token values, fixed CSS for each value. */
final class Config
{
    private static ?array $data = null;

    public static function all(): array
    {
        return self::$data ??= require APP_PATH . '/config/appearance.php';
    }

    /** @return array<string,array{label:string,family:string,file:string,fallback:string}> */
    public static function fonts(): array
    {
        return self::all()['fonts'];
    }

    /** @return array<string,string> value => label */
    public static function choices(string $token): array
    {
        return self::all()['choices'][$token];
    }

    /** Choice tokens: the token name in a pack and in the overrides. */
    public const CHOICE_TOKENS = ['radius', 'density', 'shadow', 'button_style', 'card_style', 'header_style'];

    public static function minContrast(): float
    {
        return (float) self::all()['min_contrast'];
    }
}
