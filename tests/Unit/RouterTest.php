<?php

declare(strict_types=1);

use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;

return [
    'dispatches a registered GET route' => static function (): void {
        $router = new Router();
        $router->get('/health', static fn (Request $request): Response => Response::text('ok'));
        $response = $router->dispatch(Request::create('GET', '/health'));
        if ($response->status() !== 200 || $response->body() !== 'ok') {
            throw new RuntimeException('Expected the registered route to return HTTP 200 and body "ok".');
        }
    },
    'dispatches parameterized GET routes and exposes decoded route parameters' => static function (): void {
        $router = new Router();
        $router->get('/companions/{slug}', static fn (Request $request): Response => Response::text((string) $request->routeParameter('slug')));
        $response = $router->dispatch(Request::create('GET', '/companions/amelia-rose'));
        if ($response->status() !== 200 || $response->body() !== 'amelia-rose') {
            throw new RuntimeException('Expected a parameterized route to expose its slug.');
        }
    },
    'returns 405 for a matching parameterized route with an unsupported method' => static function (): void {
        $router = new Router();
        $router->get('/companions/{slug}', static fn (Request $request): Response => Response::text('profile'));
        $response = $router->dispatch(Request::create('POST', '/companions/amelia-rose'));
        if ($response->status() !== 405 || ($response->headers()['Allow'] ?? '') !== 'GET, HEAD') {
            throw new RuntimeException('Expected parameterized routes to preserve method restrictions.');
        }
    },
    'rejects malformed parameterized route templates' => static function (): void {
        $router = new Router();
        try {
            $router->get('/companions/{slug}/extra{bad}', static fn (Request $request): Response => Response::text('x'));
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Expected malformed route placeholders to be rejected.');
    },
    'returns 404 for an unknown route' => static function (): void {
        $response = (new Router())->dispatch(Request::create('GET', '/missing'));
        if ($response->status() !== 404) {
            throw new RuntimeException('Expected an unknown route to return HTTP 404.');
        }
    },
    'returns 405 and Allow for a known path with unsupported method' => static function (): void {
        $router = new Router();
        $router->get('/health', static fn (Request $request): Response => Response::text('ok'));
        $response = $router->dispatch(Request::create('POST', '/health'));
        if ($response->status() !== 405 || ($response->headers()['Allow'] ?? '') !== 'GET, HEAD') {
            throw new RuntimeException('Expected HTTP 405 with an Allow: GET, HEAD header.');
        }
    },
    'supports HEAD requests through GET routes without returning a body' => static function (): void {
        $router = new Router();
        $router->get('/health', static fn (Request $request): Response => Response::text('ok'));
        $response = $router->dispatch(Request::create('HEAD', '/health'));
        if ($response->status() !== 200 || $response->body() !== '') {
            throw new RuntimeException('HEAD should return GET headers and no body.');
        }
    },
    'returns an empty 404 response for HEAD on an unknown route' => static function (): void {
        $response = (new Router())->dispatch(Request::create('HEAD', '/missing'));
        if ($response->status() !== 404 || $response->body() !== '') {
            throw new RuntimeException('HEAD on an unknown route must return an empty 404.');
        }
    },
    'rejects duplicate method and path registrations' => static function (): void {
        $router = new Router();
        $handler = static fn (Request $request): Response => Response::text('ok');
        $router->get('/health', $handler);
        try {
            $router->get('/health', $handler);
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Expected duplicate route registration to throw InvalidArgumentException.');
    },
];
