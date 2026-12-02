<?php
declare(strict_types=1);

namespace App\Payments\Bkash;

use App\Core\Crypto;
use App\Notifications\Redactor;
use App\Payments\PaymentException;
use PDO;

/**
 * Everything specific to bKash's "Tokenized Checkout" lives here: addresses, paths, header and field names, status words.
 * Every answer is a plain array; nothing here throws for a bKash problem and nothing here touches an order.
 *
 * UNVERIFIED: the bKash developer site could not be opened while this was written (no internet). Every constant and field
 * name below comes from the task's research hints and the author's memory, not from the official pages. Before going live,
 * compare each line marked UNVERIFIED with the current bKash documentation and the sandbox (see HANDOVER-10.md).
 */
final class Api
{
    public const PROVIDER = 'bkash';

    // UNVERIFIED: base addresses and the version path (the hint says "check the current version path").
    public const BASE_SANDBOX = 'https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout';
    public const BASE_LIVE = 'https://tokenized.pay.bka.sh/v1.2.0-beta/tokenized/checkout';
    // UNVERIFIED: endpoint paths.
    public const PATH_GRANT = '/token/grant';
    public const PATH_REFRESH = '/token/refresh';
    public const PATH_CREATE = '/create';
    public const PATH_EXECUTE = '/execute';
    public const PATH_QUERY = '/payment/status';
    public const PATH_REFUND = '/payment/refund';
    // UNVERIFIED: request values and answer words.
    public const MODE = '0011';
    public const INTENT = 'sale';
    public const CURRENCY = 'BDT';
    public const OK_CODE = '0000';
    public const COMPLETED = 'Completed';
    public const PENDING_WORDS = ['initiated', 'pending', 'authorized'];
    // UNVERIFIED: the customer is sent only to a bKash host (an open redirect would be a security hole). Both environments assumed under bka.sh.
    public const REDIRECT_DOMAIN = 'bka.sh';
    // UNVERIFIED: how long a token lives when the answer does not say (the hint says about an hour) and how long the refresh token lasts.
    public const DEFAULT_TOKEN_SECONDS = 3600;
    public const REFRESH_SECONDS = 2592000;

    public const CONNECT_TIMEOUT = 10;
    public const TIMEOUT = 30; // seconds, as the task asks

    /** @var string[] tokens seen in this request, hidden from every stored or returned text */
    private array $seenSecrets = [];
    private ?TokenManager $tokens = null;

    /**
     * @param array{app_key:string,app_secret:string,username:string,password:string,sandbox:bool} $cfg
     * @param (callable():int)|null $now unix time (tests pass a fake clock)
     */
    public function __construct(private Transport $transport, private array $cfg, private PDO $pdo, private Crypto $crypto, private $now = null)
    {
    }

    public function now(): int
    {
        return $this->now === null ? time() : (int) ($this->now)();
    }

    public function sandbox(): bool
    {
        return (bool) $this->cfg['sandbox'];
    }

    public function tokens(): TokenManager
    {
        return $this->tokens ??= new TokenManager($this->pdo, $this->crypto, $this);
    }

    public function configured(): bool
    {
        foreach (['app_key', 'app_secret', 'username', 'password'] as $k) {
            if ((string) ($this->cfg[$k] ?? '') === '') {
                return false;
            }
        }
        return true;
    }

    /** Remove every known secret and token from a text before it is stored, logged or shown. */
    public function clean(string $text, int $max = 240): string
    {
        $secrets = array_merge(
            [(string) $this->cfg['app_key'], (string) $this->cfg['app_secret'], (string) $this->cfg['username'], (string) $this->cfg['password']],
            $this->seenSecrets
        );
        return Redactor::clean($text, $secrets, $max);
    }

    public function remember(string $secret): void
    {
        if ($secret !== '') {
            $this->seenSecrets[] = $secret;
        }
    }

    // ---- token calls (used by TokenManager) ----------------------------------------------------------------------

    /** @return array{ok:bool,id_token:string,refresh_token:string,expires_in:int,error:string} */
    public function grant(): array
    {
        $res = $this->post(self::PATH_GRANT, $this->tokenHeaders(), ['app_key' => $this->cfg['app_key'], 'app_secret' => $this->cfg['app_secret']]);
        return $this->tokenAnswer($res);
    }

