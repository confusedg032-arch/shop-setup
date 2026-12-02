<?php
declare(strict_types=1);

namespace App\Notifications\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Auth\HttpResult;
use App\Core\App;
use App\Notifications\Conf;
use App\Notifications\CurlTransport;
use App\Notifications\MessengerContacts;
use App\Notifications\MessengerWebhook;
use App\Notifications\WhatsAppTemplate;
use App\Settings\SettingsService;

/** Task 09 routes: the public Messenger webhook, the list of recent contacts, "this is me", and the WhatsApp template text. */
final class MessengerController
{
    // ---- public webhook (Meta calls it: no login, no CSRF; the signature is the protection) ------------------------

    /** GET /webhooks/messenger */
    public static function webhookVerify(array $params, array $auth): void
    {
        [$status, $body] = MessengerWebhook::verify(self::rawQuery(), (string) (new Conf())->get('fb_webhook_verify_token'));
        self::plain($status, $body);
    }

    /** POST /webhooks/messenger */
    public static function webhookReceive(array $params, array $auth): void
    {
        $in = fopen('php://input', 'rb');
        $raw = $in ? (string) stream_get_contents($in, MessengerWebhook::MAX_BODY + 1) : '';
        if ($in) {
            fclose($in);
        }
        $status = MessengerWebhook::receive($raw, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null, new Conf(), App::db(), new CurlTransport());
        self::plain($status, $status === 200 ? 'EVENT_RECEIVED' : 'Refused');
    }

    /** PHP turns "hub.mode" into "hub_mode" in $_GET, so read the raw query string. @return array<string,string> */
    private static function rawQuery(): array
    {
        $out = [];
        foreach (explode('&', (string) ($_SERVER['QUERY_STRING'] ?? '')) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $out[urldecode($k)] = urldecode($v);
        }
        return $out;
    }

    /** Tests set this so the plain-text answer is thrown as an HttpResult (payload ['plain' => text]) instead of being printed. */
    public static bool $captureForTests = false;

    /** Meta wants the challenge as the bare response body, so this answer is plain text and not the usual JSON envelope. */
    private static function plain(int $status, string $body): never
    {
        if (self::$captureForTests) {
            throw new HttpResult($status, ['plain' => $body]);
        }
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo $body;
        exit;
    }

    // ---- admin ------------------------------------------------------------------------------------------------

    /** GET /admin/messenger/contacts: the 20 newest people who messaged the Page, plus which one is chosen. */
    public static function contacts(array $params, array $auth): void
    {
        $chosen = trim((new Conf())->get('fb_owner_psid'));
        $items = array_map(static fn(array $c): array => $c + ['is_owner' => $c['psid'] === $chosen], (new MessengerContacts(App::db()))->recent());
        Http::ok(['items' => $items, 'owner_set' => $chosen !== '']);
    }

    /** POST /admin/messenger/owner   body: { "psid": "..." } only a person from the list can be chosen. */
    public static function chooseOwner(array $params, array $auth): void
    {
        $psid = Http::str(Http::body(), 'psid');
        if (!preg_match('/^[0-9]{5,30}$/D', $psid)) {
            Http::fail(422, 'validation_failed', 'Choose a person from the list.', ['psid' => 'Choose a person from the list.']);
        }
        if (!(new MessengerContacts(App::db()))->exists($psid)) {
            Http::fail(404, 'not_found', 'That person is no longer in the list. Ask them to message your Page again, then reload.');
        }
        $svc = SettingsService::make();
        [$clean, $clear, $errors] = $svc->validateGroup('messenger', ['fb_owner_psid' => $psid], null);
        if ($errors) {
            Http::fail(422, 'validation_failed', 'That ID cannot be used.', $errors);
        }
        $uid = (int) $auth['user']['id'];
        $svc->apply('messenger', $clean, $clear, $uid);
        Audit::log(Audit::MESSENGER_OWNER_CHOSEN, $uid, 'messenger owner chosen');
        Http::ok(['owner_set' => true]);
    }

    /** GET /admin/notifications/whatsapp/template: the text to create in Meta. Nothing secret in it. */
    public static function template(array $params, array $auth): void
    {
        Http::ok(WhatsAppTemplate::describe());
    }
}
