<?php

declare(strict_types=1);

namespace Talyvane\\Core\\Http;

use InvalidArgumentException;

final readonly class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        private string $body = '',
        private int $status = 200,
        private array $headers = [],
    ) {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException('HTTP status must be between 100 and 599.');
        }

        foreach ($headers as $name => $value) {
            if (preg_match('/^[!#$%&\\'*+.^_`|~0-9A-Za-z-]+$/D', (string) $name) !== 1 || preg_match('/[\\r\\n]/', $value) === 1) {
                throw new InvalidArgumentException('Invalid HTTP response header.');
            }
        }
    }

    public static function text(string $body, int $status = 200, array $headers = []): self
    {
        return new self($body, $status, ['Content-Type' => 'text/plain; charset=utf-8'] + $headers);
    }

    public static function html(string $body, int $status = 200, array $headers = []): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=utf-8'] + $headers);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value, true);
        }
        echo $this->body;
    }
}
