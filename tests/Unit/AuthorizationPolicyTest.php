<?php

declare(strict_types=1);

use Talyvane\Identity\Authorization\AuthorizationPolicy;

return [
    'denies access when no matching permission is granted' => static function (): void {
        $policy = new AuthorizationPolicy();
        if ($policy->allows([], 'profile.read', 'user-a', ['owner_id' => 'user-a'])) {
            throw new RuntimeException('Authorization must deny by default.');
        }
    },
    'allows owner-scoped permissions only for the resource owner' => static function (): void {
        $policy = new AuthorizationPolicy();
        $grant = [['permission' => 'profile.update', 'scope_type' => 'own', 'scope_id' => null]];
        if (!$policy->allows($grant, 'profile.update', 'user-a', ['owner_id' => 'user-a'])) {
            throw new RuntimeException('Owner should be allowed to update their own resource.');
        }
        if ($policy->allows($grant, 'profile.update', 'user-a', ['owner_id' => 'user-b'])) {
            throw new RuntimeException('Owner scope must not cross account boundaries.');
        }
    },
    'enforces agency and assigned-case scopes without accepting missing scope data' => static function (): void {
        $policy = new AuthorizationPolicy();
        $agency = [['permission' => 'enquiry.read', 'scope_type' => 'agency', 'scope_id' => 'agency-1']];
        if (!$policy->allows($agency, 'enquiry.read', 'staff-1', ['agency_id' => 'agency-1'])) {
            throw new RuntimeException('Matching agency assignment should be permitted.');
        }
        if ($policy->allows($agency, 'enquiry.read', 'staff-1', ['agency_id' => 'agency-2'])) {
            throw new RuntimeException('Cross-agency access must be denied.');
        }
        if ($policy->allows($agency, 'enquiry.read', 'staff-1', [])) {
            throw new RuntimeException('Missing resource scope must be denied.');
        }
        $case = [['permission' => 'verification.review', 'scope_type' => 'case', 'scope_id' => 'case-1']];
        if (!$policy->allows($case, 'verification.review', 'reviewer-1', ['case_id' => 'case-1'])) {
            throw new RuntimeException('Assigned case should be accessible.');
        }
        if ($policy->allows($case, 'verification.review', 'reviewer-1', ['case_id' => 'case-2'])) {
            throw new RuntimeException('Unassigned case must be inaccessible.');
        }
    },
    'booking-scoped permissions require an exact booking identifier' => static function (): void {
        $policy = new AuthorizationPolicy();
        $grant = [['permission' => 'safety.case.manage', 'scope_type' => 'booking', 'scope_id' => 'booking-1']];
        if (!$policy->allows($grant, 'safety.case.manage', 'reviewer-1', ['booking_id' => 'booking-1'])) {
            throw new RuntimeException('Assigned booking should be accessible to its safeguarding reviewer.');
        }
        if ($policy->allows($grant, 'safety.case.manage', 'reviewer-1', ['booking_id' => 'booking-2'])
            || $policy->allows($grant, 'safety.case.manage', 'reviewer-1', [])) {
            throw new RuntimeException('Booking scope must not permit cross-booking or unscoped access.');
        }
    },
    'global scope is explicit and rejects malformed grants' => static function (): void {
        $policy = new AuthorizationPolicy();
        if (!$policy->allows([['permission' => 'security.audit', 'scope_type' => 'global', 'scope_id' => null]], 'security.audit', 'staff', [])) {
            throw new RuntimeException('Explicit global permission should be allowed.');
        }
        if ($policy->allows([['permission' => '*', 'scope_type' => 'global', 'scope_id' => null]], 'security.audit', 'staff', [])) {
            throw new RuntimeException('Wildcard permissions must not be implicitly expanded.');
        }
    },
];
