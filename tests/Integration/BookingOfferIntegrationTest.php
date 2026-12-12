<?php

declare(strict_types=1);

use Talyvane\Booking\BookingOfferService;
use Talyvane\Booking\BookingParticipantEligibility;
use Talyvane\Booking\AvailabilityReservationService;
use Talyvane\Booking\BookingAvailabilityWindowService;
use Talyvane\Booking\BookingConfirmationService;
use Talyvane\Booking\BookingCompletionService;
use Talyvane\Booking\BookingConfirmationEligibilityPolicy;
use Talyvane\Booking\BookingPolicyAcknowledgementService;
use Talyvane\Booking\BookingPortalQueryService;
use Talyvane\Booking\BookingActivityConsentPolicy;
use Talyvane\Booking\BookingActivityConsentService;
use Talyvane\Booking\BookingIntakeService;
use Talyvane\Booking\PrivatePayloadCipher;
use Talyvane\Booking\BookingNotificationOutboxDispatcher;
use Talyvane\Booking\BookingPayloadRotationService;
use Talyvane\Identity\MailTransport;
use Talyvane\Booking\BookingConciergeOperationsService;
use Talyvane\Booking\BookingSafeguardingReviewService;
use Talyvane\Booking\BookingPrivacyHoldService;
use Talyvane\Booking\BookingPrivacyRetentionService;
use Talyvane\Booking\BookingRepository;
use Talyvane\Core\Database\MigrationRunner;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

if (getenv('DB_HOST') === false) {
    return [];
}

