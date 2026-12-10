<?php

declare(strict_types=1);

namespace Talyvane\\Core\\Http;

use InvalidArgumentException;

final class Router
{
    /** @var array<string, array<string, callable(Request): Response>> */
    private array $routes = [];

    /** @param callable(Request): Response $handler */
    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    /** @param callable(Request): Response $handler */
    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    /** @param callable(Request): Response $handler */
    public function add(string $method, string $path, callable $handler): void
    {
        $method = strtoupper(trim($method));
        $request = Request::create($method, $path);
        $path = $request->path();

        if (isset($this->routes[$path][$method])) {
            throw new InvalidArgumentException(sprintf('Route already registered: %s %s', $method, $path));
        }

        $this->routes[$path][$method] = $handler;
    }

    public function dispatch(Request $request): Response
    {
        $pathRoutes = $this->routes[$request->path()] ?? null;
        if ($pathRoutes === null) {
            return Response::text('Not Found', 404);
        }

        $handler = $pathRoutes[$request->method()] ?? null;
        if ($handler === null) {
            $allowed = array_keys($pathRoutes);
            sort($allowed);
            return Response::text('Method Not Allowed', 405, ['Allow' => implode(', ', $allowed)]);
        }

        $response = $handler($request);
        if (!$response instanceof Response) {
            throw new InvalidArgumentException('Route handlers must return a Response instance.');
        }

        return $response;
    }
}
