<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;

final class BookingActivityConsentPolicy
{
    /** @var list<string> */
    private array $allowedActivities;

    /** @param list<string> $allowedActivities */
    public function __construct(array $allowedActivities)
    {
        $normalized = [];
        foreach ($allowedActivities as $activity) {
            if (!is_string($activity) || preg_match('/\A[A-Z][A-Z0-9_]{2,63}\z/D', $activity) !== 1) {
                throw new DomainException('Configured activity allow-list is invalid.');
            }
            $normalized[] = $activity;
        }
        $this->allowedActivities = array_values(array_unique($normalized));
    }

    /** @return list<string> */
    public function allowedActivities(): array
    {
        return $this->allowedActivities;
    }

    public function bookingImpliesConsent(): bool
    {
        return false;
    }

    public function assertGrantAllowed(
        string $bookingStatus,
        bool $actorIsParticipant,
        string $activityCode,
        string $policyVersion,
    ): void {
        if ($bookingStatus !== 'CONFIRMED' || !$actorIsParticipant) {
            throw new DomainException('Activity consent requires a confirmed booking and an identified participant.');
        }
        if (!in_array($activityCode, $this->allowedActivities, true)
            || preg_match('/\A[a-zA-Z0-9._-]{1,32}\z/D', $policyVersion) !== 1) {
            throw new DomainException('Activity consent policy is not valid for this request.');
        }
    }

    public function assertWithdrawalAllowed(bool $actorOwnsConsent, string $currentStatus): void
    {
        if (!$actorOwnsConsent || $currentStatus !== 'GRANTED') {
            throw new DomainException('Only the participant who granted active consent may withdraw it.');
        }
    }

    public function canWithdraw(bool $actorOwnsConsent, string $currentStatus): bool
    {
        try {
            $this->assertWithdrawalAllowed($actorOwnsConsent, $currentStatus);
            return true;
        } catch (DomainException) {
            return false;
        }
    }
}
