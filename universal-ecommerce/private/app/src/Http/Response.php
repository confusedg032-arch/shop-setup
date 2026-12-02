<?php
declare(strict_types=1);

namespace App\Http;

/**
 * Every API answer uses one envelope:
 *   success: {"ok":true,"data":...}
 *   failure: {"ok":false,"error":{"code":"...","message":"...","fields":{...}}}
 */
final class Response
{
    /** @param array<string,string> $headers */
    public function __construct(public int $status, public array $body, public array $headers = [])
    {
    }

    public static function ok(mixed $data = null, int $status = 200): self
    {
        return new self($status, ['ok' => true, 'data' => $data ?? new \stdClass()]);
    }

    public static function created(mixed $data = null): self
    {
        return self::ok($data, 201);
    }

    /** @param array<string,string> $fields */
    public static function error(int $status, string $code, string $message, array $fields = [], array $extra = []): self
    {
        $error = ['code' => $code, 'message' => $message] + $extra;
        if ($fields) {
            $error['fields'] = $fields;
        }
        return new self($status, ['ok' => false, 'error' => $error]);
    }

    /** List answer: data.items plus data.pagination {page, per_page, total, total_pages}. */
    public static function paginated(array $items, int $total, int $page, int $perPage): self
    {
        return self::ok([
            'items' => array_values($items),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $perPage > 0 ? (int) ceil($total / $perPage) : 0,
            ],
        ]);
    }

    public function send(bool $headOnly = false): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }
        if (!$headOnly) {
            echo json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
    }
}
