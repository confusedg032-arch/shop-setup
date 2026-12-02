<?php
declare(strict_types=1);

namespace App\Providers;

use App\Core\App;
use App\Core\Logger;
use App\Notifications\Redactor;
use PDO;

/**
 * The one way the shop talks to a courier or an SMS gateway (foundation F3).
 *
 * It finds the provider chosen in settings, gives the add-ons a place to book and send, and writes
 * every call to provider_calls. A provider that is not chosen, not built in, or that throws can
 * never take an order down with it: the caller gets a failed result with plain words for the owner.
 */
final class ProviderService
{
    public const KINDS = ['courier', 'sms'];

    public function __construct(private PDO $pdo, private ProviderSettings $settings)
    {
    }

    public static function make(): self
    {
        return new self(App::db(), ProviderSettings::default());
    }

    public function courier(): ?CourierProvider
    {
        $name = $this->settings->courier();
        return $name === '' ? null : Registry::courierInstance($name, $this->settings);
    }

    public function sms(): ?SmsProvider
    {
        $name = $this->settings->sms();
        return $name === '' ? null : Registry::smsInstance($name, $this->settings);
    }

    /** A provider is chosen for this kind and this shop knows how to talk to it. */
    public function ready(string $kind): bool
    {
        return $this->instance($kind) !== null;
    }

    public function book(array $order): ProviderResult
    {
        $p = $this->courier();
        return $p === null ? ProviderResult::fail($this->notSetUp('courier')) : $this->attempt($p, 'book', static fn(): ProviderResult => $p->book($order));
    }

    public function track(string $consignment): ProviderResult
    {
        $p = $this->courier();
        return $p === null ? ProviderResult::fail($this->notSetUp('courier')) : $this->attempt($p, 'track', static fn(): ProviderResult => $p->track($consignment));
    }

    public function sendSms(string $phone, string $text): ProviderResult
    {
        $p = $this->sms();
        return $p === null ? ProviderResult::fail($this->notSetUp('sms')) : $this->attempt($p, 'send', static fn(): ProviderResult => $p->send($phone, $text));
    }

    /** What the test button calls. The result is saved like any other call, with the person who pressed it. */
    public function test(string $kind, ?int $userId = null): ProviderResult
    {
        $p = $this->instance($kind);
        if ($p === null) {
            return ProviderResult::fail($this->notSetUp($kind));
        }
        return $this->attempt($p, 'test', static fn(): ProviderResult => $p->test(), $userId);
    }

    /** What this shop can talk to, for the owner's settings screen. */
    public function available(string $kind): array
    {
        $names = $kind === 'courier' ? Registry::courierNames() : Registry::smsNames();
        $active = $kind === 'courier' ? $this->settings->courier() : $this->settings->sms();
        $out = [];
        foreach ($names as $name) {
            $p = $kind === 'courier' ? Registry::courierInstance($name, $this->settings) : Registry::smsInstance($name, $this->settings);
            $out[] = ['name' => $name, 'label' => $p?->label() ?? $name, 'active' => $name === $active];
        }
        return $out;
    }

    /** The last calls of one kind (or all), newest first. Errors are already cleaned. */
    public function calls(string $kind = '', int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $where = in_array($kind, self::KINDS, true) ? 'WHERE kind = ?' : '';
        $st = $this->pdo->prepare("SELECT kind, provider, action, reference, ok, error, duration_ms, created_at FROM provider_calls $where ORDER BY id DESC LIMIT $limit");
        $st->execute($where === '' ? [] : [$kind]);
        $iso = static fn(string $t): ?string => ($t === '' || ($u = strtotime($t . ' UTC')) === false) ? null : gmdate('Y-m-d\TH:i:s\Z', $u);
        return array_map(static fn(array $r): array => [
            'kind' => (string) $r['kind'],
            'provider' => (string) $r['provider'],
            'action' => (string) $r['action'],
            'reference' => $r['reference'] === null ? null : (string) $r['reference'],
            'ok' => (int) $r['ok'] === 1,
            'error' => $r['error'] === null ? null : (string) $r['error'],
            'duration_ms' => (int) $r['duration_ms'],
            'created_at' => $iso((string) $r['created_at']),
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Tests this person pressed for this kind in the last minute, for the test button's limit. */
    public function recentTests(string $kind, int $userId, int $seconds = 60): int
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM provider_calls WHERE kind = ? AND action = 'test' AND user_id = ? AND created_at >= ?");
        $st->execute([$kind, $userId, gmdate('Y-m-d H:i:s', time() - $seconds)]);
        return (int) $st->fetchColumn();
    }

    /** The chosen provider of one kind, or null when none is chosen or the shop cannot talk to it. */
    private function instance(string $kind): CourierProvider|SmsProvider|null
    {
        return match ($kind) {
            'courier' => $this->courier(),
            'sms' => $this->sms(),
            default => null,
        };
    }

    /** Run one call, then save it. Nothing a provider does may escape as an exception. */
    private function attempt(CourierProvider|SmsProvider $p, string $action, \Closure $call, ?int $userId = null): ProviderResult
    {
        $started = microtime(true);
        try {
            $r = $call();
        } catch (\Throwable $e) {
            Logger::error('Provider call failed unexpectedly', ['provider' => $p->name(), 'action' => $action, 'class' => get_class($e)]);
            $r = ProviderResult::fail('The provider answered with an unexpected error. Check the settings and try again.', true);
        }
        // Secrets are only needed to clean a failed message, so a successful call never reads them.
        $this->record($p instanceof CourierProvider ? 'courier' : 'sms', $p->name(), $action, $r, $r->ok ? [] : $p->secrets(), (int) round((microtime(true) - $started) * 1000), $userId);
        return $r;
    }

    /** @param string[] $secrets */
    private function record(string $kind, string $provider, string $action, ProviderResult $r, array $secrets, int $ms, ?int $userId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        try {
            $this->pdo->prepare('INSERT INTO provider_calls (kind, provider, action, reference, ok, error, duration_ms, user_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$kind, mb_substr($provider, 0, 40), $action, $r->reference === null ? null : mb_substr($r->reference, 0, 100), $r->ok ? 1 : 0,
                    $r->ok ? null : Redactor::clean($r->error, $secrets, 255), max(0, $ms), $userId, $now, $now]);
        } catch (\Throwable $e) {
            // A call log the shop cannot write is not worth losing the booking over.
            Logger::error('Could not save a provider call', ['provider' => $provider, 'action' => $action, 'class' => get_class($e)]);
        }
    }

    private function notSetUp(string $kind): string
    {
        return $kind === 'courier'
            ? 'No courier is set up. Choose one under Settings, save its details, then try again.'
            : 'No SMS gateway is set up. Choose one under Settings, save its details, then try again.';
    }
}
