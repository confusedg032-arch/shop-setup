<?php
declare(strict_types=1);

namespace App\Notifications;

use App\Core\Logger;
use PDO;

/**
 * The public Messenger webhook, used only to learn the owner's page-scoped ID. Pure logic here; the route (routes/admin_notifications.php) only
 * reads the request and writes the answer. Every POST is checked with the app secret (X-Hub-Signature-256, constant-time compare) before
 * anything is read or stored. Nothing here logs the body, the signature or a secret.
 */
final class MessengerWebhook
{
    public const MAX_BODY = 262144; // 256 KB; a real Messenger delivery is far smaller

    /**
     * GET handshake. Meta sends hub.mode=subscribe, hub.verify_token and hub.challenge and expects the challenge back.
     * @param array<string,string> $query raw query pairs, keys as sent ("hub.mode")
     * @return array{0:int,1:string} status and plain-text body
     */
    public static function verify(array $query, string $verifyToken): array
    {
        $mode = (string) ($query['hub.mode'] ?? $query['hub_mode'] ?? '');
        $token = (string) ($query['hub.verify_token'] ?? $query['hub_verify_token'] ?? '');
        $challenge = (string) ($query['hub.challenge'] ?? $query['hub_challenge'] ?? '');
        if ($verifyToken === '' || $mode !== 'subscribe' || !hash_equals($verifyToken, $token)) {
            return [403, 'Forbidden'];
        }
        // the challenge is echoed as plain text; allow only plain characters so nothing can be injected
        if (!preg_match('/^[A-Za-z0-9._-]{1,200}$/D', $challenge)) {
            return [400, 'Bad request'];
        }
        return [200, $challenge];
    }

    /** True when the header carries the correct HMAC-SHA256 of the raw body made with the app secret. */
    public static function signatureValid(string $rawBody, ?string $header, string $appSecret): bool
    {
        if ($appSecret === '' || $header === null || !str_starts_with($header, 'sha256=')) {
            return false;
        }
        $given = substr($header, 7);
        if (!preg_match('/^[0-9a-f]{64}$/iD', $given)) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $rawBody, $appSecret), strtolower($given));
    }

    /**
     * POST. $rawBody is exactly what arrived. Returns the HTTP status: 200 handled (including "nothing I care about"),
     * 403 bad or missing signature, 413 too big, 400 not JSON. The page-scoped IDs of people who wrote to this Page are stored.
     */
    public static function receive(string $rawBody, ?string $signature, Conf $conf, PDO $pdo, ?JsonTransport $http = null): int
    {
        if (strlen($rawBody) > self::MAX_BODY) {
            return 413;
        }
        if (!self::signatureValid($rawBody, $signature, trim($conf->get('fb_app_secret')))) {
            Logger::warning('Messenger webhook refused a request', ['reason' => 'bad_or_missing_signature']);
            return 403;
        }
        $j = json_decode($rawBody, true, 16);
        if (!is_array($j)) {
            return 400;
        }
        if (($j['object'] ?? '') !== 'page' || !is_array($j['entry'] ?? null)) {
            return 200; // some other product of the same app: nothing for us
        }
        $pageId = trim($conf->get('fb_page_id'));
        $contacts = new MessengerContacts($pdo);
        $looked = 0;
        foreach (array_slice($j['entry'], 0, 100) as $entry) {
            foreach (is_array($entry) && is_array($entry['messaging'] ?? null) ? array_slice($entry['messaging'], 0, 100) : [] as $ev) {
                if (!is_array($ev) || !isset($ev['message']) || !is_array($ev['message']) || !empty($ev['message']['is_echo'])) {
                    continue; // only messages people send to the Page; reads, deliveries and our own echoes are ignored
                }
                $sender = $ev['sender']['id'] ?? null;
                $recipient = $ev['recipient']['id'] ?? null;
                if (!is_string($sender) || !preg_match('/^[0-9]{5,30}$/D', $sender)) {
                    continue;
                }
                if ($pageId !== '' && (string) $recipient !== $pageId) {
                    continue; // a message to another Page that uses the same app
                }
                $ms = $ev['timestamp'] ?? null;
                $t = is_int($ms) || (is_string($ms) && ctype_digit($ms)) ? intdiv((int) $ms, 1000) : time();
                if ($t < 1_000_000_000 || $t > time() + 300) {
                    $t = time();
                }
                $name = null;
                if (!$contacts->exists($sender) && $http !== null && $looked < 3) {
                    $looked++;
                    $name = self::lookupName($http, $sender, trim($conf->get('fb_page_access_token')));
                }
                $contacts->record($sender, $name, $t);
            }
        }
        return 200;
    }

    /**
     * Display name from Meta's User Profile API, one short try. Not guaranteed: Meta may withhold it, and then the list shows the ID only.
     * shortcut: no retry and no caching, upgrade when names are needed for more than choosing yourself once.
     */
    private static function lookupName(JsonTransport $http, string $psid, string $token): ?string
    {
        if ($token === '') {
            return null;
        }
        try {
            $r = $http->getJson(Meta::url($psid . '?fields=first_name,last_name'), ['Authorization: Bearer ' . $token], 3, 4);
            $j = json_decode($r['body'], true);
            if ($r['status'] === 200 && is_array($j)) {
                $n = trim(((string) ($j['first_name'] ?? '')) . ' ' . ((string) ($j['last_name'] ?? '')));
                return $n === '' ? null : $n;
            }
        } catch (\Throwable $e) {
            // a missing name is fine
        }
        return null;
    }
}
