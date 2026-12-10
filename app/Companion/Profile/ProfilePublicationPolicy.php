<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

final class ProfilePublicationPolicy
{
    private const REQUIRED_GATES = [
        'account_active',
        'age_assured',
        'identity_proofed',
        'publication_consent',
        'moderation_approved',
        'media_rights_valid',
        'jurisdiction_allowed',
        'revision_hash_matches',
    ];

    /** @param array<string, mixed> $facts */
    public function allows(array $facts): bool
    {
        foreach (self::REQUIRED_GATES as $gate) {
            if (!array_key_exists($gate, $facts) || $facts[$gate] !== true) {
                return false;
            }
        }

        return true;
    }
}
