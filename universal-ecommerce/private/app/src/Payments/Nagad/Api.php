<?php
declare(strict_types=1);

namespace App\Payments\Nagad;

use App\Notifications\Redactor;

/**
 * Everything specific to Nagad's payment gateway lives here: addresses, paths, header and field names, status words.
 * Answers are plain arrays; nothing here throws for a Nagad problem and nothing here touches an order.
 *
 * NOT TESTED WITH REAL NAGAD, and UNVERIFIED: Nagad's official integration guide is only given to approved merchants and could not
 * be opened while this was written. Every constant and field name below comes from the task's research hints, the author's memory
 * and the public README of one unofficial library (which confirmed only: API version "v-0.2.0" and client type "PC_WEB").
 * Each point is marked UNVERIFIED. A shop with real keys must compare them with the guide (see HANDOVER-11.md).
 *
 * Private key text and decrypted answers never leave this class: they are not logged, not put in errors, not returned.
 */
final class Api
{
    public const PROVIDER = 'nagad';

    // UNVERIFIED: base addresses. The sandbox is said to use plain http on an unusual port, which shared hosts often block.
    public const BASE_SANDBOX = 'http://sandbox.mynagad.com:10080/remote-payment-gateway-1.0';
    public const BASE_LIVE = 'https://api.mynagad.com';
    // UNVERIFIED: paths. {merchant}, {order} and {ref} are filled in by this class.
    public const PATH_INITIALIZE = '/api/dfs/check-out/initialize/{merchant}/{order}';
    public const PATH_COMPLETE = '/api/dfs/check-out/complete/{ref}';
    public const PATH_VERIFY = '/api/dfs/verify/payment/{ref}';
    // UNVERIFIED: request headers. (The version and client type were seen in an unofficial library; the IP header name is from memory.)
    public const HEADER_VERSION = 'X-KM-Api-Version: v-0.2.0';
    public const HEADER_CLIENT_TYPE = 'X-KM-Client-Type: PC_WEB';
    public const HEADER_IP = 'X-KM-IP-V4: ';
    // UNVERIFIED: request and answer values.
    public const CURRENCY_CODE = '050'; // Taka
    public const SUCCESS = 'success';   // status word in answers, compared case-insensitively
    // UNVERIFIED (seen in an unofficial library's sample, not in the official guide): a successful verify answer also carries statusCode "000".
    // When the answer has a statusCode that is not this, the payment is NOT marked paid (the owner can still mark it by hand after checking the Nagad app).
    public const SUCCESS_CODE = '000';
    public const PENDING_WORDS = ['pending', 'initiated', 'processing', 'ready'];
    public const CANCEL_WORDS = ['cancelled', 'canceled', 'aborted', 'cancel'];
    public const DATETIME_FORMAT = 'YmdHis'; // in Asia/Dhaka time
    // UNVERIFIED: the customer is sent only to a Nagad host.
    public const REDIRECT_DOMAIN = 'mynagad.com';
    public const SANDBOX_PORT = 10080;

    public const CONNECT_TIMEOUT = 10;
    public const TIMEOUT = 30;

    /** @var string[] extra texts to hide from anything stored or shown */
    private array $seen = [];
    /** @var callable(string):bool */
    private $extensionLoaded;

    /**
     * @param array{merchant_id:string,merchant_account:string,pg_public_key:string,private_key:string,sandbox:bool} $cfg keys as saved (PEM text)
     * @param (callable():int)|null $now unix time (tests pass a fake clock)
     * @param (callable(string):bool)|null $extensionLoaded tests pass a function that says OpenSSL is missing
     */
    public function __construct(private Transport $transport, private array $cfg, private $now = null, ?callable $extensionLoaded = null)
    {
        $this->extensionLoaded = $extensionLoaded ?? 'extension_loaded';
    }

    public function now(): int
    {
        return $this->now === null ? time() : (int) ($this->now)();
    }

    public function sandbox(): bool
    {
        return (bool) $this->cfg['sandbox'];
    }

    public function opensslPresent(): bool
    {
        return ($this->extensionLoaded)('openssl') && Keys::available();
    }

    public function configured(): bool
    {
        foreach (['merchant_id', 'merchant_account', 'pg_public_key', 'private_key'] as $k) {
            if ((string) ($this->cfg[$k] ?? '') === '') {
                return false;
            }
        }
        return $this->opensslPresent();
    }

    public function merchantId(): string
    {
        return (string) $this->cfg['merchant_id'];
    }

