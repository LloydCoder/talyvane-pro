<?php

declare(strict_types=1);

use Talyvane\Payments\PaymentCoordinationPolicy;

return [
    'remaining balance cannot be due before scheduled appointment and service completion' => static function (): void {
        $policy = new PaymentCoordinationPolicy();
        $policy->assertBalanceDueCondition('The remaining 50% is due after the scheduled appointment and completion of the agreed service.');
        foreach (['Before the appointment', 'At booking confirmation', 'After the scheduled appointment only'] as $invalid) {
            try {
                $policy->assertBalanceDueCondition($invalid);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('An early or incomplete balance due condition was accepted.');
        }
    },
    'payment approval is fail closed without exact scope and written evidence' => static function (): void {
        $policy = new PaymentCoordinationPolicy();
        $valid = [
            'method_code' => 'BANK_TRANSFER',
            'jurisdiction_code' => 'NG',
            'legal_entity' => 'Example Legal Entity Ltd',
            'activity_scope' => 'Disclosed booking coordination and companionship service',
            'evidence_reference' => 'legal-vault://approval/123',
            'policy_version' => '2026-12',
            'effective_at' => '2026-12-01 00:00:00',
            'expires_at' => '2027-12-01 00:00:00',
        ];
        $policy->assertApproval($valid, strtotime('2026-12-11 00:00:00 UTC'));
        foreach ([
            array_merge($valid, ['evidence_reference' => '']),
            array_merge($valid, ['jurisdiction_code' => 'GLOBAL']),
            array_merge($valid, ['method_code' => 'UNKNOWN']),
            array_merge($valid, ['expires_at' => '2026-12-10 00:00:00']),
            array_merge($valid, ['effective_at' => '2027-01-01 00:00:00']),
        ] as $invalid) {
            try {
                $policy->assertApproval($invalid, strtotime('2026-12-11 00:00:00 UTC'));
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('An incomplete, mismatched or expired approval was accepted.');
        }
    },
    'provider approval activation requires a different administrator from the submitter' => static function (): void {
        $policy = new PaymentCoordinationPolicy();
        $policy->assertIndependentApproval('admin-submitter', 'admin-reviewer');
        foreach ([['admin-same', 'admin-same'], ['', 'admin-reviewer'], ['admin-submitter', '']] as [$submitter, $reviewer]) {
            try {
                $policy->assertIndependentApproval($submitter, $reviewer);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Provider approval was accepted without an independent reviewer.');
        }
    },
    'eligible advance booking deposit must be at least fifty percent using integer minor units' => static function (): void {
        $policy = new PaymentCoordinationPolicy();
        foreach ([[10000, 5000], [10001, 5001], [1, 1]] as [$total, $deposit]) {
            $policy->assertDeposit($total, $deposit);
        }
        foreach ([[10000, 4999], [10001, 5000], [100, 0], [100, 101], [0, 0]] as [$total, $deposit]) {
            try {
                $policy->assertDeposit($total, $deposit);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('An invalid reservation deposit was accepted.');
        }
    },
    'private instruction expiry is bounded and card data is rejected' => static function (): void {
        $policy = new PaymentCoordinationPolicy();
        $now = strtotime('2026-12-11 00:00:00 UTC');
        $policy->assertExpiry($now + 3600, $now);
        foreach ([$now, $now + 7 * 86400 + 1] as $invalid) {
            try {
                $policy->assertExpiry($invalid, $now);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Invalid payment instruction expiry was accepted.');
        }
        $policy->assertInstructionText('Please transfer using the approved private bank instructions.');
        $policy->assertInstructionText('Use this IBAN for the bank transfer: GB82WEST12345698765432.');
        foreach ([
            'Use card security code CVV 123.',
            'Card number 4111 1111 1111 1111 should be used.',
        ] as $invalid) {
            try {
                $policy->assertInstructionText($invalid);
            } catch (DomainException) {
                continue;
            }
            throw new RuntimeException('Sensitive card data was accepted into private instruction storage.');
        }
    },
];
