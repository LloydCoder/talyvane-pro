<?php

declare(strict_types=1);

namespace Talyvane\Booking\Http;

use Talyvane\Booking\BookingConfirmationService;
use Talyvane\Booking\BookingCompletionService;
use Talyvane\Booking\AvailabilityReservationService;
use Talyvane\Booking\BookingAvailabilityWindowService;
use Talyvane\Booking\BookingConciergeOperationsService;
use Talyvane\Booking\BookingActivityConsentService;
use Talyvane\Booking\BookingPortalQueryService;
use Talyvane\Booking\BookingPrivacyHoldService;
use Talyvane\Booking\BookingIntakeService;
use Talyvane\Booking\BookingOfferService;
use Talyvane\Booking\BookingRepository;
use Talyvane\Booking\BookingPolicyAcknowledgementService;
use Talyvane\Booking\BookingSafeguardingReviewService;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Identity\Session\SessionCookie;
use Talyvane\Identity\Session\SessionService;
use DomainException;
use Throwable;

final class BookingHttpController
{
    private bool $https;
    private string $applicationHost;
    private ?int $applicationPort;

    public function __construct(
        private readonly SessionService $sessions,
        private readonly BookingIntakeService $intake,
        private readonly BookingRepository $bookings,
        private readonly AvailabilityReservationService $availability,
        private readonly BookingAvailabilityWindowService $availabilityWindows,
        private readonly BookingPolicyAcknowledgementService $acknowledgements,
        private readonly BookingConfirmationService $confirmation,
        private readonly BookingCompletionService $completion,
        private readonly BookingSafeguardingReviewService $safeguarding,
        private readonly BookingOfferService $offers,
        private readonly BookingConciergeOperationsService $conciergeOperations,
        private readonly BookingActivityConsentService $activityConsent,
        private readonly BookingPrivacyHoldService $privacyHolds,
        private readonly BookingPortalQueryService $portals,
        private readonly string $activityPolicyVersion,
        private readonly string $applicationUrl,
    ) {
        $parts = parse_url($applicationUrl);
        $this->https = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
        $this->applicationHost = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $this->applicationPort = is_array($parts) && isset($parts['port'])
            ? (int) $parts['port']
            : ($this->https ? 443 : 80);
    }

