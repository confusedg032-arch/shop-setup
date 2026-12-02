<?php
declare(strict_types=1);

namespace App\Core;

/** Server checks shown by the installer. */
final class Requirements
{
    /**
     * @return array<int,array{label:string,ok:bool,help:string}>
     */
    public static function check(string $privatePath): array
    {
        $rows = [];
        $rows[] = [
            'label' => 'PHP version 8.1 or newer',
            'ok' => PHP_VERSION_ID >= 80100,
            'help' => 'This server runs PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '. Ask your host to switch the site to PHP 8.1 or newer.',
        ];
        $ext = [
            'pdo_mysql' => 'database access',
            'openssl' => 'encryption of saved keys',
            'mbstring' => 'text handling',
            'curl' => 'talking to payment and message services',
            'json' => 'data format',
            'fileinfo' => 'checking uploaded files',
        ];
        foreach ($ext as $name => $why) {
            $rows[] = [
                'label' => "PHP extension \"$name\" ($why)",
                'ok' => extension_loaded($name),
                'help' => "Turn on \"$name\" in your hosting panel (look for PHP extensions or PHP configuration).",
            ];
        }
        $gcm = function_exists('openssl_get_cipher_methods') && in_array('aes-256-gcm', array_map('strtolower', openssl_get_cipher_methods()), true);
        $rows[] = [
            'label' => 'Strong encryption (AES-256-GCM) is available',
            'ok' => $gcm,
            'help' => 'Ask your host to update OpenSSL for PHP.',
        ];

        $storage = $privatePath . '/storage';
        foreach (['', '/logs', '/sessions', '/cache'] as $sub) {
            $dir = $storage . $sub;
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $rows[] = [
                'label' => 'Folder can be written: private/storage' . $sub,
                'ok' => is_dir($dir) && is_writable($dir),
                'help' => 'Change the folder permissions to 775 (or 755 if your host runs PHP as your own user) in the file manager.',
            ];
        }
        $env = $privatePath . '/.env';
        $rows[] = [
            'label' => 'The settings file private/.env can be created',
            'ok' => is_file($env) ? is_writable($env) : is_writable($privatePath),
            'help' => 'Make the private folder writable during installation, then you can set it back.',
        ];
        return $rows;
    }

    /** @param array<int,array{ok:bool}> $rows */
    public static function allPass(array $rows): bool
    {
        foreach ($rows as $r) {
            if (!$r['ok']) {
                return false;
            }
        }
        return true;
    }
}
