<?php

declare(strict_types=1);

use Talyvane\Identity\AccountStatus;

return [
    'allows only explicitly defined account lifecycle transitions' => static function (): void {
        if (!AccountStatus::PENDING_EMAIL->canTransitionTo(AccountStatus::ACTIVE)
            || !AccountStatus::ACTIVE->canTransitionTo(AccountStatus::LOCKED)
            || !AccountStatus::LOCKED->canTransitionTo(AccountStatus::ACTIVE)
            || !AccountStatus::DISABLED->canTransitionTo(AccountStatus::DELETION_PENDING)
            || !AccountStatus::DELETION_PENDING->canTransitionTo(AccountStatus::DELETED)) {
            throw new RuntimeException('A documented account lifecycle transition was rejected.');
        }

        foreach ([
            [AccountStatus::PENDING_EMAIL, AccountStatus::SUSPENDED],
            [AccountStatus::DELETED, AccountStatus::ACTIVE],
            [AccountStatus::ACTIVE, AccountStatus::PENDING_EMAIL],
            [AccountStatus::LOCKED, AccountStatus::DELETED],
        ] as [$from, $to]) {
            if ($from->canTransitionTo($to)) {
                throw new RuntimeException('An unsafe account lifecycle transition was accepted.');
            }
        }
    },
];
