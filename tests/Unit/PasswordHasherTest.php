<?php

declare(strict_types=1);

use Talyvane\Identity\Security\PasswordHasher;

return [
    'creates a salted password hash and verifies only the matching password' => static function (): void {
        $hasher = new PasswordHasher();
        $password = 'correct horse battery staple 2026';
        $hash = $hasher->hash($password);

        if ($hash === $password || !password_verify($password, $hash)) {
            throw new RuntimeException('Password hash must be non-reversible and verify the original password.');
        }

        if ($hasher->verify('incorrect password', $hash)) {
            throw new RuntimeException('An incorrect password must not verify.');
        }
    },
    'uses Argon2id when the runtime supports it' => static function (): void {
        if (!defined('PASSWORD_ARGON2ID') || !in_array('argon2id', password_algos(), true)) {
            throw new RuntimeException('The application requires PHP Argon2id support.');
        }

        $hash = (new PasswordHasher())->hash('another secure passphrase');
        $info = password_get_info($hash);

        if (($info['algoName'] ?? '') !== 'argon2id') {
            throw new RuntimeException('Argon2id must be preferred when supported by the PHP runtime.');
        }
    },
    'creates distinct salted hashes and detects legacy hashes for rehash' => static function (): void {
        $hasher = new PasswordHasher();
        $password = 'reusable passphrase for test';
        $first = $hasher->hash($password);
        $second = $hasher->hash($password);

        if ($first === $second) {
            throw new RuntimeException('Identical passwords must receive distinct random salts.');
        }

        if ($hasher->needsRehash($first)) {
            throw new RuntimeException('A newly created password hash should not need rehashing.');
        }

        $legacy = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        if (!is_string($legacy) || !$hasher->needsRehash($legacy)) {
            throw new RuntimeException('A legacy low-cost bcrypt hash must be scheduled for rehash.');
        }
    },
];
