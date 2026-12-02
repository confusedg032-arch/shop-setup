<?php
declare(strict_types=1);

namespace App\Payments;

use App\Core\App;
use App\Core\Crypto;
use App\Core\Db;
use App\Core\Env;
use App\Orders\OrderRepository;
use App\Payments\Bkash\Api;
use App\Payments\Bkash\CurlTransport;
use App\Payments\Bkash\Transport;
use App\Payments\Nagad\Api as NagadApi;
use App\Payments\Nagad\CurlTransport as NagadCurl;
use App\Payments\Nagad\Transport as NagadTransport;
use PDO;

/**
 * bKash payments for orders. The rules that matter:
 *  - the amount sent to bKash is the order total read from the database, never from the request;
 *  - an order becomes paid only from bKash's own execute or query answer, inside one transaction with a lock on the order;
 *  - a repeated callback changes nothing and sends nothing (this task sends no customer messages at all).
 */
final class PaymentService
{
    public const MAX_STARTS_PER_ORDER = 5;
    public const MAX_STARTS_PER_IP = 20;
    public const WINDOW_SECONDS = 600;
    /** A callback that claimed the execute call and then died can be retried after this long. */
    public const CLAIM_SECONDS = 120;

    private OrderRepository $orders;

    public function __construct(private PDO $pdo, private PaymentSettings $cfg, private Api $api, private string $baseUrl, private ?NagadApi $nagad = null)
    {
        $this->orders = new OrderRepository($pdo);
    }

    /** @var array{transport?:Transport,crypto?:Crypto,clock?:callable,base?:string} */
    private static array $test = [];

    /** For tests only: a fake bKash, a fixed key, a fake clock and a base address. Call with no arguments to clear. */
    public static function useForTesting(?Transport $transport = null, ?Crypto $crypto = null, ?callable $clock = null, ?string $base = null): void
    {
        self::$test = array_filter(['transport' => $transport, 'crypto' => $crypto, 'clock' => $clock, 'base' => $base], static fn($v): bool => $v !== null);
    }

    /** @var array{transport?:NagadTransport,clock?:callable,openssl?:callable} */
    private static array $testNagad = [];

    /** For tests only: a fake Nagad, a fake clock and an "is this extension loaded" function. Call with no arguments to clear. */
    public static function useNagadForTesting(?NagadTransport $transport = null, ?callable $clock = null, ?callable $extensionLoaded = null): void
    {
        self::$testNagad = array_filter(['transport' => $transport, 'clock' => $clock, 'openssl' => $extensionLoaded], static fn($v): bool => $v !== null);
    }

    public static function default(?Transport $transport = null): self
    {
        $cfg = PaymentSettings::default();
        $api = new Api(
            $transport ?? self::$test['transport'] ?? new CurlTransport(),
            $cfg->credentials() + ['sandbox' => $cfg->sandbox()],
            App::db(),
            self::$test['crypto'] ?? new Crypto((string) Env::get('APP_KEY')),
            self::$test['clock'] ?? null
        );
        return new self(App::db(), $cfg, $api, self::$test['base'] ?? rtrim((string) Env::get('APP_URL', ''), '/'));
    }

    public function api(): Api
    {
        return $this->api;
    }

    /** The Nagad gateway class, built from the saved settings the first time it is needed. */
    public function nagad(): NagadApi
    {
        return $this->nagad ??= new NagadApi(
            self::$testNagad['transport'] ?? new NagadCurl(),
            $this->cfg->nagadConfig(),
            self::$testNagad['clock'] ?? self::$test['clock'] ?? null,
            self::$testNagad['openssl'] ?? null
        );
    }

    // ---- customer side ---------------------------------------------------------------------------------------------