    /** @return array{ok:bool,id_token:string,refresh_token:string,expires_in:int,error:string} */
    public function refresh(string $refreshToken): array
    {
        $this->remember($refreshToken);
        $res = $this->post(self::PATH_REFRESH, $this->tokenHeaders(), [
            'app_key' => $this->cfg['app_key'], 'app_secret' => $this->cfg['app_secret'], 'refresh_token' => $refreshToken,
        ]);
        return $this->tokenAnswer($res);
    }

    // ---- payment calls -------------------------------------------------------------------------------------------

    /** Start a payment. The amount is a decimal string the caller read from the database. */
    public function create(string $amount, string $invoice, string $callbackUrl, string $payerReference): array
    {
        $n = $this->normalize($this->authed(self::PATH_CREATE, [
            'mode' => self::MODE, 'payerReference' => $payerReference, 'callbackURL' => $callbackUrl,
            'amount' => $amount, 'currency' => self::CURRENCY, 'intent' => self::INTENT, 'merchantInvoiceNumber' => $invoice,
        ]));
        $n['created'] = $n['reached'] && $n['code'] === self::OK_CODE && $n['payment_id'] !== '' && $n['bkash_url'] !== '';
        return $n;
    }

    public function execute(string $paymentId): array
    {
        return $this->normalize($this->authed(self::PATH_EXECUTE, ['paymentID' => $paymentId]));
    }

    /** "Query payment": what bKash itself says about this payment now. Used when execute times out and for the admin's Check payment. */
    public function query(string $paymentId): array
    {
        return $this->normalize($this->authed(self::PATH_QUERY, ['paymentID' => $paymentId]));
    }

    public function refund(string $paymentId, string $trxId, string $amount, string $reason): array
    {
        $n = $this->normalize($this->authed(self::PATH_REFUND, [
            'paymentID' => $paymentId, 'trxID' => $trxId, 'amount' => $amount, 'sku' => 'refund', 'reason' => $reason,
        ]));
        $n['refunded'] = $n['reached'] && $n['code'] === self::OK_CODE;
        return $n;
    }

    /** Gets a brand new token with the saved credentials. Makes no payment. Plain words either way. */
    public function testCredentials(): array
    {
        if (!$this->configured()) {
            return ['ok' => false, 'message' => 'Fill in the app key, app secret, username and password, save, then test again.'];
        }
        $r = $this->tokens()->grantNow();
        return $r['ok']
            ? ['ok' => true, 'message' => 'Credentials accepted. bKash gave this shop a token. No payment was made.']
            : ['ok' => false, 'message' => $r['error']];
    }

