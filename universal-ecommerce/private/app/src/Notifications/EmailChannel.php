<?php
declare(strict_types=1);

namespace App\Notifications;

/**
 * Email through SMTP using PHPMailer (bundled in private/vendor/phpmailer/phpmailer, see the handover).
 * Plain text plus a simple HTML version. Subjects and addresses are checked for line breaks (header injection).
 * Time limit: 10 seconds for the whole connection (PHPMailer "Timeout").
 */
final class EmailChannel implements Channel
{
    /** @var (\Closure(array,string,string,string):void)|null */
    private ?\Closure $smtp;

    /** @param (\Closure(array $cfg, string $subject, string $text, string $html):void)|null $smtp tests give a fake; it throws \RuntimeException(message) on failure */
    public function __construct(private Conf $conf, ?\Closure $smtp = null)
    {
        $this->smtp = $smtp;
    }

    public function name(): string
    {
        return 'email';
    }

    public function label(): string
    {
        return 'Email';
    }

    public function isReady(): bool
    {
        $c = $this->config();
        return $this->conf->on('smtp_enabled') && $c['host'] !== '' && $c['port'] > 0 && $c['fromAddr'] !== '' && $c['to'] !== [];
    }

    public function secrets(): array
    {
        return [$this->conf->get('smtp_password')];
    }

    public function send(Message $message): SendResult
    {
        $c = $this->config();
        if ($c['host'] === '' || $c['fromAddr'] === '' || $c['to'] === []) {
            return SendResult::fail('Email is not set up yet. Fill in the mail server, the sender address and who gets the alerts.', false);
        }
        $subject = self::cleanSubject($message->subject);
        $text = $message->text;
        $html = self::html($text);
        try {
            if ($this->smtp !== null) {
                ($this->smtp)($c, $subject, $text, $html);
            } else {
                $this->sendWithPhpMailer($c, $subject, $text, $html);
            }
            return SendResult::ok();
        } catch (\Throwable $e) {
            [$msg, $retry] = self::mapError($e->getMessage());
            return SendResult::fail($msg, $retry);
        }
    }

    /** @return array{host:string,port:int,enc:string,user:string,pass:string,fromName:string,fromAddr:string,to:string[]} */
    public function config(): array
    {
        $to = [];
        foreach (preg_split('/[,;\s]+/', $this->conf->get('notify_email_to')) ?: [] as $a) {
            $a = trim($a);
            if ($a !== '' && self::validAddress($a)) {
                $to[] = $a;
            }
        }
        $from = trim($this->conf->get('email_from_address'));
        return [
            'host' => trim($this->conf->get('smtp_host')),
            'port' => (int) $this->conf->get('smtp_port'),
            'enc' => in_array($this->conf->get('smtp_encryption'), ['ssl', 'tls', 'none'], true) ? $this->conf->get('smtp_encryption') : 'ssl',
            'user' => trim($this->conf->get('smtp_username')),
            'pass' => $this->conf->get('smtp_password'),
            'fromName' => self::cleanSubject($this->conf->get('email_from_name')),
            'fromAddr' => self::validAddress($from) ? $from : '',
            'to' => array_slice($to, 0, 3),
        ];
    }

    /** No CR, LF or other control characters; must be a normal address. */
    public static function validAddress(string $a): bool
    {
        return !preg_match('/[\x00-\x1F\x7F]/', $a) && strlen($a) <= 190 && filter_var($a, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Subjects and names go into headers: line breaks and control characters become spaces. */
    public static function cleanSubject(string $s): string
    {
        $s = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $s));
        return mb_substr($s, 0, 200);
    }

    /** Simple HTML: everything escaped, line breaks kept, web links clickable. */
    public static function html(string $text): string
    {
        $safe = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safe = (string) preg_replace('~(https://[^\s<]+)~', '<a href="$1">$1</a>', $safe);
        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;color:#222">' . nl2br($safe, false) . '</div>';
    }

    /** @return array{0:string,1:bool} plain-words message and whether trying again can help */
    public static function mapError(string $raw): array
    {
        $r = strtolower($raw);
        if (str_contains($r, 'could not authenticate') || str_contains($r, 'password not accepted') || str_contains($r, 'username and password not accepted') || str_contains($r, '535')) {
            return ['The mail server did not accept the user name or password. Check them. For Gmail use an app password.', false];
        }
        if (str_contains($r, 'certificate') || str_contains($r, 'ssl operation failed') || str_contains($r, 'tls')) {
            return ['The mail server\'s security certificate was not accepted. Check the server name, or ask your host.', false];
        }
        if (str_contains($r, 'failed to connect') || str_contains($r, 'connect() failed') || str_contains($r, 'timed out') || str_contains($r, 'connection refused') || str_contains($r, 'getaddrinfo') || str_contains($r, 'php_network_getaddresses')) {
            return ['We could not reach the mail server. Check the server name and port. Many hosts block some ports: try port 465 with SSL.', true];
        }
        if (str_contains($r, 'recipient') || str_contains($r, 'invalid address')) {
            return ['The mail server did not accept an email address. Check the sender address and the "send alerts to" addresses.', false];
        }
        if (str_contains($r, 'library is not installed')) {
            return ['The email library is not installed on the server (private/vendor/phpmailer). Ask your developer.', false];
        }
        return ['The email could not be sent. We will try again.', true];
    }

    private function sendWithPhpMailer(array $c, string $subject, string $text, string $html): void
    {
        $dir = (defined('PRIVATE_PATH') ? PRIVATE_PATH : dirname(__DIR__, 3)) . '/vendor/phpmailer/phpmailer/src/';
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class, false)) {
            foreach (['Exception.php', 'PHPMailer.php', 'SMTP.php'] as $f) {
                if (!is_file($dir . $f)) {
                    throw new \RuntimeException('The email library is not installed');
                }
                require_once $dir . $f;
            }
        }
        $m = new \PHPMailer\PHPMailer\PHPMailer(true);
        $m->isSMTP();
        $m->Host = $c['host'];
        $m->Port = $c['port'];
        $m->SMTPAuth = $c['user'] !== '';
        if ($m->SMTPAuth) {
            $m->Username = $c['user'];
            $m->Password = $c['pass'];
        }
        if ($c['enc'] === 'ssl') {
            $m->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($c['enc'] === 'tls') {
            $m->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        } else {
            $m->SMTPSecure = '';
            $m->SMTPAutoTLS = false;
        }
        $m->Timeout = 10;
        $m->CharSet = 'UTF-8';
        $m->setFrom($c['fromAddr'], $c['fromName']);
        foreach ($c['to'] as $to) {
            $m->addAddress($to);
        }
        $m->Subject = $subject;
        $m->isHTML(true);
        $m->Body = $html;
        $m->AltBody = $text;
        $m->send();
    }
}
