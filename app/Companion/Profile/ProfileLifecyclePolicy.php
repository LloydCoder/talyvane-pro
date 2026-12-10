<?php

declare(strict_types=1);

namespace Talyvane\Companion\Profile;

final class ProfileLifecyclePolicy
{
    private const TRANSITIONS = [
        'DRAFT' => ['SUBMITTED', 'WITHDRAWN'],
        'SUBMITTED' => ['IN_REVIEW', 'WITHDRAWN'],
        'IN_REVIEW' => ['CHANGES_REQUESTED', 'APPROVED', 'REJECTED'],
        'CHANGES_REQUESTED' => ['SUBMITTED', 'WITHDRAWN'],
        'APPROVED' => ['PUBLISHED', 'SUSPENDED', 'ARCHIVED'],
        'PUBLISHED' => ['SUSPENDED', 'WITHDRAWN', 'ARCHIVED'],
        'REJECTED' => ['ARCHIVED'],
        'SUSPENDED' => ['APPROVED', 'ARCHIVED'],
        'WITHDRAWN' => ['ARCHIVED'],
        'ARCHIVED' => [],
    ];

    public function canTransition(string $from, string $to): bool
    {
        return isset(self::TRANSITIONS[$from])
            && in_array($to, self::TRANSITIONS[$from], true);
    }
}
