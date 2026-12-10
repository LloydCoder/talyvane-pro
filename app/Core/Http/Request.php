<?php

declare(strict_types=1);

namespace Talyvane\\Core\\Http;

use InvalidArgumentException;

final readonly class Request
{
    private function __construct(
        private string $method,
        private string $path,
    ) {
    }

    public static function create(string $method, string $uri): self
    {
        $method = strtoupper(trim($method));
        if ($method === '' || preg_match('/^[A-Z]+$/D', $method) !== 1) {
            throw new InvalidArgumentException('Invalid HTTP method.');
        }

        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || $path[0] !== '/' || str_contains($path, "\0") || str_contains($path, '\\\\')) {
            throw new InvalidArgumentException('Invalid request path.');
        }

        if (preg_match('/%(?:2f|5c|00)/i', $path) === 1) {
            throw new InvalidArgumentException('Encoded path separators and null bytes are not allowed.');
        }

        return new self($method, $path);
    }

    public static function fromGlobals(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        if (!is_string($method) || !is_string($uri)) {
            throw new InvalidArgumentException('Malformed HTTP request.');
        }

        return self::create($method, $uri);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }
}