    public function register(Router $router): void
    {
        $router->post('/account/csrf-token', fn (Request $request): Response => $this->issueCsrfToken($request));
        $router->get('/account/booking-activity-codes', fn (Request $request): Response => $this->activityCodes($request));
        $router->get('/account/booking-portal', fn (Request $request): Response => $this->renderPortal('client'));
        $router->get('/companion/booking-portal', fn (Request $request): Response => $this->renderPortal('companion'));
        $router->get('/concierge/booking-portal', fn (Request $request): Response => $this->renderPortal('concierge'));
        $router->get('/safety/booking-portal', fn (Request $request): Response => $this->renderPortal('safety'));
        $router->post(
            '/privacy/bookings/{booking_id}/hold',
            fn (Request $request): Response => $this->placePrivacyHold($request)
        );
        $router->post(
            '/privacy/bookings/{booking_id}/release',
            fn (Request $request): Response => $this->releasePrivacyHold($request)
        );
        $router->post('/account/bookings', fn (Request $request): Response => $this->createDraft($request));
        $router->post('/account/bookings/{booking_id}/submit', fn (Request $request): Response => $this->submitDraft($request));
        $router->post(
            '/account/bookings/{booking_id}/information',
            fn (Request $request): Response => $this->submitClarification($request)
        );
        $router->post(
            '/account/bookings/{booking_id}/policy-acknowledgement',
            fn (Request $request): Response => $this->acknowledgePolicy($request)
        );
        $router->post(
            '/account/bookings/{booking_id}/activity-consent',
            fn (Request $request): Response => $this->grantActivityConsent($request)
        );
        $router->post(
            '/account/activity-consents/{consent_id}/withdraw',
            fn (Request $request): Response => $this->withdrawActivityConsent($request)
        );
        $router->post(
            '/concierge/bookings/{booking_id}/confirm',
            fn (Request $request): Response => $this->confirmBooking($request)
        );
        $router->post(
            '/concierge/bookings/{booking_id}/complete',
            fn (Request $request): Response => $this->completeBooking($request)
        );
        $router->post(
            '/concierge/bookings/{booking_id}/availability-holds',
            fn (Request $request): Response => $this->createAvailabilityHold($request)
        );
        $router->post(
            '/concierge/availability-holds/{hold_id}/release',
            fn (Request $request): Response => $this->releaseAvailabilityHold($request)
        );
        $router->post(
            '/companion/profiles/{profile_id}/availability-windows',
            fn (Request $request): Response => $this->createAvailabilityWindow($request)
        );
        $router->get(
            '/companion/profiles/{profile_id}/availability-windows',
            fn (Request $request): Response => $this->listAvailabilityWindows($request)
        );
        $router->post(
            '/companion/availability-windows/{window_id}/close',
            fn (Request $request): Response => $this->closeAvailabilityWindow($request)
        );
        $router->post(
            '/safety/bookings/{booking_id}/review',
            fn (Request $request): Response => $this->reviewSafeguarding($request)
        );
        $router->post(
            '/concierge/bookings/{booking_id}/offer',
            fn (Request $request): Response => $this->createOffer($request)
        );
        $router->post(
            '/companion/offers/{offer_id}/respond',
            fn (Request $request): Response => $this->respondToOffer($request)
        );
        $router->post(
            '/account/bookings/{booking_id}/cancel',
            fn (Request $request): Response => $this->cancelBooking($request, 'CLIENT')
        );
        $router->post(
            '/companion/bookings/{booking_id}/cancel',
            fn (Request $request): Response => $this->cancelBooking($request, 'COMPANION')
        );
        $router->post(
            '/concierge/bookings/{booking_id}/cancel',
            fn (Request $request): Response => $this->cancelBooking($request, 'CONCIERGE')
        );
        $router->post(
            '/account/bookings/{booking_id}/dispute',
            fn (Request $request): Response => $this->disputeBooking($request, 'CLIENT')
        );
        $router->post(
            '/companion/bookings/{booking_id}/dispute',
            fn (Request $request): Response => $this->disputeBooking($request, 'COMPANION')
        );
        $router->post(
            '/concierge/bookings/{booking_id}/dispute',
            fn (Request $request): Response => $this->disputeBooking($request, 'CONCIERGE')
        );
        $router->get(
            '/concierge/bookings',
            fn (Request $request): Response => $this->conciergeQueue($request)
        );
        $router->get(
            '/safety/bookings',
            fn (Request $request): Response => $this->safeguardingQueue($request)
        );
        $router->get('/account/bookings', fn (Request $request): Response => $this->clientBookingList($request));
        $router->get(
            '/account/bookings/{booking_id}',
            fn (Request $request): Response => $this->clientBookingDetail($request)
        );
        $router->get(
            '/account/bookings/{booking_id}/activity-consents',
            fn (Request $request): Response => $this->activityConsentHistory($request)
        );
        $router->get('/companion/offers', fn (Request $request): Response => $this->companionOfferList($request));
        $router->get(
            '/companion/offers/{offer_id}',
            fn (Request $request): Response => $this->companionOfferDetail($request)
        );
        $router->get(
            '/concierge/bookings/{booking_id}',
            fn (Request $request): Response => $this->conciergeBookingDetail($request)
        );
        $router->post(
            '/concierge/bookings/{booking_id}/triage',
            fn (Request $request): Response => $this->triageBooking($request)
        );
        $router->post(
            '/concierge/bookings/{booking_id}/assign',
            fn (Request $request): Response => $this->assignBooking($request)
        );
        $router->post(
            '/concierge/bookings/{booking_id}/request-information',
            fn (Request $request): Response => $this->requestBookingInformation($request)
        );
    }

