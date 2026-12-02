<?php
declare(strict_types=1);

namespace App\Payments\Admin;

use App\Auth\Audit;
use App\Auth\Http;
use App\Core\App;
use App\Core\Logger;
use App\Orders\OrderActions;
use App\Payments\Amount;
use App\Payments\PaymentException;
use App\Payments\PaymentService;

/** Admin payment endpoints. Routes are registered through Guard::route in routes/admin_payments.php. */
final class PaymentsController
{
    private const TEST_LIMIT = 5; // test connections per minute per person

    /** GET /admin/orders/{id}/payments (orders.manage): the order's payment rows. */
    public static function listForOrder(array $p, array $auth): void
    {
        try {
            $rows = PaymentService::default()->paymentsForOrder((int) ($p['id'] ?? 0));
        } catch (PaymentException $e) {
            Http::fail($e->status, $e->errorCode, $e->getMessage(), $e->fields ?: null);
        }
        Http::ok(['items' => $rows]);
    }

    /** POST /admin/orders/{id}/payment/check (orders.manage) */
    public static function check(array $p, array $auth): void
    {
        $id = (int) ($p['id'] ?? 0);
        try {
            $res = PaymentService::default()->check($id, (int) $auth['user']['id']);
            $res['order'] = OrderActions::default()->repo()->view($id);
        } catch (PaymentException $e) {
            Http::fail($e->status, $e->errorCode, $e->getMessage(), $e->fields ?: null);
        }
        Http::ok($res);
    }

    /** POST /admin/orders/{id}/payment/refund (payments.settings: owner only). Body: amount (optional), reason (required). */
    public static function refund(array $p, array $auth, ?array $body = null): void
    {
        $id = (int) ($p['id'] ?? 0);
        $b = $body ?? Http::body(); // $body is only passed by tests
        $amount = $b['amount'] ?? null;
        if (is_int($amount) || is_float($amount)) {
            $amount = number_format((float) $amount, 2, '.', '');
        } elseif ($amount !== null && !is_string($amount)) {
            Http::fail(422, 'validation_failed', 'Enter the amount as a number such as 150.00.', ['amount' => 'Enter a number.']);
        }
        try {
            $res = PaymentService::default()->refund($id, $amount === null ? null : (string) $amount, Http::str($b, 'reason'), (int) $auth['user']['id']);
            Audit::log(Audit::PAYMENT_REFUNDED, (int) $auth['user']['id'], 'order ' . $id . ', refunded ' . Amount::format((int) Amount::cents($res['refunded'])) . ' in total');
            $res['order'] = OrderActions::default()->repo()->view($id);
        } catch (PaymentException $e) {
            Http::fail($e->status, $e->errorCode, $e->getMessage(), $e->fields ?: null);
        }
        Http::ok($res);
    }

    /** POST /admin/payments/bkash/test (payments.settings): gets a token with the saved credentials. Makes no payment. */
    public static function test(array $p, array $auth): void
    {
        $uid = (int) $auth['user']['id'];
        $st = App::db()->prepare('SELECT COUNT(*) FROM audit_log WHERE action = ? AND user_id = ? AND created_at >= ?');
        $st->execute([Audit::BKASH_TEST, $uid, gmdate('Y-m-d H:i:s', time() - 60)]);
        if ((int) $st->fetchColumn() >= self::TEST_LIMIT) {
            Http::fail(429, 'rate_limited', 'Too many tests. Wait a minute and try again.');
        }
        Audit::log(Audit::BKASH_TEST, $uid, '');
        try {
            $res = PaymentService::default()->api()->testCredentials();
        } catch (\Throwable $e) {
            Logger::error('bKash connection test failed unexpectedly', ['class' => get_class($e)]);
            $res = ['ok' => false, 'message' => 'The test could not run. Check that the settings are saved and that the server can make HTTPS calls, then try again.'];
        }
        Http::ok(['ok' => $res['ok'], 'message' => $res['message']]);
    }

    /** POST /admin/payments/nagad/test (payments.settings): checks the keys and whether the gateway address answers. Makes no payment. */
    public static function nagadTest(array $p, array $auth): void
    {
        $uid = (int) $auth['user']['id'];
        $st = App::db()->prepare('SELECT COUNT(*) FROM audit_log WHERE action = ? AND user_id = ? AND created_at >= ?');
        $st->execute([Audit::NAGAD_TEST, $uid, gmdate('Y-m-d H:i:s', time() - 60)]);
        if ((int) $st->fetchColumn() >= self::TEST_LIMIT) {
            Http::fail(429, 'rate_limited', 'Too many tests. Wait a minute and try again.');
        }
        Audit::log(Audit::NAGAD_TEST, $uid, '');
        try {
            $res = PaymentService::default()->nagad()->connectionCheck();
        } catch (\Throwable $e) {
            Logger::error('Nagad connection check failed unexpectedly', ['class' => get_class($e)]);
            $res = ['ok' => false, 'checks' => [], 'note' => 'The check could not run. Check that the settings are saved, then try again.'];
        }
        Http::ok($res);
    }
}
