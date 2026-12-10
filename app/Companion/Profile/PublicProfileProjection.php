<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

final class PublicProfileProjection
{
    private const ALLOWED_FIELDS = [
        'slug',
        'display_name',
        'headline',
        'biography',
        'region_label',
        'country_code',
        'published_at',
    ];

    /** @param array<string, mixed> $record
     *  @return array<string, string|null>
     */
    public function fromRecord(array $record): array
    {
        $projection = [];
        foreach (self::ALLOWED_FIELDS as $field) {
            $value = $record[$field] ?? null;
            $projection[$field] = is_string($value) ? $value : null;
        }

        return $projection;
    }
}