    /** bKash may send the customer only to a bKash page. */
    public static function redirectAllowed(string $url): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        $host = strtolower((string) $p['host']);
        return $host === self::REDIRECT_DOMAIN || str_ends_with($host, '.' . self::REDIRECT_DOMAIN);
    }

    // ---- internals ------------------------------------------------------------------------------------------------

    private function base(): string
    {
        return $this->cfg['sandbox'] ? self::BASE_SANDBOX : self::BASE_LIVE;
    }

    /** @return string[] */
    private function tokenHeaders(): array
    {
        // UNVERIFIED: the token request carries the username and password in headers, the app key and secret in the body.
        return ['username: ' . $this->cfg['username'], 'password: ' . $this->cfg['password'], 'Accept: application/json'];
    }

    /** One HTTPS call. @return array{reached:bool,http:int,data:array,error:string} */
    private function post(string $path, array $headers, array $body): array
    {
        $res = $this->transport->postJson($this->base() . $path, $body, $headers, self::CONNECT_TIMEOUT, self::TIMEOUT);
        $http = (int) ($res['status'] ?? 0);
        if ($http === 0) {
            $why = (string) ($res['error'] ?? '');
            $timedOut = stripos($why, 'time') !== false;
            return ['reached' => false, 'http' => 0, 'data' => [],
                'error' => $timedOut ? 'bKash did not answer within ' . self::TIMEOUT . ' seconds.' : 'This server could not reach bKash. ' . $this->clean($why, 120)];
        }
        $data = json_decode((string) ($res['body'] ?? ''), true);
        $data = is_array($data) ? $data : [];
        $error = '';
        if ($http < 200 || $http >= 300) {
            $error = 'bKash answered with an error (HTTP ' . $http . ').';
        } elseif (!$data) {
            $error = 'bKash answered with something this shop could not read.';
        }
        return ['reached' => true, 'http' => $http, 'data' => $data, 'error' => $error];
    }

    /** A call that needs the token. On a rejected token it asks for a new one and tries once more. */
    private function authed(string $path, array $body): array
    {
        for ($try = 0; $try < 2; $try++) {
            try {
                $token = $this->tokens()->idToken($try > 0);
            } catch (PaymentException $e) {
                return ['reached' => false, 'http' => 0, 'data' => [], 'error' => $e->getMessage()];
            }
            // UNVERIFIED: header names for the token and the app key.
            $res = $this->post($path, ['Authorization: ' . $token, 'X-APP-Key: ' . $this->cfg['app_key'], 'Accept: application/json'], $body);
            if ($try === 0 && $res['reached'] && in_array($res['http'], [401, 403], true)) {
                continue;
            }
            return $res;
        }
        return ['reached' => false, 'http' => 0, 'data' => [], 'error' => 'bKash did not accept this shop\'s token.'];
    }

    private function normalize(array $res): array
    {
        $d = $res['data'];
        $code = (string) ($d['statusCode'] ?? ($d['errorCode'] ?? ''));
        $message = $this->clean((string) ($d['statusMessage'] ?? ($d['errorMessage'] ?? ($d['message'] ?? ''))));
        $txStatus = (string) ($d['transactionStatus'] ?? '');
        $trx = (string) ($d['trxID'] ?? '');
        $error = $res['error'];
        if ($error === '' && $code !== '' && $code !== self::OK_CODE) {
            $error = 'bKash did not accept this (code ' . $this->clean($code, 20) . ')' . ($message !== '' ? ': ' . $message : '.');
        }
        return [
            'reached' => $res['reached'],
            'code' => $this->clean($code, 20),
            'message' => $message,
            'tx_status' => $this->clean($txStatus, 30),
            'payment_id' => (string) ($d['paymentID'] ?? ''),
            'trx_id' => $trx,
            'amount' => isset($d['amount']) && (is_string($d['amount']) || is_int($d['amount']) || is_float($d['amount'])) ? (string) $d['amount'] : null,
            'currency' => isset($d['currency']) && is_string($d['currency']) ? $d['currency'] : null,
            'bkash_url' => (string) ($d['bkashURL'] ?? ''),
            'completed' => $res['reached'] && $code === self::OK_CODE && strcasecmp($txStatus, self::COMPLETED) === 0 && $trx !== '',
            'pending' => $res['reached'] && in_array(strtolower($txStatus), self::PENDING_WORDS, true),
            'error' => $this->clean($error),
        ];
    }

    /** @return array{ok:bool,id_token:string,refresh_token:string,expires_in:int,error:string} */
    private function tokenAnswer(array $res): array
    {
        $d = $res['data'];
        $code = (string) ($d['statusCode'] ?? self::OK_CODE);
        $id = is_string($d['id_token'] ?? null) ? $d['id_token'] : '';
        $refresh = is_string($d['refresh_token'] ?? null) ? $d['refresh_token'] : '';
        $this->remember($id);
        $this->remember($refresh);
        if (!$res['reached'] || $res['error'] !== '' || $code !== self::OK_CODE || $id === '') {
            $why = $res['error'];
            if ($why === '') {
                $msg = $this->clean((string) ($d['statusMessage'] ?? ($d['message'] ?? '')), 120);
                $why = 'bKash refused the credentials' . ($msg !== '' ? ': ' . $msg : '.') . ' Check the four credential fields and that test mode matches where they came from.';
            } elseif ($res['reached']) {
                $why .= ' Check the four credential fields and that test mode matches where they came from.';
            }
            return ['ok' => false, 'id_token' => '', 'refresh_token' => '', 'expires_in' => 0, 'error' => $this->clean($why)];
        }
        $in = (int) ($d['expires_in'] ?? 0);
        return ['ok' => true, 'id_token' => $id, 'refresh_token' => $refresh, 'expires_in' => $in > 0 ? $in : self::DEFAULT_TOKEN_SECONDS, 'error' => ''];
    }
}
