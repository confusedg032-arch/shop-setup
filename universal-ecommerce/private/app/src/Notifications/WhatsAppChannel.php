<?php
declare(strict_types=1);

namespace App\Notifications;

use PDO;

/**
 * WhatsApp Cloud API: POST /{phone-number-id}/messages with a template message (https://developers.facebook.com/docs/whatsapp/cloud-api/reference/messages).
 * An alert starts the conversation, so only an approved template may be used; free text works only inside 24 hours after the owner
 * last wrote to the business number. One instance per owner number ("slot"), so each number has its own outbox row and retries.
 * Messages go out only; there is no webhook.
 */
final class WhatsAppChannel implements Channel, Slot
{
    public const SLOTS = 3;

    public function __construct(private Conf $conf, private JsonTransport $http, private PDO $pdo, private int $slot)
    {
    }

    public function name(): string
    {
        return 'whatsapp_' . $this->slot;
    }

    public function label(): string
    {
        $n = $this->number();
        return $n === null ? 'WhatsApp' : 'WhatsApp (' . PhoneNumber::mask($n) . ')';
    }

    public function occupied(): bool
    {
        return $this->number() !== null;
    }

    public function isReady(): bool
    {
        return $this->conf->on('wa_enabled') && $this->number() !== null && $this->missing() === '';
    }

    public function secrets(): array
    {
        return [trim($this->conf->get('wa_access_token'))];
    }

    /** The owner number of this slot, in international digits, or null. */
    private function number(): ?string
    {
        return PhoneNumber::parse($this->conf->get('wa_owner_numbers'))[$this->slot - 1] ?? null;
    }

    /** What is still missing, in plain words ('' = nothing). */
    private function missing(): string
    {
        foreach (['wa_phone_number_id' => 'the phone number ID', 'wa_access_token' => 'the access token', 'wa_template_name' => 'the template name'] as $k => $what) {
            if (trim($this->conf->get($k)) === '') {
                return $what;
            }
        }
        return '';
    }

    public function send(Message $message): SendResult
    {
        $to = $this->number();
        $miss = $this->missing();
        if ($to === null || $miss !== '') {
            return SendResult::fail('WhatsApp is not set up yet. Fill in ' . ($miss !== '' ? $miss : 'the owner number') . '.', false);
        }
        $token = trim($this->conf->get('wa_access_token'));
        $lang = trim($this->conf->get('wa_template_language')) ?: WhatsAppTemplate::DEFAULT_LANGUAGE;
        $params = array_map(static fn(string $t): array => ['type' => 'text', 'text' => $t], WhatsAppTemplate::values($this->pdo, $message));

        $r = $this->http->postJson(Meta::url(trim($this->conf->get('wa_phone_number_id')) . '/messages'), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => [
                'name' => trim($this->conf->get('wa_template_name')),
                'language' => ['code' => $lang],
                'components' => [['type' => 'body', 'parameters' => $params]],
            ],
        ], ['Authorization: Bearer ' . $token], 5, 10);

        if ($r['status'] === 0) {
            return SendResult::fail('Could not reach WhatsApp (' . Redactor::clean($r['error'], [$token], 120) . '). We will try again.', true);
        }
        $j = json_decode($r['body'], true);
        $j = is_array($j) ? $j : [];
        if ($r['status'] >= 200 && $r['status'] < 300 && !isset($j['error']) && !empty($j['messages'][0]['id'])) {
            return SendResult::ok();
        }
        return self::mapError($r['status'], $j, $token);
    }

    /**
     * Meta's error codes in plain words. Codes are from Meta's Cloud API error list (checked 2026-11-19, see HANDOVER-09).
     * @param array<string,mixed> $j decoded answer, may be empty
     */
    public static function mapError(int $status, array $j, string $token = ''): SendResult
    {
        [$code, $sub, $msg] = Meta::error($j);
        $low = strtolower($msg);
        switch (true) {
            case $code === 190 || $sub === 463 || $sub === 467:
                return SendResult::fail('WhatsApp did not accept the access token. It is wrong or has expired. Make a new token from your System User in Meta Business and save it here.', false);
            case $code === 10 || ($code >= 200 && $code <= 299):
                return SendResult::fail('The access token is not allowed to send WhatsApp messages. In Meta Business give the System User full control of the WhatsApp account and the permission whatsapp_business_messaging, then make a new token.', false);
            case $code === 132001:
                return SendResult::fail('WhatsApp cannot find the template, or it is not approved yet, or the language does not match. Check the template name and language here against the Templates page in Meta.', false);
            case $code === 132000 || $code === 132012 || $code === 132018 || $code === 132021:
                return SendResult::fail('The template in Meta does not match the one this shop sends (a different number of variables). Create the template again with exactly the text shown on this page.', false);
            case $code === 132015 || $code === 132016:
                return SendResult::fail('Meta has paused or disabled this template. Open it in Meta, fix the quality problem or create a new template, and put its name here.', false);
            case $code === 131030:
                return SendResult::fail('This number is not on the allowed list. While the WhatsApp app is in test mode you can only message numbers you added in the API Setup page in Meta. Add this number there and confirm the code.', false);
            case $code === 131047:
                return SendResult::fail('WhatsApp only allows free text within 24 hours after you last wrote to the business number, and this shop sends a template instead. Check the template name here.', false);
            case $code === 131026:
                return SendResult::fail('WhatsApp could not deliver to this number. Check that it is right, has WhatsApp installed, and has accepted the latest WhatsApp terms.', false);
            case $code === 131042 || $code === 131031 || $code === 131053:
                return SendResult::fail('Your WhatsApp Business account has a billing or account problem. Open the account in Meta Business and fix what it asks for.', false);
            case in_array($code, [4, 17, 32, 613, 130429, 131056, 80007], true) || $status === 429:
                return SendResult::fail('WhatsApp asked us to slow down. We will try again later.', true, 60);
            case $code === 131000 || $code === 131016 || $code === 2 || $code === 1 || $status >= 500:
                return SendResult::fail('WhatsApp had a problem on its side. We will try again.', true);
            case $code === 100 && (str_contains($low, 'does not exist') || str_contains($low, 'cannot be loaded') || str_contains($low, 'missing permissions')):
                return SendResult::fail('WhatsApp cannot find the phone number ID, or the access token has no access to it. Copy the phone number ID again from the API Setup page in Meta.', false);
        }
        $why = $msg !== '' ? ': ' . Redactor::clean($msg, [$token], 100) : '.';
        return SendResult::fail('WhatsApp refused the message' . ($code ? " (code $code)" : '') . $why, false);
    }
}
