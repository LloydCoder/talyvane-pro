<?php

declare(strict_types=1);

namespace Talyvane\Admin\Http;

use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Identity\Session\SessionCookie;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Identity\Verification\VerificationQueueService;
use Talyvane\Identity\Verification\VerificationService;

final class VerificationAdminHttpController
{
    private bool $https;

    public function __construct(
        private readonly SessionService $sessions,
        private readonly VerificationQueueService $queue,
        private readonly VerificationService $verification,
        private readonly string $applicationUrl,
    ) {
        $parts = parse_url($applicationUrl);
        $this->https = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    public function register(Router $router): void
    {
        $router->get('/admin/verification-queue', fn (Request $request): Response => $this->page());
        $router->get('/admin/verification-queue/data', fn (Request $request): Response => $this->data());
        $router->post('/admin/verification/assignment/request', fn (Request $request): Response => $this->requestAssignment());
        $router->post('/admin/verification/assignment/approve', fn (Request $request): Response => $this->approveAssignment());
        $router->post('/admin/verification/assignment/reject', fn (Request $request): Response => $this->rejectAssignment());
        $router->post('/admin/verification/decision', fn (Request $request): Response => $this->decision());
    }

    private function page(): Response
    {
        $token = $this->sessionToken();
        if ($this->sessions->authenticate($token) === null) {
            return Response::text('Authentication required.', 401, $this->privateHeaders());
        }
        $result = $this->queue->queue($token);
        $requests = $this->queue->pendingAssignmentRequests($token);
        if ($result === null && $requests === null) {
            return Response::text('Access denied.', 403, $this->privateHeaders());
        }
        $cases = $result['items'] ?? [];
        $rows = '';
        foreach ($cases as $case) {
            $caseId = htmlspecialchars($case['case_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $userId = htmlspecialchars($case['user_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $type = htmlspecialchars($case['verification_type'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $status = htmlspecialchars($case['status'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $provider = htmlspecialchars($case['provider'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $assigned = htmlspecialchars($case['assigned_reviewer_id'] ?? 'Unassigned', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $rows .= '<article class="profile-case"><h2>' . $type . ' verification · ' . $status . '</h2>'
                . '<p>Account reference: <code>' . $userId . '</code></p><p>Case: <code>' . $caseId . '</code></p>'
                . '<p>Provider: ' . $provider . ' · Reviewer: ' . $assigned . '</p>'
                . (empty($case['can_assign']) ? '' : '<form class="verification-assignment-form" action="/admin/verification/assignment/request" method="post">'
                    . '<input type="hidden" name="case_id" value="' . $caseId . '">'
                    . '<label>Reviewer user ID<input name="target_reviewer_id" maxlength="36" required></label>'
                    . '<button type="submit">Request reviewer assignment</button></form>')
                . (empty($case['can_review']) ? '' : '<form class="verification-decision-form" action="/admin/verification/decision" method="post">'
                    . '<input type="hidden" name="case_id" value="' . $caseId . '">'
                    . '<label>Reason code<input name="reason_code" value="MANUAL_REVIEW_COMPLETE" pattern="[A-Z0-9_]{3,64}" required></label>'
                    . '<label>Pass expiry (UTC)<input name="expires_at" type="datetime-local"></label>'
                    . '<div class="portal-actions"><button name="decision" value="PASSED">Pass</button>'
                    . '<button name="decision" value="NEEDS_REVIEW" class="portal-secondary">Needs review</button>'
                    . '<button name="decision" value="FAILED" class="portal-danger">Fail</button></div></form>') . '</article>';
        }
        if ($rows === '') {
            $rows = '<p class="empty-state">No verification cases are currently available to this reviewer.</p>';
        }

        $requestRows = '';
        foreach ($requests ?? [] as $request) {
            $id = htmlspecialchars($request['request_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $case = htmlspecialchars($request['case_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $target = htmlspecialchars($request['target_reviewer_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $requestRows .= '<article class="profile-case"><p>Case ' . $case . ' · Reviewer ' . $target . '</p>'
                . '<form class="assignment-approval-form" action="/admin/verification/assignment/approve" method="post">'
                . '<input type="hidden" name="request_id" value="' . $id . '"><button type="submit">Approve assignment</button></form>'
                . '<form class="assignment-rejection-form" action="/admin/verification/assignment/reject" method="post">'
                . '<input type="hidden" name="request_id" value="' . $id . '"><button type="submit" class="portal-danger">Reject assignment</button></form></article>';
        }
        if ($requestRows === '') {
            $requestRows = '<p class="empty-state">No pending dual-approval assignment requests.</p>';
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>Verification operations — Maison Privé</title>'
            . '<link rel="stylesheet" href="/assets/css/admin.css"><script src="/assets/js/admin-verification-queue.js" defer></script></head>'
            . '<body><main class="admin-content profile-queue-page"><a href="/admin">← Administration overview</a>'
            . '<p class="eyebrow">STAFF WORKSPACE</p><h1>Verification operations</h1>'
            . '<p>Only case metadata is shown here. Identity documents, selfies and raw provider evidence are not stored in this application.</p>'
            . '<p id="verification-status" role="status" aria-live="polite"></p><h2>Active verification queue</h2>' . $rows
            . '<h2>Dual-approval assignment requests</h2>' . $requestRows . '</main></body></html>';
        return Response::html($html, 200, $this->privateHeaders());
    }

    private function data(): Response
    {
        $token = $this->sessionToken();
        if ($this->sessions->authenticate($token) === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        $result = $this->queue->queue($token);
        if ($result === null) {
            return $this->json(['status' => 'ACCESS_DENIED'], 403);
        }
        return $this->json(['status' => 'QUEUE_LOADED', ...$result]);
    }

    private function requestAssignment(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $case = $this->postString('case_id');
        $target = $this->postString('target_reviewer_id');
        if ($case === null || $target === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $id = $this->queue->requestAssignment($this->sessionToken(), $case, $target);
        return $this->json(['status' => $id === null ? 'ASSIGNMENT_REQUEST_REJECTED' : 'ASSIGNMENT_REQUESTED', 'request_id' => $id], $id === null ? 409 : 201);
    }

    private function approveAssignment(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $id = $this->postString('request_id');
        if ($id === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->queue->approveAssignment($this->sessionToken(), $id);
        return $this->json(['status' => $ok ? 'ASSIGNMENT_APPROVED' : 'ASSIGNMENT_APPROVAL_REJECTED'], $ok ? 200 : 409);
    }

    private function rejectAssignment(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $id = $this->postString('request_id');
        if ($id === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->queue->rejectAssignment($this->sessionToken(), $id);
        return $this->json(['status' => $ok ? 'ASSIGNMENT_REJECTED' : 'ASSIGNMENT_REJECTION_FAILED'], $ok ? 200 : 409);
    }

    private function decision(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $case = $this->postString('case_id');
        $decision = $this->postString('decision');
        $reason = $this->postString('reason_code');
        if ($case === null || $decision === null || $reason === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $expiry = $this->postString('expires_at');
        if ($expiry !== null && $expiry !== '') {
            $date = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $expiry, new \DateTimeZone('UTC'));
            $expiry = $date === false ? null : $date->format('Y-m-d H:i:s');
        } else {
            $expiry = null;
        }
        $ok = $this->verification->recordManualDecision(
            $case,
            $this->sessionToken(),
            $decision,
            $reason,
            $expiry
        );
        return $this->json(['status' => $ok ? 'VERIFICATION_DECISION_RECORDED' : 'VERIFICATION_DECISION_REJECTED'], $ok ? 200 : 409);
    }

    private function validPost(): bool
    {
        $token = $this->sessionToken();
        $identity = $this->sessions->authenticate($token);
        $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
        return $identity !== null && is_string($csrf) && $this->sameOrigin()
            && $this->sessions->verifyCsrf($token, $csrf);
    }

    private function sessionToken(): string
    {
        $token = $_COOKIE[SessionCookie::name($this->https)] ?? '';
        return is_string($token) ? $token : '';
    }

    private function sameOrigin(): bool
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $expected = parse_url($this->applicationUrl);
        $actual = parse_url(is_string($origin) ? $origin : '');
        if (!is_array($expected) || !is_array($actual)
            || !isset($expected['scheme'], $expected['host'], $actual['scheme'], $actual['host'])) {
            return false;
        }
        $expectedPort = $expected['port'] ?? (strtolower($expected['scheme']) === 'https' ? 443 : 80);
        $actualPort = $actual['port'] ?? (strtolower($actual['scheme']) === 'https' ? 443 : 80);
        return strtolower($expected['scheme']) === strtolower($actual['scheme'])
            && strtolower($expected['host']) === strtolower($actual['host'])
            && $expectedPort === $actualPort
            && !isset($actual['user']) && !isset($actual['pass']);
    }

    private function postString(string $key): ?string
    {
        $value = $_POST[$key] ?? null;
        return is_string($value) && strlen($value) <= 4096 ? $value : null;
    }

    /** @return array<string, string> */
    private function privateHeaders(): array
    {
        return ['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache', 'X-Robots-Tag' => 'noindex, nofollow'];
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status = 200): Response
    {
        return new Response(
            json_encode($payload, JSON_THROW_ON_ERROR),
            $status,
            [
                'Content-Type' => 'application/json; charset=utf-8',
                'Cache-Control' => 'no-store, private',
                'Pragma' => 'no-cache',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]
        );
    }
}
