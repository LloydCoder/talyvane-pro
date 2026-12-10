<?php

declare(strict_types=1);

namespace Talyvane\Companion\Discovery;

use InvalidArgumentException;

final readonly class PublicDiscoveryFilters
{
    public const CATEGORY_KEYS = [
        'DINNER_DATES',
        'TRAVEL_COMPANIONSHIP',
        'VIP_EVENTS',
        'EXTENDED_BOOKINGS',
        'DATE_TO_DATE',
        'LOCAL_GUIDE',
        'CELEBRATIONS',
        'PRIVATE_EXPERIENCES',
        'CUSTOM_REQUESTS',
    ];

    public const LOCALES = ['en', 'fr', 'es', 'de'];

    private function __construct(
        public string $query,
        public ?string $category,
        public ?string $countryCode,
        public string $region,
        public int $page,
        public string $locale,
    ) {
    }

    /** @param array<string, mixed> $query */
    public static function fromQuery(array $query): self
    {
        $allowed = ['q', 'category', 'country', 'region', 'page', 'lang'];
        if (array_diff(array_keys($query), $allowed) !== []) {
            throw new InvalidArgumentException('Unsupported discovery query parameter.');
        }
        $search = trim(self::scalar($query, 'q', ''));
        if (self::length($search) > 80 || preg_match('/[\x00-\x1F\x7F]/', $search) === 1) {
            throw new InvalidArgumentException('Search query is invalid.');
        }

        $category = self::scalar($query, 'category', '');
        $category = $category === '' ? null : $category;
        if ($category !== null && !in_array($category, self::CATEGORY_KEYS, true)) {
            throw new InvalidArgumentException('Unsupported discovery category.');
        }

        $country = strtoupper(trim(self::scalar($query, 'country', '')));
        if ($country !== '' && preg_match('/\A[A-Z]{2}\z/D', $country) !== 1) {
            throw new InvalidArgumentException('Country filter is invalid.');
        }

        $region = trim(self::scalar($query, 'region', ''));
        if (self::length($region) > 60 || preg_match('/[\x00-\x1F\x7F]/', $region) === 1
            || preg_match('/\b\d{1,5}\s+[\p{L}][\p{L} .\'-]{2,40}\b/u', $region) === 1) {
            throw new InvalidArgumentException('Region filter is invalid.');
        }

        $pageValue = self::scalar($query, 'page', '1');
        if (preg_match('/\A[0-9]{1,3}\z/D', $pageValue) !== 1) {
            throw new InvalidArgumentException('Page value is invalid.');
        }
        $page = (int) $pageValue;
        if ($page < 1 || $page > 100) {
            throw new InvalidArgumentException('Page is outside the supported range.');
        }

        $locale = self::scalar($query, 'lang', 'en');
        if (!in_array($locale, self::LOCALES, true)) {
            throw new InvalidArgumentException('Unsupported interface language.');
        }

        return new self($search, $category, $country === '' ? null : $country, $region, $page, $locale);
    }

    public function hasFilters(): bool
    {
        return $this->query !== '' || $this->category !== null || $this->countryCode !== null || $this->region !== '';
    }

    /** @param array<string, mixed> $query */
    private static function scalar(array $query, string $key, string $default): string
    {
        if (!array_key_exists($key, $query)) {
            return $default;
        }
        if (!is_string($query[$key]) && !is_int($query[$key])) {
            throw new InvalidArgumentException('Discovery filter must be a scalar value.');
        }
        return (string) $query[$key];
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }
}
