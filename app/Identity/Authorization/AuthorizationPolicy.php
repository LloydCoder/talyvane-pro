<?php

declare(strict_types=1);

namespace Talyvane\Identity\Authorization;

final class AuthorizationPolicy
{
    /**
     * @param list<array{permission: string, scope_type: string, scope_id: ?string}> $grants
     * @param array<string, string|null> $resource
     */
    public function allows(array $grants, string $permission, string $subjectId, array $resource): bool
    {
        if ($permission === '' || $subjectId === '' || str_contains($permission, '*')) {
            return false;
        }

        foreach ($grants as $grant) {
            if (
                !is_array($grant)
                || ($grant['permission'] ?? null) !== $permission
                || !is_string($grant['scope_type'] ?? null)
            ) {
                continue;
            }

            $scopeId = $grant['scope_id'] ?? null;
            switch ($grant['scope_type']) {
                case 'global':
                    if ($scopeId === null) {
                        return true;
                    }
                    break;
                case 'own':
                    if (($resource['owner_id'] ?? null) === $subjectId && $scopeId === null) {
                        return true;
                    }
                    break;
                case 'agency':
                    if (is_string($scopeId) && $scopeId !== '' && ($resource['agency_id'] ?? null) === $scopeId) {
                        return true;
                    }
                    break;
                case 'case':
                    if (is_string($scopeId) && $scopeId !== '' && ($resource['case_id'] ?? null) === $scopeId) {
                        return true;
                    }
                    break;
                case 'booking':
                    if (is_string($scopeId) && $scopeId !== '' && ($resource['booking_id'] ?? null) === $scopeId) {
                        return true;
                    }
                    break;
            }
        }

        return false;
    }
}
