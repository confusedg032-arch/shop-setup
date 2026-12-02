<?php
declare(strict_types=1);

namespace App\Orders;

use PDO;

/**
 * Order guard pipeline (foundation task F1).
 *
 * Checks OrderService runs before it saves anything. A guard gets the cleaned input, the
 * catalog-loaded lines and the PDO connection, and returns null (nothing to say) or one of:
 *   ['action' => 'flag', 'reason' => '...', 'points' => N]  — saved to order_flags with the order
 *   ['action' => 'block', 'message' => '...']               — refuse the order (customer-safe message)
 *
 * Guards are named, so a feature booted twice replaces its own guard instead of running it twice.
 */
final class OrderGuards
{
    /** @var array<string, \Closure> */
    private static array $guards = [];

    public static function register(string $name, \Closure $guard): void
    {
        self::$guards[$name] = $guard;
    }

    /**
     * Run every guard. The first block stops the pipeline; flags gathered before it are dropped
     * along with the order they would have described.
     *
     * @return array{block: ?string, flags: list<array{reason: string, points: int}>}
     */
    public static function run(array $clean, array $lines, PDO $pdo): array
    {
        $flags = [];
        foreach (self::$guards as $guard) {
            $r = $guard($clean, $lines, $pdo);
            $action = is_array($r) ? ($r['action'] ?? null) : null;
            if ($action === 'block') {
                return ['block' => (string) ($r['message'] ?? 'This order could not be placed.'), 'flags' => []];
            }
            if ($action === 'flag') {
                $flags[] = [
                    'reason' => mb_substr((string) ($r['reason'] ?? 'flagged'), 0, 255),
                    'points' => (int) ($r['points'] ?? 0),
                ];
            }
        }
        return ['block' => null, 'flags' => $flags];
    }

    /** For tests. */
    public static function reset(): void
    {
        self::$guards = [];
    }
}
