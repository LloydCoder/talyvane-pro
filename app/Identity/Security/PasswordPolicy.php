<?php

declare(strict_types=1);

namespace Talyvane\Identity\Security;

use InvalidArgumentException;

final class PasswordPolicy
{
    private const BLOCKLIST = [
        'password123456',
        'password123456789',
        'passwordpassword',
        'qwertyuiopasdfg',
        'asdfghjklqwerty',
        '123456789012345',
        '1234567890123456',
        '111111111111111',
        '000000000000000',
        'letmeinletmein1',
        'welcomehome1234',
        'iloveyouiloveyou',
        'changemechangeme',
        'adminadminadmin',
        'trustno1trustno1',
        'correcthorsebatterystaple',
    ];

    public static function assertValid(string $password, int $minimumCharacters = 15): void
    {
        if ($minimumCharacters < 8 || $minimumCharacters > 128 || strlen($password) > 1024 || preg_match('//u', $password) !== 1) {
            throw new InvalidArgumentException('Password length or character encoding is invalid.');
        }

        $characters = preg_match_all('/./us', $password);
        if ($characters === false || $characters < $minimumCharacters) {
            throw new InvalidArgumentException(sprintf('Password must contain at least %d characters.', $minimumCharacters));
        }

        $normalized = strtolower($password);
        if (in_array($normalized, self::BLOCKLIST, true) || preg_match('/\A(.)\1{14,}\z/us', $password) === 1) {
            throw new InvalidArgumentException('Choose a password that is not commonly used or easily guessed.');
        }
    }
}
