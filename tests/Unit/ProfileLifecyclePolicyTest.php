<?php

declare(strict_types=1);

use Talyvane\Companion\Profile\ProfileLifecyclePolicy;

return [
    'allows only documented companion profile lifecycle transitions' => static function (): void {
        $policy = new ProfileLifecyclePolicy();
        foreach ([
            ['DRAFT', 'SUBMITTED'],
            ['SUBMITTED', 'IN_REVIEW'],
            ['IN_REVIEW', 'CHANGES_REQUESTED'],
            ['IN_REVIEW', 'APPROVED'],
            ['CHANGES_REQUESTED', 'SUBMITTED'],
            ['APPROVED', 'PUBLISHED'],
            ['PUBLISHED', 'SUSPENDED'],
            ['PUBLISHED', 'WITHDRAWN'],
            ['SUSPENDED', 'APPROVED'],
            ['WITHDRAWN', 'ARCHIVED'],
        ] as [$from, $to]) {
            if (!$policy->canTransition($from, $to)) {
                throw new RuntimeException("Expected lifecycle transition {$from} -> {$to} to be allowed.");
            }
        }
    },
    'rejects skipped, terminal and unknown profile lifecycle transitions' => static function (): void {
        $policy = new ProfileLifecyclePolicy();
        foreach ([
            ['DRAFT', 'PUBLISHED'],
            ['SUBMITTED', 'APPROVED'],
            ['IN_REVIEW', 'PUBLISHED'],
            ['REJECTED', 'PUBLISHED'],
            ['ARCHIVED', 'DRAFT'],
            ['PUBLISHED', 'DRAFT'],
            ['UNKNOWN', 'SUBMITTED'],
            ['DRAFT', 'UNKNOWN'],
            ['DRAFT', 'DRAFT'],
        ] as [$from, $to]) {
            if ($policy->canTransition($from, $to)) {
                throw new RuntimeException("Unexpected lifecycle transition {$from} -> {$to} was allowed.");
            }
        }
    },
];
