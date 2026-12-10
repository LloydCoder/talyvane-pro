<?php

declare(strict_types=1);

use Talyvane\\Core\\Http\\Response;

return [
    'rejects response header injection' => static function (): void {
        try {
            new Response('', 200, ['X-Test' => "ok\r\nSet-Cookie: injected=yes"]);
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Expected CRLF in response headers to be rejected.');
    },
    'rejects invalid HTTP status codes' => static function (): void {
        try {
            new Response('', 99);
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Expected an out-of-range HTTP status to be rejected.');
    },
];
