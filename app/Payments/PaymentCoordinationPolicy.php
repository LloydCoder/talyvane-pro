<?php

declare(strict_types=1);

namespace Talyvane\Payments;

use DomainException;

final class PaymentCoordinationPolicy
{
    public const METHODS = ['CARD', 'BANK_TRANSFER', 'ZELLE', 'PAYPAL', 'CRYPTO_WALLET', 'DIGITAL_WALLET'];

    public function assertApproval(array $approval, ?int $now = null): void
    {
        $now ??= time();
        foreach (['method_code', 'jurisdiction_code', 'legal_entity', 'activity_scope', 'evidence_reference', 'policy_version'] as $field) {
            if (!is_string($approval[$field] ?? null) || trim($approval[$field]) === '') {
                throw new DomainException('Payment approval evidence is incomplete.');
            }
        }
        if (!in_array($approval['method_code'], self::METHODS, true)
            || preg_match('/\A[A-Z]{2}\z/D', $approval['jurisdiction_code']) !== 1
            || strlen($approval['legal_entity']) > 190
            || strlen($approval['activity_scope']) > 500
            || strlen($approval['evidence_reference']) > 512
            || strlen($approval['policy_version']) > 32
            || !is_string($approval['effective_at'] ?? null)
            || !is_string($approval['expires_at'] ?? null)) {
            throw new DomainException('Payment approval scope is invalid.');
        }
        $effective = strtotime($approval['effective_at'] . ' UTC');
        $expires = strtotime($approval['expires_at'] . ' UTC');
        if ($effective === false || $expires === false || $effective > $now || $expires <= $now || $expires <= $effective) {
            throw new DomainException('Payment approval is not currently effective.');
        }
    }

    public function assertDeposit(int $totalMinor, int $depositMinor): void
    {
        if ($totalMinor < 1 || $totalMinor > 9000000000000000
            || $depositMinor < 1 || $depositMinor > $totalMinor
            || $depositMinor < intdiv($totalMinor, 2) + ($totalMinor % 2)) {
            throw new DomainException('Eligible advance reservations require a deposit of at least 50 percent.');
        }
    }

    public function assertExpiry(int $expiresAt, ?int $now = null): void
    {
        $now ??= time();
        if ($expiresAt <= $now || $expiresAt > $now + 7 * 86400) {
            throw new DomainException('Payment instructions must expire within seven days.');
        }
    }

    public function assertInstructionText(string $instructions): void
    {
        $length = strlen($instructions);
        if ($length < 10 || $length > 12000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $instructions) === 1) {
            throw new DomainException('Private payment instructions are invalid.');
        }
        // This platform never collects or stores card security codes or full card numbers.
        if (preg_match('/\b(?:CVV|CVC|CVV2|security code)\b/i', $instructions) === 1
            || preg_match('/\b(?:\d[ -]*?){13,19}\b/', $instructions) === 1) {
            throw new DomainException('Card numbers and security codes must never be stored.');
        }
    }
}
