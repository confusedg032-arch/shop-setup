<?php
declare(strict_types=1);

namespace App\Notifications;

/**
 * Messenger Send API: POST /{page-id}/messages, plain text, messaging_type RESPONSE (https://developers.facebook.com/docs/messenger-platform/send-messages).
 *
 * The honest limit (Meta's Send API reference, checked 2026-11-19): a Page can message a person only after that person has messaged the Page,
 * and then only for 24 hours after their latest message. The tags that used to allow a later update (POST_PURCHASE_UPDATE, ACCOUNT_UPDATE,
 * CONFIRMED_EVENT_UPDATE) were removed; the HUMAN_AGENT tag allows 7 days but only for a person typing a reply, not for automatic messages, and
 * needs Meta's approval. So the only allowed alert is a RESPONSE inside the 24 hours. When Meta says the window is closed we say so plainly and
 * do not retry on a timer; the owner writes to the Page and presses "Retry notification" on the order.
 */
final class MessengerChannel implements Channel
{
    /** Messenger allows 2000 characters per text; we stay well below. */
    public const CUT_AT = 1900;

    public function __construct(private Conf $conf, private JsonTransport $http)
    {
    }

    public function name(): string
    {
        return 'messenger';
    }

    public function label(): string
    {
        return 'Messenger';
    }

    public function isReady(): bool
    {
        return $this->conf->on('fb_enabled') && trim($this->conf->get('fb_page_id')) !== '' && trim($this->conf->get('fb_page_access_token')) !== '' && trim($this->conf->get('fb_owner_psid')) !== '';
    }

    public function secrets(): array
    {
        return [trim($this->conf->get('fb_page_access_token')), trim($this->conf->get('fb_app_secret')), trim($this->conf->get('fb_webhook_verify_token'))];
    }

    public function send(Message $message): SendResult
    {
        $page = trim($this->conf->get('fb_page_id'));
        $token = trim($this->conf->get('fb_page_access_token'));
        $psid = trim($this->conf->get('fb_owner_psid'));
        if ($page === '' || $token === '' || $psid === '') {
            return SendResult::fail('Messenger is not set up yet. Fill in the page ID and the page access token, and choose yourself in the list of people who messaged your Page.', false);
        }
        $r = $this->http->postJson(Meta::url($page . '/messages'), [
            'recipient' => ['id' => $psid],
            'messaging_type' => 'RESPONSE',
            'message' => ['text' => TelegramChannel::cut($message->text, self::CUT_AT)],
        ], ['Authorization: Bearer ' . $token], 5, 10);

        if ($r['status'] === 0) {
            return SendResult::fail('Could not reach Messenger (' . Redactor::clean($r['error'], $this->secrets(), 120) . '). We will try again.', true);
        }
        $j = json_decode($r['body'], true);
        $j = is_array($j) ? $j : [];
        if ($r['status'] >= 200 && $r['status'] < 300 && !isset($j['error']) && !empty($j['message_id'])) {
            return SendResult::ok();
        }
        return self::mapError($r['status'], $j, $this->secrets());
    }

    /** @param array<string,mixed> $j decoded answer, may be empty @param string[] $secrets */
    public static function mapError(int $status, array $j, array $secrets = []): SendResult
    {
        [$code, $sub, $msg] = Meta::error($j);
        $low = strtolower($msg);
        switch (true) {
            case $code === 190:
                return SendResult::fail('Messenger did not accept the page access token. It is wrong or has expired. Make a new Page access token in your Meta app and save it here.', false);
            case $sub === 2018278 || str_contains($low, 'allowed window') || str_contains($low, 'outside of allowed'):
                return SendResult::fail('The 24-hour window is closed. Messenger only lets your Page message you within 24 hours after you last wrote to it. Send your Page any message, then press "Retry notification" on the order.', false);
            case $code === 551 || $sub === 1545041 || $sub === 2018108:
                return SendResult::fail('Messenger says you cannot be reached right now. Open the chat with your Page, send it a message, then retry.', false);
            case $sub === 2018001 || ($code === 100 && (str_contains($low, 'no matching user') || str_contains($low, 'invalid user'))):
                return SendResult::fail('Messenger cannot find that person. Choose yourself again in the list of people who messaged your Page.', false);
            case $code === 200 || $code === 10 || $code === 299:
                return SendResult::fail('The token is not allowed to send messages for this Page. Check that the Page access token belongs to this Page and has the permission pages_messaging.', false);
            case in_array($code, [4, 17, 32, 613], true) || $status === 429:
                return SendResult::fail('Messenger asked us to slow down. We will try again later.', true, 60);
            case $code === 1 || $code === 2 || $status >= 500:
                return SendResult::fail('Messenger had a problem on its side. We will try again.', true);
            case $code === 100 && (str_contains($low, 'does not exist') || str_contains($low, 'cannot be loaded') || str_contains($low, 'missing permissions')):
                return SendResult::fail('Messenger cannot find the page ID, or the token has no access to it. Check the page ID and the token.', false);
        }
        $why = $msg !== '' ? ': ' . Redactor::clean($msg, $secrets, 100) : '.';
        return SendResult::fail('Messenger refused the message' . ($code ? " (code $code)" : '') . $why, false);
    }
}
