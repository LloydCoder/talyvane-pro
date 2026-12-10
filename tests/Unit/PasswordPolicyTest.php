<?php

declare(strict_types=1);

use Talyvane\Identity\Security\PasswordPolicy;

return [
    'requires the configured minimum number of Unicode characters' => static function (): void {
        try {
            PasswordPolicy::assertValid('shortpass1234');
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('A password below the 15-character single-factor minimum was accepted.');
    },
    'accepts a long passphrase without composition rules' => static function (): void {
        PasswordPolicy::assertValid('violet harbour lantern meadow');
    },
    'rejects a locally blocklisted common password' => static function (): void {
        try {
            PasswordPolicy::assertValid('123456789012345');
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('A blocklisted common password was accepted.');
    },
    'counts Unicode code points rather than bytes' => static function (): void {
        PasswordPolicy::assertValid('éàîôùñçøåßđłœžþ');
    },
    'rejects invalid UTF-8 password input' => static function (): void {
        try {
            PasswordPolicy::assertValid("\xC3\x28");
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Invalid UTF-8 password input was accepted.');
    },
];