    private function renderPortal(string $role): Response
    {
        $pages = [
            'client' => ['Client booking portal', 'Review private requests, policy acknowledgements and activity-specific consent.'],
            'companion' => ['Companion portal', 'Respond to offers and manage your published availability windows.'],
            'concierge' => ['Concierge operations', 'Triage requests, coordinate offers and manage confirmed bookings.'],
            'safety' => ['Safeguarding review', 'Review limited operational metadata and record independent safeguarding decisions.'],
        ];
        if (!isset($pages[$role])) {
            return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
        [$title, $description] = $pages[$role];
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</title>'
            . '<link rel="stylesheet" href="/assets/css/booking-portals.css">'
            . '<script src="/assets/js/booking-portals.js" defer></script></head><body>'
            . '<header class="portal-header"><p class="eyebrow">PRIVATE OPERATIONS</p><h1>'
            . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</h1><p>' . htmlspecialchars($description, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</p></header><main id="booking-portal" data-portal="' . $role . '">'
            . '<p id="portal-status" class="status" role="status" aria-live="polite">Loading secure portal…</p>'
            . '<section id="portal-actions" class="panel" aria-label="Portal actions"></section>'
            . '<section id="portal-items" class="items" aria-label="Records"></section>'
            . '<section id="portal-detail" class="panel detail" aria-label="Selected record" hidden></section>'
            . '</main><footer class="portal-footer">Private booking operations · No public checkout or payment capture</footer>'
            . '</body></html>';
        return new Response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
        ]);
    }

    private function issueCsrfToken(Request $request): Response
    {
        if (!$this->sameOriginRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $token = $this->sessions->issueCsrfToken($this->sessionToken());
        if ($token === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        return $this->json(['csrf_token' => $token], 200);
    }

    private function placePrivacyHold(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $reasonCode = $this->postString('reason_code');
        if ($reasonCode === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $this->privacyHolds->place(
                $this->sessionToken(),
                $request->routeParameter('booking_id') ?? '',
                strtoupper($reasonCode)
            );
        } catch (DomainException) {
            return $this->json(['status' => 'PRIVACY_HOLD_NOT_PLACED'], 409);
        }
        return $this->json(['status' => 'PRIVACY_HOLD_PLACED'], 202);
    }

    private function releasePrivacyHold(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $reasonCode = $this->postString('reason_code');
        if ($reasonCode === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $this->privacyHolds->release(
                $this->sessionToken(),
                $request->routeParameter('booking_id') ?? '',
                strtoupper($reasonCode)
            );
        } catch (DomainException) {
            return $this->json(['status' => 'PRIVACY_HOLD_NOT_RELEASED'], 409);
        }
        return $this->json(['status' => 'PRIVACY_HOLD_RELEASED'], 202);
    }

    private function createDraft(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $serviceCode = $this->postString('service_code');
        $jurisdictionCode = $this->postString('jurisdiction_code');
        $timezoneName = $this->postString('timezone_name');
        $privatePayload = $this->postString('private_payload');
        $idempotencyKey = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
        if ($serviceCode === null || $jurisdictionCode === null || $timezoneName === null
            || !is_string($idempotencyKey) || $idempotencyKey === '') {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }

        try {
            $bookingId = $this->intake->createDraft(
                $this->sessionToken(),
                $serviceCode,
                $jurisdictionCode,
                $timezoneName,
                $idempotencyKey,
                $privatePayload
            );
        } catch (DomainException) {
            return $this->json(['status' => 'INVALID_OR_UNAVAILABLE_REQUEST'], 400);
        }
        return $this->json(['booking_id' => $bookingId, 'status' => 'DRAFT'], 201);
    }

    private function submitDraft(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        try {
            $this->bookings->transition(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                'CLIENT',
                'SUBMITTED'
            );
        } catch (DomainException) {
            return $this->json(['status' => 'REQUEST_NOT_ACCEPTED'], 404);
        }
        return $this->json(['status' => 'SUBMITTED'], 202);
    }

    private function submitClarification(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $payload = $this->postString('private_payload');
        $idempotencyKey = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
        if ($payload === null || !is_string($idempotencyKey) || $idempotencyKey === '') {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $this->intake->appendClarification(
                $this->sessionToken(),
                $request->routeParameter('booking_id') ?? '',
                $idempotencyKey,
                $payload
            );
        } catch (DomainException) {
            return $this->json(['status' => 'CLARIFICATION_NOT_ACCEPTED'], 409);
        }
        return $this->json(['status' => 'TRIAGED'], 202);
    }

    private function acknowledgePolicy(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $bookingId = $request->routeParameter('booking_id') ?? '';
        if (!$this->acknowledgements->acknowledge($this->sessionToken(), $bookingId)) {
            return $this->json(['status' => 'REQUEST_NOT_ACCEPTED'], 404);
        }
        return $this->json(['status' => 'ACKNOWLEDGED'], 202);
    }

    private function grantActivityConsent(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        $activityCode = $this->postString('activity_code');
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($activityCode === null || $this->activityPolicyVersion === '') {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $consentId = $this->activityConsent->grant(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                strtoupper($activityCode),
                $this->activityPolicyVersion
            );
        } catch (DomainException) {
            return $this->json(['status' => 'CONSENT_NOT_RECORDED'], 409);
        }
        return $this->json(['consent_id' => $consentId, 'status' => 'GRANTED'], 201);
    }

    private function withdrawActivityConsent(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        try {
            $this->activityConsent->withdraw(
                $request->routeParameter('consent_id') ?? '',
                $identity->userId
            );
        } catch (DomainException) {
            return $this->json(['status' => 'CONSENT_NOT_WITHDRAWN'], 409);
        }
        return $this->json(['status' => 'WITHDRAWN'], 202);
    }

    private function confirmBooking(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }

        try {
            $this->confirmation->confirm(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                $identity->authLevel
            );
        } catch (DomainException) {
            return $this->json(['status' => 'BOOKING_NOT_ELIGIBLE'], 409);
        }
        return $this->json(['status' => 'CONFIRMED'], 200);
    }

    private function completeBooking(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        $reasonCode = $this->postString('reason_code');
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($reasonCode === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $reviewId = $this->completion->complete(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                $identity->authLevel,
                strtoupper($reasonCode)
            );
        } catch (DomainException) {
            return $this->json(['status' => 'COMPLETION_NOT_AVAILABLE'], 409);
        }
        return $this->json(['completion_review_id' => $reviewId, 'status' => 'COMPLETED'], 200);
    }

    private function createAvailabilityWindow(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $start = $this->postString('starts_at_utc');
        $end = $this->postString('ends_at_utc');
        if ($start === null || $end === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $windowId = $this->availabilityWindows->create(
                $this->sessionToken(),
                $request->routeParameter('profile_id') ?? '',
                $start,
                $end
            );
        } catch (DomainException) {
            return $this->json(['status' => 'AVAILABILITY_NOT_CREATED'], 409);
        }
        return $this->json(['window_id' => $windowId, 'status' => 'OPEN'], 201);
    }

    private function listAvailabilityWindows(Request $request): Response
    {
        try {
            return $this->json([
                'items' => $this->availabilityWindows->listForOwner(
                    $this->sessionToken(),
                    $request->routeParameter('profile_id') ?? ''
                ),
            ]);
        } catch (DomainException) {
            return $this->json(['status' => 'AVAILABILITY_NOT_FOUND'], 404);
        }
    }

    private function closeAvailabilityWindow(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        try {
            $this->availabilityWindows->close(
                $this->sessionToken(),
                $request->routeParameter('window_id') ?? ''
            );
        } catch (DomainException) {
            return $this->json(['status' => 'AVAILABILITY_NOT_CLOSED'], 409);
        }
        return $this->json(['status' => 'CLOSED'], 202);
    }

    private function createAvailabilityHold(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        $windowId = $this->postString('availability_window_id');
        $start = $this->postString('starts_at_utc');
        $end = $this->postString('ends_at_utc');
        $expires = $this->postString('expires_at_utc');
        if ($windowId === null || $start === null || $end === null || $expires === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $holdId = $this->availability->hold(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                $windowId,
                $start,
                $end,
                $expires,
                $identity->authLevel
            );
        } catch (DomainException) {
            return $this->json(['status' => 'AVAILABILITY_NOT_HELD'], 409);
        }
        return $this->json(['hold_id' => $holdId, 'status' => 'HELD'], 201);
    }

    private function releaseAvailabilityHold(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        try {
            $this->availability->release(
                $request->routeParameter('hold_id') ?? '',
                $identity->userId,
                $identity->authLevel
            );
        } catch (DomainException) {
            return $this->json(['status' => 'AVAILABILITY_NOT_RELEASED'], 409);
        }
        return $this->json(['status' => 'RELEASED'], 202);
    }

    private function reviewSafeguarding(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $outcome = $this->postString('outcome');
        $reasonCode = $this->postString('reason_code');
        if ($outcome === null || $reasonCode === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }

        try {
            $this->safeguarding->review(
                $this->sessionToken(),
                $request->routeParameter('booking_id') ?? '',
                $outcome,
                $reasonCode
            );
        } catch (Throwable) {
            return $this->json(['status' => 'REVIEW_NOT_ACCEPTED'], 403);
        }
        return $this->json(['status' => 'REVIEW_RECORDED'], 202);
    }

    private function createOffer(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        $profileId = $this->postString('companion_profile_id');
        $expiresAt = $this->postString('expires_at_utc');
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($profileId === null || $expiresAt === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $offerId = $this->offers->createOffer(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                $identity->authLevel,
                $profileId,
                $expiresAt
            );
        } catch (DomainException) {
            return $this->json(['status' => 'OFFER_NOT_AVAILABLE'], 409);
        }
        return $this->json(['offer_id' => $offerId, 'status' => 'OFFERED'], 201);
    }

    private function respondToOffer(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        $decision = $this->postString('decision');
        $reasonCode = $this->postString('reason_code');
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($decision === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $this->offers->respond(
                $request->routeParameter('offer_id') ?? '',
                $identity->userId,
                strtoupper($decision),
                $reasonCode === null ? null : strtoupper($reasonCode)
            );
        } catch (DomainException) {
            return $this->json(['status' => 'OFFER_NOT_AVAILABLE'], 409);
        }
        return $this->json(['status' => 'RESPONSE_RECORDED'], 202);
    }

    private function cancelBooking(Request $request, string $actorRole): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        $reasonCode = $this->postString('reason_code');
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($reasonCode === null || preg_match('/\\A[A-Z0-9_]{3,64}\\z/D', strtoupper($reasonCode)) !== 1) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $this->bookings->transition(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                $actorRole,
                'CANCELLED',
                ['reason_code' => strtoupper($reasonCode)],
                $identity->authLevel
            );
        } catch (DomainException) {
            return $this->json(['status' => 'CANCELLATION_NOT_AVAILABLE'], 409);
        }
        return $this->json(['status' => 'CANCELLED'], 202);
    }

    private function activityCodes(Request $request): Response
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        return $this->json(['items' => $this->activityConsent->allowedActivityCodes()]);
    }

    private function disputeBooking(Request $request, string $actorRole): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        $reasonCode = $this->postString('reason_code');
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($reasonCode === null || preg_match('/\\A[A-Z0-9_]{3,64}\\z/D', strtoupper($reasonCode)) !== 1) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $this->bookings->transition(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                $actorRole,
                'DISPUTED',
                ['reason_code' => strtoupper($reasonCode)],
                $identity->authLevel
            );
        } catch (DomainException) {
            return $this->json(['status' => 'DISPUTE_NOT_AVAILABLE'], 409);
        }
        return $this->json(['status' => 'DISPUTED'], 202);
    }

    private function clientBookingList(Request $request): Response
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        return $this->json(['items' => $this->portals->clientBookings($identity->userId)]);
    }

    private function activityConsentHistory(Request $request): Response
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        try {
            return $this->json([
                'items' => $this->activityConsent->listForParticipant(
                    $request->routeParameter('booking_id') ?? '',
                    $identity->userId
                ),
            ]);
        } catch (DomainException) {
            return $this->json(['status' => 'CONSENT_HISTORY_NOT_FOUND'], 404);
        }
    }

    private function clientBookingDetail(Request $request): Response
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        try {
            return $this->json($this->portals->clientDetail(
                $identity->userId,
                $request->routeParameter('booking_id') ?? ''
            ));
        } catch (DomainException) {
            return $this->json(['status' => 'BOOKING_NOT_FOUND'], 404);
        }
    }

    private function companionOfferList(Request $request): Response
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        return $this->json(['items' => $this->portals->companionOffers($identity->userId)]);
    }

    private function companionOfferDetail(Request $request): Response
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        try {
            return $this->json($this->portals->companionOfferDetail(
                $identity->userId,
                $request->routeParameter('offer_id') ?? ''
            ));
        } catch (DomainException) {
            return $this->json(['status' => 'OFFER_NOT_FOUND'], 404);
        }
    }

    private function conciergeBookingDetail(Request $request): Response
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        try {
            return $this->json($this->portals->conciergeDetail(
                $identity->userId,
                $identity->authLevel,
                $request->routeParameter('booking_id') ?? ''
            ));
        } catch (DomainException) {
            return $this->json(['status' => 'BOOKING_NOT_FOUND'], 404);
        }
    }

    private function safeguardingQueue(Request $request): Response
    {
        try {
            return $this->json(['items' => $this->safeguarding->queue($this->sessionToken())]);
        } catch (DomainException) {
            return $this->json(['status' => 'QUEUE_UNAVAILABLE'], 403);
        }
    }

    private function conciergeQueue(Request $request): Response
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        try {
            return $this->json(['items' => $this->conciergeOperations->queue($identity->userId, $identity->authLevel)]);
        } catch (DomainException) {
            return $this->json(['status' => 'QUEUE_UNAVAILABLE'], 403);
        }
    }

    private function triageBooking(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        try {
            $this->conciergeOperations->triage(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                $identity->authLevel
            );
        } catch (DomainException) {
            return $this->json(['status' => 'BOOKING_NOT_AVAILABLE'], 409);
        }
        return $this->json(['status' => 'TRIAGED'], 202);
    }

    private function assignBooking(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        $target = $this->postString('concierge_user_id');
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($target === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $this->conciergeOperations->assign(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                $identity->authLevel,
                $target
            );
        } catch (DomainException) {
            return $this->json(['status' => 'ASSIGNMENT_NOT_AVAILABLE'], 409);
        }
        return $this->json(['status' => 'ASSIGNED'], 202);
    }

    private function requestBookingInformation(Request $request): Response
    {
        if (!$this->validSessionRequest()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $identity = $this->sessions->authenticate($this->sessionToken());
        $reason = $this->postString('reason_code');
        if ($identity === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        if ($reason === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $this->conciergeOperations->requestInformation(
                $request->routeParameter('booking_id') ?? '',
                $identity->userId,
                $identity->authLevel,
                strtoupper($reason)
            );
        } catch (DomainException) {
            return $this->json(['status' => 'CLARIFICATION_NOT_AVAILABLE'], 409);
        }
        return $this->json(['status' => 'NEEDS_INFORMATION'], 202);
    }

    private function validSessionRequest(): bool
    {
        $token = $this->sessionToken();
        $submitted = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        return is_string($submitted) && $submitted !== ''
            && $this->sessions->verifyCsrf($token, $submitted)
            && $this->sameOriginRequest();
    }

    private function sameOriginRequest(): bool
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if (!is_string($origin) || $origin === '') {
            return false;
        }
        $parts = parse_url($origin);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        return $scheme === ($this->https ? 'https' : 'http')
            && $host !== ''
            && hash_equals($this->applicationHost, $host)
            && $port === $this->applicationPort;
    }

    private function sessionToken(): string
    {
        $token = $_COOKIE[SessionCookie::name($this->https)] ?? '';
        return is_string($token) ? $token : '';
    }

    private function postString(string $key): ?string
    {
        $value = $_POST[$key] ?? null;
        return is_string($value) && strlen($value) <= 16384 ? $value : null;
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status = 200): Response
    {
        return new Response(
            json_encode($payload, JSON_THROW_ON_ERROR),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']
        );
    }
}
