<?php

declare(strict_types=1);

namespace Talyvane\Core\Http;

use InvalidArgumentException;

final class Router
{
    /** @var array<string, array<string, callable(Request): Response>> */
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function add(string $method, string $path, callable $handler): void
    {
        $method = strtoupper(trim($method));
        $path = Request::create($method, $path)->path();

        if (isset($this->routes[$path][$method])) {
            throw new InvalidArgumentException(sprintf('Route already registered: %s %s', $method, $path));
        }

        $this->routes[$path][$method] = $handler;
    }

    public function dispatch(Request $request): Response
    {
        $routes = $this->routes[$request->path()] ?? null;
        if ($routes === null) {
            return $this->withoutHeadBody($request, Response::text('Not Found', 404));
        }

        $method = $request->method();
        $handler = $routes[$method] ?? ($method === 'HEAD' ? ($routes['GET'] ?? null) : null);
        if ($handler === null) {
            $allowed = array_keys($routes);
            if (isset($routes['GET'])) {
                $allowed[] = 'HEAD';
            }
            $allowed = array_values(array_unique($allowed));
            sort($allowed);
            return $this->withoutHeadBody($request, Response::text('Method Not Allowed', 405, ['Allow' => implode(', ', $allowed)]));
        }

        $response = $handler($request);
        if (!$response instanceof Response) {
            throw new InvalidArgumentException('Route handlers must return a Response instance.');
        }

        return $this->withoutHeadBody($request, $response);
    }

    private function withoutHeadBody(Request $request, Response $response): Response
    {
        if ($request->method() !== 'HEAD') {
            return $response;
        }

        return new Response('', $response->status(), $response->headers());
    }
}