return [
    'private offers are concierge-created companion-responded and expire atomically' => static function (): void {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        (new MigrationRunner($pdo, dirname(__DIR__, 2) . '/database/migrations'))->migrate();
        $sessions = new SessionService($pdo);
        $authorization = new AuthorizationService($pdo);
        $repository = new BookingRepository($pdo, $authorization);
        $offers = new BookingOfferService($pdo, $authorization, approvedJurisdictions: ['NG']);
        $operations = new BookingConciergeOperationsService($pdo, $authorization, approvedJurisdictions: ['NG']);
        $availability = new AvailabilityReservationService($pdo, $authorization);
        $availabilityWindows = new BookingAvailabilityWindowService($pdo, $sessions, ['NG']);
        $completion = new BookingCompletionService($pdo, $authorization);
        $activityConsent = new BookingActivityConsentService($pdo, new BookingActivityConsentPolicy(['COMPANIONSHIP']), ['NG']);
        $payloadKeyV1 = random_bytes(32);
        $payloadKeyV2 = random_bytes(32);
        $fingerprintKey = random_bytes(32);
        $cipher = new PrivatePayloadCipher(['v1' => $payloadKeyV1], 'v1', $fingerprintKey);
        $rotationCipher = new PrivatePayloadCipher(
            ['v1' => $payloadKeyV1, 'v2' => $payloadKeyV2],
            'v2',
            $fingerprintKey
        );
        $intake = new BookingIntakeService($pdo, $sessions, $repository, $cipher);
        $portals = new BookingPortalQueryService($pdo, $authorization, $rotationCipher);
        $payloadRotation = new BookingPayloadRotationService($pdo, $rotationCipher, 'v2');

        $makeUser = static function (string $prefix, ?string $role = null) use ($pdo): string {
            $id = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
            $email = $prefix . '-' . bin2hex(random_bytes(5)) . '@example.test';
            $insert = $pdo->prepare(
                "INSERT INTO users (id, email, email_normalized, password_hash, status, email_verified_at, created_at, updated_at)
                 VALUES (:id, :email, :normalized, :hash, 'ACTIVE', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            $insert->execute(['id' => $id, 'email' => $email, 'normalized' => strtolower($email), 'hash' => str_repeat('x', 60)]);
            if ($role !== null) {
                $grant = $pdo->prepare(
                    'INSERT INTO user_roles (user_id, role_id, scope_type, scope_id)
                     SELECT :user, id, :scope, NULL FROM roles WHERE role_slug = :role'
                );
                $grant->execute(['user' => $id, 'scope' => 'global', 'role' => $role]);
            }
            return $id;
        };

        $clientId = $makeUser('offer-client', 'client');
        $clientSession = $sessions->create($clientId);
        $companionId = $makeUser('offer-companion', 'companion');
        $companionSession = $sessions->create($companionId);
        $conciergeId = $makeUser('offer-concierge', 'concierge_operator');
        $secondConciergeId = $makeUser('offer-concierge-two', 'concierge_operator');
        $safetyReviewerId = $makeUser('offer-safety-reviewer', 'safety_reviewer');
        $secondSafetyReviewerId = $makeUser('offer-safety-reviewer-two', 'safety_reviewer');
        $jurisdictionDate = gmdate('Y-m-d H:i:s');
        $jurisdictionExpiry = gmdate('Y-m-d H:i:s', time() + 86400);
        $pdo->prepare(
            "INSERT INTO reference_countries
             (country_code,alpha3_code,numeric_code,active_reference,dataset_version,source_reference,source_checksum,licence_notice,imported_at)
             VALUES ('NG','NGA','566',1,'test-fixture','https://example.test/countries',:checksum,'Synthetic fixture only',:imported)"
        )->execute(['checksum' => str_repeat('a', 64), 'imported' => $jurisdictionDate]);
        $insertJurisdictionPolicy = $pdo->prepare(
            "INSERT INTO jurisdiction_service_policies
             (id,jurisdiction_code,jurisdiction_level,service_code,policy_version,status,effective_from,
              legal_evidence_reference,evidence_expires_at,created_by,approved_by,approval_reason,
              created_at,submitted_at,approved_at)
             VALUES (:id,'NG','COUNTRY',:service,1,'APPROVED',:effective,
                     'controlled://phase8/booking-test',:expires,:creator,:approver,
                     'Integration fixture',:created,:submitted,:approved)"
        );
        $ageAssurancePolicyId = null;
        foreach (['BOOKING', 'PROFILE_PUBLICATION', 'AGE_ASSURANCE'] as $serviceCode) {
            $policyId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
            if ($serviceCode === 'AGE_ASSURANCE') {
                $ageAssurancePolicyId = $policyId;
            }
            $insertJurisdictionPolicy->execute([
                'id' => $policyId,
                'service' => $serviceCode, 'effective' => gmdate('Y-m-d H:i:s', time() - 60),
                'expires' => $jurisdictionExpiry, 'creator' => $safetyReviewerId,
                'approver' => $secondSafetyReviewerId, 'created' => $jurisdictionDate,
                'submitted' => $jurisdictionDate, 'approved' => $jurisdictionDate,
            ]);
        }

        $pdo->prepare(
            "INSERT INTO reference_countries
             (country_code,alpha3_code,numeric_code,active_reference,dataset_version,source_reference,source_checksum,licence_notice,imported_at)
             VALUES ('US','USA','840',1,'test-fixture','https://example.test/countries',:checksum,:licence,:imported)"
        )->execute(['checksum' => str_repeat('b', 64), 'licence' => 'Synthetic fixture only', 'imported' => $jurisdictionDate]);
        $missingBookingPolicyRejected = false;
        try {
            $intake->createDraft($clientSession->sessionToken, 'DINNER', 'US', 'America/New_York', 'NO_POLICY_' . bin2hex(random_bytes(4)), null);
        } catch (DomainException) {
            $missingBookingPolicyRejected = true;
        }
        if (!$missingBookingPolicyRejected) {
            throw new RuntimeException('Booking intake must fail closed when the exact jurisdiction has no current BOOKING approval.');
        }
        $privacyAdminId = $makeUser('offer-privacy-admin', 'security_administrator');
        $privacyClientId = $makeUser('offer-privacy-client', 'client');
        $privacyClientSession = $sessions->create($privacyClientId);
        $privacyHolds = new BookingPrivacyHoldService($pdo, $sessions, $authorization);
        $privacyRetention = new BookingPrivacyRetentionService($pdo, 1);
        $safeguarding = new BookingSafeguardingReviewService($pdo, $sessions, $authorization);
        $makeMfaSession = static function (string $userId) use ($pdo, $sessions): string {
            $challengeId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
            $now = time();
            $pdo->prepare(
                'INSERT INTO auth_challenges
                 (id, user_id, challenge_hash, attempts, expires_at, consumed_at, verified_at, created_at)
                 VALUES (:id, :user, :hash, 0, :expires, :consumed, :verified, :created)'
            )->execute([
                'id' => $challengeId,
                'user' => $userId,
                'hash' => hash('sha256', random_bytes(32)),
                'expires' => gmdate('Y-m-d H:i:s', $now + 300),
                'consumed' => gmdate('Y-m-d H:i:s', $now),
                'verified' => gmdate('Y-m-d H:i:s', $now),
                'created' => gmdate('Y-m-d H:i:s', $now),
            ]);
            return $sessions->createFromMfaChallenge($userId, $challengeId, $now)->sessionToken;
        };
        $safetySessionToken = $makeMfaSession($safetyReviewerId);
        $secondSafetySessionToken = $makeMfaSession($secondSafetyReviewerId);

        $verifyParticipant = static function (string $userId) use ($pdo): void {
            $insert = $pdo->prepare(
                "INSERT INTO verification_cases
                 (id, user_id, verification_type, status, provider, assurance_level, expires_at, created_at, updated_at)
                 VALUES (:id, :user, :type, 'PASSED', 'integration-test', 'HIGH',
                         DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );
            foreach (['AGE', 'IDENTITY'] as $type) {
                $id = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
                $insert->execute(['id' => $id, 'user' => $userId, 'type' => $type]);
            }
        };
        $verifyParticipant($clientId);
        $verifyParticipant($companionId);
        $eligibility = new BookingParticipantEligibility($pdo);
        if (!is_string($ageAssurancePolicyId)) {
            throw new RuntimeException('Age-assurance policy fixture was not created.');
        }
        $pdo->prepare("UPDATE jurisdiction_service_policies SET status='SUSPENDED' WHERE id=:id")
            ->execute(['id' => $ageAssurancePolicyId]);
        $ageAssuranceDenied = false;
        try {
            $eligibility->assertVerifiedAdult($clientId, 'NG');
        } catch (DomainException) {
            $ageAssuranceDenied = true;
        }
        if (!$ageAssuranceDenied) {
            throw new RuntimeException('Valid identity evidence must not bypass a suspended exact-jurisdiction AGE_ASSURANCE policy.');
        }
        $pdo->prepare("UPDATE jurisdiction_service_policies SET status='APPROVED' WHERE id=:id")
            ->execute(['id' => $ageAssurancePolicyId]);
        $eligibility->assertVerifiedAdult($clientId, 'NG');
        $profileId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $profile = $pdo->prepare(
            "INSERT INTO companion_profiles
             (id, owner_user_id, slug, lifecycle_state, display_name, biography, country_code,
              publication_consent_at, jurisdiction_status, created_at, updated_at, published_at)
             VALUES (:id, :owner, :slug, 'PUBLISHED', 'Test Companion', '', 'NG',
                     UTC_TIMESTAMP(), 'APPROVED', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        );
        $profile->execute(['id' => $profileId, 'owner' => $companionId, 'slug' => 'offer-' . bin2hex(random_bytes(5))]);
        $revisionId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $snapshotJson = json_encode(['display_name' => 'Test Companion', 'country_code' => 'NG'], JSON_THROW_ON_ERROR);
        $pdo->prepare(
            "INSERT INTO companion_profile_revisions
             (id, profile_id, revision_number, snapshot_json, content_hash, submitted_by, submitted_at, moderation_status)
             VALUES (:id, :profile, 1, :snapshot, :hash, :submitter, UTC_TIMESTAMP(), 'APPROVED')"
        )->execute([
            'id' => $revisionId,
            'profile' => $profileId,
            'snapshot' => $snapshotJson,
            'hash' => hash('sha256', $snapshotJson),
            'submitter' => $companionId,
        ]);
        $pdo->prepare('UPDATE companion_profiles SET current_revision_id = :revision WHERE id = :profile')
            ->execute(['revision' => $revisionId, 'profile' => $profileId]);
        $assetId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $assetHash = hash('sha256', 'booking-test-image');
        $pdo->prepare(
            "INSERT INTO media_assets
             (id, uploader_user_id, storage_key, content_sha256, detected_mime, byte_size, width, height,
              scan_status, moderation_status, retention_status, created_at, scanned_at)
             VALUES (:id, :uploader, :storage, :hash, 'image/jpeg', 2048, 1200, 1600,
                     'CLEAN', 'APPROVED', 'ACTIVE', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        )->execute([
            'id' => $assetId,
            'uploader' => $companionId,
            'storage' => 'integration/' . bin2hex(random_bytes(12)) . '.jpg',
            'hash' => $assetHash,
        ]);
        $rightsGrantId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $pdo->prepare(
            "INSERT INTO media_rights_grants
             (id, asset_id, subject_user_id, granted_by, purpose, channels_json, granted_at)
             VALUES (:id, :asset, :subject, :grantor, 'PROFILE_PUBLICATION', JSON_ARRAY('PUBLIC_PROFILE'), UTC_TIMESTAMP())"
        )->execute([
            'id' => $rightsGrantId,
            'asset' => $assetId,
            'subject' => $companionId,
            'grantor' => $companionId,
        ]);
        $pdo->prepare(
            "INSERT INTO media_renditions
             (id, asset_id, rendition_key, rendition_type, detected_mime, content_sha256,
              byte_size, width, height, created_at)
             VALUES (:id, :asset, :key, 'PUBLIC', 'image/jpeg', :hash, 2048, 1200, 1600, UTC_TIMESTAMP())"
        )->execute([
            'id' => sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6))),
            'asset' => $assetId,
            'key' => 'integration/rendition-' . bin2hex(random_bytes(12)) . '.jpg',
            'hash' => $assetHash,
        ]);
        $pdo->prepare(
            "INSERT INTO companion_profile_media
             (id, profile_id, revision_id, asset_id, rights_grant_id, alt_text, approved_at, created_at)
             VALUES (:id, :profile, :revision, :asset, :rights, 'Test profile image', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        )->execute([
            'id' => sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6))),
            'profile' => $profileId,
            'revision' => $revisionId,
            'asset' => $assetId,
            'rights' => $rightsGrantId,
        ]);

        $queueBookingId = $repository->createDraft($clientId, 'DINNER', 'NG', 'Africa/Lagos', 'QUEUE_' . bin2hex(random_bytes(4)));
        $repository->transition($queueBookingId, $clientId, 'CLIENT', 'SUBMITTED');
        $queue = $operations->queue($conciergeId, 2);
        $queueRow = array_values(array_filter($queue, static fn (array $row): bool => $row['booking_id'] === $queueBookingId))[0] ?? null;
        if (!is_array($queueRow) || array_key_exists('client_user_id', $queueRow) || array_key_exists('private_payload_ciphertext', $queueRow)) {
            throw new RuntimeException('Concierge queue must show assigned work metadata without client identifiers or private payload.');
        }
        $operations->assign($queueBookingId, $conciergeId, 2, $secondConciergeId);
        $firstQueue = $operations->queue($conciergeId, 2);
        $secondQueue = $operations->queue($secondConciergeId, 2);
        if (in_array($queueBookingId, array_column($firstQueue, 'booking_id'), true)
            || !in_array($queueBookingId, array_column($secondQueue, 'booking_id'), true)) {
            throw new RuntimeException('Concierge assignment must transfer queue visibility to the assigned operator.');
        }
        $operations->triage($queueBookingId, $secondConciergeId, 2);
        $operations->requestInformation($queueBookingId, $secondConciergeId, 2, 'CLARIFY_TIME');
        $assignmentTakeoverRejected = false;
        try {
            $operations->assign($queueBookingId, $conciergeId, 2, $conciergeId);
        } catch (DomainException) {
            $assignmentTakeoverRejected = true;
        }
        if (!$assignmentTakeoverRejected) {
            throw new RuntimeException('An unrelated concierge must not take over an assigned booking.');
        }
        $queueStatus = $pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
        $queueStatus->execute(['id' => $queueBookingId]);
        if ($queueStatus->fetchColumn() !== 'NEEDS_INFORMATION') {
            throw new RuntimeException('Assigned concierge clarification must move the request into NEEDS_INFORMATION.');
        }

        $clarification = '{"special_requirements":"Quiet","clarification_response":"Time is flexible"}';
        $clarificationRetry = '{"clarification_response":"Time is flexible","special_requirements":"Quiet"}';
        $intake->appendClarification($clientSession->sessionToken, $queueBookingId, 'INFO_001', $clarification);
        $intake->appendClarification($clientSession->sessionToken, $queueBookingId, 'INFO_001', $clarificationRetry);
        $clarificationConflict = false;
        try {
            $intake->appendClarification(
                $clientSession->sessionToken,
                $queueBookingId,
                'INFO_001',
                '{"clarification_response":"Different answer"}'
            );
        } catch (DomainException) {
            $clarificationConflict = true;
        }
        if (!$clarificationConflict) {
            throw new RuntimeException('Clarification idempotency must reject reuse with changed content.');
        }
        $storedPrivate = $pdo->prepare(
            'SELECT private_payload_ciphertext, private_payload_key_version, status
             FROM booking_requests WHERE id = :id'
        );
        $storedPrivate->execute(['id' => $queueBookingId]);
        $storedRow = $storedPrivate->fetch(PDO::FETCH_ASSOC);
        if (!is_array($storedRow) || $storedRow['status'] !== 'TRIAGED'
            || str_contains((string) $storedRow['private_payload_ciphertext'], 'Time is flexible')
            || json_decode($cipher->decrypt(
                (string) $storedRow['private_payload_ciphertext'],
                (string) $storedRow['private_payload_key_version'],
                $queueBookingId
            ), true, 8, JSON_THROW_ON_ERROR)['clarification_response'] !== 'Time is flexible') {
            throw new RuntimeException('Clarification must be encrypted at rest, idempotent and return the request to TRIAGED.');
        }
        if ($payloadRotation->rotateDue(20) < 1) {
            throw new RuntimeException('Payload key rotation must re-encrypt older ciphertext with the active key version.');
        }
        $rotatedPayload = $pdo->prepare(
            'SELECT private_payload_ciphertext, private_payload_key_version
             FROM booking_requests WHERE id = :id'
        );
        $rotatedPayload->execute(['id' => $queueBookingId]);
        $rotatedRow = $rotatedPayload->fetch(PDO::FETCH_ASSOC);
        if (!is_array($rotatedRow) || $rotatedRow['private_payload_key_version'] !== 'v2'
            || json_decode($rotationCipher->decrypt(
                (string) $rotatedRow['private_payload_ciphertext'],
                (string) $rotatedRow['private_payload_key_version'],
                $queueBookingId
            ), true, 8, JSON_THROW_ON_ERROR)['clarification_response'] !== 'Time is flexible') {
            throw new RuntimeException('Rotated ciphertext must remain decryptable and preserve the original private payload.');
        }

        $clientDetail = $portals->clientDetail($clientId, $queueBookingId);
        $conciergeDetail = $portals->conciergeDetail($secondConciergeId, 2, $queueBookingId);
        $unassignedConciergeReadRejected = false;
        try {
            $portals->conciergeDetail($conciergeId, 2, $queueBookingId);
        } catch (DomainException) {
            $unassignedConciergeReadRejected = true;
        }
        if (!$unassignedConciergeReadRejected) {
            throw new RuntimeException('An unrelated concierge must not read another operator assigned private booking.');
        }
        $unassignedBookingId = $repository->createDraft(
            $clientId, 'DINNER', 'NG', 'Africa/Lagos', 'UNASSIGNED_' . bin2hex(random_bytes(4))
        );
        $repository->transition($unassignedBookingId, $clientId, 'CLIENT', 'SUBMITTED');
        $unassignedPrivateReadRejected = false;
        try {
            $portals->conciergeDetail($conciergeId, 2, $unassignedBookingId);
        } catch (DomainException) {
            $unassignedPrivateReadRejected = true;
        }
        if (!$unassignedPrivateReadRejected) {
            throw new RuntimeException('An unassigned booking must not disclose private details to a concierge before assignment.');
        }
        $clientList = $portals->clientBookings($clientId);
        if (($clientDetail['private_details']['clarification_response'] ?? null) !== 'Time is flexible'
            || ($conciergeDetail['private_details']['special_requirements'] ?? null) !== 'Quiet'
            || !in_array($queueBookingId, array_column($clientList, 'id'), true)) {
            throw new RuntimeException('Client and assigned concierge portals must expose only their authorized booking details.');
        }
        $unauthorizedClientRead = false;
        try {
            $portals->clientDetail($companionId, $queueBookingId);
        } catch (DomainException) {
            $unauthorizedClientRead = true;
        }
        if (!$unauthorizedClientRead) {
            throw new RuntimeException('A companion must not read another client booking detail.');
        }

        $runOffer = static function (string $idempotency) use ($repository, $clientId, $conciergeId, $companionId, $profileId, $offers, $operations, $pdo): array {
            $bookingId = $repository->createDraft($clientId, 'DINNER', 'NG', 'Africa/Lagos', $idempotency);
            $repository->transition($bookingId, $clientId, 'CLIENT', 'SUBMITTED');
            $participantEligibility = new BookingParticipantEligibility($pdo);
            try {
                $participantEligibility->assertNotBookingParticipant($bookingId, $clientId);
                throw new RuntimeException('A client must not act as concierge for their own booking.');
            } catch (DomainException $exception) {
                if (!str_contains($exception->getMessage(), 'participants')) {
                    throw $exception;
                }
            }
            $participantEligibility->assertNotBookingParticipant($bookingId, $conciergeId);
            $operations->triage($bookingId, $conciergeId, 2);
            $expires = gmdate('Y-m-d H:i:s', time() + 3600);
            $offerId = $offers->createOffer($bookingId, $conciergeId, 2, $profileId, $expires);
            try {
                $participantEligibility->assertNotBookingParticipant($bookingId, $companionId);
                throw new RuntimeException('A companion must not act as concierge for their own booking.');
            } catch (DomainException $exception) {
                if (!str_contains($exception->getMessage(), 'participants')) {
                    throw $exception;
                }
            }
            $status = $pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
            $status->execute(['id' => $bookingId]);
            if ($status->fetchColumn() !== 'OFFERED') {
                throw new RuntimeException('Creating an offer must transition the request to OFFERED.');
            }
            return [$bookingId, $offerId];
        };
        
        [$escalatedBookingId, $escalatedOfferId] = $runOffer('SAFEGUARD_ESCALATE_' . bin2hex(random_bytes(4)));
        $offers->respond($escalatedOfferId, $companionId, 'ACCEPT');
        $safeguarding->review($safetySessionToken, $escalatedBookingId, 'ESCALATE', 'COERCION_REPORT');
        $escalationQueue = $safeguarding->queue($secondSafetySessionToken);
        if (!in_array($escalatedBookingId, array_column($escalationQueue, 'booking_id'), true)) {
            throw new RuntimeException('Escalated safeguarding cases must enter the independent reviewer queue.');
        }
        $escalationNotice = $pdo->prepare(
            "SELECT COUNT(*) FROM booking_notification_outbox
             WHERE booking_id = :booking AND recipient_user_id = :reviewer
               AND template_key = 'booking.safeguarding_review_required'"
        );
        $escalationNotice->execute(['booking' => $escalatedBookingId, 'reviewer' => $secondSafetyReviewerId]);
        if ((int) $escalationNotice->fetchColumn() !== 1) {
            throw new RuntimeException('Escalation must notify an authorized independent safeguarding reviewer with generic content.');
        }
        $sameReviewerResolutionRejected = false;
        try {
            $safeguarding->review($safetySessionToken, $escalatedBookingId, 'CLEARED', 'REVIEWED_AGAIN');
        } catch (DomainException) {
            $sameReviewerResolutionRejected = true;
        }
        if (!$sameReviewerResolutionRejected) {
            throw new RuntimeException('The reviewer who escalated a case must not clear their own escalation.');
        }
        $safeguarding->review($secondSafetySessionToken, $escalatedBookingId, 'CLEARED', 'INDEPENDENT_CLEARANCE');
        $resolvedQueue = $safeguarding->queue($secondSafetySessionToken);
        if (in_array($escalatedBookingId, array_column($resolvedQueue, 'booking_id'), true)) {
            throw new RuntimeException('A current independent clearance must remove the case from the escalation queue.');
        }

        $privacyAdminSessionToken = $makeMfaSession($privacyAdminId);
        $privacyBookingId = $intake->createDraft(
            $privacyClientSession->sessionToken,
            'PRIVACY_TEST',
            'NG',
            'Africa/Lagos',
            'PRIVACY_HOLD_' . bin2hex(random_bytes(4)),
            json_encode(['contact_name' => 'Private Test Client'], JSON_THROW_ON_ERROR)
        );
        $repository->transition(
            $privacyBookingId,
            $privacyClientId,
            'CLIENT',
            'CANCELLED',
            ['reason_code' => 'CLIENT_CANCELLED']
        );
        $unauthorizedHoldRejected = false;
        try {
            $privacyHolds->place($privacyClientSession->sessionToken, $privacyBookingId, 'LEGAL_HOLD');
        } catch (DomainException) {
            $unauthorizedHoldRejected = true;
        }
        if (!$unauthorizedHoldRejected) {
            throw new RuntimeException('A client session must not be able to place a legal privacy hold.');
        }
        $privacyHolds->place($privacyAdminSessionToken, $privacyBookingId, 'LEGAL_HOLD');
        if ($privacyRetention->purgeForUser($privacyClientId) !== 0) {
            throw new RuntimeException('Private booking payloads under an active privacy hold must not be purged.');
        }
        $privacyHolds->release($privacyAdminSessionToken, $privacyBookingId, 'LEGAL_HOLD_RELEASED');
        if ($privacyRetention->purgeForUser($privacyClientId) !== 1) {
            throw new RuntimeException('An authorized hold release must allow eligible private payload erasure.');
        }
        $privacyHoldHistory = $pdo->prepare(
            'SELECT event_type FROM booking_privacy_hold_events
             WHERE booking_id = :booking ORDER BY sequence_number'
        );
        $privacyHoldHistory->execute(['booking' => $privacyBookingId]);
        if ($privacyHoldHistory->fetchAll(PDO::FETCH_COLUMN) !== ['PLACED', 'RELEASED']) {
            throw new RuntimeException('Privacy hold placement and release must remain auditable.');
        }

        [$acceptedBookingId, $acceptedOfferId] = $runOffer('OFFER_ACCEPT_' . bin2hex(random_bytes(4)));
        $wrongActorRejected = false;
        try {
            $offers->respond($acceptedOfferId, $clientId, 'ACCEPT');
        } catch (DomainException) {
            $wrongActorRejected = true;
        }
        if (!$wrongActorRejected) {
            throw new RuntimeException('A non-owner must not respond to a companion offer.');
        }
        $pdo->prepare(
            'UPDATE companion_profiles SET publication_consent_revoked_at = UTC_TIMESTAMP() WHERE id = :id'
        )->execute(['id' => $profileId]);
        $withdrawnProfileRejected = false;
        try {
            $offers->respond($acceptedOfferId, $companionId, 'ACCEPT');
        } catch (DomainException) {
            $withdrawnProfileRejected = true;
        }
        if (!$withdrawnProfileRejected) {
            throw new RuntimeException('Companion acceptance must fail after profile publication consent is revoked.');
        }
        $pdo->prepare(
            'UPDATE companion_profiles SET publication_consent_revoked_at = NULL WHERE id = :id'
        )->execute(['id' => $profileId]);

        $expireClientAge = $pdo->prepare(
            "UPDATE verification_cases SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)
             WHERE user_id = :user AND verification_type = 'AGE'"
        );
        $expireClientAge->execute(['user' => $clientId]);
        $staleClientRejected = false;
        try {
            $offers->respond($acceptedOfferId, $companionId, 'ACCEPT');
        } catch (DomainException) {
            $staleClientRejected = true;
        }
        if (!$staleClientRejected) {
            throw new RuntimeException('Companion acceptance must revalidate the client age assurance.');
        }
        $pdo->prepare(
            "UPDATE verification_cases SET expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY)
             WHERE user_id = :user AND verification_type = 'AGE'"
        )->execute(['user' => $clientId]);
        $offers->respond($acceptedOfferId, $companionId, 'ACCEPT');
        $accepted = $pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
        $accepted->execute(['id' => $acceptedBookingId]);
        if ($accepted->fetchColumn() !== 'ACCEPTED') {
            throw new RuntimeException('Companion acceptance must transition the booking to ACCEPTED.');
        }
        $activeConciergeQueue = $operations->queue($conciergeId, 2);
        if (!in_array($acceptedBookingId, array_column($activeConciergeQueue, 'booking_id'), true)) {
            throw new RuntimeException('Accepted requests must remain visible to their assigned concierge for confirmation.');
        }
        $availabilityWindowId = $availabilityWindows->create(
            $companionSession->sessionToken,
            $profileId,
            gmdate('Y-m-d H:i:s', time() + 3600),
            gmdate('Y-m-d H:i:s', time() + 18000)
        );
        $ownerWindows = $availabilityWindows->listForOwner($companionSession->sessionToken, $profileId);
        if (!in_array($availabilityWindowId, array_column($ownerWindows, 'id'), true)) {
            throw new RuntimeException('Companion owners must be able to view their own availability windows.');
        }
        $overlapWindowRejected = false;
        try {
            $availabilityWindows->create(
                $companionSession->sessionToken,
                $profileId,
                gmdate('Y-m-d H:i:s', time() + 7200),
                gmdate('Y-m-d H:i:s', time() + 21600)
            );
        } catch (DomainException) {
            $overlapWindowRejected = true;
        }
        if (!$overlapWindowRejected) {
            throw new RuntimeException('Companion availability windows must reject overlapping intervals.');
        }
        $pdo2 = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('DB_HOST'), (int) (getenv('DB_PORT') ?: 3306), getenv('DB_NAME')),
            (string) getenv('DB_USER'),
            (string) getenv('DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
        $pdo2->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $availabilityConcurrent = new AvailabilityReservationService($pdo2, new AuthorizationService($pdo2));
        $pdo->beginTransaction();
        $pdo->prepare('SELECT id FROM companion_profiles WHERE id = :id FOR UPDATE')
            ->execute(['id' => $profileId]);
        $profileLockTimeoutObserved = false;
        try {
            $availabilityConcurrent->hold(
                $acceptedBookingId,
                $conciergeId,
                $availabilityWindowId,
                gmdate('Y-m-d H:i:s', time() + 7200),
                gmdate('Y-m-d H:i:s', time() + 10800),
                gmdate('Y-m-d H:i:s', time() + 3600),
                2
            );
        } catch (PDOException $exception) {
            $profileLockTimeoutObserved = (int) ($exception->errorInfo[1] ?? 0) === 1205;
        } finally {
            $pdo->rollBack();
        }
        if (!$profileLockTimeoutObserved) {
            throw new RuntimeException('Concurrent availability writes must serialize on the companion profile row.');
        }
        $holdId = $availability->hold(
            $acceptedBookingId,
            $conciergeId,
            $availabilityWindowId,
            gmdate('Y-m-d H:i:s', time() + 7200),
            gmdate('Y-m-d H:i:s', time() + 10800),
            gmdate('Y-m-d H:i:s', time() + 3600),
            2
        );
        $unassignedHoldRejected = false;
        try {
            $availability->hold(
                $acceptedBookingId,
                $secondConciergeId,
                $availabilityWindowId,
                gmdate('Y-m-d H:i:s', time() + 7200),
                gmdate('Y-m-d H:i:s', time() + 10800),
                gmdate('Y-m-d H:i:s', time() + 3600),
                2
            );
        } catch (DomainException) {
            $unassignedHoldRejected = true;
        }
        if (!$unassignedHoldRejected) {
            throw new RuntimeException('Only the assigned concierge may reserve companion availability.');
        }
        $expiryWindowId = $availabilityWindows->create(
            $companionSession->sessionToken,
            $profileId,
            gmdate('Y-m-d H:i:s', time() + 28800),
            gmdate('Y-m-d H:i:s', time() + 43200)
        );
        $expiryHoldId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $pdo->prepare(
            "INSERT INTO booking_availability_holds
             (id, booking_id, availability_window_id, starts_at_utc, ends_at_utc, status, expires_at, created_at)
             VALUES (:id, :booking, :window, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 9 HOUR),
                     DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 HOUR), 'HELD',
                     DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE), UTC_TIMESTAMP())"
        )->execute(['id' => $expiryHoldId, 'booking' => $acceptedBookingId, 'window' => $expiryWindowId]);

        if ($availability->expireDue(10) !== 1 || $availability->expireDue(10) !== 0) {
            throw new RuntimeException('Availability expiry must process due holds exactly once.');
        }
        $holdExpiryStatus = $pdo->prepare('SELECT status FROM booking_availability_holds WHERE id = :id');
        $holdExpiryStatus->execute(['id' => $expiryHoldId]);
        if ($holdExpiryStatus->fetchColumn() !== 'EXPIRED') {
            throw new RuntimeException('Expired availability holds must leave the active reservation set.');
        }
        $availabilityWindows->close($companionSession->sessionToken, $expiryWindowId);
        $closedWindow = $pdo->prepare('SELECT status FROM booking_availability_windows WHERE id = :id');
        $closedWindow->execute(['id' => $expiryWindowId]);
        if ($closedWindow->fetchColumn() !== 'CLOSED') {
            throw new RuntimeException('Profile owners must be able to close windows after all active holds are released.');
        }
        $confirmation = new BookingConfirmationService(
            $pdo,
            $authorization,
            new BookingConfirmationEligibilityPolicy(['NG'], 'booking-v1')
        );
        $policyAcknowledgements = new BookingPolicyAcknowledgementService($pdo, $sessions, 'booking-v1');
        if (!$policyAcknowledgements->acknowledge($clientSession->sessionToken, $acceptedBookingId)
            || !$policyAcknowledgements->acknowledge($companionSession->sessionToken, $acceptedBookingId)) {
            throw new RuntimeException('Both booking participants must acknowledge the current confirmation policy.');
        }
        $pdo->prepare(
            "INSERT INTO booking_safeguarding_reviews
             (id, booking_id, reviewer_user_id, outcome, reason_code, reviewed_at)
             VALUES (:id, :booking, :reviewer, 'CLEARED', 'TEST_CLEARANCE', UTC_TIMESTAMP())"
        )->execute([
            'id' => sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6))),
            'booking' => $acceptedBookingId,
            'reviewer' => $safetyReviewerId,
        ]);
        $mfaBypassRejected = false;
        try {
            $repository->transition(
                $acceptedBookingId,
                $conciergeId,
                'CONCIERGE',
                'CANCELLED',
                ['reason_code' => 'OPERATOR_CANCELLED'],
                1
            );
        } catch (DomainException) {
            $mfaBypassRejected = true;
        }
        if (!$mfaBypassRejected) {
            throw new RuntimeException('Repository concierge transitions must honor the caller actual MFA assurance level.');
        }
        $unassignedRepositoryActionRejected = false;
        try {
            $repository->transition(
                $acceptedBookingId,
                $secondConciergeId,
                'CONCIERGE',
                'CANCELLED',
                ['reason_code' => 'OPERATOR_CANCELLED'],
                2
            );
        } catch (DomainException) {
            $unassignedRepositoryActionRejected = true;
        }
        if (!$unassignedRepositoryActionRejected) {
            throw new RuntimeException('An unrelated concierge must not mutate another operator assigned booking.');
        }
        $unassignedConfirmRejected = false;
        try {
            $confirmation->confirm($acceptedBookingId, $secondConciergeId, 2);
        } catch (DomainException $exception) {
            $unassignedConfirmRejected = str_contains($exception->getMessage(), 'assigned concierge');
        }
        if (!$unassignedConfirmRejected) {
            throw new RuntimeException('Only the assigned concierge may confirm an accepted booking.');
        }
        $pdo->prepare(
            "UPDATE verification_cases SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)
             WHERE user_id = :user AND verification_type = 'AGE'"
        )->execute(['user' => $clientId]);
        $staleConfirmationRejected = false;
        try {
            $confirmation->confirm($acceptedBookingId, $conciergeId, 2);
        } catch (DomainException) {
            $staleConfirmationRejected = true;
        }
        if (!$staleConfirmationRejected) {
            throw new RuntimeException('Booking confirmation must reject expired client age assurance.');
        }
        $pdo->prepare(
            "UPDATE verification_cases SET expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY)
             WHERE user_id = :user AND verification_type = 'AGE'"
        )->execute(['user' => $clientId]);
        $confirmation->confirm($acceptedBookingId, $conciergeId, 2);
        $confirmation->confirm($acceptedBookingId, $conciergeId, 2);
        $confirmedStatus = $pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
        $confirmedStatus->execute(['id' => $acceptedBookingId]);
        $confirmedHoldStatus = $pdo->prepare('SELECT status FROM booking_availability_holds WHERE id = :id');
        $confirmedHoldStatus->execute(['id' => $holdId]);
        $confirmationEventCount = $pdo->prepare(
            "SELECT COUNT(*) FROM booking_events WHERE booking_id = :booking AND to_state = 'CONFIRMED'"
        );
        $confirmationEventCount->execute(['booking' => $acceptedBookingId]);
        if ($confirmedStatus->fetchColumn() !== 'CONFIRMED'
            || $confirmedHoldStatus->fetchColumn() !== 'CONFIRMED'
            || (int) $confirmationEventCount->fetchColumn() !== 1) {
            throw new RuntimeException('Confirmation must atomically reserve availability, record the transition and tolerate retries.');
        }
        $pdo->prepare(
            'UPDATE booking_availability_holds SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = :id'
        )->execute(['id' => $holdId]);
        $confirmedWindowCloseRejected = false;
        try {
            $availabilityWindows->close($companionSession->sessionToken, $availabilityWindowId);
        } catch (DomainException) {
            $confirmedWindowCloseRejected = true;
        }
        if (!$confirmedWindowCloseRejected) {
            throw new RuntimeException('A confirmed reservation must continue to block window closure after the temporary hold lease expires.');
        }

        $companionOffer = $portals->companionOfferDetail($companionId, $acceptedOfferId);
        $companionOfferList = $portals->companionOffers($companionId);
        if (array_key_exists('client_user_id', $companionOffer)
            || array_key_exists('private_details', $companionOffer)
            || !in_array($acceptedOfferId, array_column($companionOfferList, 'offer_id'), true)) {
            throw new RuntimeException('Companion portal must expose assigned offers without client identifiers or private details.');
        }
        $unauthorizedOfferRead = false;
        try {
            $portals->companionOfferDetail($clientId, $acceptedOfferId);
        } catch (DomainException) {
            $unauthorizedOfferRead = true;
        }
        if (!$unauthorizedOfferRead) {
            throw new RuntimeException('A client must not access another participant companion offer detail.');
        }
        $privateReadAudit = $pdo->prepare(
            "SELECT COUNT(*) FROM security_events WHERE event_code = 'BOOKING_PRIVATE_PAYLOAD_READ'
             AND user_id IN (:client, :concierge)"
        );
        $privateReadAudit->execute(['client' => $clientId, 'concierge' => $secondConciergeId]);
        if ((int) $privateReadAudit->fetchColumn() !== 2) {
            throw new RuntimeException('Every decrypted private booking detail read must be audited.');
        }
        $conciergeDetailWithHold = $portals->conciergeDetail($conciergeId, 2, $acceptedBookingId);
        if (!is_array($conciergeDetailWithHold['availability_hold'])
            || !hash_equals($holdId, (string) $conciergeDetailWithHold['availability_hold']['id'])
            || $conciergeDetailWithHold['completion_recorded'] !== false) {
            throw new RuntimeException('Assigned concierge detail must expose only the active hold metadata needed for safe release.');
        }

        $consentId = $activityConsent->grant($acceptedBookingId, $clientId, 'COMPANIONSHIP', 'activity-v1');
        $wrongConsentActorRejected = false;
        try {
            $activityConsent->withdraw($consentId, $companionId);
        } catch (DomainException) {
            $wrongConsentActorRejected = true;
        }
        if (!$wrongConsentActorRejected) {
            throw new RuntimeException('Only the participant who granted activity consent may withdraw it.');
        }
        $activityConsent->withdraw($consentId, $clientId);
        $consentHistory = $pdo->prepare(
            'SELECT event_type FROM booking_activity_consent_events
             WHERE consent_id = :consent ORDER BY id DESC LIMIT 1'
        );
        $consentHistory->execute(['consent' => $consentId]);
        if ($consentHistory->fetchColumn() !== 'WITHDRAWN') {
            throw new RuntimeException('Activity consent withdrawal must be recorded as a separate event.');
        }
        $participantConsentHistory = $activityConsent->listForParticipant($acceptedBookingId, $clientId);
        if (count($participantConsentHistory) !== 1
            || $participantConsentHistory[0]['event_type'] !== 'WITHDRAWN'
            || $participantConsentHistory[0]['activity_code'] !== 'COMPANIONSHIP') {
            throw new RuntimeException('Participants must be able to inspect their latest activity-specific consent state.');
        }
        $nonParticipantConsentHistoryRejected = false;
        try {
            $activityConsent->listForParticipant($acceptedBookingId, $secondConciergeId);
        } catch (DomainException) {
            $nonParticipantConsentHistoryRejected = true;
        }
        if (!$nonParticipantConsentHistoryRejected) {
            throw new RuntimeException('Non-participants must not read activity consent history.');
        }
        $pdo->prepare(
            "UPDATE verification_cases SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)
             WHERE user_id = :user AND verification_type = 'AGE'"
        )->execute(['user' => $clientId]);
        $staleConsentRejected = false;
        try {
            $activityConsent->grant($acceptedBookingId, $clientId, 'COMPANIONSHIP', 'activity-v1');
        } catch (DomainException) {
            $staleConsentRejected = true;
        }
        if (!$staleConsentRejected) {
            throw new RuntimeException('Activity consent must revalidate current age assurance.');
        }
        $pdo->prepare(
            "UPDATE verification_cases SET expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY)
             WHERE user_id = :user AND verification_type = 'AGE'"
        )->execute(['user' => $clientId]);
        $pdo->prepare(
            "UPDATE booking_safeguarding_reviews SET superseded_at = UTC_TIMESTAMP()
             WHERE booking_id = :booking AND superseded_at IS NULL"
        )->execute(['booking' => $acceptedBookingId]);
        $pdo->prepare(
            "INSERT INTO booking_safeguarding_reviews
             (id, booking_id, reviewer_user_id, outcome, reason_code, reviewed_at)
             VALUES (:id, :booking, :reviewer, 'BLOCKED', 'TEST_BLOCK', UTC_TIMESTAMP())"
        )->execute([
            'id' => sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6))),
            'booking' => $acceptedBookingId,
            'reviewer' => $conciergeId,
        ]);
        $blockedConsentRejected = false;
        try {
            $activityConsent->grant($acceptedBookingId, $clientId, 'COMPANIONSHIP', 'activity-v1');
        } catch (DomainException) {
            $blockedConsentRejected = true;
        }
        if (!$blockedConsentRejected) {
            throw new RuntimeException('Activity consent must be blocked by a non-cleared safeguarding decision.');
        }
        $pdo->prepare(
            "UPDATE booking_safeguarding_reviews SET superseded_at = UTC_TIMESTAMP()
             WHERE booking_id = :booking AND superseded_at IS NULL"
        )->execute(['booking' => $acceptedBookingId]);
        $pdo->prepare(
            "INSERT INTO booking_safeguarding_reviews
             (id, booking_id, reviewer_user_id, outcome, reason_code, reviewed_at)
             VALUES (:id, :booking, :reviewer, 'CLEARED', 'TEST_RESTORED_CLEARANCE', UTC_TIMESTAMP())"
        )->execute([
            'id' => sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6))),
            'booking' => $acceptedBookingId,
            'reviewer' => $safetyReviewerId,
        ]);
        $safeguarding->review($safetySessionToken, $acceptedBookingId, 'ESCALATE', 'COERCION_REPORT');
        $frozenStatus = $pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
        $frozenStatus->execute(['id' => $acceptedBookingId]);
        if ($frozenStatus->fetchColumn() !== 'DISPUTED') {
            throw new RuntimeException('A blocked or escalated safeguarding decision must freeze a confirmed booking as disputed.');
        }
        $sameReviewerClearRejected = false;
        try {
            $safeguarding->review($safetySessionToken, $acceptedBookingId, 'CLEARED', 'SELF_CLEARANCE');
        } catch (DomainException) {
            $sameReviewerClearRejected = true;
        }
        if (!$sameReviewerClearRejected) {
            throw new RuntimeException('The reviewer who escalated a confirmed booking must not clear it.');
        }
        $safeguarding->review($secondSafetySessionToken, $acceptedBookingId, 'CLEARED', 'INDEPENDENT_CLEARANCE');
        $escalationSequenceQuery = $pdo->prepare(
            "SELECT sequence_number FROM booking_events
             WHERE booking_id = :booking AND reason_code = 'COERCION_REPORT'
             ORDER BY sequence_number DESC LIMIT 1"
        );
        $escalationSequenceQuery->execute(['booking' => $acceptedBookingId]);
        $escalationSequence = (int) $escalationSequenceQuery->fetchColumn();
        $participantStatusNotice = $pdo->prepare(
            "SELECT COUNT(*) FROM booking_notification_outbox
             WHERE booking_id = :booking AND event_sequence = :sequence
               AND template_key = 'booking.status_updated'
               AND recipient_user_id IN (:client, :companion)"
        );
        $participantStatusNotice->execute([
            'booking' => $acceptedBookingId,
            'sequence' => $escalationSequence,
            'client' => $clientId,
            'companion' => $companionId,
        ]);
        if ((int) $participantStatusNotice->fetchColumn() !== 2) {
            throw new RuntimeException('Safeguarding freeze must notify both participants with generic status-only content.');
        }
        $completionHoldId = $holdId;
        $wrongCompleterRejected = false;
        try {
            $completion->complete($acceptedBookingId, $secondConciergeId, 2, 'SERVICE_COMPLETED');
        } catch (DomainException $exception) {
            $wrongCompleterRejected = str_contains($exception->getMessage(), 'assigned');
        }
        if (!$wrongCompleterRejected) {
            throw new RuntimeException('Only the assigned concierge may complete a booking.');
        }
        $unresolvedDisputeRejected = false;
        try {
            $completion->complete($acceptedBookingId, $conciergeId, 2, 'SERVICE_COMPLETED');
        } catch (DomainException $exception) {
            $unresolvedDisputeRejected = str_contains($exception->getMessage(), 'DISPUTE_RESOLVED');
        }
        if (!$unresolvedDisputeRejected) {
            throw new RuntimeException('A disputed booking must require an explicit dispute-resolution decision before completion.');
        }
        $completionReviewId = $completion->complete($acceptedBookingId, $conciergeId, 2, 'DISPUTE_RESOLVED');
        if (!hash_equals($completionReviewId, $completion->complete($acceptedBookingId, $conciergeId, 2, 'SERVICE_COMPLETED'))) {
            throw new RuntimeException('Completion retries must return the original review without duplicate events.');
        }
        $completedStatus = $pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
        $completedStatus->execute(['id' => $acceptedBookingId]);
        $completedHold = $pdo->prepare('SELECT status FROM booking_availability_holds WHERE id = :id');
        $completedHold->execute(['id' => $completionHoldId]);
        if ($completedStatus->fetchColumn() !== 'COMPLETED'
            || $completedHold->fetchColumn() !== 'RELEASED') {
            throw new RuntimeException('Completion must atomically close the booking and release confirmed availability.');
        }
        $completedDetail = $portals->conciergeDetail($conciergeId, 2, $acceptedBookingId);
        if ($completedDetail['completion_recorded'] !== true) {
            throw new RuntimeException('Concierge detail must distinguish completed bookings before later dispute handling.');
        }
        $availabilityWindows->close($companionSession->sessionToken, $availabilityWindowId);
        $closedConfirmedWindow = $pdo->prepare('SELECT status FROM booking_availability_windows WHERE id = :id');
        $closedConfirmedWindow->execute(['id' => $availabilityWindowId]);
        if ($closedConfirmedWindow->fetchColumn() !== 'CLOSED') {
            throw new RuntimeException('Completion must release reservations so companions can close the now-unused window.');
        }

        $repository->transition(
            $acceptedBookingId,
            $clientId,
            'CLIENT',
            'DISPUTED',
            ['reason_code' => 'CLIENT_DISPUTE']
        );
        $disputedStatus = $pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
        $disputedStatus->execute(['id' => $acceptedBookingId]);
        $disputeEvent = $pdo->prepare(
            "SELECT COUNT(*) FROM booking_events
             WHERE booking_id = :booking AND to_state = 'DISPUTED' AND reason_code = 'CLIENT_DISPUTE'"
        );
        $disputeEvent->execute(['booking' => $acceptedBookingId]);
        if ($disputedStatus->fetchColumn() !== 'DISPUTED' || (int) $disputeEvent->fetchColumn() !== 1) {
            throw new RuntimeException('A client dispute must transition a completed booking and preserve its reason in the audit timeline.');
        }
        $postCompletionRetryRejected = false;
        try {
            $completion->complete($acceptedBookingId, $conciergeId, 2, 'DISPUTE_RESOLVED');
        } catch (DomainException) {
            $postCompletionRetryRejected = true;
        }
        if (!$postCompletionRetryRejected) {
            throw new RuntimeException('A dispute raised after completion must not create a second completion review.');
        }
        $disputedConciergeQueue = $operations->queue($conciergeId, 2);
        if (!in_array($acceptedBookingId, array_column($disputedConciergeQueue, 'booking_id'), true)) {
            throw new RuntimeException('Disputed bookings must return to the assigned concierge queue for resolution.');
        }

        [$expiredBookingId, $expiredOfferId] = $runOffer('OFFER_EXPIRE_' . bin2hex(random_bytes(4)));
        $expire = $pdo->prepare('UPDATE booking_offers SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = :id');
        $expire->execute(['id' => $expiredOfferId]);
        if ($offers->expireDue(10) !== 1) {
            throw new RuntimeException('The expiry worker must process the due offer exactly once.');
        }
        $expired = $pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
        $expired->execute(['id' => $expiredBookingId]);
        if ($expired->fetchColumn() !== 'EXPIRED') {
            throw new RuntimeException('Offer expiry must atomically expire the booking request.');
        }
        if ($offers->expireDue(10) !== 0) {
            throw new RuntimeException('Offer expiry must be idempotent.');
        }

        [$cancelledBookingId, $cancelledOfferId] = $runOffer('OFFER_CANCEL_' . bin2hex(random_bytes(4)));
        $windowId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $pdo->prepare(
            "INSERT INTO booking_availability_windows
             (id, companion_profile_id, starts_at_utc, ends_at_utc, status, created_at, updated_at)
             VALUES (:id, :profile, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR),
                     DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 HOUR), 'OPEN', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        )->execute(['id' => $windowId, 'profile' => $profileId]);
        $holdId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $pdo->prepare(
            "INSERT INTO booking_availability_holds
             (id, booking_id, availability_window_id, starts_at_utc, ends_at_utc, status, expires_at, created_at)
             VALUES (:id, :booking, :window, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR),
                     DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR), 'HELD',
                     DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), UTC_TIMESTAMP())"
        )->execute(['id' => $holdId, 'booking' => $cancelledBookingId, 'window' => $windowId]);
        $pdo->prepare("UPDATE booking_availability_holds SET status = 'RELEASED' WHERE id = :id")
            ->execute(['id' => $holdId]);
        $reopenedHoldId = sprintf('%s-%s-%s-%s-%s', bin2hex(random_bytes(4)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(2)), bin2hex(random_bytes(6)));
        $pdo->prepare(
            "INSERT INTO booking_availability_holds
             (id, booking_id, availability_window_id, starts_at_utc, ends_at_utc, status, expires_at, created_at)
             VALUES (:id, :booking, :window, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR),
                     DATE_ADD(UTC_TIMESTAMP(), INTERVAL 3 HOUR), 'HELD',
                     DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), UTC_TIMESTAMP())"
        )->execute(['id' => $reopenedHoldId, 'booking' => $cancelledBookingId, 'window' => $windowId]);
        $repository->transition(
            $cancelledBookingId,
            $clientId,
            'CLIENT',
            'CANCELLED',
            ['reason_code' => 'CLIENT_CANCELLED']
        );
        $holdStatus = $pdo->prepare('SELECT status FROM booking_availability_holds WHERE id = :id');
        $holdStatus->execute(['id' => $reopenedHoldId]);
        if ($holdStatus->fetchColumn() !== 'RELEASED') {
            throw new RuntimeException('Cancellation must release the reopened active availability hold atomically.');
        }
        $cancelledOffer = $pdo->prepare('SELECT status FROM booking_offers WHERE id = :id');
        $cancelledOffer->execute(['id' => $cancelledOfferId]);
        if ($cancelledOffer->fetchColumn() !== 'CANCELLED') {
            throw new RuntimeException('Cancelling a booking must close its outstanding offer.');
        }
        if ($offers->expireDue(10) !== 0) {
            throw new RuntimeException('Cancelled offers must not be reprocessed by the expiry worker.');
        }

        $transport = new class implements MailTransport {
            public array $messages = [];
            public function send(string $recipient, string $subject, string $body): void
            {
                $this->messages[] = [$recipient, $subject, $body];
            }
        };
        $dispatcher = new BookingNotificationOutboxDispatcher($pdo, $transport);
        if ($dispatcher->dispatch(100) < 1 || $dispatcher->dispatch(100) !== 0) {
            throw new RuntimeException('Outbox delivery must send pending messages once and leave sent messages unclaimed.');
        }

        $failedOutbox = $pdo->prepare(
            "INSERT INTO booking_notification_outbox
             (booking_id, event_sequence, recipient_user_id, channel, template_key, payload_json,
              status, attempts, available_at, created_at)
             VALUES (:booking, 999, :recipient, 'EMAIL', 'booking.status_updated', JSON_OBJECT(),
                     'PENDING', 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())"
        );
        $failedOutbox->execute(['booking' => $acceptedBookingId, 'recipient' => $clientId]);
        $failedId = (int) $pdo->lastInsertId();
        $failingTransport = new class implements MailTransport {
            public function send(string $recipient, string $subject, string $body): void
            {
                throw new RuntimeException('simulated provider outage');
            }
        };
        $retryDispatcher = new BookingNotificationOutboxDispatcher($pdo, $failingTransport, maxAttempts: 2);
        $retryDispatcher->dispatch(1);
        $pdo->prepare('UPDATE booking_notification_outbox SET available_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = :id')->execute(['id' => $failedId]);
        $retryDispatcher->dispatch(1);
        $failedState = $pdo->prepare('SELECT status, attempts, last_error_code, failed_at FROM booking_notification_outbox WHERE id = :id');
        $failedState->execute(['id' => $failedId]);
        $failedRow = $failedState->fetch(PDO::FETCH_ASSOC);
        if (!is_array($failedRow) || $failedRow['status'] !== 'FAILED' || (int) $failedRow['attempts'] !== 2
            || $failedRow['last_error_code'] !== 'DELIVERY_FAILED' || $failedRow['failed_at'] === null) {
            throw new RuntimeException('Outbox retries must stop at the configured maximum and record a safe dead-letter code.');
        }
        $outboxStats = $retryDispatcher->statusCounts();
        if (($outboxStats['FAILED'] ?? 0) < 1) {
            throw new RuntimeException('Outbox status metrics must expose failed deliveries for operator alerting.');
        }
    },
];
