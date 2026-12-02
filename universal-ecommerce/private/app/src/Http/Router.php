<?php
declare(strict_types=1);

namespace App\Http;

/**
 * Method + path pattern router.
 *   $r->get('/products/{id:\d+}', fn(Request $req) => Response::ok([...]), ['auth']);
 * Patterns are relative to /api/v1. {name} matches one path part; {name:regex} adds a rule.
 * Handler: fn(Request $req): Response|array|null  (an array becomes the "data" of an ok envelope).
 * Middleware are referred to by name (see middleware()), optionally with an argument: 'perm:products.manage'.
 */
final class Router
{
    /** @var array<int,array{method:string,regex:string,handler:callable,mw:string[]}> */
    private array $routes = [];
    /** @var array<string,callable> name => factory(?string $arg): callable(Request,callable):Response */
    private array $factories = [];

    /** @param string[] $middleware */
    public function add(string $method, string $pattern, callable $handler, array $middleware = []): void
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => self::compile(Request::normalizePath($pattern)),
            'handler' => $handler,
            'mw' => $middleware,
        ];
    }

    public function get(string $p, callable $h, array $mw = []): void { $this->add('GET', $p, $h, $mw); }
    public function post(string $p, callable $h, array $mw = []): void { $this->add('POST', $p, $h, $mw); }
    public function put(string $p, callable $h, array $mw = []): void { $this->add('PUT', $p, $h, $mw); }
    public function patch(string $p, callable $h, array $mw = []): void { $this->add('PATCH', $p, $h, $mw); }
    public function delete(string $p, callable $h, array $mw = []): void { $this->add('DELETE', $p, $h, $mw); }

    /**
     * Register a middleware by name. The factory gets the text after ":" (or null) and returns
     * fn(Request $req, callable $next): Response.
     */
    public function middleware(string $name, callable $factory): void
    {
        $this->factories[$name] = $factory;
    }

    public function dispatch(Request $req): Response
    {
        $allowed = [];
        $head = $req->method === 'HEAD';
        $method = $head ? 'GET' : $req->method;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $req->path, $m)) {
                continue;
            }
            if ($route['method'] !== $method) {
                $allowed[$route['method']] = true;
                continue;
            }
            $req->params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            // Body problems (400/413/415) are reported only for routes that exist.
            if ($req->hasBody()) {
                $req->json();
            }
            $core = static fn(Request $r): Response => self::toResponse(($route['handler'])($r));
            return $this->chain($route['mw'], $core)($req);
        }
        if ($allowed) {
            if (isset($allowed['GET'])) {
                $allowed['HEAD'] = true;
            }
            throw new ApiException(405, 'method_not_allowed', 'This address does not accept ' . $req->method . ' requests. Allowed: ' . implode(', ', array_keys($allowed)) . '.', [], ['Allow' => implode(', ', array_keys($allowed))]);
        }
        throw new ApiException(404, 'not_found', 'There is nothing at this address.');
    }

    /** @param string[] $names */
    private function chain(array $names, callable $core): callable
    {
        $next = $core;
        foreach (array_reverse($names) as $spec) {
            [$name, $arg] = array_pad(explode(':', $spec, 2), 2, null);
            if (!isset($this->factories[$name])) {
                // A route asked for a middleware nobody registered. Fail closed, never skip it.
                throw new \LogicException("Route uses unknown middleware \"$name\".");
            }
            $mw = ($this->factories[$name])($arg);
            $inner = $next;
            $next = static fn(Request $r): Response => $mw($r, $inner);
        }
        return $next;
    }

    private static function toResponse(mixed $result): Response
    {
        return $result instanceof Response ? $result : Response::ok($result);
    }

    private static function compile(string $pattern): string
    {
        $regex = preg_replace_callback('~\{(\w+)(?::([^}]+))?\}|[^{]+~', static function (array $m): string {
            if (isset($m[1]) && $m[1] !== '') {
                return '(?P<' . $m[1] . '>' . ($m[2] ?? '[^/]+') . ')';
            }
            return preg_quote($m[0], '~');
        }, $pattern);
        return '~^' . $regex . '$~';
    }
}
