<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

final class ProfileContentPolicy
{
    private const CONTACT_PATTERNS = [
        '/\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b/i',
        '/\b(?:https?:\/\/|www\.)[^\s]+/i',
        '/\b[a-z0-9-]+\.(?:com|net|org|io|co|me|app|info|biz)\b/i',
        '/(?<!\w)\+?\d[\d\s().-]{6,}\d(?!\w)/',
        '/(?<!\w)@[A-Za-z0-9_.]{2,}/',
    ];

    private const STREET_ADDRESS_PATTERN = '/\b\d{1,5}\s+[A-Za-z0-9.\'-]+(?:\s+[A-Za-z0-9.\'-]+){0,3}\s+(?:street|st\.?|road|rd\.?|avenue|ave\.?|drive|dr\.?|lane|ln\.?|close|crescent|court|ct\.?|boulevard|blvd\.?)\b/i';

    /** @param array<string, string> $fields */
    public function allows(array $fields): bool
    {
        foreach (['display_name', 'headline', 'biography', 'region_label'] as $field) {
            $value = $fields[$field] ?? '';
            if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1
                || preg_match(self::STREET_ADDRESS_PATTERN, $value) === 1) {
                return false;
            }
            foreach (self::CONTACT_PATTERNS as $pattern) {
                if (preg_match($pattern, $value) === 1) {
                    return false;
                }
            }
        }

        $contactIntent = '/\b(?:call|text|message|whatsapp|telegram|signal|wechat|contact|dm)\s+(?:me|us|directly)\b/i';
        foreach (['headline', 'biography'] as $field) {
            if (preg_match($contactIntent, $fields[$field] ?? '') === 1) {
                return false;
            }
        }

        return true;
    }
}
