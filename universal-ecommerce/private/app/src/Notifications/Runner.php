<?php
declare(strict_types=1);

namespace App\Notifications;

use App\Core\App;
use App\Core\Env;
use App\Core\Logger;
use App\Settings\SettingsService;

/**
 * Builds the engine from the live settings and decides WHEN to send:
 *  - after the response has gone out, when the host allows it (fastcgi_finish_request), otherwise at the end of the request
 *    with short time limits (connect 5 s, total 10 s per channel);
 *  - due retries are also run at the end of some requests ("opportunistic", at most once a minute), because shared hosting may have no cron.
 * A real cron job can run bin/notify-run.php instead (see CONVENTIONS.md).
 */
final class Runner
{
    /** @var int[] */
    private static array $queue = [];
    private static bool $registered = false;
    private static bool $defer = true;
    private static ?NotificationService $override = null;

    /** The channels (task 09 added WhatsApp, one per owner number, and Messenger). */
    public static function service(): NotificationService
    {
        if (self::$override !== null) {
            return self::$override;
        }
        $conf = new Conf();
        $svc = SettingsService::make();
        $cfg = $svc->config();
        $builder = new MessageBuilder(App::db(), $cfg['shop_name'], $cfg['shop_timezone'], (string) Env::get('APP_URL', ''));
        $curl = new CurlTransport();
        $channels = [new TelegramChannel($conf, $curl), new EmailChannel($conf), new MessengerChannel($conf, $curl)];
        $members = [];
        for ($i = 1; $i <= WhatsAppChannel::SLOTS; $i++) { // one WhatsApp channel per owner number
            $channels[] = new WhatsAppChannel($conf, $curl, App::db(), $i);
            $members[] = 'whatsapp_' . $i;
        }
        return new NotificationService(App::db(), $channels, $builder, static fn(): array => $svc->typed('notification_routes'), null, ['whatsapp' => ['label' => 'WhatsApp', 'members' => $members]]);
    }

    /** For tests: use this engine and send immediately (no shutdown function). */
    public static function useForTesting(?NotificationService $svc, bool $defer = false): void
    {
        self::$override = $svc;
        self::$defer = $defer;
        self::$queue = [];
    }

    /** Raise an alert and arrange for it to be sent. Never throws. */
    public static function raise(string $event, int $orderId): void
    {
        try {
            $ids = self::service()->raise($event, $orderId);
            if ($ids) {
                self::queue($ids);
            }
        } catch (\Throwable $e) {
            Logger::error('Could not raise notification', ['event' => $event, 'error' => get_class($e)]);
        }
    }

    /** @param int[] $ids */
    public static function queue(array $ids): void
    {
        self::$queue = array_merge(self::$queue, $ids);
        if (!self::$defer || PHP_SAPI === 'cli') {
            self::flush();
            return;
        }
        self::register();
    }

    /** Run due retries at the end of this request, but at most once a minute. */
    public static function opportunistic(): void
    {
        try {
            $mark = (defined('PRIVATE_PATH') ? PRIVATE_PATH . '/storage' : sys_get_temp_dir()) . '/notify-last-run';
            if (is_file($mark) && time() - (int) filemtime($mark) < 60) {
                return;
            }
            @touch($mark);
            if (!self::$defer || PHP_SAPI === 'cli') {
                self::flush();
                return;
            }
            self::register();
        } catch (\Throwable $e) {
            Logger::error('Opportunistic notification run failed to start', ['error' => get_class($e)]);
        }
    }

    public static function flush(): void
    {
        try {
            @set_time_limit(60);
            $svc = self::service();
            foreach (array_unique(self::$queue) as $id) {
                $svc->deliver((int) $id);
            }
            self::$queue = [];
            $svc->runDue(10);
        } catch (\Throwable $e) {
            Logger::error('Notification run failed', ['error' => get_class($e)]);
        }
    }

    private static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        register_shutdown_function(static function (): void {
            ignore_user_abort(true);
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request(); // the customer already has the answer; sending continues quietly
            }
            self::flush();
        });
    }
}