    /** Remove the private key and anything seen from a text before it is stored, logged or shown. */
    public function clean(string $text, int $max = 240): string
    {
        $secrets = $this->seen;
        $pk = (string) $this->cfg['private_key'];
        if ($pk !== '') {
            $secrets[] = $pk;
            $secrets[] = (string) preg_replace('/-----[A-Z ]+-----|\s+/', '', $pk);
        }
        return Redactor::clean($text, $secrets, $max);
    }

    /** The order id Nagad is given for one attempt. Letters and digits only, at most 20 characters. */
    public static function merchantOrderId(string $orderNumber, int $paymentRowId): string
    {
        return substr('ORD' . $orderNumber . 'X' . $paymentRowId, 0, 20);
    }

    // ---- payment calls --------------------------------------------------------------------------------------------

    /**
     * Step 1 and 2: initialize, then complete. The amount is a decimal string the caller read from the database.
     * @return array{started:bool,payment_ref:string,redirect_url:string,error:string,reached:bool}
     */
    public function start(string $orderId, string $amount, string $callbackUrl, string $clientIp, string $note): array
    {
        $fail = fn(string $e, bool $reached = true): array => ['started' => false, 'payment_ref' => '', 'redirect_url' => '', 'reached' => $reached, 'error' => $this->clean($e)];
        if (!$this->configured()) {
            return $fail('The Nagad keys are not saved or the OpenSSL extension is missing.', false);
        }
        $time = $this->dhakaTime();
        $challenge = bin2hex(random_bytes(20));
        $this->seen[] = $challenge;

        $init = $this->secureCall(
            'POST',
            self::PATH_INITIALIZE,
            ['{merchant}' => $this->cfg['merchant_id'], '{order}' => $orderId],
            ['merchantId' => $this->cfg['merchant_id'], 'datetime' => $time, 'orderId' => $orderId, 'challenge' => $challenge],
            $clientIp,
            ['accountNumber' => $this->cfg['merchant_account'], 'dateTime' => $time]
        );
        if (!$init['ok']) {
            return $fail($init['error'], $init['reached']);
        }
        $ref = is_string($init['data']['paymentReferenceId'] ?? null) ? $init['data']['paymentReferenceId'] : '';
        $theirChallenge = is_string($init['data']['challenge'] ?? null) ? $init['data']['challenge'] : '';
        if (!preg_match('/^[A-Za-z0-9_-]{4,100}$/D', $ref) || $theirChallenge === '') {
            return $fail('Nagad\'s first answer did not have a payment reference. Check the keys and the merchant details.');
        }
        $this->seen[] = $theirChallenge;

        $done = $this->secureCall(
            'POST',
            self::PATH_COMPLETE,
            ['{ref}' => $ref],
            ['merchantId' => $this->cfg['merchant_id'], 'orderId' => $orderId, 'currencyCode' => self::CURRENCY_CODE, 'amount' => $amount, 'challenge' => $theirChallenge],
            $clientIp,
            ['merchantCallbackURL' => $callbackUrl, 'additionalMerchantInfo' => ['note' => $note]],
            false
        );
        if (!$done['ok']) {
            return $fail($done['error'], $done['reached']);
        }
        $status = (string) ($done['data']['status'] ?? '');
        $url = is_string($done['data']['callBackUrl'] ?? null) ? $done['data']['callBackUrl'] : '';
        if (strcasecmp($status, self::SUCCESS) !== 0 || $url === '') {
            $msg = $this->clean((string) ($done['data']['message'] ?? ($done['data']['reason'] ?? '')), 120);
            return $fail('Nagad did not accept the payment' . ($msg !== '' ? ': ' . $msg : '.'));
        }
        return ['started' => true, 'payment_ref' => $ref, 'redirect_url' => $url, 'reached' => true, 'error' => ''];
    }

