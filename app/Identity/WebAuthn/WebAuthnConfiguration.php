<?php

declare(strict_types=1);

namespace Talyvane\Identity\WebAuthn;

use InvalidArgumentException;

final readonly class WebAuthnConfiguration
{
    private function __construct(
        public bool $enabled,
        public string $rpId,
        public string $origin,
        public string $rpName,
    ) {
    }

    public static function fromValues(bool $enabled, string $rpId, string $origin, string $rpName): self
    {
        if (!$enabled) {
            return new self(false, '', '', '');
        }

        $rpId = strtolower(trim($rpId));
        $rpName = trim($rpName);
        $origin = trim($origin);
        $parts = parse_url($origin);

        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
            throw new InvalidArgumentException('WebAuthn requires a canonical HTTPS origin without a path, query or fragment.');
        }

        $host = strtolower((string) $parts['host']);
        if ($host === ''
            || filter_var($host, FILTER_VALIDATE_IP) !== false
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || $rpId === ''
            || !hash_equals($host, $rpId)) {
            throw new InvalidArgumentException('The WebAuthn RP ID must exactly match the configured origin host.');
        }

        if ($rpName === '' || strlen($rpName) > 64) {
            throw new InvalidArgumentException('The WebAuthn relying-party name must contain 1 to 64 bytes.');
        }

        $portNumber = isset($parts['port']) ? (int) $parts['port'] : null;
        if ($portNumber !== null && ($portNumber < 1 || $portNumber > 65535)) {
            throw new InvalidArgumentException('The WebAuthn origin port is invalid.');
        }
        $port = $portNumber !== null && $portNumber !== 443 ? ':' . $portNumber : '';
        $canonicalOrigin = 'https://' . $host . $port;
        $suppliedOrigin = rtrim($origin, '/');
        if (!hash_equals($canonicalOrigin, $suppliedOrigin)) {
            throw new InvalidArgumentException('The WebAuthn origin must use its canonical HTTPS representation.');
        }

        return new self(true, $rpId, $canonicalOrigin, $rpName);
    }
}
