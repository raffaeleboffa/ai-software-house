<?php
declare(strict_types=1);

namespace App\Core;

use App\Core\Middleware\AuthMiddleware;
use App\Core\Middleware\CsrfMiddleware;
use App\Core\Middleware\MiddlewareInterface;
use App\Core\Middleware\RoleMiddleware;

final class Router
{
    /** @var list<array{method:string,regex:string,handler:mixed,middleware:list<string>}> */
    private array $routes = [];

    /** @param array{0:class-string,1:string}|callable $handler @param list<string> $middleware */
    public function add(string $method, string $pattern, mixed $handler, array $middleware = []): void
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => self::compile($pattern),
            'handler' => $handler,
            'middleware' => $middleware,
        ];
    }

    public function get(string $p, mixed $h, array $m = []): void { $this->add('GET', $p, $h, $m); }
    public function post(string $p, mixed $h, array $m = []): void { $this->add('POST', $p, $h, $m); }
    public function put(string $p, mixed $h, array $m = []): void { $this->add('PUT', $p, $h, $m); }
    public function delete(string $p, mixed $h, array $m = []): void { $this->add('DELETE', $p, $h, $m); }

    public static function compile(string $pattern): string
    {
        $parts = [];
        foreach (explode('/', trim($pattern, '/')) as $seg) {
            if (preg_match('/^\{([A-Za-z_][A-Za-z0-9_]*)\}$/', $seg, $m)) {
                $parts[] = '(?P<' . $m[1] . '>[^/]+)';
            } else {
                $parts[] = preg_quote($seg, '#');
            }
        }
        return '#^/' . implode('/', $parts) . '/?$#';
    }

    /** @return array{0:?array,1:list<string>} [route|null, allowedMethods] */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $m) === 1) {
                if ($route['method'] === strtoupper($method)) {
                    $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                    return [['route' => $route, 'params' => $params], []];
                }
                $allowed[] = $route['method'];
            }
        }
        return [null, array_values(array_unique($allowed))];
    }

    public function dispatch(Request $request): Response
    {
        [$found, $allowed] = $this->match($request->method, $request->path);
        if ($found === null) {
            if ($allowed !== []) {
                throw new HttpException(405, 'Metodo non consentito.', 'METHOD_NOT_ALLOWED', 'VALIDATION_ERROR', ['Allow' => implode(', ', $allowed)]);
            }
            throw new HttpException(404, 'Risorsa non trovata.', 'NOT_FOUND');
        }

        $route = $found['route'];
        foreach ($route['middleware'] as $spec) {
            $early = $this->resolveMiddleware($spec)->handle($request);
            if ($early !== null) {
                return $early;
            }
        }

        $handler = $route['handler'];
        if (is_array($handler)) {
            [$class, $method] = $handler;
            $result = (new $class())->$method($request, $found['params']);
        } else {
            $result = $handler($request, $found['params']);
        }
        if (!$result instanceof Response) {
            throw new \LogicException('Un handler deve restituire un Response.');
        }
        return $result;
    }

    private function resolveMiddleware(string $spec): MiddlewareInterface
    {
        [$name, $arg] = array_pad(explode(':', $spec, 2), 2, null);
        return match ($name) {
            'auth' => new AuthMiddleware(),
            'csrf' => new CsrfMiddleware(),
            'role' => new RoleMiddleware((string) $arg),
            default => throw new \LogicException("Middleware sconosciuto: {$spec}"),
        };
    }
}
