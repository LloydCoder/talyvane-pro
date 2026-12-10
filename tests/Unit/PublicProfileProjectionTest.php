<?php

declare(strict_types=1);

use Talyvane\Companion\Profile\PublicProfileProjection;

return [
    'projects only the approved public profile allow-list' => static function (): void {
        $projection = new PublicProfileProjection();
        $result = $projection->fromRecord([
            'slug' => 'sample-companion',
            'display_name' => 'Sample',
            'headline' => 'A sample headline',
            'biography' => 'Approved public biography',
            'region_label' => 'Central District',
            'country_code' => 'NG',
            'published_at' => '2026-12-10 10:00:00',
            'owner_user_id' => 'private-user-id',
            'email' => 'private@example.test',
            'phone' => '+000000000',
            'date_of_birth' => '1990-01-01',
            'reviewer_notes' => 'private notes',
            'provider_reference' => 'private-provider-ref',
            'private_storage_key' => 'private/key',
            'original_filename' => 'identity.jpg',
            'internal_status' => 'APPROVED',
        ]);
        $expected = [
            'slug', 'display_name', 'headline', 'biography',
            'region_label', 'country_code', 'published_at',
        ];
        sort($expected);
        $actual = array_keys($result);
        sort($actual);
        if ($actual !== $expected) {
            throw new RuntimeException('Public projection must contain exactly the approved scalar allow-list.');
        }
        if (isset($result['owner_user_id'], $result['email'], $result['reviewer_notes'])) {
            throw new RuntimeException('Private profile data leaked into the public projection.');
        }
    },
];
