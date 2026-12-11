<?php

declare(strict_types=1);

namespace Talyvane\Market;

use JsonException;

final class MarketPolicyPayloadValidator
{
    private const FORBIDDEN_KEYS = [
        'account_number',
        'bank_account',
        'card_number',
        'cvv',
        'password',
        'private_key',
        'secret',
        'token',
        'wallet_address',
    ];

    /** @param array<string, mixed> $payload */
    public static function isValid(string $serviceCode, bool $enabled, array $payload, int $schemaVersion): bool
    {
        if (!MarketServiceCode::isKnown($serviceCode) || $schemaVersion !== 1
            || array_is_list($payload) || ($payload['schema_version'] ?? null) !== 1
            || !is_array($payload['controls'] ?? null) || array_is_list($payload['controls'])
            || count($payload) > 8) {
            return false;
        }

        foreach (array_keys($payload) as $key) {
            if (!in_array($key, ['schema_version', 'controls', 'notes_code'], true)) {
                return false;
            }
        }
        if (isset($payload['notes_code'])
            && (!is_string($payload['notes_code']) || strlen($payload['notes_code']) > 64)) {
            return false;
        }

        if (!self::safeTree($payload, 0)) {
            return false;
        }

        if (!$enabled) {
            return true;
        }

        $controls = $payload['controls'];
        return match ($serviceCode) {
            MarketServiceCode::COMPANIONSHIP,
            MarketServiceCode::PROFILE_PUBLICATION,
            MarketServiceCode::BOOKING => self::adultControls($controls),
            MarketServiceCode::MEDIA_PUBLICATION => ($controls['rights_review_required'] ?? null) === true,
            MarketServiceCode::PAYMENTS => self::paymentControls($controls),
            MarketServiceCode::AGE_ASSURANCE => self::ageAssuranceControls($controls),
            MarketServiceCode::DATA_RETENTION => self::retentionControls($controls),
            MarketServiceCode::ADVERTISING => self::nonEmptyReference($controls['advertising_review_reference'] ?? null),
            MarketServiceCode::COMMUNICATIONS => ($controls['marketing_consent_required'] ?? null) === true,
            MarketServiceCode::MEMBERSHIPS => self::nonEmptyReference($controls['membership_terms_reference'] ?? null),
            MarketServiceCode::SAFEGUARDING => self::nonEmptyReference($controls['safeguarding_review_reference'] ?? null),
            default => false,
        };
    }

    /** @param array<string, mixed> $controls */
    private static function adultControls(array $controls): bool
    {
        return is_int($controls['minimum_age'] ?? null)
            && $controls['minimum_age'] >= 18
            && $controls['minimum_age'] <= 100
            && ($controls['age_assurance_required'] ?? null) === true
            && self::nonEmptyReference($controls['safeguarding_review_reference'] ?? null);
    }

    /** @param array<string, mixed> $controls */
    private static function ageAssuranceControls(array $controls): bool
    {
        $methods = $controls['verification_methods'] ?? null;
        if (!is_int($controls['minimum_age'] ?? null) || $controls['minimum_age'] < 18
            || $controls['minimum_age'] > 100 || !is_array($methods) || !array_is_list($methods)
            || $methods === [] || count($methods) > 8) {
            return false;
        }
        foreach ($methods as $method) {
            if (!is_string($method) || !in_array($method, ['GOVERNMENT_ID', 'TRUSTED_PROVIDER', 'IN_PERSON_CHECK', 'AGE_ESTIMATION'], true)) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, mixed> $controls */
    private static function retentionControls(array $controls): bool
    {
        return is_int($controls['retention_days'] ?? null)
            && $controls['retention_days'] >= 1
            && $controls['retention_days'] <= 3650
            && is_array($controls['data_classes'] ?? null)
            && $controls['data_classes'] !== [];
    }

    /** @param array<string, mixed> $controls */
    private static function paymentControls(array $controls): bool
    {
        return self::nonEmptyReference($controls['phase7_provider_approval_reference'] ?? null)
            && is_array($controls['provider_scope'] ?? null)
            && $controls['provider_scope'] !== [];
    }

    private static function nonEmptyReference(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= 255;
    }

    private static function safeTree(mixed $value, int $depth): bool
    {
        if ($depth > 6) {
            return false;
        }
        if (is_array($value)) {
            if (count($value) > 64) {
                return false;
            }
            foreach ($value as $key => $child) {
                if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
                    return false;
                }
                if (!self::safeTree($child, $depth + 1)) {
                    return false;
                }
            }
            return true;
        }
        if (is_string($value)) {
            return strlen($value) <= 255;
        }
        return is_int($value) || is_bool($value) || $value === null;
    }
}
