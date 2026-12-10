<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final class BookingOfferPolicy
{
    public function assertExpiry(string $expiresAtUtc, DateTimeImmutable $now): DateTimeImmutable
    {
        $expiry = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $expiresAtUtc,
            new DateTimeZone('UTC')
        );
        $errors = DateTimeImmutable::getLastErrors();
        if (!$expiry instanceof DateTimeImmutable
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $expiry->format('Y-m-d H:i:s') !== $expiresAtUtc) {
            throw new DomainException('Offer expiry must be a UTC datetime.');
        }

        $minimum = $now->modify('+5 minutes');
        $maximum = $now->modify('+72 hours');
        if ($expiry < $minimum || $expiry > $maximum) {
            throw new DomainException('Offer expiry must be between five minutes and seventy-two hours.');
        }
        return $expiry;
    }

    public function assertResponse(string $decision, ?string $reasonCode): void
    {
        if (!in_array($decision, ['ACCEPT', 'DECLINE'], true)) {
            throw new DomainException('Offer response must be ACCEPT or DECLINE.');
        }
        if ($decision === 'ACCEPT' && $reasonCode !== null) {
            throw new DomainException('Acceptance must not include a decline reason.');
        }
        if ($decision === 'DECLINE'
            && (!is_string($reasonCode) || preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1)) {
            throw new DomainException('A valid decline reason code is required.');
        }
    }
}
