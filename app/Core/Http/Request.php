<?php

declare(strict_types=1);

namespace Talyvane\Core\Http;

use InvalidArgumentException;

final readonly class Request
{
    /**
     * @param array<string, mixed> $queryParameters
     * @param array<string, string> $routeParameters
     */
    private function __construct(
        private string $method,
        private string $path,
        private array $queryParameters = [],
        private array $routeParameters = [],
        private ?string $clientAddress = null,
    ) {
    }

    public static function create(string $method, string $uri, ?string $clientAddress = null): self
    {
        $method = strtoupper(trim($method));
        if ($method === '' || preg_match('/^[A-Z]+$/D', $method) !== 1) {
            throw new InvalidArgumentException('Invalid HTTP method.');
        }

        $parts = parse_url($uri);
        $path = is_array($parts) ? ($parts['path'] ?? null) : null;
        if (!is_string($path) || $path === '' || $path[0] !== '/' || str_contains($path, "\0") || str_contains($path, '\\')) {
            throw new InvalidArgumentException('Invalid request path.');
        }

        if (preg_match('/%(?:2f|5c|00)/i', $path) === 1) {
            throw new InvalidArgumentException('Encoded path separators and null bytes are not allowed.');
        }

        $queryString = is_array($parts) && isset($parts['query']) && is_string($parts['query'])
            ? $parts['query']
            : '';
        if (strlen($queryString) > 4096) {
            throw new InvalidArgumentException('Request query string is too long.');
        }
        $queryParameters = [];
        if ($queryString !== '') {
            parse_str($queryString, $queryParameters);
        }

        return new self($method, $path, $queryParameters, [], $clientAddress);
    }

    public static function fromGlobals(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        if (!is_string($method) || !is_string($uri)) {
            throw new InvalidArgumentException('Malformed HTTP request.');
        }

        return self::create($method, $uri, is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : null);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function query(string $key, ?string $default = null): ?string
    {
        $value = $this->queryParameters[$key] ?? null;
        if (is_string($value) || is_int($value)) {
            return (string) $value;
        }

        return $default;
    }

    /** @return array<string, mixed> */
    public function queryParameters(): array
    {
        return $this->queryParameters;
    }

    public function clientAddress(): ?string
    {
        return $this->clientAddress;
    }

    public function routeParameter(string $key): ?string
    {
        return $this->routeParameters[$key] ?? null;
    }

    /** @param array<string, string> $parameters */
    public function withRouteParameters(array $parameters): self
    {
        return new self($this->method, $this->path, $this->queryParameters, $parameters, $this->clientAddress);
    }
}
