<?php

declare(strict_types=1);

namespace Talyvane\Payments\Http;

use DomainException;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Identity\Session\SessionCookie;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Payments\PaymentCoordinationService;
use Talyvane\Payments\Presentation\PaymentCoordinationRenderer;

final class PaymentCoordinationHttpController
{
    private bool $https;

    public function __construct(
        private readonly PaymentCoordinationService $payments,
        private readonly SessionService $sessions,
        private readonly string $applicationUrl,
        private readonly PaymentCoordinationRenderer $renderer = new PaymentCoordinationRenderer(),
    ) {
        $parts = parse_url($applicationUrl);
        $this->https = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    public function register(Router $router): void
    {
        $router->get('/admin/payments', fn (Request $request): Response => $this->adminPage());
        $router->get('/account/payment', fn (Request $request): Response => $this->clientPage());
        $router->get('/admin/payments/approvals/pending', fn (Request $request): Response => $this->adminPendingApprovals());
        $router->get('/admin/payments/approvals/active', fn (Request $request): Response => $this->adminActiveApprovals());
        $router->post('/admin/payments/approvals', fn (Request $request): Response => $this->recordApproval());
        $router->post('/admin/payments/approvals/{approval_id}/approve', fn (Request $request): Response => $this->approveApproval($request->routeParameter('approval_id') ?? ''));
        $router->post('/admin/payments/approvals/{approval_id}/suspend', fn (Request $request): Response => $this->suspendApproval($request->routeParameter('approval_id') ?? ''));
        $router->post('/admin/payments/bookings/{booking_id}/terms', fn (Request $request): Response => $this->createTerms($request->routeParameter('booking_id') ?? ''));
        $router->get('/account/payment/terms', fn (Request $request): Response => $this->clientPaymentTermsList());
        $router->get('/account/payment/terms/{terms_id}', fn (Request $request): Response => $this->clientPaymentTerms($request->routeParameter('terms_id') ?? ''));
        $router->post('/account/payment/terms/{terms_id}/acknowledge', fn (Request $request): Response => $this->acknowledgeTerms($request->routeParameter('terms_id') ?? ''));
        $router->post('/admin/payments/bookings/{booking_id}/instructions', fn (Request $request): Response => $this->issueInstructions($request->routeParameter('booking_id') ?? ''));
        $router->get('/account/payment/instructions', fn (Request $request): Response => $this->clientInstructionsList());
        $router->get('/account/payment/instructions/{instruction_id}', fn (Request $request): Response => $this->clientInstructions($request->routeParameter('instruction_id') ?? ''));
        $router->post('/account/payment/instructions/{instruction_id}/receipt', fn (Request $request): Response => $this->submitReceipt($request->routeParameter('instruction_id') ?? ''));
        $router->post('/admin/payments/instructions/{instruction_id}/revoke', fn (Request $request): Response => $this->revokeInstructions($request->routeParameter('instruction_id') ?? ''));
        $router->get('/admin/payments/receipts', fn (Request $request): Response => $this->adminPendingReceipts());
        $router->get('/admin/payments/receipts/{receipt_id}', fn (Request $request): Response => $this->adminReceiptDetail($request->routeParameter('receipt_id') ?? ''));
        $router->post('/admin/payments/receipts/{receipt_id}/review', fn (Request $request): Response => $this->reviewReceipt($request->routeParameter('receipt_id') ?? ''));
    }

    private function adminPage(): Response
    {
        $token = $this->sessionToken();
        $identity = $this->sessions->authenticate($token);
        if ($identity === null || $identity->authLevel < 2 || $identity->createdAt < time() - 300) {
            return Response::text('Recent multi-factor authentication is required.', 403, $this->privateHeaders());
        }
        $csrf = $this->sessions->issueCsrfToken($token);
        if (!is_string($csrf)) return Response::text('Authentication required.', 401, $this->privateHeaders());
        return Response::html($this->renderer->admin($csrf), 200, $this->privateHeaders());
    }

    private function clientPage(): Response
    {
        $token = $this->sessionToken();
        if ($this->sessions->authenticate($token) === null) {
            return Response::text('Authentication required.', 401, $this->privateHeaders());
        }
        $csrf = $this->sessions->issueCsrfToken($token);
        if (!is_string($csrf)) return Response::text('Authentication required.', 401, $this->privateHeaders());
        return Response::html($this->renderer->client($csrf), 200, $this->privateHeaders());
    }

    private function adminActiveApprovals(): Response
    {
        try {
            return $this->json(['status' => 'AVAILABLE', 'approvals' => $this->payments->adminActiveApprovals($this->sessionToken())]);
        } catch (DomainException) {
            return $this->json(['status' => 'NOT_AVAILABLE'], 403);
        }
    }

    private function adminPendingApprovals(): Response
    {
        try {
            return $this->json(['status' => 'AVAILABLE', 'approvals' => $this->payments->adminPendingApprovals($this->sessionToken())]);
        } catch (DomainException) {
            return $this->json(['status' => 'NOT_AVAILABLE'], 403);
        }
    }

    private function recordApproval(): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $id = $this->payments->recordApproval($this->sessionToken(), [
                'method_code' => $this->postString('method_code'),
                'provider_name' => $this->postString('provider_name'),
                'jurisdiction_code' => $this->postString('jurisdiction_code'),
                'legal_entity' => $this->postString('legal_entity'),
                'activity_scope' => $this->postString('activity_scope'),
                'evidence_reference' => $this->postString('evidence_reference'),
                'policy_version' => $this->postString('policy_version'),
                'logo_asset_path' => $this->postString('logo_asset_path'),
                'logo_alt_text' => $this->postString('logo_alt_text'),
                'logo_asset_sha256' => $this->postString('logo_asset_sha256'),
                'logo_license_reference' => $this->postString('logo_license_reference'),
                'effective_at' => $this->postString('effective_at'),
                'expires_at' => $this->postString('expires_at'),
            ]);
            return $this->json(['status' => 'APPROVAL_SUBMITTED_FOR_REVIEW', 'approval_id' => $id], 201);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function approveApproval(string $id): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->payments->approveApproval($this->sessionToken(), $id);
            return $this->json(['status' => 'APPROVAL_INDEPENDENTLY_APPROVED']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function suspendApproval(string $id): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->payments->suspendApproval($this->sessionToken(), $id, $this->postString('reason_code'));
            return $this->json(['status' => 'APPROVAL_SUSPENDED']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function createTerms(string $bookingId): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $id = $this->payments->createTerms($this->sessionToken(), $bookingId, [
                'currency_code' => $this->postString('currency_code'),
                'total_amount_minor' => $this->postInt('total_amount_minor'),
                'deposit_amount_minor' => $this->postInt('deposit_amount_minor'),
                'deposit_due_at' => $this->postString('deposit_due_at'),
                'balance_due_condition' => $this->postString('balance_due_condition'),
                'cancellation_terms' => $this->postString('cancellation_terms'),
                'reschedule_terms' => $this->postString('reschedule_terms'),
                'refund_terms' => $this->postString('refund_terms'),
                'policy_version' => $this->postString('policy_version'),
                'legal_entity' => $this->postString('legal_entity'),
            ]);
            return $this->json(['status' => 'TERMS_PREPARED', 'terms_id' => $id], 201);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function clientPaymentTermsList(): Response
    {
        try {
            return $this->json(['status' => 'AVAILABLE', 'terms' => $this->payments->clientPaymentTermsList($this->sessionToken())]);
        } catch (DomainException) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
    }

    private function clientPaymentTerms(string $termsId): Response
    {
        try {
            return $this->json(['status' => 'AVAILABLE', 'terms' => $this->payments->clientPaymentTerms($this->sessionToken(), $termsId)]);
        } catch (DomainException) {
            return $this->json(['status' => 'NOT_AVAILABLE'], 404);
        }
    }

    private function acknowledgeTerms(string $termsId): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->payments->acknowledgeTerms($this->sessionToken(), $termsId);
            return $this->json(['status' => 'TERMS_ACKNOWLEDGED']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function issueInstructions(string $bookingId): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $id = $this->payments->issueInstructions(
                $this->sessionToken(), $bookingId, $this->postString('approval_id'),
                $this->postString('instructions'), $this->postInt('expires_at')
            );
            return $this->json(['status' => 'PRIVATE_INSTRUCTIONS_ISSUED', 'instruction_id' => $id], 201);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function clientInstructionsList(): Response
    {
        try {
            return $this->json(['status' => 'AVAILABLE', 'instructions' => $this->payments->clientInstructionsList($this->sessionToken())]);
        } catch (DomainException) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
    }

    private function clientInstructions(string $instructionId): Response
    {
        try {
            $result = $this->payments->clientInstructions($this->sessionToken(), $instructionId);
            return $this->json(['status' => 'AVAILABLE'] + $result);
        } catch (DomainException) {
            return $this->json(['status' => 'NOT_AVAILABLE'], 404);
        }
    }

    private function submitReceipt(string $instructionId): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $id = $this->payments->submitReceipt(
                $this->sessionToken(), $instructionId, $this->postInt('amount_minor'),
                $this->postString('currency_code'), $this->postString('reference')
            );
            return $this->json(['status' => 'RECEIPT_SUBMITTED', 'receipt_id' => $id], 201);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function revokeInstructions(string $instructionId): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->payments->revokeInstructions($this->sessionToken(), $instructionId, $this->postString('reason_code'));
            return $this->json(['status' => 'INSTRUCTIONS_REVOKED']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function adminPendingReceipts(): Response
    {
        try {
            return $this->json(['status' => 'AVAILABLE', 'receipts' => $this->payments->adminPendingReceipts($this->sessionToken())]);
        } catch (DomainException) {
            return $this->json(['status' => 'NOT_AVAILABLE'], 403);
        }
    }

    private function adminReceiptDetail(string $receiptId): Response
    {
        try {
            return $this->json(['status' => 'AVAILABLE', 'receipt' => $this->payments->adminReceiptDetail($this->sessionToken(), $receiptId)]);
        } catch (DomainException) {
            return $this->json(['status' => 'NOT_AVAILABLE'], 404);
        }
    }

    private function reviewReceipt(string $receiptId): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        $decision = $this->postString('decision');
        if (!in_array($decision, ['VERIFY', 'REJECT'], true)) {
            return $this->json(['status' => 'INVALID_DECISION'], 400);
        }
        try {
            $this->payments->reviewReceipt($this->sessionToken(), $receiptId, $decision === 'VERIFY', $this->postString('reason_code'));
            return $this->json(['status' => $decision === 'VERIFY' ? 'RECEIPT_VERIFIED' : 'RECEIPT_REJECTED']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function validPost(): bool
    {
        $token = $this->sessionToken();
        $csrf = $_POST['_csrf'] ?? '';
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $expected = parse_url($this->applicationUrl);
        $actual = parse_url(is_string($origin) ? $origin : '');
        if (!is_string($csrf) || !is_array($expected) || !is_array($actual)
            || !isset($expected['scheme'], $expected['host'], $actual['scheme'], $actual['host'])) {
            return false;
        }
        $expectedPort = $expected['port'] ?? (strtolower($expected['scheme']) === 'https' ? 443 : 80);
        $actualPort = $actual['port'] ?? (strtolower($actual['scheme']) === 'https' ? 443 : 80);
        if (strtolower($expected['scheme']) !== strtolower($actual['scheme'])
            || strtolower($expected['host']) !== strtolower($actual['host']) || $expectedPort !== $actualPort) {
            return false;
        }
        return $this->sessions->verifyCsrf($token, $csrf);
    }

    private function sessionToken(): string
    {
        $token = $_COOKIE[SessionCookie::name($this->https)] ?? '';
        return is_string($token) ? $token : '';
    }

    private function postString(string $key): string
    {
        $value = $_POST[$key] ?? '';
        return is_string($value) && strlen($value) <= 12000 ? trim($value) : '';
    }

    private function postInt(string $key): int
    {
        $value = $_POST[$key] ?? null;
        if (is_int($value)) return $value;
        if (is_string($value) && preg_match('/\A[0-9]{1,16}\z/D', $value) === 1) return (int) $value;
        return 0;
    }

    /** @return array<string, string> */
    private function privateHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status = 200): Response
    {
        return new Response(json_encode($payload, JSON_THROW_ON_ERROR), $status, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
