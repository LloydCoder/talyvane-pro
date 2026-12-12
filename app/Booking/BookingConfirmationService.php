<?php

declare(strict_types=1);

namespace Talyvane\Booking;

use DateTimeImmutable;
use DomainException;
use PDO;
use Throwable;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class BookingConfirmationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthorizationService $authorization,
        private readonly BookingConfirmationEligibilityPolicy $eligibility,
        private readonly BookingStateMachine $stateMachine = new BookingStateMachine(),
    ) {
    }

    public function confirm(string $bookingId, string $conciergeUserId, int $authLevel): void
    {
        if ($bookingId === '' || $conciergeUserId === '' || $authLevel < 2) {
            throw new DomainException('An MFA-authenticated concierge and booking are required.');
        }

        $now = time();
        $this->pdo->beginTransaction();
        try {
            $bookingQuery = $this->pdo->prepare(
                'SELECT id, client_user_id, companion_profile_id, assigned_concierge_user_id, status, jurisdiction_code
                 FROM booking_requests WHERE id = :id FOR UPDATE'
            );
            $bookingQuery->execute(['id' => $bookingId]);
            $booking = $bookingQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($booking) || !is_string($booking['companion_profile_id'])) {
                throw new DomainException('Booking request is not eligible for confirmation.');
            }

            (new BookingParticipantEligibility($this->pdo))->assertNotBookingParticipant($bookingId, $conciergeUserId);

            if (!$this->authorization->allows(
                $conciergeUserId,
                'booking.manage',
                ['owner_id' => (string) $booking['client_user_id']],
                $authLevel
            )) {
                throw new DomainException('Concierge is not authorized to confirm this booking.');
            }
            if (!is_string($booking['assigned_concierge_user_id'])
                || !hash_equals($conciergeUserId, $booking['assigned_concierge_user_id'])) {
                throw new DomainException('Only the assigned concierge may confirm this booking.');
            }
            if ($booking['status'] === 'CONFIRMED') {
                $this->pdo->commit();
                return;
            }
            if ($booking['status'] !== 'ACCEPTED') {
                throw new DomainException('Only an accepted booking can be confirmed.');
            }

            $profileQuery = $this->pdo->prepare(
                'SELECT p.owner_user_id, p.lifecycle_state, p.country_code, p.publication_consent_at,
                        p.publication_consent_revoked_at, p.jurisdiction_status, p.current_revision_id,
                        r.content_hash, r.snapshot_json, r.moderation_status
                 FROM companion_profiles p
                 INNER JOIN companion_profile_revisions r ON r.id = p.current_revision_id
                 WHERE p.id = :profile AND p.owner_user_id IS NOT NULL
                 FOR UPDATE'
            );
            $profileQuery->execute(['profile' => $booking['companion_profile_id']]);
            $profile = $profileQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($profile)) {
                throw new DomainException('Companion profile is not eligible for confirmation.');
            }

            $companionUserId = (string) $profile['owner_user_id'];
            $clientUserId = (string) $booking['client_user_id'];
            $clientActive = $this->isActiveVerifiedAccount($clientUserId);
            $companionActive = $this->isActiveVerifiedAccount($companionUserId);
            $clientAge = $this->hasCurrentVerification($clientUserId, 'AGE');
            $companionAge = $this->hasCurrentVerification($companionUserId, 'AGE');
            $clientIdentity = $this->hasCurrentVerification($clientUserId, 'IDENTITY');
            $companionIdentity = $this->hasCurrentVerification($companionUserId, 'IDENTITY');

            $revisionHashValid = is_string($profile['content_hash'])
                && is_string($profile['snapshot_json'])
                && hash_equals((string) $profile['content_hash'], hash('sha256', (string) $profile['snapshot_json']));
            $profilePublished = $profile['lifecycle_state'] === 'PUBLISHED'
                && $profile['moderation_status'] === 'APPROVED'
                && $revisionHashValid;
            $profileConsentCurrent = $profile['publication_consent_at'] !== null
                && $profile['publication_consent_revoked_at'] === null;
            $jurisdictionPolicies = new JurisdictionPolicyService($this->pdo);
            $profilePublicationDecision = $jurisdictionPolicies->evaluate(
                (string) $profile['country_code'],
                'PROFILE_PUBLICATION',
                new DateTimeImmutable('@' . $now)
            );
            $bookingDecision = $jurisdictionPolicies->evaluate(
                (string) $booking['jurisdiction_code'],
                'BOOKING',
                new DateTimeImmutable('@' . $now)
            );
            $ageAssuranceDecision = $jurisdictionPolicies->evaluate(
                (string) $booking['jurisdiction_code'],
                'AGE_ASSURANCE',
                new DateTimeImmutable('@' . $now)
            );
            $profileJurisdictionApproved = $profile['jurisdiction_status'] === 'APPROVED'
                && hash_equals((string) $profile['country_code'], (string) $booking['jurisdiction_code'])
                && $profilePublicationDecision['allowed'] === true
                && $bookingDecision['allowed'] === true
                && $ageAssuranceDecision['allowed'] === true;

            $mediaRightsQuery = $this->pdo->prepare(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN a.scan_status = 'CLEAN'
                            AND a.moderation_status = 'APPROVED'
                            AND pm.approved_at IS NOT NULL
                            AND mr.subject_user_id = :owner
                            AND a.uploader_user_id = mr.subject_user_id
                            AND mr.purpose = 'PROFILE_PUBLICATION'
                            AND a.retention_status = 'ACTIVE'
                            AND mr.revoked_at IS NULL
                            AND (mr.expires_at IS NULL OR mr.expires_at > :now)
                            AND JSON_CONTAINS(mr.channels_json, JSON_QUOTE('PUBLIC_PROFILE'))
                            AND EXISTS (
                                SELECT 1 FROM media_renditions rd
                                WHERE rd.asset_id = a.id AND rd.revoked_at IS NULL
                                  AND rd.rendition_type = 'PUBLIC'
                            )
                            THEN 1 ELSE 0 END) AS eligible
                 FROM companion_profile_media pm
                 INNER JOIN media_assets a ON a.id = pm.asset_id
                 INNER JOIN media_rights_grants mr ON mr.id = pm.rights_grant_id
                 WHERE pm.profile_id = :profile AND pm.revision_id = :revision"
            );
            $mediaRightsQuery->execute([
                'owner' => $companionUserId,
                'now' => gmdate('Y-m-d H:i:s'),
                'profile' => $booking['companion_profile_id'],
                'revision' => $profile['current_revision_id'],
            ]);
            $mediaRightsState = $mediaRightsQuery->fetch(PDO::FETCH_ASSOC);
            $profileMediaRightsCurrent = is_array($mediaRightsState)
                && (int) $mediaRightsState['total'] > 0
                && (int) $mediaRightsState['total'] === (int) $mediaRightsState['eligible'];

            $acceptance = $this->pdo->prepare(
                "SELECT actor_user_id FROM booking_events
                 WHERE booking_id = :booking AND to_state = 'ACCEPTED'
                   AND actor_role = 'COMPANION'
                 ORDER BY sequence_number DESC LIMIT 1"
            );
            $acceptance->execute(['booking' => $bookingId]);
            $acceptanceActor = $acceptance->fetchColumn();
            $companionAccepted = is_string($acceptanceActor)
                && hash_equals($companionUserId, $acceptanceActor);

            $policyVersion = $this->eligibility->requiredPolicyVersion();
            $clientAcknowledged = $this->hasPolicyAcknowledgement($bookingId, $clientUserId, $policyVersion);
            $companionAcknowledged = $this->hasPolicyAcknowledgement($bookingId, $companionUserId, $policyVersion);

            $holdQuery = $this->pdo->prepare(
                "SELECT h.id, h.status, h.expires_at, h.starts_at_utc, h.ends_at_utc,
                        w.status AS window_status, w.companion_profile_id,
                        w.starts_at_utc AS window_start, w.ends_at_utc AS window_end
                 FROM booking_availability_holds h
                 INNER JOIN booking_availability_windows w ON w.id = h.availability_window_id
                 WHERE h.booking_id = :booking AND h.status = 'HELD'
                   AND h.expires_at > UTC_TIMESTAMP()
                   AND h.ends_at_utc > UTC_TIMESTAMP()
                   AND w.status = 'OPEN'
                   AND w.companion_profile_id = :profile
                   AND h.starts_at_utc >= w.starts_at_utc
                   AND h.ends_at_utc <= w.ends_at_utc
                 ORDER BY h.created_at DESC LIMIT 1 FOR UPDATE"
            );
            $holdQuery->execute(['booking' => $bookingId, 'profile' => $booking['companion_profile_id']]);
            $hold = $holdQuery->fetch(PDO::FETCH_ASSOC);
            $holdActive = is_array($hold)
                && $hold['status'] === 'HELD'
                && $hold['window_status'] === 'OPEN';

            $safeguardingReviewer = $this->currentSafeguardingReviewer($bookingId);
            $safeguardingClear = is_string($safeguardingReviewer)
                && !hash_equals($conciergeUserId, $safeguardingReviewer)
                && $this->authorization->allows(
                    $safeguardingReviewer,
                    'safety.case.manage',
                    ['booking_id' => $bookingId],
                    2
                );

            $facts = [
                'booking_status' => $booking['status'],
                'hold_status' => is_array($hold) ? $hold['status'] : null,
                'jurisdiction_code' => $booking['jurisdiction_code'],
                'policy_version' => $policyVersion,
                'client_user_id' => $clientUserId,
                'companion_user_id' => $companionUserId,
                'client_active' => $clientActive,
                'companion_active' => $companionActive,
                'client_age_verified' => $clientAge,
                'companion_age_verified' => $companionAge,
                'client_identity_verified' => $clientIdentity,
                'companion_identity_verified' => $companionIdentity,
                'profile_published' => $profilePublished,
                'profile_consent_current' => $profileConsentCurrent,
                'profile_jurisdiction_approved' => $profileJurisdictionApproved,
                'profile_media_rights_current' => $profileMediaRightsCurrent,
                'companion_acceptance_recorded' => $companionAccepted,
                'client_acknowledgement_recorded' => $clientAcknowledged,
                'companion_acknowledgement_recorded' => $companionAcknowledged,
                'availability_hold_active' => $holdActive,
                'safeguarding_clear' => $safeguardingClear,
            ];
            $this->eligibility->assertEligible($facts);
            $this->stateMachine->transition('ACCEPTED', 'CONFIRMED', 'CONCIERGE', [
                'client_age_verified' => $clientAge,
                'companion_age_verified' => $companionAge,
                'client_identity_verified' => $clientIdentity,
                'companion_identity_verified' => $companionIdentity,
                'jurisdiction_approved' => true,
                'profile_eligible' => $profilePublished && $profileConsentCurrent
                    && $profileJurisdictionApproved && $profileMediaRightsCurrent,
                'companion_acceptance_recorded' => $companionAccepted,
                'client_acknowledgement_recorded' => $clientAcknowledged,
                'availability_reserved' => $holdActive,
                'safeguarding_clear' => $safeguardingClear,
                'policy_acknowledged' => $clientAcknowledged && $companionAcknowledged,
            ]);

            if (!is_array($hold)) {
                throw new DomainException('A live availability hold is required.');
            }

            $now = gmdate('Y-m-d H:i:s');
            $holdUpdate = $this->pdo->prepare(
                "UPDATE booking_availability_holds
                 SET status = 'CONFIRMED'
                 WHERE id = :id AND status = 'HELD' AND expires_at > UTC_TIMESTAMP()"
            );
            $holdUpdate->execute(['id' => $hold['id']]);
            if ($holdUpdate->rowCount() !== 1) {
                throw new DomainException('Availability hold expired or changed during confirmation.');
            }

            $bookingUpdate = $this->pdo->prepare(
                "UPDATE booking_requests
                 SET status = 'CONFIRMED', confirmed_at = :confirmed, updated_at = :updated
                 WHERE id = :id AND status = 'ACCEPTED'"
            );
            $bookingUpdate->execute(['confirmed' => $now, 'updated' => $now, 'id' => $bookingId]);
            if ($bookingUpdate->rowCount() !== 1) {
                throw new DomainException('Booking state changed during confirmation.');
            }

            $sequenceQuery = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sequence_number), 0) + 1
                 FROM booking_events WHERE booking_id = :booking'
            );
            $sequenceQuery->execute(['booking' => $bookingId]);
            $sequence = (int) $sequenceQuery->fetchColumn();
            $event = $this->pdo->prepare(
                'INSERT INTO booking_events
                 (booking_id, sequence_number, from_state, to_state, actor_user_id, actor_role,
                  context_json, occurred_at)
                 VALUES (:booking, :sequence, :from_state, :to_state, :actor, :role, :context, :occurred)'
            );
            $event->execute([
                'booking' => $bookingId,
                'sequence' => $sequence,
                'from_state' => 'ACCEPTED',
                'to_state' => 'CONFIRMED',
                'actor' => $conciergeUserId,
                'role' => 'CONCIERGE',
                'context' => json_encode([
                    'availability_hold_id' => $hold['id'],
                    'policy_version' => $policyVersion,
                ], JSON_THROW_ON_ERROR),
                'occurred' => $now,
            ]);

            $this->enqueueMinimalNotification($bookingId, $sequence, $clientUserId, $now);
            if (!hash_equals($clientUserId, $companionUserId)) {
                $this->enqueueMinimalNotification($bookingId, $sequence, $companionUserId, $now);
            }
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function isActiveVerifiedAccount(string $userId): bool
    {
        $query = $this->pdo->prepare(
            "SELECT 1 FROM users
             WHERE id = :id AND status = 'ACTIVE' AND email_verified_at IS NOT NULL
             LIMIT 1 FOR UPDATE"
        );
        $query->execute(['id' => $userId]);
        return $query->fetchColumn() !== false;
    }

    private function hasCurrentVerification(string $userId, string $type): bool
    {
        $query = $this->pdo->prepare(
            'SELECT status, expires_at FROM verification_cases
             WHERE user_id = :user AND verification_type = :type
             ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE'
        );
        $query->execute(['user' => $userId, 'type' => $type]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row)
            && $row['status'] === 'PASSED'
            && is_string($row['expires_at'])
            && strtotime($row['expires_at'] . ' UTC') > time();
    }

    private function hasPolicyAcknowledgement(string $bookingId, string $userId, string $version): bool
    {
        $query = $this->pdo->prepare(
            "SELECT 1 FROM booking_policy_acknowledgements
             WHERE booking_id = :booking AND user_id = :user
               AND policy_key = 'BOOKING_CONFIRMATION'
               AND policy_version = :version AND revoked_at IS NULL
             LIMIT 1 FOR UPDATE"
        );
        $query->execute(['booking' => $bookingId, 'user' => $userId, 'version' => $version]);
        return $query->fetchColumn() !== false;
    }

    private function currentSafeguardingReviewer(string $bookingId): ?string
    {
        $query = $this->pdo->prepare(
            "SELECT reviewer_user_id, outcome FROM booking_safeguarding_reviews
             WHERE booking_id = :booking AND superseded_at IS NULL
             ORDER BY reviewed_at DESC LIMIT 1 FOR UPDATE"
        );
        $query->execute(['booking' => $bookingId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        return is_array($row) && $row['outcome'] === 'CLEARED'
            ? (string) $row['reviewer_user_id']
            : null;
    }

    private function enqueueMinimalNotification(string $bookingId, int $sequence, string $recipientUserId, string $now): void
    {
        $insert = $this->pdo->prepare(
            "INSERT INTO booking_notification_outbox
             (booking_id, event_sequence, recipient_user_id, channel, template_key, payload_json,
              status, attempts, available_at, created_at)
             VALUES (:booking, :sequence, :recipient, 'EMAIL', 'booking.status_updated', JSON_OBJECT(),
                     'PENDING', 0, :available, :created)"
        );
        $insert->execute([
            'booking' => $bookingId,
            'sequence' => $sequence,
            'recipient' => $recipientUserId,
            'available' => $now,
            'created' => $now,
        ]);
    }
}
