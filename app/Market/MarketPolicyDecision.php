<?php

declare(strict_types=1);

namespace Talyvane\Market;

final class MarketPolicyDecision
{
    /** @param array<string, mixed>|null $payload */
    private function __construct(
        public readonly bool $allowed,
        public readonly string $reasonCode,
        public readonly ?string $policyVersionId = null,
        public readonly ?array $payload = null
    ) {
    }

    public static function allow(string $policyVersionId, array $payload): self
    {
        return new self(true, 'APPROVED', $policyVersionId, $payload);
    }

    public static function deny(string $reasonCode): self
    {
        return new self(false, $reasonCode);
    }
}
