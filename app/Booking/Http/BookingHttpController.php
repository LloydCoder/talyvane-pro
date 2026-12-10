<?php

declare(strict_types=1);

namespace Talyvane\Booking\Http;

use Talyvane\Booking\BookingConfirmationService;
use Talyvane\Booking\BookingPolicyAcknowledgementService;
use Talyvane\Booking\BookingSafeguardingReviewService;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Identity\Session\SessionCookie;
use Talyvane\Identity\Session\SessionService;
use DomainException;

final class BookingHttpController
{
    private bool $https;
    private string $applicationHost;
    private ?int $applicationPort;

    public function __construct(
        private readonly SessionService $sessions,
        private readonly BookingPolicyAcknowledgementService $acknowledgements,
        private readonly BookingConfirmationService $confirmation,
        private readonly BookingSafeguardingReviewService $safeguarding,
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
        $router->post(
            '/account/bookings/{booking_id}/policy-acknowledgement',
            fn (Request $request): Response => $this->acknowledgePolicy($request)
        );
        $router->post(
            '/concierge/bookings/{booking_id}/confirm',
            fn (Request $request): Response => $this->confirmBooking($request)
        );
        $router->post(
            '/concierge/bookings/{booking_id}/safeguarding-review',
            fn (Request $request): Response => $this->reviewSafeguarding($request)
        );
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

    private function validSessionRequest(): bool
    {
        $token = $this->sessionToken();
        $submitted = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        if (!is_string($submitted) || $submitted === ''
            || !$this->sessions->verifyCsrf($token, $submitted)) {
            return false;
        }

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
        return is_string($value) && strlen($value) <= 128 ? $value : null;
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
