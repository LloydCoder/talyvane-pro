<?php

declare(strict_types=1);

namespace Talyvane\Admin\Http;

use Talyvane\Companion\Media\MediaPreviewService;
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
        private readonly ?MediaPreviewService $mediaPreview = null,
    ) {
        $parts = parse_url($applicationUrl);
        $this->https = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    public function register(Router $router): void
    {
        $router->get('/admin/profile-queue', fn (Request $request): Response => $this->queuePage());
        $router->get('/admin/profile-queue/data', fn (Request $request): Response => $this->queueData());
        $router->get('/admin/media-queue', fn (Request $request): Response => $this->mediaQueuePage());
        $router->get('/admin/media/preview', fn (Request $request): Response => $this->mediaPreview());
        $router->post('/admin/profile/assign', fn (Request $request): Response => $this->assign());
        $router->post('/admin/profile/decision', fn (Request $request): Response => $this->decision());
        $router->post('/admin/profile/jurisdiction', fn (Request $request): Response => $this->jurisdiction());
        $router->post('/admin/profile/publish', fn (Request $request): Response => $this->publish());
        $router->post('/admin/profile/suspend', fn (Request $request): Response => $this->changeState('SUSPEND'));
        $router->post('/admin/profile/archive', fn (Request $request): Response => $this->changeState('ARCHIVE'));
        $router->post('/admin/profile/badge/assign', fn (Request $request): Response => $this->assignBadge());
        $router->post('/admin/profile/badge/revoke', fn (Request $request): Response => $this->revokeBadge());
        $router->post('/admin/profile/category/approve', fn (Request $request): Response => $this->approveCategory());
        $router->post('/admin/media/scan', fn (Request $request): Response => $this->recordMediaScan());
        $router->post('/admin/media/approve', fn (Request $request): Response => $this->approveMedia());
        $router->post('/admin/media/rendition', fn (Request $request): Response => $this->createRendition());
    }

    private function queuePage(): Response
    {
        $token = $this->sessionToken();
        if ($this->sessions->authenticate($token) === null) {
            return Response::text('Authentication required.', 401, $this->privateHeaders());
        }
        $cases = $this->moderation->queue($token);
        if ($cases === null) {
            return Response::text('Access denied.', 403, $this->privateHeaders());
        }

        $reviewers = $this->moderation->assignableReviewers($token);
        $rows = '';
        foreach ($cases as $case) {
            $caseId = htmlspecialchars((string) $case['case_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $slug = htmlspecialchars((string) $case['profile_slug'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $display = htmlspecialchars((string) $case['display_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $revision = htmlspecialchars((string) $case['revision_number'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $status = htmlspecialchars((string) $case['status'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $headline = htmlspecialchars((string) ($case['headline'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $biography = htmlspecialchars((string) ($case['biography'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $region = htmlspecialchars((string) ($case['region_label'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $country = htmlspecialchars((string) ($case['country_code'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $assignmentForm = '';
            if (is_array($reviewers) && $reviewers !== []) {
                $options = '';
                foreach ($reviewers as $reviewer) {
                    $reviewerId = htmlspecialchars($reviewer['user_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $reviewerEmail = htmlspecialchars($reviewer['email'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    $options .= '<option value="' . $reviewerId . '">' . $reviewerEmail . '</option>';
                }
                $assignmentForm = '<form class="assignment-form" action="/admin/profile/assign" method="post">'
                    . '<input type="hidden" name="case_id" value="' . $caseId . '">'
                    . '<label>Assign to verified MFA reviewer<select name="reviewer_user_id" required>' . $options . '</select></label>'
                    . '<button class="portal-secondary">Assign reviewer</button></form>';
            }
            $rows .= '<article class="profile-case"><div class="profile-case-heading"><div><h2>' . $display
                . '</h2><p>' . $slug . ' · Revision ' . $revision . '</p></div><span>' . $status . '</span></div>'
                . '<section class="profile-case-content"><h3>' . $headline . '</h3><p>' . $biography
                . '</p><p class="portal-muted">' . $region . ' · ' . $country . '</p></section>'
                . '<form class="moderation-form" action="/admin/profile/decision" method="post">'
                . '<input type="hidden" name="case_id" value="' . $caseId . '">'
                . '<label>Reason code<input name="reason_code" value="REVIEW_COMPLETE" maxlength="64" required pattern="[A-Z0-9_]{3,64}"></label>'
                . '<label>Private reviewer note<textarea name="private_note" rows="2" maxlength="2000"></textarea></label>'
                . '<div class="portal-actions"><button name="decision" value="APPROVE">Approve revision</button>'
                . '<button name="decision" value="REQUEST_CHANGES" class="portal-secondary">Request changes</button>'
                . '<button name="decision" value="REJECT" class="portal-danger">Reject revision</button></div></form>'
                . $assignmentForm . '</article>';
        }
        if ($rows === '') {
            $rows = '<p class="empty-state">No profile moderation cases are currently assigned to this account.</p>';
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>Profile moderation — Maison Privé</title>'
            . '<link rel="stylesheet" href="/assets/css/admin.css"><script src="/assets/js/admin-profile-queue.js" defer></script></head>'
            . '<body><main class="admin-content profile-queue-page"><a href="/admin">← Administration overview</a>'
            . '<p class="eyebrow">STAFF WORKSPACE</p><h1>Profile moderation queue</h1>'
            . '<p>Decisions apply to the submitted revision only. Publication remains a separate, gated operation.</p>'
            . '<p><a href="/admin/media-queue">Open private media review →</a></p>'
            . '<p id="queue-status" role="status" aria-live="polite"></p>' . $rows . '</main></body></html>';

        return Response::html($html, 200, $this->privateHeaders());
    }

    private function mediaQueuePage(): Response
    {
        $token = $this->sessionToken();
        if ($this->sessions->authenticate($token) === null) {
            return Response::text('Authentication required.', 401, $this->privateHeaders());
        }
        $assets = $this->mediaReview->queue($token);
        if ($assets === null) {
            return Response::text('Access denied.', 403, $this->privateHeaders());
        }

        $rows = '';
        foreach ($assets as $asset) {
            $id = htmlspecialchars((string) $asset['asset_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $case = htmlspecialchars((string) $asset['case_id'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $name = htmlspecialchars((string) $asset['display_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $slug = htmlspecialchars((string) $asset['profile_slug'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $alt = htmlspecialchars((string) $asset['alt_text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $state = htmlspecialchars((string) $asset['scan_status'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $preview = '/admin/media/preview?asset_id=' . rawurlencode((string) $asset['asset_id']);
            $rows .= '<article class="profile-case media-case"><div class="profile-case-heading"><div><h2>' . $name
                . '</h2><p>' . $slug . ' · ' . $state . '</p></div></div>'
                . '<img class="media-review-preview" src="' . $preview . '" alt="' . $alt . '" loading="lazy">'
                . '<p>' . $alt . '</p><p class="portal-muted">' . (int) $asset['width'] . ' × ' . (int) $asset['height']
                . ' px · ' . number_format((int) $asset['byte_size']) . ' bytes</p>';
            if ($asset['scan_status'] === 'PENDING') {
                $rows .= '<form class="media-review-form" action="/admin/media/scan" method="post">'
                    . '<input type="hidden" name="asset_id" value="' . $id . '">'
                    . '<input type="hidden" name="reason_code" value="MANUAL_IMAGE_INSPECTION">'
                    . '<div class="portal-actions"><button name="result" value="CLEAN">Mark image inspection clean</button>'
                    . '<button name="result" value="REJECTED" class="portal-danger">Reject image</button></div></form>';
            } elseif ($asset['scan_status'] === 'CLEAN') {
                $rows .= '<form class="media-approve-form" action="/admin/media/approve" method="post">'
                    . '<input type="hidden" name="asset_id" value="' . $id . '">'
                    . '<input type="hidden" name="reason_code" value="MEDIA_RIGHTS_AND_CONTENT_REVIEWED">'
                    . '<button>Approve for public-profile use</button></form>';
            }
            $rows .= '</article>';
        }
        if ($rows === '') {
            $rows = '<p class="empty-state">No media items are waiting for review.</p>';
        }
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>Media review — Maison Privé</title>'
            . '<link rel="stylesheet" href="/assets/css/admin.css"><script src="/assets/js/admin-media-queue.js" defer></script></head>'
            . '<body><main class="admin-content profile-queue-page"><a href="/admin">← Administration overview</a>'
            . '<p class="eyebrow">STAFF WORKSPACE</p><h1>Private media review</h1>'
            . '<p>Images are private, re-encoded JPEGs. This is a manual content inspection workflow, not an antivirus scan service.</p>'
            . '<p id="media-queue-status" role="status" aria-live="polite"></p>' . $rows . '</main></body></html>';
        return Response::html($html, 200, $this->privateHeaders());
    }

    private function mediaPreview(): Response
    {
        if ($this->mediaPreview === null) {
            return Response::text('Not found.', 404, $this->privateHeaders());
        }
        $assetId = $_GET['asset_id'] ?? '';
        if (!is_string($assetId)) {
            return Response::text('Not found.', 404, $this->privateHeaders());
        }
        $result = $this->mediaPreview->readForReviewer($this->sessionToken(), $assetId);
        if ($result === null) {
            return Response::text('Not found.', 404, $this->privateHeaders());
        }
        return new Response($result['body'], 200, [
            'Content-Type' => $result['mime'],
            'Content-Length' => (string) strlen($result['body']),
            'Content-Disposition' => 'inline; filename="review.jpg"',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function queueData(): Response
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

    private function changeState(string $action): Response
    {
        if (!$this->validPost()) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profile = $this->postString('profile_id');
        $reason = $this->postString('reason_code');
        if ($profile === null || $reason === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->moderation->suspendOrArchive($this->sessionToken(), $profile, $action, $reason);
        return $this->json(['status' => $ok ? 'PROFILE_' . $action . 'D' : 'PROFILE_STATE_CHANGE_REJECTED'], $ok ? 200 : 409);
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
    /** @return array<string, string> */
    private function privateHeaders(): array
    {
        return ['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache', 'X-Robots-Tag' => 'noindex, nofollow'];
    }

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
