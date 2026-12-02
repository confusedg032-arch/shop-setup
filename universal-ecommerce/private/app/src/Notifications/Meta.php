<?php
declare(strict_types=1);

namespace App\Notifications;

/**
 * The one place that knows which Graph API version we call (WhatsApp Cloud API and the Messenger Send API share it).
 * To move to a newer version, change GRAPH_VERSION here and nothing else. Checked against Meta's changelog on 2026-11-19:
 * v26.0 is the newest, v25.0 is still supported (https://developers.facebook.com/docs/graph-api/changelog).
 */
final class Meta
{
    public const GRAPH_VERSION = 'v25.0';
    public const GRAPH_BASE = 'https://graph.facebook.com';

    /** @param string $path for example "123456/messages" (no leading slash) */
    public static function url(string $path): string
    {
        return self::GRAPH_BASE . '/' . self::GRAPH_VERSION . '/' . ltrim($path, '/');
    }

    /**
     * Turns Meta's error answer into [code, subcode, message]. Meta wraps every error as {"error":{"message","code","error_subcode",...}}.
     * @param array<string,mixed> $json
     * @return array{0:int,1:int,2:string}
     */
    public static function error(array $json): array
    {
        $e = is_array($json['error'] ?? null) ? $json['error'] : [];
        return [(int) ($e['code'] ?? 0), (int) ($e['error_subcode'] ?? 0), (string) ($e['message'] ?? '')];
    }
}
