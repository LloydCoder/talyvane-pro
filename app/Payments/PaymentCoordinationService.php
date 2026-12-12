<?php

declare(strict_types=1);

namespace Talyvane\Payments;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;
use Talyvane\Booking\BookingParticipantEligibility;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class PaymentCoordinationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
        private readonly PaymentPayloadCipher $cipher,
        private readonly PaymentCoordinationPolicy $policy = new PaymentCoordinationPolicy(),
    ) {
    }

    /** @return list<array<string, string>> */
    public function publicApprovedMethods(string $jurisdictionCode, string $legalEntity, string $activityScope, ?int $now = null): array
    {
        $now ??= time();
        if (preg_match('/\A[A-Z]{2}\z/D', $jurisdictionCode) !== 1 || trim($legalEntity) === '' || trim($activityScope) === '') {
            return [];
        }

        $jurisdictionDecision = (new JurisdictionPolicyService($this->pdo))->evaluate(
            $jurisdictionCode,
            'PAYMENTS',
            new DateTimeImmutable('@' . $now)
        );
        if ($jurisdictionDecision['allowed'] !== true) {
            return [];
        }
        $query = $this->pdo->prepare(
            "SELECT DISTINCT method_code, provider_name FROM payment_method_approvals
             WHERE jurisdiction_code = :jurisdiction AND legal_entity = :entity
               AND activity_scope = :scope AND status = 'APPROVED'
               AND effective_at <= :effective_now AND expires_at > :expires_now
             ORDER BY method_code, provider_name"
        );
        $query->execute(['jurisdiction' => $jurisdictionCode, 'entity' => $legalEntity, 'scope' => $activityScope, 'effective_now' => gmdate('Y-m-d H:i:s', $now), 'expires_now' => gmdate('Y-m-d H:i:s', $now)]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function adminPendingApprovals(string $sessionToken, ?int $now = null): array
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.approval.review', $now);
        $query = $this->pdo->query(
            "SELECT id, method_code, provider_name, jurisdiction_code, legal_entity,
                    activity_scope, evidence_reference, policy_version, effective_at,
                    expires_at, created_by, created_at
             FROM payment_method_approvals WHERE status = 'PENDING'
             ORDER BY created_at ASC, id ASC LIMIT 100"
        );
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $this->audit($actor->userId, null, null, 'APPROVAL_REVIEW_QUEUE_ACCESSED', ['count' => count($rows)], gmdate('Y-m-d H:i:s', $now));
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function adminActiveApprovals(string $sessionToken, ?int $now = null): array
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.approval.review', $now);
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $query = $this->pdo->prepare(
            "SELECT id, method_code, provider_name, jurisdiction_code, legal_entity,
                    activity_scope, effective_at, expires_at, reviewed_at
             FROM payment_method_approvals
             WHERE status = 'APPROVED' AND effective_at <= :effective_now AND expires_at > :expires_now
             ORDER BY reviewed_at DESC, id DESC LIMIT 100"
        );
        $query->execute(['effective_now' => $timestamp, 'expires_now' => $timestamp]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $this->audit($actor->userId, null, null, 'APPROVAL_ACTIVE_QUEUE_ACCESSED', ['count' => count($rows)], $timestamp);
        return $rows;
    }

    /** @param array<string, string> $input */
    public function recordApproval(string $sessionToken, array $input, ?int $now = null): string
    {
        return $this->withinTransaction(fn (): string => $this->recordApprovalWithinTransaction($sessionToken, $input, $now));
    }

    private function recordApprovalWithinTransaction(string $sessionToken, array $input, ?int $now = null): string
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.approval.manage', $now);
        $this->policy->assertApproval($input, $now);
        $provider = trim($input['provider_name'] ?? '');
        if ($provider === '' || strlen($provider) > 120) {
            throw new DomainException('A provider name is required.');
        }

        $id = self::uuid();
        $date = gmdate('Y-m-d H:i:s', $now);
        $insert = $this->pdo->prepare(
            "INSERT INTO payment_method_approvals
             (id, method_code, provider_name, jurisdiction_code, legal_entity, activity_scope,
              evidence_reference, policy_version, logo_asset_path, logo_alt_text, logo_asset_sha256,
              logo_license_reference, status, effective_at, expires_at, created_by,
              reviewed_by, reviewed_at, created_at, updated_at)
             VALUES (:id, :method, :provider, :jurisdiction, :entity, :scope, :evidence,
              :version, :logo_path, :logo_alt, :logo_hash, :logo_license, 'PENDING', :effective, :expires, :creator, NULL, NULL, :created, :updated)"
        );
        $insert->execute([
            'id' => $id, 'method' => $input['method_code'], 'provider' => $provider,
            'jurisdiction' => $input['jurisdiction_code'], 'entity' => trim($input['legal_entity']),
            'scope' => trim($input['activity_scope']), 'evidence' => trim($input['evidence_reference']),
            'version' => trim($input['policy_version']), 'logo_path' => trim($input['logo_asset_path'] ?? '') ?: null,
            'logo_alt' => trim($input['logo_alt_text'] ?? '') ?: null,
            'logo_hash' => trim($input['logo_asset_sha256'] ?? '') ?: null,
            'logo_license' => trim($input['logo_license_reference'] ?? '') ?: null,
            'effective' => $input['effective_at'],
            'expires' => $input['expires_at'], 'creator' => $actor->userId,
            'created' => $date, 'updated' => $date,
        ]);
        $this->audit($actor->userId, null, null, 'APPROVAL_SUBMITTED_FOR_REVIEW', ['approval_id' => $id, 'method_code' => $input['method_code'], 'jurisdiction' => $input['jurisdiction_code']], $date);
        return $id;
    }

    public function approveApproval(string $sessionToken, string $approvalId, ?int $now = null): void
    {
        $this->withinTransaction(function () use ($sessionToken, $approvalId, $now): void {
            $now ??= time();
            $actor = $this->requireAdministrator($sessionToken, 'payment.approval.review', $now);
            $query = $this->pdo->prepare('SELECT created_by, status FROM payment_method_approvals WHERE id = :id LIMIT 1 FOR UPDATE');
            $query->execute(['id' => $approvalId]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $row['status'] !== 'PENDING'
                || !is_string($row['created_by']) || hash_equals((string) $row['created_by'], $actor->userId)) {
                throw new DomainException('Independent approval by a different authorized administrator is required.');
            }
            $date = gmdate('Y-m-d H:i:s', $now);
            $update = $this->pdo->prepare(
                "UPDATE payment_method_approvals SET status = 'APPROVED', reviewed_by = :reviewer,
                 reviewed_at = :reviewed, updated_at = :updated WHERE id = :id AND status = 'PENDING'"
            );
            $update->execute(['reviewer' => $actor->userId, 'reviewed' => $date, 'updated' => $date, 'id' => $approvalId]);
            if ($update->rowCount() !== 1) {
                throw new DomainException('Payment approval could not be independently approved.');
            }
            $this->audit($actor->userId, null, null, 'APPROVAL_INDEPENDENTLY_APPROVED', ['approval_id' => $approvalId], $date);
        });
    }

    public function suspendApproval(string $sessionToken, string $approvalId, string $reasonCode, ?int $now = null): void
    {
        $this->withinTransaction(function () use ($sessionToken, $approvalId, $reasonCode, $now): void {
            $this->suspendApprovalWithinTransaction($sessionToken, $approvalId, $reasonCode, $now);
        });
    }

    private function suspendApprovalWithinTransaction(string $sessionToken, string $approvalId, string $reasonCode, ?int $now = null): void
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.approval.review', $now);
        if (preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            throw new DomainException('A valid approval suspension reason is required.');
        }
        $date = gmdate('Y-m-d H:i:s', $now);
        $update = $this->pdo->prepare(
            "UPDATE payment_method_approvals SET status = 'SUSPENDED', reviewed_by = :actor,
             reviewed_at = :reviewed, updated_at = :updated WHERE id = :id AND status = 'APPROVED'"
        );
        $update->execute(['actor' => $actor->userId, 'reviewed' => $date, 'updated' => $date, 'id' => $approvalId]);
        if ($update->rowCount() !== 1) {
            throw new DomainException('Approved payment method was not found.');
        }
        $revoke = $this->pdo->prepare(
            'UPDATE private_payment_instructions SET revoked_at = :revoked
             WHERE approval_id = :approval AND revoked_at IS NULL'
        );
        $revoke->execute(['revoked' => $date, 'approval' => $approvalId]);
        $this->audit($actor->userId, null, null, 'APPROVAL_SUSPENDED', [
            'approval_id' => $approvalId,
            'reason_code' => $reasonCode,
            'instructions_revoked' => $revoke->rowCount(),
        ], $date);
    }

    /**
     * @param array{currency_code:string,total_amount_minor:int,deposit_amount_minor:int,deposit_due_at:string,balance_due_condition:string,cancellation_terms:string,reschedule_terms:string,refund_terms:string,policy_version:string,legal_entity:string} $terms
     */
    public function createTerms(string $sessionToken, string $bookingId, array $terms, ?int $now = null): string
    {
        return $this->withinTransaction(fn (): string => $this->createTermsWithinTransaction($sessionToken, $bookingId, $terms, $now));
    }

    private function createTermsWithinTransaction(string $sessionToken, string $bookingId, array $terms, ?int $now = null): string
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.instructions.manage', $now);
        $booking = $this->booking($bookingId);
        $this->assertIndependentBookingAdministrator($booking, $actor->userId);
        if (!in_array($booking['status'], ['CONFIRMED'], true)) {
            throw new DomainException('Payment terms can only be prepared for a confirmed booking.');
        }
        if (!preg_match('/\A[A-Z]{3}\z/D', $terms['currency_code'] ?? '')
            || trim($terms['legal_entity'] ?? '') === '' || strlen($terms['legal_entity']) > 190
            || preg_match('/[\x00-\x1F]/', $terms['legal_entity']) === 1
            || strlen($terms['balance_due_condition'] ?? '') > 255
            || strlen($terms['cancellation_terms'] ?? '') > 4000
            || strlen($terms['reschedule_terms'] ?? '') > 4000
            || strlen($terms['refund_terms'] ?? '') > 4000
            || strlen($terms['policy_version'] ?? '') > 32
            || trim($terms['balance_due_condition'] ?? '') === ''
            || trim($terms['cancellation_terms'] ?? '') === ''
            || trim($terms['reschedule_terms'] ?? '') === ''
            || trim($terms['refund_terms'] ?? '') === '') {
            throw new DomainException('Agreed payment terms are incomplete.');
        }
        $this->policy->assertDeposit((int) $terms['total_amount_minor'], (int) $terms['deposit_amount_minor']);
        $this->policy->assertBalanceDueCondition($terms['balance_due_condition']);
        $due = strtotime($terms['deposit_due_at'] . ' UTC');
        if ($due === false || $due <= $now || $due > $now + 30 * 86400) {
            throw new DomainException('Deposit due date is invalid.');
        }

        $id = self::uuid();
        $date = gmdate('Y-m-d H:i:s', $now);
        $insert = $this->pdo->prepare(
            'INSERT INTO booking_payment_terms
             (id, booking_id, client_user_id, legal_entity, currency_code, total_amount_minor,
              deposit_amount_minor, deposit_due_at, balance_due_condition, cancellation_terms,
              reschedule_terms, refund_terms, policy_version, agreed_by, acknowledged_at, created_at, updated_at)
             VALUES (:id, :booking, :client, :entity, :currency, :total, :deposit, :due,
              :balance, :cancel, :reschedule, :refund, :version, :actor, NULL, :created, :updated)'
        );
        $insert->execute([
            'id' => $id, 'booking' => $bookingId, 'client' => $booking['client_user_id'],
            'entity' => trim($terms['legal_entity']), 'currency' => $terms['currency_code'],
            'total' => $terms['total_amount_minor'], 'deposit' => $terms['deposit_amount_minor'],
            'due' => gmdate('Y-m-d H:i:s', $due), 'balance' => trim($terms['balance_due_condition']),
            'cancel' => trim($terms['cancellation_terms']), 'reschedule' => trim($terms['reschedule_terms']),
            'refund' => trim($terms['refund_terms']), 'version' => trim($terms['policy_version']),
            'actor' => $actor->userId, 'created' => $date, 'updated' => $date,
        ]);
        $notify = $this->pdo->prepare(
            "INSERT INTO payment_notification_outbox (recipient_user_id, booking_id, event_code, status, available_at, created_at)
             VALUES (:recipient, :booking, 'PAYMENT_TERMS_READY', 'PENDING', :available, :created)"
        );
        $notify->execute(['recipient' => $booking['client_user_id'], 'booking' => $bookingId, 'available' => $date, 'created' => $date]);
        $this->audit($actor->userId, $bookingId, null, 'TERMS_PREPARED', ['terms_id' => $id, 'policy_version' => $terms['policy_version']], $date);
        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function clientPaymentTermsList(string $sessionToken, ?int $now = null): array
    {
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null) throw new DomainException('Authentication is required.');
        $query = $this->pdo->prepare(
            'SELECT id, booking_id, currency_code, total_amount_minor, deposit_amount_minor,
                    deposit_due_at, policy_version, acknowledged_at
             FROM booking_payment_terms WHERE client_user_id = :client
             ORDER BY created_at DESC, id DESC LIMIT 50'
        );
        $query->execute(['client' => $identity->userId]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($rows, function (array $row) use ($now): bool {
            try {
                $this->booking((string) $row['booking_id'], $now);
                return true;
            } catch (DomainException) {
                return false;
            }
        }));
    }

    public function clientPaymentTerms(string $sessionToken, string $termsId, ?int $now = null): array
    {
        $now ??= time();
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null) {
            throw new DomainException('Authentication is required.');
        }
        $query = $this->pdo->prepare(
            'SELECT id, booking_id, currency_code, total_amount_minor, deposit_amount_minor,
                    deposit_due_at, balance_due_condition, cancellation_terms, reschedule_terms,
                    refund_terms, policy_version, acknowledged_at
             FROM booking_payment_terms WHERE id = :id AND client_user_id = :client LIMIT 1'
        );
        $query->execute(['id' => $termsId, 'client' => $identity->userId]);
        $terms = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($terms)) {
            throw new DomainException('Payment terms are unavailable.');
        }
        $this->booking((string) $terms['booking_id'], $now);
        return $terms;
    }

    public function acknowledgeTerms(string $sessionToken, string $termsId, ?int $now = null): void
    {
        $this->withinTransaction(function () use ($sessionToken, $termsId, $now): void {
            $this->acknowledgeTermsWithinTransaction($sessionToken, $termsId, $now);
        });
    }

    private function acknowledgeTermsWithinTransaction(string $sessionToken, string $termsId, ?int $now = null): void
    {
        $now ??= time();
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null || $identity->authLevel < 1) {
            throw new DomainException('Authentication is required.');
        }
        $context = $this->pdo->prepare(
            'SELECT booking_id FROM booking_payment_terms WHERE id=:id AND client_user_id=:client LIMIT 1 FOR UPDATE'
        );
        $context->execute(['id' => $termsId, 'client' => $identity->userId]);
        $bookingId = $context->fetchColumn();
        if (!is_string($bookingId)) {
            throw new DomainException('Payment terms are unavailable.');
        }
        $this->booking($bookingId, $now);
        $date = gmdate('Y-m-d H:i:s', $now);
        $update = $this->pdo->prepare(
            'UPDATE booking_payment_terms SET acknowledged_at = :acknowledged, updated_at = :updated
             WHERE id = :id AND client_user_id = :client AND acknowledged_at IS NULL'
        );
        $update->execute(['acknowledged' => $date, 'updated' => $date, 'id' => $termsId, 'client' => $identity->userId]);
        if ($update->rowCount() !== 1) {
            throw new DomainException('Payment terms are unavailable or already acknowledged.');
        }
        $this->audit($identity->userId, $bookingId, null, 'TERMS_ACKNOWLEDGED', ['terms_id' => $termsId], $date);
    }

    public function issueInstructions(string $sessionToken, string $bookingId, string $approvalId, string $instructionText, int $expiresAt, ?int $now = null): string
    {
        return $this->withinTransaction(fn (): string => $this->issueInstructionsWithinTransaction($sessionToken, $bookingId, $approvalId, $instructionText, $expiresAt, $now));
    }

    private function issueInstructionsWithinTransaction(string $sessionToken, string $bookingId, string $approvalId, string $instructionText, int $expiresAt, ?int $now = null): string
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.instructions.manage', $now);
        $this->policy->assertInstructionText($instructionText);
        $this->policy->assertExpiry($expiresAt, $now);
        $booking = $this->booking($bookingId);
        $this->assertIndependentBookingAdministrator($booking, $actor->userId);
        if ($booking['status'] !== 'CONFIRMED') {
            throw new DomainException('Payment instructions require a confirmed booking.');
        }
        $termsQuery = $this->pdo->prepare(
            'SELECT * FROM booking_payment_terms WHERE booking_id = :booking AND client_user_id = :client
             AND acknowledged_at IS NOT NULL LIMIT 1'
        );
        $termsQuery->execute(['booking' => $bookingId, 'client' => $booking['client_user_id']]);
        $terms = $termsQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($terms)) {
            throw new DomainException('Client acknowledgement of the agreed payment terms is required.');
        }
        $approvalQuery = $this->pdo->prepare(
            "SELECT * FROM payment_method_approvals WHERE id = :id AND status = 'APPROVED'
             AND jurisdiction_code = :jurisdiction AND legal_entity = :entity
             AND activity_scope = :scope AND effective_at <= :effective_now AND expires_at > :expires_now LIMIT 1 FOR UPDATE"
        );
        $date = gmdate('Y-m-d H:i:s', $now);
        $approvalQuery->execute([
            'id' => $approvalId, 'jurisdiction' => $booking['jurisdiction_code'],
            'entity' => $terms['legal_entity'], 'scope' => $booking['service_code'], 'effective_now' => $date, 'expires_now' => $date,
        ]);
        $approval = $approvalQuery->fetch(PDO::FETCH_ASSOC);
        if (!is_array($approval)) {
            throw new DomainException('No current written provider approval matches this booking, entity and activity.');
        }
        $this->policy->assertApproval($approval, $now);

        $active = $this->pdo->prepare(
            'SELECT id FROM private_payment_instructions WHERE booking_id = :booking
             AND revoked_at IS NULL AND expires_at > :now LIMIT 1'
        );
        $active->execute(['booking' => $bookingId, 'now' => $date]);
        if (is_string($active->fetchColumn())) {
            throw new DomainException('An active payment instruction already exists; revoke it before reissuing.');
        }

        $id = self::uuid();
        $encrypted = $this->cipher->encrypt($instructionText, $bookingId, $id, 'instruction');
        $insert = $this->pdo->prepare(
            'INSERT INTO private_payment_instructions
             (id, booking_id, terms_id, approval_id, recipient_user_id, issued_by,
              instruction_ciphertext, key_version, expires_at, revoked_at, created_at)
             VALUES (:id, :booking, :terms, :approval, :recipient, :issuer, :cipher, :version, :expires, NULL, :created)'
        );
        $insert->execute([
            'id' => $id, 'booking' => $bookingId, 'terms' => $terms['id'], 'approval' => $approvalId,
            'recipient' => $booking['client_user_id'], 'issuer' => $actor->userId,
            'cipher' => $encrypted['ciphertext'], 'version' => $encrypted['key_version'],
            'expires' => gmdate('Y-m-d H:i:s', $expiresAt), 'created' => $date,
        ]);
        $outbox = $this->pdo->prepare(
            "INSERT INTO payment_notification_outbox (recipient_user_id, booking_id, event_code, status, available_at, created_at)
             VALUES (:recipient, :booking, 'PRIVATE_PAYMENT_INSTRUCTIONS_AVAILABLE', 'PENDING', :available, :created)"
        );
        $outbox->execute(['recipient' => $booking['client_user_id'], 'booking' => $bookingId, 'available' => $date, 'created' => $date]);
        $this->audit($actor->userId, $bookingId, $id, 'INSTRUCTIONS_ISSUED', ['approval_id' => $approvalId, 'expires_at' => gmdate('Y-m-d H:i:s', $expiresAt)], $date);
        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function clientInstructionsList(string $sessionToken, ?int $now = null): array
    {
        $now ??= time();
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null) throw new DomainException('Authentication is required.');
        $query = $this->pdo->prepare(
            "SELECT i.id, i.booking_id, i.expires_at, i.created_at
             FROM private_payment_instructions i
             INNER JOIN payment_method_approvals a ON a.id = i.approval_id
             WHERE i.recipient_user_id = :recipient AND i.revoked_at IS NULL AND i.expires_at > :now
               AND a.status = 'APPROVED' AND a.effective_at <= :approval_effective
               AND a.expires_at > :approval_expiry
             ORDER BY i.created_at DESC, i.id DESC LIMIT 50"
        );
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $query->execute([
            'recipient' => $identity->userId, 'now' => $timestamp,
            'approval_effective' => $timestamp, 'approval_expiry' => $timestamp,
        ]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return array_values(array_filter($rows, function (array $row) use ($now): bool {
            try {
                $this->booking((string) $row['booking_id'], $now);
                return true;
            } catch (DomainException) {
                return false;
            }
        }));
    }

    public function clientInstructions(string $sessionToken, string $instructionId, ?int $now = null): array
    {
        $now ??= time();
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null) {
            throw new DomainException('Authentication is required.');
        }
        $query = $this->pdo->prepare(
            "SELECT i.id, i.booking_id, i.instruction_ciphertext, i.key_version, i.expires_at
             FROM private_payment_instructions i
             INNER JOIN payment_method_approvals a ON a.id = i.approval_id
             WHERE i.id = :id AND i.recipient_user_id = :recipient AND i.revoked_at IS NULL
               AND i.expires_at > :now AND a.status = 'APPROVED'
               AND a.effective_at <= :approval_effective AND a.expires_at > :approval_expiry LIMIT 1"
        );
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $query->execute([
            'id' => $instructionId, 'recipient' => $identity->userId,
            'now' => $timestamp, 'approval_effective' => $timestamp, 'approval_expiry' => $timestamp,
        ]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new DomainException('Payment instructions are unavailable.');
        }
        $this->booking((string) $row['booking_id'], $now);
        $text = $this->cipher->decrypt((string) $row['instruction_ciphertext'], (string) $row['key_version'], (string) $row['booking_id'], $instructionId, 'instruction');
        $this->audit($identity->userId, (string) $row['booking_id'], $instructionId, 'INSTRUCTIONS_ACCESSED', [], gmdate('Y-m-d H:i:s', $now));
        return ['instruction_id' => $instructionId, 'expires_at' => $row['expires_at'], 'instructions' => $text];
    }

    public function revokeInstructions(string $sessionToken, string $instructionId, string $reasonCode, ?int $now = null): void
    {
        $this->withinTransaction(function () use ($sessionToken, $instructionId, $reasonCode, $now): void {
            $this->revokeInstructionsWithinTransaction($sessionToken, $instructionId, $reasonCode, $now);
        });
    }

    private function revokeInstructionsWithinTransaction(string $sessionToken, string $instructionId, string $reasonCode, ?int $now = null): void
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.instructions.manage', $now);
        if (preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            throw new DomainException('A valid revocation reason is required.');
        }
        $context = $this->pdo->prepare(
            'SELECT booking_id FROM private_payment_instructions
             WHERE id = :id AND revoked_at IS NULL LIMIT 1 FOR UPDATE'
        );
        $context->execute(['id' => $instructionId]);
        $bookingId = $context->fetchColumn();
        if (!is_string($bookingId)) {
            throw new DomainException('Active payment instruction was not found.');
        }
        $booking = $this->booking($bookingId);
        $this->assertIndependentBookingAdministrator($booking, $actor->userId);
        $date = gmdate('Y-m-d H:i:s', $now);
        $update = $this->pdo->prepare(
            'UPDATE private_payment_instructions SET revoked_at = :date
             WHERE id = :id AND revoked_at IS NULL'
        );
        $update->execute(['date' => $date, 'id' => $instructionId]);
        if ($update->rowCount() !== 1) {
            throw new DomainException('Active payment instruction was not found.');
        }
        $query = $this->pdo->prepare('SELECT booking_id FROM private_payment_instructions WHERE id = :id');
        $query->execute(['id' => $instructionId]);
        $bookingId = $query->fetchColumn();
        $this->audit($actor->userId, is_string($bookingId) ? $bookingId : null, $instructionId, 'INSTRUCTIONS_REVOKED', ['reason_code' => $reasonCode], $date);
    }

    public function submitReceipt(string $sessionToken, string $instructionId, int $amountMinor, string $currencyCode, string $reference, ?int $now = null): string
    {
        return $this->withinTransaction(fn (): string => $this->submitReceiptWithinTransaction($sessionToken, $instructionId, $amountMinor, $currencyCode, $reference, $now));
    }

    private function submitReceiptWithinTransaction(string $sessionToken, string $instructionId, int $amountMinor, string $currencyCode, string $reference, ?int $now = null): string
    {
        $now ??= time();
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null || $amountMinor < 1 || $amountMinor > 9000000000000000
            || preg_match('/\A[A-Z]{3}\z/D', $currencyCode) !== 1
            || strlen($reference) < 3 || strlen($reference) > 512
            || preg_match('/[\x00-\x1F]/', $reference) === 1) {
            throw new DomainException('Receipt submission is invalid.');
        }
        $query = $this->pdo->prepare(
            "SELECT i.booking_id, i.expires_at, i.revoked_at, t.currency_code, t.deposit_amount_minor, t.client_user_id
             FROM private_payment_instructions i INNER JOIN booking_payment_terms t ON t.id = i.terms_id
             INNER JOIN payment_method_approvals a ON a.id = i.approval_id
             WHERE i.id = :id AND i.recipient_user_id = :recipient
               AND a.status = 'APPROVED' AND a.effective_at <= :approval_effective_now
               AND a.expires_at > :approval_expires_now LIMIT 1 FOR UPDATE"
        );
        $query->execute([
            'id' => $instructionId, 'recipient' => $identity->userId,
            'approval_effective_now' => gmdate('Y-m-d H:i:s', $now),
            'approval_expires_now' => gmdate('Y-m-d H:i:s', $now),
        ]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['revoked_at'] !== null || strtotime((string) $row['expires_at'] . ' UTC') <= $now
            || $row['currency_code'] !== $currencyCode || $amountMinor > (int) $row['deposit_amount_minor']) {
            throw new DomainException('Receipt submission is unavailable for this instruction.');
        }
        $this->booking((string) $row['booking_id'], $now);
        $alreadySubmitted = $this->pdo->prepare(
            "SELECT COALESCE(SUM(amount_minor), 0) FROM payment_receipt_submissions
             WHERE instruction_id = :instruction AND status IN ('SUBMITTED', 'VERIFIED')"
        );
        $alreadySubmitted->execute(['instruction' => $instructionId]);
        if ((int) $alreadySubmitted->fetchColumn() + $amountMinor > (int) $row['deposit_amount_minor']) {
            throw new DomainException('Submitted and verified receipts cannot exceed the agreed deposit amount.');
        }
        $id = self::uuid();
        $encrypted = $this->cipher->encrypt($reference, (string) $row['booking_id'], $id, 'receipt');
        $date = gmdate('Y-m-d H:i:s', $now);
        $insert = $this->pdo->prepare(
            "INSERT INTO payment_receipt_submissions
             (id, instruction_id, booking_id, submitted_by, amount_minor, currency_code,
              reference_ciphertext, key_version, status, created_at)
             VALUES (:id, :instruction, :booking, :submitter, :amount, :currency, :reference, :version, 'SUBMITTED', :created)"
        );
        $insert->execute([
            'id' => $id, 'instruction' => $instructionId, 'booking' => $row['booking_id'],
            'submitter' => $identity->userId, 'amount' => $amountMinor, 'currency' => $currencyCode,
            'reference' => $encrypted['ciphertext'], 'version' => $encrypted['key_version'], 'created' => $date,
        ]);
        $this->audit($identity->userId, (string) $row['booking_id'], $instructionId, 'RECEIPT_SUBMITTED', ['receipt_id' => $id, 'amount_minor' => $amountMinor, 'currency' => $currencyCode], $date);
        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function adminPendingReceipts(string $sessionToken, ?int $now = null): array
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.receipt.review', $now);
        $query = $this->pdo->prepare(
            "SELECT r.id, r.booking_id, r.instruction_id, r.amount_minor, r.currency_code, r.status, r.created_at
             FROM payment_receipt_submissions r
             INNER JOIN private_payment_instructions i ON i.id = r.instruction_id
             INNER JOIN booking_requests b ON b.id = r.booking_id
             LEFT JOIN companion_profiles p ON p.id = b.companion_profile_id
             WHERE r.status = 'SUBMITTED' AND i.issued_by <> :issuer
               AND b.client_user_id <> :client_actor
               AND (p.owner_user_id IS NULL OR p.owner_user_id <> :companion_actor)
               AND (b.assigned_concierge_user_id IS NULL OR b.assigned_concierge_user_id <> :concierge_actor)
             ORDER BY r.created_at ASC, r.id ASC LIMIT 100"
        );
        $query->execute([
            'issuer' => $actor->userId,
            'client_actor' => $actor->userId,
            'companion_actor' => $actor->userId,
            'concierge_actor' => $actor->userId,
        ]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $rows = array_values(array_filter($rows, function (array $row) use ($now): bool {
            try {
                $this->booking((string) $row['booking_id'], $now);
                return true;
            } catch (DomainException) {
                return false;
            }
        }));
        $this->audit($actor->userId, null, null, 'RECEIPT_QUEUE_ACCESSED', ['count' => count($rows)], gmdate('Y-m-d H:i:s', $now));
        return $rows;
    }

    public function adminReceiptDetail(string $sessionToken, string $receiptId, ?int $now = null): array
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.receipt.review', $now);
        $query = $this->pdo->prepare(
            'SELECT r.id, r.booking_id, r.instruction_id, r.amount_minor, r.currency_code,
                    r.reference_ciphertext, r.key_version, r.status, r.created_at
             FROM payment_receipt_submissions r
             INNER JOIN private_payment_instructions i ON i.id = r.instruction_id
             INNER JOIN booking_requests b ON b.id = r.booking_id
             LEFT JOIN companion_profiles p ON p.id = b.companion_profile_id
             WHERE r.id = :id AND i.issued_by <> :issuer
               AND b.client_user_id <> :client_actor
               AND (p.owner_user_id IS NULL OR p.owner_user_id <> :companion_actor)
               AND (b.assigned_concierge_user_id IS NULL OR b.assigned_concierge_user_id <> :concierge_actor)
             LIMIT 1'
        );
        $query->execute([
            'id' => $receiptId,
            'issuer' => $actor->userId,
            'client_actor' => $actor->userId,
            'companion_actor' => $actor->userId,
            'concierge_actor' => $actor->userId,
        ]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new DomainException('Receipt was not found.');
        }
        $this->booking((string) $row['booking_id'], $now);
        $reference = $this->cipher->decrypt((string) $row['reference_ciphertext'], (string) $row['key_version'], (string) $row['booking_id'], $receiptId, 'receipt');
        $this->audit($actor->userId, (string) $row['booking_id'], (string) $row['instruction_id'], 'RECEIPT_ACCESSED_FOR_REVIEW', ['receipt_id' => $receiptId], gmdate('Y-m-d H:i:s', $now));
        unset($row['reference_ciphertext'], $row['key_version']);
        $row['reference'] = $reference;
        return $row;
    }

    public function reviewReceipt(string $sessionToken, string $receiptId, bool $verified, string $reasonCode, ?int $now = null): void
    {
        $this->withinTransaction(function () use ($sessionToken, $receiptId, $verified, $reasonCode, $now): void {
            $this->reviewReceiptWithinTransaction($sessionToken, $receiptId, $verified, $reasonCode, $now);
        });
    }

    private function reviewReceiptWithinTransaction(string $sessionToken, string $receiptId, bool $verified, string $reasonCode, ?int $now = null): void
    {
        $now ??= time();
        $actor = $this->requireAdministrator($sessionToken, 'payment.receipt.review', $now);
        if (preg_match('/\A[A-Z0-9_]{3,64}\z/D', $reasonCode) !== 1) {
            throw new DomainException('A valid receipt decision reason is required.');
        }
        $receiptContext = $this->pdo->prepare(
            'SELECT r.booking_id, i.issued_by FROM payment_receipt_submissions r
             INNER JOIN private_payment_instructions i ON i.id = r.instruction_id
             WHERE r.id = :id AND r.status = \'SUBMITTED\' LIMIT 1 FOR UPDATE'
        );
        $receiptContext->execute(['id' => $receiptId]);
        $receipt = $receiptContext->fetch(PDO::FETCH_ASSOC);
        if (!is_array($receipt) || hash_equals((string) $receipt['issued_by'], $actor->userId)) {
            throw new DomainException('Independent review by an administrator other than the instruction issuer is required.');
        }
        $receiptBooking = $this->booking((string) $receipt['booking_id']);
        $this->assertIndependentBookingAdministrator($receiptBooking, $actor->userId);

        $date = gmdate('Y-m-d H:i:s', $now);
        $update = $this->pdo->prepare(
            "UPDATE payment_receipt_submissions SET status = :status, reviewed_by = :actor,
             reviewed_at = :reviewed, decision_reason_code = :reason
             WHERE id = :id AND status = 'SUBMITTED'"
        );
        $update->execute([
            'status' => $verified ? 'VERIFIED' : 'REJECTED', 'actor' => $actor->userId,
            'reviewed' => $date, 'reason' => $reasonCode, 'id' => $receiptId,
        ]);
        if ($update->rowCount() !== 1) {
            throw new DomainException('Unreviewed receipt was not found.');
        }
        $query = $this->pdo->prepare('SELECT booking_id, instruction_id FROM payment_receipt_submissions WHERE id = :id');
        $query->execute(['id' => $receiptId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $this->audit($actor->userId, (string) $row['booking_id'], (string) $row['instruction_id'], $verified ? 'RECEIPT_VERIFIED_MANUALLY' : 'RECEIPT_REJECTED', ['receipt_id' => $receiptId, 'reason_code' => $reasonCode], $date);
    }

    private function withinTransaction(callable $operation): mixed
    {
        $ownsTransaction = !$this->pdo->inTransaction();
        $savepoint = 'payment_coordination_operation';
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        } else {
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        }
        try {
            $result = $operation();
            if ($ownsTransaction) {
                $this->pdo->commit();
            } else {
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $result;
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            throw $exception;
        }
    }

    /** @param array<string, string|null> $booking */
    private function assertIndependentBookingAdministrator(array $booking, string $userId): void
    {
        (new BookingParticipantEligibility($this->pdo))->assertNotBookingParticipant((string) $booking['id'], $userId);
        if (is_string($booking['assigned_concierge_user_id'])
            && hash_equals($booking['assigned_concierge_user_id'], $userId)) {
            throw new DomainException('The assigned concierge cannot administer payment instructions or receipt review for the same booking.');
        }
    }

    private function requireAdministrator(string $sessionToken, string $permission, int $now): \Talyvane\Identity\Session\SessionIdentity
    {
        $identity = $this->sessions->authenticate($sessionToken, $now);
        if ($identity === null || $identity->authLevel < 2 || $identity->createdAt < $now - 300
            || !$this->authorization->allows($identity->userId, $permission, [], $identity->authLevel)) {
            throw new DomainException('Recent multi-factor administrator authorization is required.');
        }
        return $identity;
    }

    /** @return array<string, string|null> */
    private function booking(string $bookingId, ?int $now = null): array
    {
        $query = $this->pdo->prepare('SELECT id, client_user_id, service_code, jurisdiction_code, status, assigned_concierge_user_id FROM booking_requests WHERE id = :id LIMIT 1 FOR UPDATE');
        $query->execute(['id' => $bookingId]);
        $booking = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($booking)) {
            throw new DomainException('Booking was not found.');
        }
        $policies = new JurisdictionPolicyService($this->pdo);
        $instant = $now === null
            ? new DateTimeImmutable('now', new DateTimeZone('UTC'))
            : new DateTimeImmutable('@' . $now);
        foreach (['BOOKING', 'PAYMENTS'] as $serviceCode) {
            if ($policies->evaluate((string) $booking['jurisdiction_code'], $serviceCode, $instant)['allowed'] !== true) {
                throw new DomainException('The booking and payment services are not approved for this exact jurisdiction.');
            }
        }
        return $booking;
    }

    /** @param array<string, scalar|null> $metadata */
    private function audit(?string $actor, ?string $bookingId, ?string $instructionId, string $event, array $metadata, string $date): void
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO payment_coordination_audit (actor_user_id, booking_id, instruction_id, event_code, metadata_json, occurred_at)
             VALUES (:actor, :booking, :instruction, :event, :metadata, :date)'
        );
        $insert->execute([
            'actor' => $actor, 'booking' => $bookingId, 'instruction' => $instructionId,
            'event' => $event, 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'date' => $date,
        ]);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
