<?php
declare(strict_types=1);

namespace App\Notifications;

/**
 * Telegram Bot API, sendMessage with HTML formatting (https://core.telegram.org/bots/api#sendmessage).
 * Text limit is 4096 characters after formatting is parsed; we cut the plain text at CUT_AT first, then escape.
 * Messages go out only; there is no webhook.
 */
final class TelegramChannel implements Channel
{
    public const CUT_AT = 3800;

    public function __construct(private Conf $conf, private HttpTransport $http)
    {
    }

    public function name(): string
    {
        return 'telegram';
    }

    public function label(): string
    {
        return 'Telegram';
    }

    public function isReady(): bool
    {
        return $this->conf->on('telegram_enabled') && trim($this->conf->get('telegram_bot_token')) !== '' && trim($this->conf->get('telegram_chat_id')) !== '';
    }

    public function secrets(): array
    {
        return [trim($this->conf->get('telegram_bot_token'))];
    }

    public function send(Message $message): SendResult
    {
        $token = trim($this->conf->get('telegram_bot_token'));
        $chat = trim($this->conf->get('telegram_chat_id'));
        if ($token === '' || $chat === '') {
            return SendResult::fail('Telegram is not set up yet. Fill in the bot token and the chat ID.', false);
        }
        $r = $this->http->post('https://api.telegram.org/bot' . $token . '/sendMessage', [
            'chat_id' => $chat,
            'text' => self::format($message->text),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => 'true',
        ], 5, 10);

        if ($r['status'] === 0) {
            return SendResult::fail('Could not reach Telegram (' . Redactor::clean($r['error'], [$token], 120) . '). We will try again.', true);
        }
        $j = json_decode($r['body'], true);
        if (is_array($j) && ($j['ok'] ?? false) === true) {
            return SendResult::ok();
        }
        return self::mapError($r['status'], is_array($j) ? $j : [], $token);
    }

    /** Plain text in, Telegram HTML out: first line bold, everything escaped, cut to a safe length. */
    public static function format(string $plain): string
    {
        $plain = self::cut($plain, self::CUT_AT);
        $parts = explode("\n", $plain, 2);
        $out = '<b>' . self::esc($parts[0]) . '</b>';
        if (isset($parts[1]) && $parts[1] !== '') {
            $out .= "\n" . self::esc($parts[1]);
        }
        return $out;
    }

    /** Telegram only needs & < > escaped. Customer text such as "<b>" must arrive as text, never as markup. */
    public static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function cut(string $s, int $max): string
    {
        return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 12)) . "\n… (cut)" : $s;
    }

    /** @param array<string,mixed> $j decoded answer, may be empty */
    public static function mapError(int $status, array $j, string $token = ''): SendResult
    {
        $code = (int) ($j['error_code'] ?? $status);
        $desc = strtolower((string) ($j['description'] ?? ''));
        if ($code === 429 || str_contains($desc, 'too many requests')) {
            $wait = (int) ($j['parameters']['retry_after'] ?? 30);
            return SendResult::fail("Telegram asked us to slow down. We will try again in $wait seconds.", true, $wait);
        }
        if ($code === 401 || $code === 404 || str_contains($desc, 'unauthorized')) {
            return SendResult::fail('Telegram did not accept the bot token. Copy the token from BotFather again.', false);
        }
        if (str_contains($desc, 'chat not found')) {
            return SendResult::fail('Telegram cannot find that chat ID. Check the number, and send your bot a message first.', false);
        }
        if (str_contains($desc, 'blocked by the user')) {
            return SendResult::fail('The bot is blocked. Open the chat with the bot and unblock it, then press Start.', false);
        }
        if (str_contains($desc, 'not a member') || str_contains($desc, 'kicked') || str_contains($desc, 'was removed') || str_contains($desc, 'not enough rights')) {
            return SendResult::fail('The bot is not in the group or channel. Add the bot there (as an administrator for a channel) and try again.', false);
        }
        if (str_contains($desc, "can't initiate") || str_contains($desc, 'cannot initiate')) {
            return SendResult::fail('Send your bot a message first. A bot cannot start a chat with you.', false);
        }
        if (str_contains($desc, 'too long')) {
            return SendResult::fail('The message was too long for Telegram.', false);
        }
        if ($status >= 500 || $code >= 500) {
            return SendResult::fail('Telegram had a problem on its side. We will try again.', true);
        }
        return SendResult::fail('Telegram refused the message' . ($desc !== '' ? ': ' . Redactor::clean($desc, [$token], 100) : '.'), false);
    }
}
