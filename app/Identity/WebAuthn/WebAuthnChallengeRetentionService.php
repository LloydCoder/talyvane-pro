<?php

declare(strict_types=1);

namespace Talyvane\Identity\WebAuthn;

use PDO;
use InvalidArgumentException;

final class WebAuthnChallengeRetentionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $retentionSeconds = 86400
    ) {
        if ($retentionSeconds < 3600 || $retentionSeconds > 2592000) {
            throw new InvalidArgumentException('WebAuthn challenge retention must be between one hour and thirty days.');
        }
    }

    public function pruneDue(?int $now = null): int
    {
        $cutoff = gmdate('Y-m-d H:i:s', ($now ?? time()) - $this->retentionSeconds);
        $statement = $this->pdo->prepare(
            'DELETE FROM webauthn_challenges
             WHERE expires_at < :expired_before
                OR (consumed_at IS NOT NULL AND consumed_at < :consumed_before)'
        );
        $statement->execute([
            'expired_before' => $cutoff,
            'consumed_before' => $cutoff,
        ]);
        return $statement->rowCount();
    }
}
