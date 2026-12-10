<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use PDO;
use Throwable;
use Talyvane\Identity\MailTransport;

final class BookingNotificationOutboxDispatcher
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly MailTransport $transport,
        private readonly BookingNotificationTemplateCatalog $templates = new BookingNotificationTemplateCatalog(),
        private readonly int $maxAttempts = 5,
    ) {
        if ($maxAttempts < 1 || $maxAttempts > 20) {
            throw new \InvalidArgumentException('Outbox maximum attempts must be between 1 and 20.');
        }
    }

    /**
     * Claims a bounded batch in a short transaction and sends outside the lock.
     * The payload_json column is intentionally never rendered into outbound mail.
     */
    public function dispatch(int $batchSize = 10): int
    {
        if ($batchSize < 1 || $batchSize > 100) {
            throw new \InvalidArgumentException('Outbox batch size must be between 1 and 100.');
        }

        $this->pdo->beginTransaction();
        try {
            $suppress = $this->pdo->prepare(
                "UPDATE booking_notification_outbox o
                 LEFT JOIN users u ON u.id = o.recipient_user_id
                 SET o.status = 'FAILED', o.last_error_code = 'RECIPIENT_UNAVAILABLE',
                     o.failed_at = UTC_TIMESTAMP(), o.claim_token = NULL, o.claimed_at = NULL
                 WHERE o.status = 'PENDING'
                   AND (u.id IS NULL OR u.status <> 'ACTIVE' OR u.email_verified_at IS NULL)"
            );
            $suppress->execute();
            $exhausted = $this->pdo->prepare(
                "UPDATE booking_notification_outbox
                 SET status = 'FAILED', last_error_code = 'LEASE_ATTEMPTS_EXHAUSTED',
                     failed_at = UTC_TIMESTAMP(), claim_token = NULL, claimed_at = NULL
                 WHERE status = 'PROCESSING'
                   AND claimed_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE
                   AND attempts >= :max_attempts"
            );
            $exhausted->execute(['max_attempts' => $this->maxAttempts]);
            $query = $this->pdo->query(
                "SELECT o.id, o.recipient_user_id, o.template_key, o.attempts, o.claim_token, u.email
                 FROM booking_notification_outbox o
                 INNER JOIN users u ON u.id = o.recipient_user_id
                 WHERE o.channel = 'EMAIL'
                   AND u.status = 'ACTIVE'
                   AND u.email_verified_at IS NOT NULL
                   AND o.available_at <= UTC_TIMESTAMP()
                   AND (o.status = 'PENDING'
                        OR (o.status = 'PROCESSING' AND o.claimed_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE AND o.attempts < " . $this->maxAttempts . "))
                 ORDER BY o.available_at, o.id
                 LIMIT " . $batchSize . " FOR UPDATE SKIP LOCKED"
            );
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);
            $claimed = [];
            $claim = $this->pdo->prepare(
                "UPDATE booking_notification_outbox
                 SET status = 'PROCESSING', claim_token = :token, claimed_at = UTC_TIMESTAMP(), attempts = attempts + 1
                 WHERE id = :id"
            );
            foreach ($rows as $row) {
                $token = bin2hex(random_bytes(32));
                $claim->execute(['token' => $token, 'id' => $row['id']]);
                $claimed[] = [
                    'id' => (int) $row['id'],
                    'recipient' => (string) $row['email'],
                    'template' => (string) $row['template_key'],
                    'attempts' => (int) $row['attempts'] + 1,
                    'token' => $token,
                ];
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $sent = 0;
        foreach ($claimed as $item) {
            try {
                $message = $this->templates->render($item['template']);
                $this->transport->send($item['recipient'], $message['subject'], $message['body']);
                $update = $this->pdo->prepare(
                    "UPDATE booking_notification_outbox
                     SET status = 'SENT', sent_at = UTC_TIMESTAMP(), last_error_code = NULL, failed_at = NULL, claim_token = NULL, claimed_at = NULL
                     WHERE id = :id AND status = 'PROCESSING' AND claim_token = :token"
                );
                $update->execute(['id' => $item['id'], 'token' => $item['token']]);
                if ($update->rowCount() === 1) {
                    ++$sent;
                }
            } catch (Throwable $exception) {
                $terminal = $item['attempts'] >= $this->maxAttempts;
                $errorCode = $exception instanceof \\DomainException ? 'TEMPLATE_REJECTED' : 'DELIVERY_FAILED';
                $delay = min(3600, 30 * (2 ** min(7, $item['attempts'] - 1)));
                $update = $this->pdo->prepare(
                    "UPDATE booking_notification_outbox
                     SET status = :status, available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL :delay SECOND),
                         last_error_code = :error_code,
                         failed_at = CASE WHEN :is_terminal = 1 THEN UTC_TIMESTAMP() ELSE NULL END,
                         claim_token = NULL, claimed_at = NULL
                     WHERE id = :id AND status = 'PROCESSING' AND claim_token = :token"
                );
                $update->execute([
                    'status' => $terminal ? 'FAILED' : 'PENDING',
                    'delay' => $delay,
                    'error_code' => $errorCode,
                    'is_terminal' => $terminal ? 1 : 0,
                    'id' => $item['id'],
                    'token' => $item['token'],
                ]);
            }
        }

        return $sent;
    }

    /** @return array<string, int> */
    public function statusCounts(): array
    {
        $rows = $this->pdo->query(
            'SELECT status, COUNT(*) AS total FROM booking_notification_outbox GROUP BY status'
        )->fetchAll(PDO::FETCH_ASSOC);
        $counts = ['PENDING' => 0, 'PROCESSING' => 0, 'SENT' => 0, 'FAILED' => 0];
        foreach ($rows as $row) {
            $status = (string) $row['status'];
            if (array_key_exists($status, $counts)) {
                $counts[$status] = (int) $row['total'];
            }
        }
        return $counts;
    }
}
