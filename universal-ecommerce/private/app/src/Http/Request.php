<?php
declare(strict_types=1);

namespace App\Http;

final class Request
{
    public const MAX_BODY_BYTES = 1048576; // 1 MB of JSON
    public const MAX_PER_PAGE = 100;

    /** @var array<string,string> filled by the router from {name} parts */
    public array $params = [];
    /** Anything middleware wants to pass to the handler (for example the logged-in user). */
    public array $attributes = [];
    private ?array $json = null;

    /** @param array<string,mixed> $query @param array<string,string> $headers lower-case names */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $headers = [],
        private ?string $rawBody = null,
    ) {
    }

    /** Build from PHP globals. $path is what comes after /api/v1. */
    public static function fromGlobals(): self
    {
        $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $uri = rawurldecode($uri);
        $pos = strpos($uri, '/api/v1');
        $path = $pos === false ? $uri : substr($uri, $pos + strlen('/api/v1'));
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (strncmp($k, 'HTTP_', 5) === 0) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $k => $name) {
            if (isset($_SERVER[$k])) {
                $headers[$name] = (string) $_SERVER[$k];
            }
        }
        return new self(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), self::normalizePath($path), $_GET, $headers);
    }

    public static function normalizePath(string $path): string
    {
        $path = '/' . trim($path, '/');
        return $path;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? '';
    }

    public function ip(): string
    {
        // shortcut: uses REMOTE_ADDR only (not proxy headers), upgrade when the site sits behind a trusted proxy or CDN
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    public function page(): int
    {
        return max(1, (int) ($this->query['page'] ?? 1));
    }

    public function perPage(int $default = 20): int
    {
        $n = (int) ($this->query['per_page'] ?? $default);
        return min(self::MAX_PER_PAGE, max(1, $n));
    }

    /** True when the request carries a body (JSON). */
    public function hasBody(): bool
    {
        return $this->bodyText() !== '';
    }

    /**
     * Decoded JSON body as an array (empty array when there is no body).
     * Throws 413 when too big, 415 when not JSON, 400 when the JSON is broken or not an object/array.
     */
    public function json(): array
    {
        if ($this->json !== null) {
            return $this->json;
        }
        $text = $this->bodyText();
        if ($text === '') {
            return $this->json = [];
        }
        $type = strtolower((string) $this->header('content-type'));
        if (!str_starts_with($type, 'application/json')) {
            throw new ApiException(415, 'unsupported_media_type', 'Send the request body as JSON with the header "Content-Type: application/json".');
        }
        try {
            $data = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ApiException(400, 'invalid_json', 'The request body is not valid JSON. Check for missing quotes or commas.');
        }
        if (!is_array($data)) {
            throw new ApiException(400, 'invalid_json', 'The request body must be a JSON object or list.');
        }
        return $this->json = $data;
    }

    private function bodyText(): string
    {
        if ($this->rawBody !== null) {
            if (strlen($this->rawBody) > self::MAX_BODY_BYTES) {
                throw new ApiException(413, 'payload_too_large', 'The request body is too large (limit 1 MB).');
            }
            return $this->rawBody;
        }
        if (in_array($this->method, ['GET', 'HEAD'], true)) {
            return $this->rawBody = '';
        }
        // Task 04: file uploads (multipart/form-data) are read by PHP into $_FILES, not through php://input,
        // and have their own limits (post_max_size and the image rules), so the 1 MB JSON limit does not apply.
        if (str_starts_with(strtolower((string) $this->header('content-type')), 'multipart/form-data')) {
            return $this->rawBody = '';
        }
        $len = (int) ($this->header('content-length') ?? 0);
        if ($len > self::MAX_BODY_BYTES) {
            throw new ApiException(413, 'payload_too_large', 'The request body is too large (limit 1 MB).');
        }
        // Read at most limit+1 bytes so a lying Content-Length cannot use up memory.
        $in = fopen('php://input', 'rb');
        $text = $in ? (string) stream_get_contents($in, self::MAX_BODY_BYTES + 1) : '';
        if ($in) {
            fclose($in);
        }
        $this->rawBody = $text;
        return $this->bodyText();
    }
}
