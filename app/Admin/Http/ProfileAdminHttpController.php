<?php

declare(strict_types=1);

namespace Talyvane\Admin\Http;

use Talyvane\Companion\Media\MediaRenditionService;
use Talyvane\Companion\Media\MediaReviewService;
use Talyvane\Companion\Profile\ProfileBadgeService;
use Talyvane\Companion\Profile\ProfileCategoryService;
use Talyvane\Companion\Profile\ProfileComplianceService;
use Talyvane\Companion\Profile\ProfileModerationService;
use Talyvane\Companion\Profile\ProfilePublicationService;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Identity\Session\SessionCookie;
use Talyvane\Identity\Session\SessionService;

final class ProfileAdminHttpController
{
    private bool $https;

    public function __construct(
        private readonly SessionService $sessions,
        private readonly ProfileModerationService $moderation,
        private readonly ProfilePublicationService $publication,
        private readonly ProfileComplianceService $compliance,
        private readonly ProfileBadgeService $badges,
        private readonly ProfileCategoryService $categories,
        private readonly MediaReviewService $mediaReview,
        private readonly MediaRenditionService $renditions,
        private readonly string $applicationUrl,
    ) {
        $parts = parse_url($applicationUrl);
        $this->https = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    public function register(Router $router): void
    {
        $router->get('/admin/profile-queue', fn (Request $request): Response => $this->queue());
        $router->post('/admin/profile/assign', fn (Request $request): Response => $this->assign());
        $router->post('/admin/profile/decision', fn (Request $request): Response => $this->decision());
        $router->post('/admin/profile/jurisdiction', fn (Request $request): Response => $this->jurisdiction());
        $router->post('/admin/profile/publish', fn (Request $request): Response => $this->publish());
        $router->post('/admin/profile/badge/assign', fn (Request $request): Response => $this->assignBadge());
        $router->post('/admin/profile/badge/revoke', fn (Request $request): Response => $this->revokeBadge());
        $router->post('/admin/profile/category/approve', fn (Request $request): Response => $this->approveCategory());
        $router->post('/admin/media/scan', fn (Request $request): Response => $this->recordMediaScan());
        $router->post('/admin/media/approve', fn (Request $request): Response => $this->approveMedia());
        $router->post('/admin/media/rendition', fn (Request $request): Response => $this->createRendition());
    }

    private function queue(): Response
    {
        $token = $this->sessionToken();
        if ($this->sessions->authenticate($token) === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        $cases = $this->moderation->queue($token);
        if ($cases === null) {
            return $this->json(['status' => 'ACCESS_DENIED'], 403);
        }
        return $this->json(['status' => 'QUEUE_LOADED', 'cases' => $cases]);
    }

    private function assign(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $case = $this->postString('case_id');
        $reviewer = $this->postString('reviewer_user_id');
        if ($case === null || $reviewer === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->moderation->assignCase($this->sessionToken(), $case, $reviewer);
        return $this->json(['status' => $ok ? 'CASE_ASSIGNED' : 'CASE_ASSIGNMENT_REJECTED'], $ok ? 200 : 409);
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
        $ok = $this->moderation->decide(
            $this->sessionToken(),
            $case,
            $decision,
            $reason,
            $this->postString('private_note')
        );
        return $this->json(['status' => $ok ? 'MODERATION_DECISION_RECORDED' : 'MODERATION_DECISION_REJECTED'], $ok ? 200 : 409);
    }

    private function jurisdiction(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profile = $this->postString('profile_id');
        $decision = $this->postString('decision');
        $reason = $this->postString('reason_code');
        if ($profile === null || $decision === null || $reason === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->compliance->decideJurisdiction($this->sessionToken(), $profile, $decision, $reason);
        return $this->json(['status' => $ok ? 'JURISDICTION_DECISION_RECORDED' : 'JURISDICTION_DECISION_REJECTED'], $ok ? 200 : 409);
    }

    private function publish(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profile = $this->postString('profile_id');
        if ($profile === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->publication->publish($this->sessionToken(), $profile);
        return $this->json(['status' => $ok ? 'PROFILE_PUBLISHED' : 'PUBLICATION_BLOCKED'], $ok ? 200 : 409);
    }

    private function assignBadge(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profile = $this->postString('profile_id');
        $badge = $this->postString('badge_key');
        $reason = $this->postString('reason_code');
        if ($profile === null || $badge === null || $reason === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->badges->assign($this->sessionToken(), $profile, $badge, $reason, $this->postString('expires_at'));
        return $this->json(['status' => $ok ? 'BADGE_ASSIGNED' : 'BADGE_ASSIGNMENT_REJECTED'], $ok ? 200 : 409);
    }

    private function revokeBadge(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profile = $this->postString('profile_id');
        $badge = $this->postString('badge_key');
        if ($profile === null || $badge === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->badges->revoke($this->sessionToken(), $profile, $badge);
        return $this->json(['status' => $ok ? 'BADGE_REVOKED' : 'BADGE_REVOCATION_REJECTED'], $ok ? 200 : 409);
    }

    private function approveCategory(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profile = $this->postString('profile_id');
        $case = $this->postString('case_id');
        $category = $this->postInt('category_id');
        if ($profile === null || $case === null || $category === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->categories->approve($this->sessionToken(), $profile, $category, $case);
        return $this->json(['status' => $ok ? 'CATEGORY_APPROVED' : 'CATEGORY_APPROVAL_REJECTED'], $ok ? 200 : 409);
    }

    private function recordMediaScan(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $asset = $this->postString('asset_id');
        $result = $this->postString('result');
        $reason = $this->postString('reason_code');
        if ($asset === null || $result === null || $reason === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->mediaReview->recordScanResult($this->sessionToken(), $asset, $result, $reason);
        return $this->json(['status' => $ok ? 'MEDIA_SCAN_RECORDED' : 'MEDIA_SCAN_REJECTED'], $ok ? 200 : 409);
    }

    private function approveMedia(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $asset = $this->postString('asset_id');
        $reason = $this->postString('reason_code');
        if ($asset === null || $reason === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->mediaReview->approve($this->sessionToken(), $asset, $reason);
        return $this->json(['status' => $ok ? 'MEDIA_APPROVED' : 'MEDIA_APPROVAL_REJECTED'], $ok ? 200 : 409);
    }

    private function createRendition(): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $asset = $this->postString('asset_id');
        if ($asset === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $id = $this->renditions->createPublicRendition($this->sessionToken(), $asset);
        return $this->json(['status' => $id === null ? 'RENDITION_REJECTED' : 'PUBLIC_RENDITION_CREATED', 'rendition_id' => $id], $id === null ? 409 : 201);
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

    private function postInt(string $key): ?int
    {
        $value = filter_var($_POST[$key] ?? null, FILTER_VALIDATE_INT);
        return is_int($value) ? $value : null;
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
