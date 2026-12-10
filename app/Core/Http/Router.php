<?php

declare(strict_types=1);

namespace Talyvane\Core\Http;

use InvalidArgumentException;

final class Router
{
    /** @var array<string, array<string, callable(Request): Response>> */
    private array $routes = [];

    /** @var list<array{path:string,method:string,regex:string,names:list<string>,handler:callable(Request):Response}> */
    private array $patternRoutes = [];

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

        if (!str_contains($path, '{') && !str_contains($path, '}')) {
            if (isset($this->routes[$path][$method])) {
                throw new InvalidArgumentException(sprintf('Route already registered: %s %s', $method, $path));
            }
            $this->routes[$path][$method] = $handler;
            return;
        }

        $segments = explode('/', $path);
        $regexSegments = [];
        $names = [];
        foreach ($segments as $segment) {
            if (str_contains($segment, '{') || str_contains($segment, '}')) {
                if (preg_match('/\A\{([a-z][a-z0-9_]*)\}\z/D', $segment, $matches) !== 1) {
                    throw new InvalidArgumentException('Route placeholders must occupy a complete path segment.');
                }
                if (in_array($matches[1], $names, true)) {
                    throw new InvalidArgumentException('Route placeholder names must be unique.');
                }
                $names[] = $matches[1];
                $regexSegments[] = '(?P<' . $matches[1] . '>[^/]+)';
            } else {
                $regexSegments[] = preg_quote($segment, '#');
            }
        }

        foreach ($this->patternRoutes as $route) {
            if ($route['path'] === $path && $route['method'] === $method) {
                throw new InvalidArgumentException(sprintf('Route already registered: %s %s', $method, $path));
            }
        }

        $this->patternRoutes[] = [
            'path' => $path,
            'method' => $method,
            'regex' => '#^' . implode('/', $regexSegments) . '$#D',
            'names' => $names,
            'handler' => $handler,
        ];
    }

    public function dispatch(Request $request): Response
    {
        $routes = $this->routes[$request->path()] ?? null;
        if ($routes !== null) {
            return $this->dispatchMatched($request, $routes);
        }

        $matches = [];
        foreach ($this->patternRoutes as $route) {
            if (preg_match($route['regex'], $request->path(), $captures) !== 1) {
                continue;
            }
            $matches[] = ['route' => $route, 'captures' => $captures];
        }

        if ($matches === []) {
            return $this->withoutHeadBody($request, Response::text('Not Found', 404));
        }

        $allowed = array_values(array_unique(array_map(
            static fn (array $match): string => $match['route']['method'],
            $matches
        )));
        if (in_array('GET', $allowed, true)) {
            $allowed[] = 'HEAD';
        }
        $allowed = array_values(array_unique($allowed));
        sort($allowed);

        foreach ($matches as $match) {
            $route = $match['route'];
            if ($route['method'] !== $request->method()
                && !($request->method() === 'HEAD' && $route['method'] === 'GET')) {
                continue;
            }

            $parameters = [];
            foreach ($route['names'] as $name) {
                $value = rawurldecode((string) ($match['captures'][$name] ?? ''));
                if ($value === '' || str_contains($value, '/') || str_contains($value, '\\') || str_contains($value, "\0")) {
                    return $this->withoutHeadBody($request, Response::text('Not Found', 404));
                }
                $parameters[$name] = $value;
            }

            $response = ($route['handler'])($request->withRouteParameters($parameters));
            if (!$response instanceof Response) {
                throw new InvalidArgumentException('Route handlers must return a Response instance.');
            }
            return $this->withoutHeadBody($request, $response);
        }

        return $this->withoutHeadBody(
            $request,
            Response::text('Method Not Allowed', 405, ['Allow' => implode(', ', $allowed)])
        );
    }

    /** @param array<string, callable(Request): Response> $routes */
    private function dispatchMatched(Request $request, array $routes): Response
    {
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
