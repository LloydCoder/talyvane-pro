<?php

declare(strict_types=1);

use Talyvane\Companion\Profile\ProfilePublicationPolicy;

return [
    'requires every independent publication gate to pass' => static function (): void {
        $policy = new ProfilePublicationPolicy();
        $facts = [
            'account_active' => true,
            'age_assured' => true,
            'identity_proofed' => true,
            'publication_consent' => true,
            'moderation_approved' => true,
            'media_rights_valid' => true,
            'jurisdiction_allowed' => true,
            'revision_hash_matches' => true,
        ];
        if (!$policy->allows($facts)) {
            throw new RuntimeException('A fully eligible profile revision should be publishable.');
        }
        foreach (array_keys($facts) as $gate) {
            $blocked = $facts;
            $blocked[$gate] = false;
            if ($policy->allows($blocked)) {
                throw new RuntimeException("Publication must be blocked when {$gate} is false.");
            }
        }
    },
    'fails closed for missing, null and non-boolean publication facts' => static function (): void {
        $policy = new ProfilePublicationPolicy();
        foreach ([[], ['account_active' => true], ['account_active' => 1]] as $facts) {
            if ($policy->allows($facts)) {
                throw new RuntimeException('Incomplete or non-boolean publication facts must fail closed.');
            }
        }
    },
];
