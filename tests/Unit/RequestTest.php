<?php

declare(strict_types=1);

use Talyvane\\Core\\Http\\Request;

return [
    'normalizes HTTP methods and strips query strings from paths' => static function (): void {
        $request = Request::create('get', '/enquiry?source=homepage');
        if ($request->method() !== 'GET' || $request->path() !== '/enquiry') {
            throw new RuntimeException('Expected an uppercase method and path without query string.');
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
