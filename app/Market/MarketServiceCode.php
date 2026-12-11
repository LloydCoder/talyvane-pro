<?php

declare(strict_types=1);

namespace Talyvane\Market;

final class MarketServiceCode
{
    public const COMPANIONSHIP = 'COMPANIONSHIP';
    public const PROFILE_PUBLICATION = 'PROFILE_PUBLICATION';
    public const MEDIA_PUBLICATION = 'MEDIA_PUBLICATION';
    public const BOOKING = 'BOOKING';
    public const PAYMENTS = 'PAYMENTS';
    public const MEMBERSHIPS = 'MEMBERSHIPS';
    public const ADVERTISING = 'ADVERTISING';
    public const COMMUNICATIONS = 'COMMUNICATIONS';
    public const AGE_ASSURANCE = 'AGE_ASSURANCE';
    public const DATA_RETENTION = 'DATA_RETENTION';
    public const SAFEGUARDING = 'SAFEGUARDING';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::COMPANIONSHIP,
            self::PROFILE_PUBLICATION,
            self::MEDIA_PUBLICATION,
            self::BOOKING,
            self::PAYMENTS,
            self::MEMBERSHIPS,
            self::ADVERTISING,
            self::COMMUNICATIONS,
            self::AGE_ASSURANCE,
            self::DATA_RETENTION,
            self::SAFEGUARDING,
        ];
    }

    public static function isKnown(string $code): bool
    {
        return in_array($code, self::all(), true);
    }
}
