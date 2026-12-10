<?php

declare(strict_types=1);

use Talyvane\Core\Http\Request;

return [
    'normalizes HTTP methods and strips query strings from paths' => static function (): void {
        $request = Request::create('get', '/enquiry?source=homepage');
        if ($request->method() !== 'GET' || $request->path() !== '/enquiry') {
            throw new RuntimeException('Expected an uppercase method and path without query string.');
        }
    },
    'exposes only scalar query parameters without changing the route path' => static function (): void {
        $request = Request::create('GET', '/companions?q=dining&page=2&lang=fr&bad[]=x');
        if ($request->path() !== '/companions' || $request->query('q') !== 'dining'
            || $request->query('page') !== '2' || $request->query('lang') !== 'fr'
            || $request->query('bad') !== null) {
            throw new RuntimeException('Expected scalar query values and no array parameter coercion.');
        }
    },
    'exposes matched route parameters on a derived request' => static function (): void {
        $request = Request::create('GET', '/companions/amelia-rose')->withRouteParameters(['slug' => 'amelia-rose']);
        if ($request->routeParameter('slug') !== 'amelia-rose') {
            throw new RuntimeException('Expected a route parameter to be available on the request.');
        }
    },
    'rejects encoded path separators' => static function (): void {
        try {
            Request::create('GET', '/profiles%2Fprivate');
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Expected encoded path separators to be rejected.');
    },
    'rejects malformed HTTP methods' => static function (): void {
        try {
            Request::create("GET\r\nX-Injected: yes", '/');
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Expected malformed HTTP method to be rejected.');
    },
];
