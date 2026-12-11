<?php

declare(strict_types=1);

namespace Talyvane\Globalization;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Symfony\Component\Intl\Countries;

final class InternationalPhoneNumberNormalizer
{
    private readonly PhoneNumberUtil $phoneNumberUtil;

    public function __construct(?PhoneNumberUtil $phoneNumberUtil = null)
    {
        $this->phoneNumberUtil = $phoneNumberUtil ?? PhoneNumberUtil::getInstance();
    }

    public function normalize(string $input, ?string $defaultRegion = null): ?string
    {
        $input = trim($input);
        if ($input === '' || strlen($input) > 64) {
            return null;
        }

        $region = $defaultRegion === null ? null : strtoupper(trim($defaultRegion));
        if ($region !== null && (!preg_match('/^[A-Z]{2}$/D', $region) || !Countries::exists($region))) {
            return null;
        }
        if (!str_starts_with($input, '+') && $region === null) {
            return null;
        }

        try {
            $number = $this->phoneNumberUtil->parse($input, $region);
        } catch (NumberParseException) {
            return null;
        }

        if (!$this->phoneNumberUtil->isValidNumber($number)) {
            return null;
        }

        if ($region !== null) {
            $actualRegion = $this->phoneNumberUtil->getRegionCodeForNumber($number);
            if (!is_string($actualRegion) || $actualRegion !== $region) {
                return null;
            }
        }

        $normalized = $this->phoneNumberUtil->format($number, PhoneNumberFormat::E164);
        return preg_match('/^\+[1-9][0-9]{1,14}$/D', $normalized) ? $normalized : null;
    }
}
