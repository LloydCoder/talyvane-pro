<?php

declare(strict_types=1);

namespace Talyvane\Identity;

enum AccountStatus: string
{
    case INVITED = 'INVITED';
    case PENDING_EMAIL = 'PENDING_EMAIL';
    case ACTIVE = 'ACTIVE';
    case LOCKED = 'LOCKED';
    case SUSPENDED = 'SUSPENDED';
    case DISABLED = 'DISABLED';
    case DELETION_PENDING = 'DELETION_PENDING';
    case DELETED = 'DELETED';

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, match ($this) {
            self::INVITED => [self::PENDING_EMAIL, self::DISABLED],
            self::PENDING_EMAIL => [self::ACTIVE, self::DISABLED, self::DELETION_PENDING],
            self::ACTIVE => [self::LOCKED, self::SUSPENDED, self::DISABLED, self::DELETION_PENDING],
            self::LOCKED => [self::ACTIVE, self::SUSPENDED, self::DISABLED, self::DELETION_PENDING],
            self::SUSPENDED => [self::ACTIVE, self::DISABLED, self::DELETION_PENDING],
            self::DISABLED => [self::DELETION_PENDING],
            self::DELETION_PENDING => [self::DELETED],
            self::DELETED => [],
        }, true);
    }
}
