<?php

declare(strict_types=1);

use Talyvane\Companion\Profile\ProfileContentPolicy;

return [
    'rejects direct contact details, handles, URLs and precise street addresses' => static function (): void {
        $policy = new ProfileContentPolicy();
        foreach ([
            ['display_name' => 'Alex', 'headline' => 'Fine dining companion', 'biography' => 'Email me at alex@example.test', 'region_label' => 'Central'],
            ['display_name' => 'Alex', 'headline' => 'Fine dining companion', 'biography' => 'Message me on WhatsApp', 'region_label' => 'Central'],
            ['display_name' => 'Alex', 'headline' => 'Fine dining companion', 'biography' => 'Find my site at https://example.test/profile', 'region_label' => 'Central'],
            ['display_name' => 'Alex', 'headline' => 'Fine dining companion', 'biography' => 'Based at 42 King Street', 'region_label' => 'Central'],
            ['display_name' => 'Alex', 'headline' => 'Fine dining companion', 'biography' => 'Private editorial profile', 'region_label' => '14 Broad Road'],
        ] as $fields) {
            if ($policy->allows($fields)) {
                throw new RuntimeException('Contact details and precise street addresses must not enter public profile content.');
            }
        }
    },
    'allows editorial copy with broad region labels' => static function (): void {
        $policy = new ProfileContentPolicy();
        if (!$policy->allows([
            'display_name' => 'Alex Morgan',
            'headline' => 'Considered company for cultural evenings',
            'biography' => 'An independent professional with an interest in art, food and travel.',
            'region_label' => 'Central District',
        ])) {
            throw new RuntimeException('Ordinary editorial copy and broad region labels should remain usable.');
        }
    },
];
