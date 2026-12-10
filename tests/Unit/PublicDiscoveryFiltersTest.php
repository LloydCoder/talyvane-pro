<?php

declare(strict_types=1);

use Talyvane\Companion\Discovery\PublicDiscoveryFilters;

return [
    'normalizes only supported discovery filters and defaults safely' => static function (): void {
        $filters = PublicDiscoveryFilters::fromQuery([
            'q' => '  fine dining  ',
            'category' => 'DINNER_DATES',
            'country' => 'ng',
            'region' => '  Lagos  ',
            'page' => '2',
            'lang' => 'fr',
        ]);
        if ($filters->query !== 'fine dining' || $filters->category !== 'DINNER_DATES'
            || $filters->countryCode !== 'NG' || $filters->region !== 'Lagos'
            || $filters->page !== 2 || $filters->locale !== 'fr') {
            throw new RuntimeException('Expected supported filters to be normalized.');
        }
    },
    'uses safe defaults when no query parameters are supplied' => static function (): void {
        $filters = PublicDiscoveryFilters::fromQuery([]);
        if ($filters->query !== '' || $filters->category !== null || $filters->countryCode !== null
            || $filters->region !== '' || $filters->page !== 1 || $filters->locale !== 'en') {
            throw new RuntimeException('Expected empty discovery filters to use safe defaults.');
        }
    },
    'rejects unsupported categories and locales' => static function (): void {
        foreach ([['category' => 'PRIVATE_REQUEST'], ['lang' => 'xx']] as $query) {
            try {
                PublicDiscoveryFilters::fromQuery($query);
            } catch (InvalidArgumentException) {
                continue;
            }
            throw new RuntimeException('Unsupported category and locale values must be rejected.');
        }
    },
    'rejects oversized or control-character search queries' => static function (): void {
        foreach ([['q' => str_repeat('x', 81)], ['q' => "hello\nworld"]] as $query) {
            try {
                PublicDiscoveryFilters::fromQuery($query);
            } catch (InvalidArgumentException) {
                continue;
            }
            throw new RuntimeException('Unsafe search query input must be rejected.');
        }
    },
    'bounds pagination and rejects malformed page values' => static function (): void {
        foreach ([['page' => '0'], ['page' => '101'], ['page' => '1.5'], ['page' => ['1']]] as $query) {
            try {
                PublicDiscoveryFilters::fromQuery($query);
            } catch (InvalidArgumentException) {
                continue;
            }
            throw new RuntimeException('Out-of-range or malformed page values must be rejected.');
        }
    },
];