    /**
     * Step 4: ask Nagad what happened. The only answer the shop trusts.
     * $expectedOrderId and $expectedAmount come from the database. "completed" is true only when every one of these holds:
     * Nagad answered, status is success, the payment reference matches, the order id matches, the merchant matches, the amount matches.
     * @return array{reached:bool,completed:bool,pending:bool,cancelled:bool,status:string,code:string,message:string,payment_id:string,trx_id:string,amount:?string,currency:?string,order_id:string,error:string}
     */
    public function verify(string $paymentRef, string $expectedOrderId, string $expectedAmount): array
    {
        $none = ['reached' => false, 'completed' => false, 'pending' => false, 'cancelled' => false, 'status' => '', 'code' => '', 'message' => '', 'payment_id' => '', 'trx_id' => '', 'amount' => null, 'currency' => null, 'order_id' => '', 'error' => ''];
        if (!preg_match('/^[A-Za-z0-9_-]{4,100}$/D', $paymentRef)) {
            return ['error' => 'The payment reference is not valid.'] + $none;
        }
        $res = $this->http('GET', self::PATH_VERIFY, ['{ref}' => $paymentRef], null, '');
        if (!$res['reached'] || $res['error'] !== '') {
            return ['reached' => false, 'error' => $res['error']] + $none; // could not be asked: never a final answer
        }
        $d = $res['data'];
        $status = is_string($d['status'] ?? null) ? $d['status'] : '';
        $amount = isset($d['amount']) && (is_string($d['amount']) || is_int($d['amount']) || is_float($d['amount'])) ? (string) $d['amount'] : null;
        $ref = is_string($d['paymentRefId'] ?? null) ? $d['paymentRefId'] : '';
        $orderId = is_string($d['orderId'] ?? null) ? $d['orderId'] : '';
        $merchant = is_string($d['merchantId'] ?? null) ? $d['merchantId'] : '';
        $trx = is_string($d['issuerPaymentRefNo'] ?? null) && $d['issuerPaymentRefNo'] !== '' ? $d['issuerPaymentRefNo'] : $ref; // UNVERIFIED field name; the payment reference is the fallback record
        $code = is_string($d['statusCode'] ?? null) ? $d['statusCode'] : '';
        $isSuccess = strcasecmp($status, self::SUCCESS) === 0;
        $problem = '';
        if ($isSuccess) {
            if (!hash_equals($paymentRef, $ref)) {
                $problem = 'Nagad answered for a different payment.';
            } elseif (!hash_equals($expectedOrderId, $orderId)) {
                $problem = 'Nagad answered for a different order.';
            } elseif ($merchant !== '' && !hash_equals((string) $this->cfg['merchant_id'], $merchant)) {
                $problem = 'Nagad answered for a different merchant.';
            } elseif (!\App\Payments\Amount::same($amount, $expectedAmount)) {
                $problem = 'The amount Nagad reports does not match the order total.';
            } elseif ($code !== '' && $code !== self::SUCCESS_CODE) {
                $problem = 'Nagad\'s status code for this payment is not the success code.';
            } elseif ($trx === '') {
                $problem = 'Nagad gave no transaction reference.';
            }
        }
        return [
            'reached' => true,
            'completed' => $isSuccess && $problem === '',
            'pending' => in_array(strtolower($status), self::PENDING_WORDS, true),
            'cancelled' => in_array(strtolower($status), self::CANCEL_WORDS, true),
            'status' => $this->clean($status, 30),
            'code' => $this->clean($code, 20),
            'message' => $this->clean($isSuccess ? '' : (string) ($d['message'] ?? ''), 120),
            'payment_id' => $ref,
            'trx_id' => $trx,
            'amount' => $amount,
            'currency' => null, // the verify answer is not known to carry a currency
            'order_id' => $orderId,
            'error' => $problem !== '' ? $problem : ($isSuccess ? '' : $this->clean('Nagad says the payment is "' . $status . '".', 120)),
        ];
    }