    /**
     * Create the bKash payment for an order and return the address to send the customer to.
     * The order number alone is not enough: the order's public_token must match too.
     * @return array{redirect_url:string}
     */
    public function start(string $orderNumber, string $publicToken, string $ip): array
    {
        $o = $this->startableOrder($orderNumber, $publicToken, 'bkash', 'bKash');
        if (!$this->cfg->bkashEnabled() || $this->cfg->bkashMode() !== 'gateway' || !$this->api->configured() || $this->baseUrl === '') {
            throw new PaymentException(409, 'payment_unavailable', 'Online bKash payment is not available right now. Please contact the shop.');
        }
        $cents = Amount::cents($o['total']);
        if ($cents === null || $cents <= 0) {
            throw new PaymentException(409, 'nothing_to_pay', 'This order has nothing to pay.');
        }

        $this->checkStartLimits($o, $ip);

        $amount = Amount::format($cents); // from the database row, never from the request
        $now = gmdate('Y-m-d H:i:s', $this->api->now());
        $this->pdo->prepare('INSERT INTO payments (order_id, method, mode, sandbox, amount, currency, status, ip_address, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int) $o['id'], 'bkash', 'gateway', $this->api->sandbox() ? 1 : 0, $amount, 'BDT', 'initiated', substr($ip, 0, 45), $now, $now]);
        $rowId = (int) $this->pdo->lastInsertId();

        $r = $this->api->create($amount, 'ORD' . $o['order_number'] . '-' . $rowId, $this->baseUrl . '/api/v1/payments/bkash/callback', 'order-' . $o['order_number']);
        if (!$r['created']) {
            $this->fail($rowId, $r, $r['error'] !== '' ? $r['error'] : 'bKash did not start the payment.');
            throw new PaymentException(502, 'payment_unavailable', 'Online payment could not be started. Please try again, or contact the shop.');
        }
        if (!Api::redirectAllowed($r['bkash_url'])) {
            $this->fail($rowId, $r, 'bKash sent an address this shop does not trust, so the customer was not sent there.');
            throw new PaymentException(502, 'payment_unavailable', 'Online payment could not be started. Please try again, or contact the shop.');
        }
        try {
            $this->pdo->prepare('UPDATE payments SET provider_payment_id = ?, provider_status_code = ?, provider_message = ?, updated_at = ? WHERE id = ?')
                ->execute([substr($r['payment_id'], 0, 100), substr($r['code'], 0, 20), substr($r['message'], 0, 255), $now, $rowId]);
        } catch (\PDOException) {
            $this->fail($rowId, $r, 'bKash gave a payment ID that is already in use.');
            throw new PaymentException(502, 'payment_unavailable', 'Online payment could not be started. Please try again, or contact the shop.');
        }
        return ['redirect_url' => $r['bkash_url']];
    }

    /**
     * Shared by both gateways: the order must exist (order number AND public_token match), be a gateway order of this method,
     * unpaid and not cancelled.
     */
    private function startableOrder(string $orderNumber, string $publicToken, string $method, string $label): array
    {
        $fields = [];
        if (!preg_match('/^\d{1,18}$/D', $orderNumber)) {
            $fields['order_number'] = 'Send the order number.';
        }
        if (!preg_match('/^[A-Za-z0-9]{32}$/D', $publicToken)) {
            $fields['public_token'] = 'Send the order token.';
        }
        if ($fields) {
            throw new PaymentException(422, 'validation_failed', 'The order number or token is missing or wrong.', $fields);
        }
        $st = $this->pdo->prepare('SELECT * FROM orders WHERE order_number = ?');
        $st->execute([(int) $orderNumber]);
        $o = $st->fetch();
        if (!$o || !hash_equals((string) $o['public_token'], $publicToken)) {
            throw new PaymentException(404, 'not_found', 'We could not find this order.');
        }
        if ($o['payment_method'] !== $method || $o['payment_mode'] !== 'gateway') {
            throw new PaymentException(409, 'payment_not_online', "This order was not placed with $label online payment.");
        }
        if (in_array($o['payment_status'], ['paid', 'refunded'], true)) {
            throw new PaymentException(409, 'already_paid', 'This order is already paid.');
        }
        if ($o['order_status'] === 'cancelled') {
            throw new PaymentException(409, 'order_cancelled', 'This order was cancelled, so it cannot be paid.');
        }
        return $o;
    }

    /** Same limits as bKash: per order and per IP, counted from the payment rows. */
    private function checkStartLimits(array $o, string $ip): void
    {
        $since = gmdate('Y-m-d H:i:s', $this->api->now() - self::WINDOW_SECONDS);
        $byOrder = $this->count('SELECT COUNT(*) FROM payments WHERE order_id = ? AND created_at >= ?', [(int) $o['id'], $since]);
        $byIp = $this->count('SELECT COUNT(*) FROM payments WHERE ip_address = ? AND created_at >= ?', [substr($ip, 0, 45), $since]);
        if ($byOrder >= self::MAX_STARTS_PER_ORDER || $byIp >= self::MAX_STARTS_PER_IP) {
            throw new PaymentException(429, 'rate_limited', 'Too many payment attempts. Please wait a few minutes and try again.');
        }
    }

    /**
     * Create the Nagad payment for an order and return the address to send the customer to.
     * The amount is the order total from the database; the order's public_token must match.
     * @return array{redirect_url:string}
     */
    public function startNagad(string $orderNumber, string $publicToken, string $ip): array
    {
        $o = $this->startableOrder($orderNumber, $publicToken, 'nagad', 'Nagad');
        $n = $this->nagad();
        if (!$this->cfg->nagadEnabled() || $this->cfg->nagadMode() !== 'gateway' || !$n->configured() || $this->baseUrl === '') {
            throw new PaymentException(409, 'payment_unavailable', 'Online Nagad payment is not available right now. Please contact the shop.');
        }
        $cents = Amount::cents($o['total']);
        if ($cents === null || $cents <= 0) {
            throw new PaymentException(409, 'nothing_to_pay', 'This order has nothing to pay.');
        }
        $this->checkStartLimits($o, $ip);

        $amount = Amount::format($cents);
        $now = gmdate('Y-m-d H:i:s', $this->api->now());
        $this->pdo->prepare('INSERT INTO payments (order_id, method, mode, sandbox, amount, currency, status, ip_address, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int) $o['id'], 'nagad', 'gateway', $n->sandbox() ? 1 : 0, $amount, 'BDT', 'initiated', substr($ip, 0, 45), $now, $now]);
        $rowId = (int) $this->pdo->lastInsertId();

        $r = $n->start(NagadApi::merchantOrderId((string) $o['order_number'], $rowId), $amount, $this->baseUrl . '/api/v1/payments/nagad/callback', $ip, 'order-' . $o['order_number']);
        $sorry = new PaymentException(502, 'payment_unavailable', 'Online payment could not be started. Please try again, or contact the shop.');
        if (!$r['started']) {
            $this->failRow($rowId, $r['error'] !== '' ? $r['error'] : 'Nagad did not start the payment.');
            throw $sorry;
        }
        if (!NagadApi::redirectAllowed($r['redirect_url'])) {
            $this->failRow($rowId, 'Nagad sent an address this shop does not trust, so the customer was not sent there.');
            throw $sorry;
        }
        try {
            $this->pdo->prepare('UPDATE payments SET provider_payment_id = ?, updated_at = ? WHERE id = ?')->execute([substr($r['payment_ref'], 0, 100), $now, $rowId]);
        } catch (\PDOException) {
            $this->failRow($rowId, 'Nagad gave a payment reference that is already in use.');
            throw $sorry;
        }
        return ['redirect_url' => $r['redirect_url']];
    }

    /**
     * Nagad sends the customer's browser back here. Returns the address to redirect to: /order/{public_token}?payment=<word>
     * (paid, failed, cancelled, or pending when the answer is not final). Nothing in the address decides the outcome:
     * the payment reference only finds the row, and Nagad's verify answer decides everything.
     */
    public function callbackNagad(string $paymentRef, string $status): string
    {
        $p = preg_match('/^[A-Za-z0-9_-]{4,100}$/D', $paymentRef) ? $this->paymentByProviderId($paymentRef) : null;
        $o = $p === null || $p['method'] !== 'nagad' ? null : $this->orders->row((int) $p['order_id']);
        if ($p === null || $o === null) {
            return '/?payment=failed'; // unknown payment: nothing is touched
        }
        $to = static fn(string $word): string => '/order/' . $o['public_token'] . '?payment=' . $word;
        if (in_array($p['status'], ['completed', 'refunded'], true)) {
            return $to('paid');
        }
        $r = $this->verifyNagad($p, $o);
        if (!$r['reached']) {
            $this->noteError((int) $p['id'], $r['error'] . ' The shop can press "Check payment" on the order.');
            return $to('pending');
        }
        if ($r['completed']) {
            return $to($this->finalize($p, $r, null));
        }
        if ($r['pending']) {
            return $to('pending');
        }
        // $status (from the address) is ignored on purpose: only Nagad's own answer counts.
        if ($r['status'] === '') {
            return $to('pending'); // Nagad's answer does not say the payment ended: change nothing
        }
        return $to($this->nagadNotPaid($p, $o, $r, null));
    }

    /** Nagad gave a final answer that is not a matching success. Records it and returns the word for the customer address. */
    private function nagadNotPaid(array $p, array $o, array $r, ?int $adminId): string
    {
        $word = $r['cancelled'] ? 'cancelled' : 'failed';
        if ($p['status'] === 'initiated') {
            $this->markNotPaid($p, $word, $r);
            if (strcasecmp($r['status'], NagadApi::SUCCESS) === 0) {
                $this->orders->addEvent((int) $o['id'], 'payment', null, null, 'Nagad says the payment succeeded, but it does not match this order (' . $r['error'] . ') so the order was left unpaid. Check the Nagad merchant app.', $adminId);
            }
        }
        return $word;
    }

    /** Asks Nagad about one payment row. The expected order id and amount come from the database. */
    private function verifyNagad(array $p, array $o): array
    {
        $expectedOrder = NagadApi::merchantOrderId((string) $o['order_number'], (int) $p['id']);
        return $this->nagad()->verify((string) $p['provider_payment_id'], $expectedOrder, Amount::format((int) Amount::cents($p['amount'])));
    }

    private function checkNagad(array $o, ?int $adminId): array
    {
        $p = $this->latestPayment((int) $o['id']);
        if ($p === null) {
            throw new PaymentException(409, 'no_payment', 'The customer has not started a Nagad payment for this order yet.');
        }
        if (in_array($p['status'], ['completed', 'refunded'], true) && in_array($o['payment_status'], ['paid', 'refunded'], true)) {
            return ['result' => 'paid', 'message' => 'Already paid. Nagad reference ' . (string) $p['provider_trx_id'] . '.'];
        }
        if (!$this->nagad()->configured()) {
            throw new PaymentException(409, 'payment_unavailable', 'The Nagad keys are not saved. Fill them in under Payments first.');
        }
        $r = $this->verifyNagad($p, $o);
        if (!$r['reached']) {
            $this->noteError((int) $p['id'], $r['error']);
            return ['result' => 'error', 'message' => $r['error']];
        }
        if ($r['completed']) {
            return $this->finalize($p, $r, $adminId) === 'paid'
                ? ['result' => 'paid', 'message' => 'Nagad confirms the payment. The order is now marked paid (reference ' . $r['trx_id'] . ').']
                : ['result' => 'failed', 'message' => 'Nagad says the payment is complete, but it does not match this order, so the order was left unpaid. See the order timeline and check the Nagad merchant app.'];
        }
        if ($r['pending']) {
            return ['result' => 'pending', 'message' => 'Nagad says the customer has not finished paying yet. Check again in a few minutes.'];
        }
        if ($r['status'] === '') {
            return ['result' => 'pending', 'message' => 'Nagad has no final answer for this payment yet. If the customer says they paid, check the Nagad merchant app.'];
        }
        $this->nagadNotPaid($p, $o, $r, $adminId);
        return ['result' => 'failed', 'message' => 'Nagad says this payment did not go through' . ($r['error'] !== '' ? ': ' . $r['error'] : '.')];
    }

    /**
     * bKash sends the customer's browser back here. Returns the address to redirect to: /order/{public_token}?payment=<word>
     * (paid, failed, cancelled, or pending when bKash could not be asked). The word is never taken from the request: it comes from bKash.
     */
    public function callback(string $paymentId, string $status): string
    {
        $p = preg_match('/^[A-Za-z0-9_-]{4,100}$/D', $paymentId) ? $this->paymentByProviderId($paymentId) : null;
        $o = $p === null ? null : $this->orders->row((int) $p['order_id']);
        if ($p === null || $o === null) {
            return '/?payment=failed'; // unknown payment: nothing is touched
        }
        $to = static fn(string $word): string => '/order/' . $o['public_token'] . '?payment=' . $word;
        if (in_array($p['status'], ['completed', 'refunded'], true)) {
            return $to('paid'); // a refresh or a second callback: nothing changes
        }

        $status = strtolower(trim($status));
        if ($status === 'success') {
            $viaExecute = false;
            $r = null;
            if ($this->claimExecute((int) $p['id'])) {
                $r = $this->api->execute($paymentId);
                $viaExecute = $r['reached'];
            }
            if (!$viaExecute) {
                $r = $this->api->query($paymentId); // execute timed out, or another callback is running it
            }
            if (!$r['reached']) {
                $this->noteError((int) $p['id'], $r['error'] . ' The shop can press "Check payment" on the order.');
                return $to('pending');
            }
            if ($r['completed']) {
                return $to($this->finalize($p, $r, null));
            }
            if ($viaExecute) {
                // bKash itself refused the execute. Unless an overlapping callback already completed it, the payment failed.
                $fresh = $this->paymentByProviderId($paymentId);
                if ($fresh !== null && in_array($fresh['status'], ['completed', 'refunded'], true)) {
                    return $to('paid');
                }
                $this->markNotPaid($p, 'failed', $r);
                return $to('failed');
            }
            // execute timed out, or another callback is running it: bKash's query does not say "complete" yet, so change nothing
            return $to('pending');
        }

        // failure or cancel: bKash is asked anyway, because a browser address can be forged
        $word = in_array($status, ['cancel', 'cancelled', 'canceled'], true) ? 'cancelled' : 'failed';
        $r = $this->api->query($paymentId);
        if ($r['reached'] && $r['completed']) {
            return $to($this->finalize($p, $r, null));
        }
        if ($r['reached'] && $p['status'] === 'initiated') {
            $this->markNotPaid($p, $word, $r);
        }
        return $to($word);
    }

    // ---- admin side ------------------------------------------------------------------------------------------------

    /**
     * "Check payment": asks bKash what happened and updates the order if the payment is complete.
     * @return array{result:string,message:string} result: paid | pending | failed | error
     */
    public function check(int $orderId, ?int $adminId): array
    {
        $o = $this->orderOrFail($orderId);
        if ($o['payment_method'] === 'nagad' && $o['payment_mode'] === 'gateway') {
            return $this->checkNagad($o, $adminId);
        }
        if ($o['payment_method'] !== 'bkash' || $o['payment_mode'] !== 'gateway') {
            throw new PaymentException(409, 'not_gateway', 'Only orders paid through bKash or Nagad online payment can be checked here.');
        }
        $p = $this->latestPayment($orderId);
        if ($p === null) {
            throw new PaymentException(409, 'no_payment', 'The customer has not started a bKash payment for this order yet.');
        }
        if (in_array($p['status'], ['completed', 'refunded'], true) && in_array($o['payment_status'], ['paid', 'refunded'], true)) {
            return ['result' => 'paid', 'message' => 'Already paid. bKash transaction ID ' . (string) $p['provider_trx_id'] . '.'];
        }
        if (!$this->api->configured()) {
            throw new PaymentException(409, 'payment_unavailable', 'The bKash credentials are not saved. Fill them in under Payments first.');
        }
        $r = $this->api->query((string) $p['provider_payment_id']);
        if (!$r['reached']) {
            $this->noteError((int) $p['id'], $r['error']);
            return ['result' => 'error', 'message' => $r['error']];
        }
        if ($r['completed']) {
            $word = $this->finalize($p, $r, $adminId);
            return $word === 'paid'
                ? ['result' => 'paid', 'message' => 'bKash confirms the payment. The order is now marked paid (transaction ID ' . $r['trx_id'] . ').']
                : ['result' => 'failed', 'message' => 'bKash says the payment is complete, but it does not match this order, so the order was left unpaid. See the order timeline and check bKash.'];
        }
        if ($r['pending']) {
            return ['result' => 'pending', 'message' => 'bKash says the customer has not finished paying yet. Check again in a few minutes.'];
        }
        if ($p['status'] === 'initiated') {
            $this->markNotPaid($p, 'failed', $r);
        }
        return ['result' => 'failed', 'message' => 'bKash says this payment did not go through' . ($r['message'] !== '' ? ': ' . $r['message'] : '.')];
    }

    /**
     * Owner only. Full or partial refund through bKash. $amount null = everything not yet refunded.
     * @return array{refunded:string,remaining:string,full:bool}
     */
    public function refund(int $orderId, ?string $amount, string $reason, ?int $adminId): array
    {
        $o = $this->orderOrFail($orderId);
        if ($o['payment_method'] === 'nagad') {
            throw new PaymentException(409, 'not_refundable', 'Refund Nagad payments in the Nagad merchant app. This shop cannot refund them.');
        }
        if ($o['payment_method'] !== 'bkash' || $o['payment_mode'] !== 'gateway') {
            throw new PaymentException(409, 'not_refundable', 'Only orders paid through bKash online payment can be refunded here. Cash and manual bKash payments are refunded by hand.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 300 || preg_match('/[<>]/', $reason)) {
            throw new PaymentException(422, 'validation_failed', 'Write a short reason (3 to 300 characters, no < or >).', ['reason' => 'Required: 3 to 300 characters.']);
        }
        $p = $this->latestPayment($orderId, ['completed', 'refunded']);
        if ($p === null || (string) $p['provider_trx_id'] === '') {
            throw new PaymentException(409, 'not_refundable', 'There is no completed bKash payment on this order to refund.');
        }
        $paid = (int) Amount::cents($p['amount']);
        $already = (int) Amount::cents($p['refunded_amount']);
        $left = $paid - $already;
        if ($left <= 0) {
            throw new PaymentException(409, 'already_refunded', 'This payment has already been refunded in full.');
        }
        $want = $amount === null || trim($amount) === '' ? $left : Amount::cents($amount);
        if ($want === null || $want <= 0 || $want > $left) {
            throw new PaymentException(422, 'validation_failed', 'Enter an amount above 0 and up to ' . Amount::format($left) . ' taka.', ['amount' => 'Between 0.01 and ' . Amount::format($left) . '.']);
        }
        if (!$this->api->configured()) {
            throw new PaymentException(409, 'payment_unavailable', 'The bKash credentials are not saved. Fill them in under Payments first.');
        }

        $r = $this->api->refund((string) $p['provider_payment_id'], (string) $p['provider_trx_id'], Amount::format($want), $reason);
        if (!$r['reached']) {
            $this->noteError((int) $p['id'], 'Refund: ' . $r['error']);
            throw new PaymentException(502, 'refund_unclear', 'bKash did not answer. The refund may or may not have gone through. Look in your bKash merchant account before trying again. ' . $r['error']);
        }
        if (!$r['refunded']) {
            $this->noteError((int) $p['id'], 'Refund refused: ' . $r['error']);
            throw new PaymentException(502, 'refund_refused', 'bKash did not accept the refund. ' . $r['error']);
        }

        $now = gmdate('Y-m-d H:i:s', $this->api->now());
        $full = Db::transaction($this->pdo, function () use ($p, $o, $want, $reason, $adminId, $now): bool {
            $fresh = $this->lockedPayment((int) $p['id']);
            $total = (int) Amount::cents($fresh['amount']);
            $new = (int) Amount::cents($fresh['refunded_amount']) + $want;
            $isFull = $new >= $total;
            $this->pdo->prepare('UPDATE payments SET refunded_amount = ?, status = ?, last_error = NULL, updated_at = ? WHERE id = ?')
                ->execute([Amount::format(min($new, $total)), $isFull ? 'refunded' : $fresh['status'], $now, (int) $p['id']]);
            if ($isFull) {
                $this->pdo->prepare("UPDATE orders SET payment_status = 'refunded', updated_at = ? WHERE id = ? AND payment_status = 'paid'")
                    ->execute([$now, (int) $o['id']]);
            }
            $this->orders->addEvent((int) $o['id'], 'payment', (string) $o['payment_status'], $isFull ? 'refunded' : (string) $o['payment_status'],
                'Refunded ' . Amount::format($want) . ' BDT through bKash' . ($isFull ? ' (full refund)' : ' (partial refund)') . '. Reason: ' . $reason, $adminId);
            return $isFull;
        });
        $afterCents = min($already + $want, $paid);
        return ['refunded' => Amount::format($afterCents), 'remaining' => Amount::format($paid - $afterCents), 'full' => (bool) $full];
    }

    /** Payment rows of an order for the admin screen. No provider secrets exist in these rows. */
    public function paymentsForOrder(int $orderId): array
    {
        $this->orderOrFail($orderId);
        $st = $this->pdo->prepare('SELECT * FROM payments WHERE order_id = ? ORDER BY id DESC LIMIT 20');
        $st->execute([$orderId]);
        $out = [];
        foreach ($st->fetchAll() as $p) {
            $paid = (int) Amount::cents($p['amount']);
            $ref = (int) Amount::cents($p['refunded_amount']);
            $out[] = [
                'id' => (int) $p['id'],
                'method' => (string) $p['method'],
                'mode' => (string) $p['mode'],
                'sandbox' => (int) $p['sandbox'] === 1,
                'status' => (string) $p['status'],
                'amount' => Amount::format($paid),
                'refunded_amount' => Amount::format($ref),
                'refundable' => $p['method'] === 'bkash' && $p['status'] === 'completed' && (string) $p['provider_trx_id'] !== '' ? Amount::format(max(0, $paid - $ref)) : '0.00',
                'transaction_id' => $p['provider_trx_id'],
                'last_error' => $p['last_error'],
                'created_at' => OrderRepository::iso((string) $p['created_at']),
                'completed_at' => OrderRepository::iso($p['completed_at'] === null ? null : (string) $p['completed_at']),
            ];
        }
        return $out;
    }

    // ---- the one place an order becomes paid ---------------------------------------------------------------------

    /**
     * $r is bKash's own answer saying the payment is complete. Checks it against the database, then marks the order paid.
     * One transaction, a lock on the order row (MySQL), and a compare-and-swap on the payment row: running this twice
     * (or twice at the same instant) marks paid once and writes one timeline event.
     * @return string 'paid' or 'failed'
     */
    private function finalize(array $p, array $r, ?int $adminId): string
    {
        return Db::transaction($this->pdo, function () use ($p, $r, $adminId): string {
            $o = $this->lockedOrder((int) $p['order_id']);
            if ($o === null) {
                return 'failed';
            }
            $now = gmdate('Y-m-d H:i:s', $this->api->now());
            $trx = mb_substr((string) $r['trx_id'], 0, 100);
            $name = $p['method'] === 'nagad' ? 'Nagad' : 'bKash';
            $problem = '';
            if ($trx === '') {
                $problem = $name . ' gave no transaction ID.';
            } elseif (!Amount::same($r['amount'], $o['total']) || !Amount::same($p['amount'], $o['total'])) {
                $problem = 'The amount ' . $name . ' reports does not match the order total.';
            } elseif ($r['currency'] !== null && strtoupper((string) $r['currency']) !== 'BDT') {
                $problem = $name . ' reports a currency other than BDT.';
            } elseif (!hash_equals((string) $p['provider_payment_id'], (string) ($r['payment_id'] !== '' ? $r['payment_id'] : $p['provider_payment_id']))) {
                $problem = $name . ' answered for a different payment.';
            }
            if ($problem !== '') {
                $st = $this->pdo->prepare("UPDATE payments SET status = 'failed', provider_status_code = ?, provider_message = ?, last_error = ?, updated_at = ? WHERE id = ? AND status IN ('initiated', 'failed', 'cancelled')");
                $st->execute([substr($r['code'], 0, 20), substr($r['message'], 0, 255), substr($this->cleanFor($p, $problem . ' The order was left unpaid. Check ' . $name . '.'), 0, 255), $now, (int) $p['id']]);
                if ($st->rowCount() === 1) {
                    $this->orders->addEvent((int) $o['id'], 'payment', null, null, $problem . ' The order was left unpaid. Check this payment in your ' . $name . ' merchant account.', $adminId);
                }
                return 'failed';
            }

            $st = $this->pdo->prepare("UPDATE payments SET status = 'completed', provider_trx_id = ?, provider_status_code = ?, provider_message = ?, last_error = NULL, completed_at = ?, updated_at = ? WHERE id = ? AND status IN ('initiated', 'failed', 'cancelled')");
            $st->execute([$trx, substr($r['code'], 0, 20), substr($r['message'], 0, 255), $now, $now, (int) $p['id']]);
            if ($st->rowCount() !== 1) {
                return 'paid'; // another callback got here first and did the work: nothing more to do
            }
            if (in_array($o['payment_status'], ['paid', 'refunded'], true)) {
                $this->pdo->prepare('UPDATE payments SET last_error = ?, updated_at = ? WHERE id = ?')
                    ->execute(['The order was already paid when ' . $name . ' confirmed this payment. Check for a double payment.', $now, (int) $p['id']]);
                $this->orders->addEvent((int) $o['id'], 'payment', null, null, $name . ' confirmed a payment (transaction ' . $trx . ') but the order was already marked paid. Check for a double payment.', $adminId);
                return 'paid';
            }
            $this->pdo->prepare("UPDATE orders SET payment_status = 'paid', payment_reference = ?, updated_at = ? WHERE id = ? AND payment_status NOT IN ('paid', 'refunded')")
                ->execute([$trx, $now, (int) $o['id']]);
            $this->orders->addEvent((int) $o['id'], 'payment', (string) $o['payment_status'], 'paid', 'Paid with ' . $name . ' online payment. Transaction ID ' . $trx . '.', $adminId);
            return 'paid';
        });
    }

    // ---- small helpers -------------------------------------------------------------------------------------------

    private function claimExecute(int $paymentRowId): bool
    {
        $now = $this->api->now();
        $st = $this->pdo->prepare("UPDATE payments SET execute_started_at = ?, updated_at = ? WHERE id = ? AND status IN ('initiated', 'failed', 'cancelled') AND (execute_started_at IS NULL OR execute_started_at < ?)");
        $st->execute([gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now), $paymentRowId, gmdate('Y-m-d H:i:s', $now - self::CLAIM_SECONDS)]);
        return $st->rowCount() === 1;
    }

    private function markNotPaid(array $p, string $status, array $r): void
    {
        $why = $r['error'] !== '' ? $r['error'] : 'The customer did not complete the ' . ($p['method'] === 'nagad' ? 'Nagad' : 'bKash') . ' payment.';
        $this->pdo->prepare("UPDATE payments SET status = ?, provider_status_code = ?, provider_message = ?, last_error = ?, updated_at = ? WHERE id = ? AND status IN ('initiated', 'failed', 'cancelled')")
            ->execute([$status, substr($r['code'], 0, 20), substr($r['message'], 0, 255), substr($this->cleanFor($p, $why), 0, 255), gmdate('Y-m-d H:i:s', $this->api->now()), (int) $p['id']]);
    }

    private function fail(int $rowId, array $r, string $why): void
    {
        $this->pdo->prepare("UPDATE payments SET status = 'failed', provider_status_code = ?, provider_message = ?, last_error = ?, updated_at = ? WHERE id = ?")
            ->execute([substr((string) ($r['code'] ?? ''), 0, 20), substr((string) ($r['message'] ?? ''), 0, 255), substr($this->api->clean($why), 0, 255), gmdate('Y-m-d H:i:s', $this->api->now()), $rowId]);
    }

    /** Remove secrets from a text using the right gateway's list (the Nagad private key is hidden too). */
    private function cleanFor(array $p, string $text): string
    {
        return $p['method'] === 'nagad' ? $this->nagad()->clean($text) : $this->api->clean($text);
    }

    private function failRow(int $rowId, string $why): void
    {
        $this->pdo->prepare("UPDATE payments SET status = 'failed', last_error = ?, updated_at = ? WHERE id = ?")
            ->execute([substr($this->nagad()->clean($why), 0, 255), gmdate('Y-m-d H:i:s', $this->api->now()), $rowId]);
    }

    private function noteError(int $rowId, string $why): void
    {
        $this->pdo->prepare('UPDATE payments SET last_error = ?, updated_at = ? WHERE id = ?')
            ->execute([substr($this->api->clean($why), 0, 255), gmdate('Y-m-d H:i:s', $this->api->now()), $rowId]);
    }

    private function count(string $sql, array $args): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return (int) $st->fetchColumn();
    }

    private function paymentByProviderId(string $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM payments WHERE provider_payment_id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    /** @param string[]|null $statuses */
    private function latestPayment(int $orderId, ?array $statuses = null): ?array
    {
        $in = $statuses === null ? '' : ' AND status IN (' . implode(', ', array_fill(0, count($statuses), '?')) . ')';
        $st = $this->pdo->prepare('SELECT * FROM payments WHERE order_id = ? AND provider_payment_id IS NOT NULL' . $in . ' ORDER BY id DESC LIMIT 1');
        $st->execute(array_merge([$orderId], $statuses ?? []));
        return $st->fetch() ?: null;
    }

    private function orderOrFail(int $id): array
    {
        return $this->orders->row($id) ?? throw new PaymentException(404, 'not_found', 'Order not found.');
    }

    private function lockedOrder(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM orders WHERE id = ?' . $this->forUpdate());
        $st->execute([$id]);
        return $st->fetch() ?: null;
    }

    private function lockedPayment(int $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM payments WHERE id = ?' . $this->forUpdate());
        $st->execute([$id]);
        return $st->fetch() ?: throw new PaymentException(404, 'not_found', 'Payment not found.');
    }

    private function forUpdate(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }
}
