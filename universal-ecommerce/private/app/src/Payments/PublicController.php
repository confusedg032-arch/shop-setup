<?php
declare(strict_types=1);

namespace App\Payments;

use App\Auth\Http;
use App\Core\Logger;

/** The three customer-facing payment endpoints. No login (the customer's browser calls them); everything is re-checked on the server. */
final class PublicController
{
    /** GET /payments/methods: enabled payment methods. Never a secret. */
    public static function methods(array $p, array $auth): void
    {
        Http::ok(['items' => PaymentSettings::default()->publicMethods()]);
    }

    /** POST /payments/bkash/start: body { order_number, public_token } */
    public static function start(array $p, array $auth, ?array $body = null): void
    {
        $b = $body ?? Http::body(); // $body is only passed by tests
        $number = $b['order_number'] ?? '';
        $number = is_int($number) ? (string) $number : (is_string($number) ? trim($number) : '');
        try {
            $res = PaymentService::default()->start($number, Http::str($b, 'public_token'), Http::ip());
        } catch (PaymentException $e) {
            Http::fail($e->status, $e->errorCode, $e->getMessage(), $e->fields ?: null);
        }
        Http::ok($res);
    }

    /** GET /payments/bkash/callback?paymentID=...&status=...: bKash sends the browser here. Always answers with a redirect. */
    public static function callback(array $p, array $auth): void
    {
        $id = is_string($_GET['paymentID'] ?? null) ? $_GET['paymentID'] : '';
        $status = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
        try {
            $to = PaymentService::default()->callback($id, $status);
        } catch (\Throwable $e) {
            Logger::error('bKash callback failed unexpectedly', ['class' => get_class($e)]);
            $to = '/?payment=failed';
        }
        Http::json(302, ['ok' => true], ['Location: ' . $to]);
    }

    /** POST /payments/nagad/start: body { order_number, public_token } */
    public static function nagadStart(array $p, array $auth, ?array $body = null): void
    {
        $b = $body ?? Http::body(); // $body is only passed by tests
        $number = $b['order_number'] ?? '';
        $number = is_int($number) ? (string) $number : (is_string($number) ? trim($number) : '');
        try {
            $res = PaymentService::default()->startNagad($number, Http::str($b, 'public_token'), Http::ip());
        } catch (PaymentException $e) {
            Http::fail($e->status, $e->errorCode, $e->getMessage(), $e->fields ?: null);
        } catch (\Throwable $e) {
            Logger::error('Nagad start failed unexpectedly', ['class' => get_class($e)]);
            Http::fail(502, 'payment_unavailable', 'Online payment could not be started. Please try again, or contact the shop.');
        }
        Http::ok($res);
    }

    /** GET /payments/nagad/callback?payment_ref_id=...&status=...: Nagad sends the browser here. Always answers with a redirect. */
    public static function nagadCallback(array $p, array $auth): void
    {
        $ref = is_string($_GET['payment_ref_id'] ?? null) ? $_GET['payment_ref_id'] : '';
        $status = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
        try {
            $to = PaymentService::default()->callbackNagad($ref, $status);
        } catch (\Throwable $e) {
            Logger::error('Nagad callback failed unexpectedly', ['class' => get_class($e)]);
            $to = '/?payment=failed';
        }
        Http::json(302, ['ok' => true], ['Location: ' . $to]);
    }
}