    /** Nagad may send the customer only to a Nagad page. */
    public static function redirectAllowed(string $url): bool
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        $host = strtolower((string) $p['host']);
        if ($host !== self::REDIRECT_DOMAIN && !str_ends_with($host, '.' . self::REDIRECT_DOMAIN)) {
            return false;
        }
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        // UNVERIFIED: the test gateway may hand out an http address. Plain http is accepted only on a sandbox*.mynagad.com host (an unofficial sample shows sandbox-ssl.mynagad.com:10061).
        return $scheme === 'https' || ($scheme === 'http' && (bool) preg_match('/^sandbox[a-z0-9-]*\.' . preg_quote(self::REDIRECT_DOMAIN, '/') . '$/D', $host));
    }

    // ---- connection check (no payment) -----------------------------------------------------------------------------

    /**
     * Checks the shop's side and whether the gateway address answers. Does NOT prove Nagad accepts the shop's keys:
     * only a real test payment shows that.
     * @return array{ok:bool,checks:list<array{key:string,label:string,ok:bool,message:string}>,note:string}
     */
    public function connectionCheck(): array
    {
        $checks = [];
        $add = static function (string $key, string $label, bool $ok, string $msg) use (&$checks): bool {
            $checks[] = ['key' => $key, 'label' => $label, 'ok' => $ok, 'message' => $msg];
            return $ok;
        };
        $note = 'This checks your keys and whether this server can reach Nagad. It cannot show that Nagad accepts your keys: only a test payment does.';

        $ssl = $add('openssl', 'OpenSSL on this server', $this->opensslPresent(), $this->opensslPresent()
            ? 'The PHP OpenSSL extension is installed.'
            : 'The PHP OpenSSL extension is missing. Ask your host to enable it. Nagad payments cannot work without it.');
        $add('settings', 'Merchant details', (string) $this->cfg['merchant_id'] !== '' && (string) $this->cfg['merchant_account'] !== '',
            (string) $this->cfg['merchant_id'] !== '' && (string) $this->cfg['merchant_account'] !== '' ? 'Merchant ID and merchant account number are saved.' : 'Save the merchant ID and the merchant account number.');

        $priv = null;
        $pub = null;
        if ($ssl) {
            $priv = (string) $this->cfg['private_key'] !== '' ? Keys::privatePem((string) $this->cfg['private_key']) : null;
            $add('private_key', 'Your private key', $priv !== null, $priv !== null
                ? 'The private key was read.'
                : ((string) $this->cfg['private_key'] === '' ? 'No private key is saved.' : 'The saved private key cannot be read. Paste it again, with no passphrase.'));
            $pub = (string) $this->cfg['pg_public_key'] !== '' ? Keys::publicPem((string) $this->cfg['pg_public_key']) : null;
            $add('pg_public_key', 'Nagad\'s public key', $pub !== null, $pub !== null
                ? 'Nagad\'s public key was read.'
                : ((string) $this->cfg['pg_public_key'] === '' ? 'No public key from Nagad is saved.' : 'The saved Nagad public key cannot be read. Paste it again.'));
            if ($priv !== null) {
                $own = Keys::publicFromPrivate($priv);
                $sig = $own === null ? null : Keys::sign('connection-check', $priv);
                $good = $sig !== null && Keys::verify('connection-check', $sig, (string) $own) && !Keys::verify('connection-check-x', $sig, (string) $own);
                $add('sign', 'Signing test', $good, $good ? 'The private key can sign, and the signature checks out against its own public key.' : 'The private key could not sign and verify a test message.');
            }
        } else {
            foreach ([['private_key', 'Your private key'], ['pg_public_key', 'Nagad\'s public key'], ['sign', 'Signing test']] as [$k, $l]) {
                $add($k, $l, false, 'Skipped: OpenSSL is missing.');
            }
        }

        $res = $this->transport->request('GET', $this->base(), null, [self::HEADER_VERSION, self::HEADER_CLIENT_TYPE], self::CONNECT_TIMEOUT, 15);
        if ((int) $res['status'] > 0) {
            $add('gateway', 'Nagad gateway address', true, 'The Nagad address answered (HTTP ' . (int) $res['status'] . ').');
        } else {
            $why = (string) $res['error'];
            $blocked = $this->sandbox() && (stripos($why, 'time') !== false || stripos($why, 'refused') !== false || stripos($why, 'connect') !== false);
            $add('gateway', 'Nagad gateway address', false, $blocked
                ? 'This server could not connect to Nagad\'s test address, which uses port ' . self::SANDBOX_PORT . '. Shared hosts often block that outgoing port: ask your host to open it.'
                : 'This server could not reach Nagad. ' . $this->clean($why, 120));
        }
        $ok = true;
        foreach ($checks as $c) {
            $ok = $ok && $c['ok'];
        }
        return ['ok' => $ok, 'checks' => $checks, 'note' => $note];
    }

    // ---- internals --------------------------------------------------------------------------------------------------

    private function base(): string
    {
        return $this->cfg['sandbox'] ? self::BASE_SANDBOX : self::BASE_LIVE;
    }

    private function dhakaTime(): string
    {
        return (new \DateTimeImmutable('@' . $this->now()))->setTimezone(new \DateTimeZone('Asia/Dhaka'))->format(self::DATETIME_FORMAT);
    }

    /**
     * An encrypted and signed POST. $secret is encrypted with Nagad's public key and signed with the shop's private key.
     * $parts holds the other body fields. For the first call the answer is {sensitiveData, signature}: its signature is checked with
     * Nagad's public key, then it is decrypted with the shop's private key. For the second call the answer is plain JSON.
     * @return array{ok:bool,reached:bool,data:array,error:string}
     */
    private function secureCall(string $method, string $path, array $vars, array $secret, string $ip, array $parts, bool $encryptedAnswer = true): array
    {
        $json = json_encode($secret, JSON_UNESCAPED_SLASHES);
        $enc = $json === false ? null : Keys::encrypt($json, (string) $this->cfg['pg_public_key']);
        $sig = $json === false ? null : Keys::sign($json, (string) $this->cfg['private_key']);
        if ($enc === null || $sig === null) {
            return ['ok' => false, 'reached' => false, 'data' => [], 'error' => 'The shop\'s Nagad keys could not be used. Run the connection check under Payments.'];
        }
        $res = $this->http($method, $path, $vars, ['sensitiveData' => $enc, 'signature' => $sig] + $parts, $ip);
        if (!$res['reached'] || $res['error'] !== '') {
            return ['ok' => false, 'reached' => $res['reached'], 'data' => [], 'error' => $res['error']];
        }
        if (!$encryptedAnswer) {
            return ['ok' => true, 'reached' => true, 'data' => $res['data'], 'error' => ''];
        }
        $sd = is_string($res['data']['sensitiveData'] ?? null) ? $res['data']['sensitiveData'] : '';
        $sg = is_string($res['data']['signature'] ?? null) ? $res['data']['signature'] : '';
        if ($sd === '') {
            $msg = $this->clean((string) ($res['data']['message'] ?? ($res['data']['reason'] ?? '')), 120);
            return ['ok' => false, 'reached' => true, 'data' => [], 'error' => 'Nagad did not accept the request' . ($msg !== '' ? ': ' . $msg : '. Check that the keys, merchant ID and test mode match what Nagad gave you.')];
        }
        $plain = Keys::decrypt($sd, (string) $this->cfg['private_key']);
        if ($plain === null) {
            return ['ok' => false, 'reached' => true, 'data' => [], 'error' => 'Nagad\'s answer could not be decrypted. The private key may not be the one registered with Nagad.'];
        }
        if ($sg !== '' && !Keys::verify($plain, $sg, (string) $this->cfg['pg_public_key'])) {
            return ['ok' => false, 'reached' => true, 'data' => [], 'error' => 'Nagad\'s answer did not carry a valid signature, so it was not trusted. Check Nagad\'s public key.'];
        }
        $data = json_decode($plain, true);
        return is_array($data) ? ['ok' => true, 'reached' => true, 'data' => $data, 'error' => ''] : ['ok' => false, 'reached' => true, 'data' => [], 'error' => 'Nagad\'s answer could not be read.'];
    }

    /** One HTTP call with the standard headers. @return array{reached:bool,data:array,error:string} */
    private function http(string $method, string $path, array $vars, ?array $body, string $ip): array
    {
        $url = $this->base() . strtr($path, array_map('rawurlencode', $vars));
        $headers = [self::HEADER_VERSION, self::HEADER_CLIENT_TYPE, 'Accept: application/json'];
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $headers[] = self::HEADER_IP . $ip;
        }
        $res = $this->transport->request($method, $url, $body, $headers, self::CONNECT_TIMEOUT, self::TIMEOUT);
        $http = (int) ($res['status'] ?? 0);
        if ($http === 0) {
            $timedOut = stripos((string) ($res['error'] ?? ''), 'time') !== false;
            $hint = $this->sandbox() ? ' If this keeps happening, your host may block the outgoing port ' . self::SANDBOX_PORT . ': ask them to open it.' : '';
            return ['reached' => false, 'data' => [], 'error' => ($timedOut ? 'Nagad did not answer within ' . self::TIMEOUT . ' seconds.' : 'This server could not reach Nagad. ' . $this->clean((string) ($res['error'] ?? ''), 100)) . $hint];
        }
        $data = json_decode((string) ($res['body'] ?? ''), true);
        $data = is_array($data) ? $data : [];
        $error = '';
        if ($http < 200 || $http >= 300) {
            $msg = $this->clean((string) ($data['message'] ?? ($data['reason'] ?? '')), 100);
            $error = 'Nagad answered with an error (HTTP ' . $http . ')' . ($msg !== '' ? ': ' . $msg : '.');
        } elseif (!$data) {
            $error = 'Nagad answered with something this shop could not read.';
        }
        return ['reached' => true, 'data' => $data, 'error' => $error];
    }
}
