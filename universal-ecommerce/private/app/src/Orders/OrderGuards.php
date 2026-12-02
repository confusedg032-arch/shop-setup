<?php
declare(strict_types=1);

namespace App\Orders;

use PDO;

/**
 * Order guard pipeline (foundation task F1).
 *
 * A list of checks OrderService runs before it saves anything.
 * Each guard returns one of:
 *   ['action' => 'allow']                          — let the order through
 *   ['action' => 'flag', 'reason' => '...', 'points' => N]  — flag the order (saved to order_flags)
 *   ['action' => 'block', 'message' => '...']       — refuse the order (customer-safe message)
 *
 * Guards are registered with OrderGuards::register(fn (array $clean, array $lines, PDO $pdo): array => [...]).
 * Run with OrderGuards::run($clean, $lines, $pdo) which returns all guard results.
 */
final class OrderGuards
{
    /** @var \Closure[] */
    private static array $guards = [];

    /**
     * Register a guard check. The guard closure receives the cleaned input, the catalog-loaded lines,
     * and the PDO connection, and returns an array with one of:
     *   ['action' => 'allow']
     *   ['action' => 'flag', 'reason' => '...', 'points' => N]
     *   ['action' => 'block', 'message' => '...']
     */
    public static function register(\Closure $guard): void
    {
        self::$guards[] = $guard;
    }

    /**
     * Run all registered guard checks.
     *
     * @return array<int, array{action:string, reason?:string, points?:int, message?:string}>
     */
    public static function run(array $clean, array $lines, PDO $pdo): array
    {
        $results = [];
        foreach (self::$guards as $guard) {
            $r = $guard($clean, $lines, $pdo);
            if (is_array($r) && isset($r['action']) && in_array($r['action'], ['allow', 'flag', 'block'], true)) {
                $results[] = $r;
            }
        }
        return $results;
    }

    /** For tests. */
    public static function reset(): void
    {
        self::$guards = [];
    }
}