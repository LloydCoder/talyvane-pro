<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DomainException;

final class BookingConfirmationEligibilityPolicy
{
    /** @var list<string> */
    private array $approvedJurisdictions;

    /** @var list<string> */
    private const REQUIRED_FACTS = [
        'client_active',
        'companion_active',
        'client_age_verified',
        'companion_age_verified',
        'client_identity_verified',
        'companion_identity_verified',
        'profile_published',
        'profile_consent_current',
        'profile_jurisdiction_approved',
        'profile_media_rights_current',
        'companion_acceptance_recorded',
        'client_acknowledgement_recorded',
        'companion_acknowledgement_recorded',
        'availability_hold_active',
        'safeguarding_clear',
    ];

    /** @param list<string> $approvedJurisdictions */
    public function __construct(
        array $approvedJurisdictions,
        private readonly string $requiredPolicyVersion,
    ) {
        $normalized = [];
        foreach ($approvedJurisdictions as $jurisdiction) {
            if (!is_string($jurisdiction)
                || preg_match('/\A[A-Z]{2}\z/D', $jurisdiction) !== 1) {
                throw new DomainException('Approved booking jurisdiction configuration is invalid.');
            }
            $normalized[] = $jurisdiction;
        }
        if ($normalized === []
            || preg_match('/\A[a-zA-Z0-9._-]{1,32}\z/D', $requiredPolicyVersion) !== 1) {
            throw new DomainException('Booking confirmation policy configuration is incomplete.');
        }
        $this->approvedJurisdictions = array_values(array_unique($normalized));
    }

    public function requiredPolicyVersion(): string
    {
        return $this->requiredPolicyVersion;
    }

    /** @param array<string, mixed> $facts */
    public function assertEligible(array $facts): void
    {
        if (($facts['booking_status'] ?? null) !== 'ACCEPTED'
            || ($facts['hold_status'] ?? null) !== 'HELD') {
            throw new DomainException('Only an accepted request with a live availability hold can be confirmed.');
        }

        $jurisdiction = $facts['jurisdiction_code'] ?? null;
        if (!is_string($jurisdiction)
            || !in_array($jurisdiction, $this->approvedJurisdictions, true)) {
            throw new DomainException('Booking jurisdiction is not approved for confirmation.');
        }

        if (($facts['policy_version'] ?? null) !== $this->requiredPolicyVersion) {
            throw new DomainException('The current booking policy must be acknowledged before confirmation.');
        }

        $clientId = $facts['client_user_id'] ?? null;
        $companionId = $facts['companion_user_id'] ?? null;
        if (!is_string($clientId) || $clientId === ''
            || !is_string($companionId) || $companionId === ''
            || hash_equals($clientId, $companionId)) {
            throw new DomainException('Booking participants must be distinct identified accounts.');
        }

        foreach (self::REQUIRED_FACTS as $fact) {
            if (($facts[$fact] ?? false) !== true) {
                throw new DomainException('Booking confirmation requirements are not satisfied.');
            }
        }
    }
}
