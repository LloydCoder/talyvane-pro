<?php

declare(strict_types=1);

namespace Talyvane\Identity\WebAuthn;

use Webauthn\Counter\CounterChecker;
use Webauthn\CredentialRecord;

/**
 * WebAuthn counters are advisory: synced authenticators may report zero and concurrent assertions
 * can arrive out of order. The service records non-zero regressions as risk signals without
 * treating them as proof of cloning or blocking a legitimate account holder.
 */
final class ObservedCounterChecker implements CounterChecker
{
    public function check(CredentialRecord $credentialRecord, int $currentCounter): void
    {
        // The caller compares and records the prior/current values after signature verification.
    }
}
