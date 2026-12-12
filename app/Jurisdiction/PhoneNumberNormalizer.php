<?php

declare(strict_types=1);

namespace Talyvane\Jurisdiction;

use DomainException;

/**
 * Conservative E.164 syntax normalizer. It requires an explicit international
 * prefix and a trusted calling code from active reference metadata. It does not
 * validate national numbering-plan ranges or prove assignment/reachability.
 */
final class PhoneNumberNormalizer
{
    public function normalizeInternational(string $input, string $callingCode): string
    {
        if (preg_match('/\\A[1-9][0-9]{0,2}\\z/D', $callingCode) !== 1) {
            throw new DomainException('A canonical international calling code is required.');
        }
        if (preg_match('/[\\x00-\\x1F\\x7F]/', $input) === 1) {
            throw new DomainException('Phone number must not contain control characters.');
        }
        $candidate = preg_replace('/[\\s().-]/', '', trim($input));
        if (!is_string($candidate)
            || preg_match('/\\A\\+[1-9][0-9]{7,14}\\z/D', $candidate) !== 1
            || !str_starts_with($candidate, '+' . $callingCode)) {
            throw new DomainException('Phone number must be explicit E.164 syntax and match the selected country calling code.');
        }
        return $candidate;
    }
}
