<?php
declare(strict_types=1);

use App\Auth\Bridge;
use App\Auth\Guard;
use App\Http\Router;
use App\Notifications\Admin\MessengerController as M;
use App\Notifications\Admin\NotificationsController as N;
use App\Notifications\Wiring;

require_once dirname(__DIR__) . '/Auth/bootstrap.php';

// Task 08. The front controller loads this file on every API request, so the order hooks are wired for checkout too.
return static function (Router $r): void {
    Bridge::useRouter($r);
    Wiring::register();
    $b = '/api/v1/admin';
    $settings = ['permission' => 'notifications.settings'];

    Guard::route('POST', "$b/notifications/test/{channel:[a-z]+}", $settings, [N::class, 'test']);
    Guard::route('GET', "$b/notifications/outbox", $settings, [N::class, 'outbox']);
    // task 09: WhatsApp template text, Messenger contacts and "this is me"
    Guard::route('GET', "$b/notifications/whatsapp/template", $settings, [M::class, 'template']);
    Guard::route('GET', "$b/messenger/contacts", $settings, [M::class, 'contacts']);
    Guard::route('POST', "$b/messenger/owner", $settings, [M::class, 'chooseOwner']);
    // task 09: Meta calls these two. No login and no CSRF (Meta has neither); every POST must carry a valid signature.
    Guard::route('GET', '/api/v1/webhooks/messenger', ['public' => true], [M::class, 'webhookVerify']);
    Guard::route('POST', '/api/v1/webhooks/messenger', ['public' => true, 'csrf' => false], [M::class, 'webhookReceive']);
    // staff may retry: it needs orders.manage, not notifications.settings
    Guard::route('POST', "$b/orders/{id:\\d+}/notifications/retry", ['permission' => 'orders.manage'], [N::class, 'retryOrder']);
};
