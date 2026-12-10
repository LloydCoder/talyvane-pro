<?php

declare(strict_types=1);

namespace Talyvane\Companion\Http;

use RuntimeException;
use Talyvane\Companion\Media\MediaIntakeService;
use Talyvane\Companion\Media\MediaRightsService;
use Talyvane\Companion\Profile\CompanionProfileService;
use Talyvane\Companion\Profile\ProfileCategoryService;
use Talyvane\Companion\Profile\ProfileConsentService;
use Talyvane\Companion\Profile\ProfileMediaService;
use Talyvane\Companion\Profile\ProfileAgencyAffiliationService;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Identity\Session\SessionCookie;
use Talyvane\Identity\Session\SessionService;

final class CompanionProfileHttpController
{
    private bool $https;

    public function __construct(
        private readonly CompanionProfileService $profiles,
        private readonly ProfileConsentService $consent,
        private readonly ProfileCategoryService $categories,
        private readonly MediaIntakeService $mediaIntake,
        private readonly MediaRightsService $mediaRights,
        private readonly ProfileMediaService $profileMedia,\n        private readonly ProfileAgencyAffiliationService $agencyAffiliations,
        private readonly SessionService $sessions,
        private readonly string $applicationUrl,
    ) {
        $parts = parse_url($applicationUrl);
        $this->https = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    public function register(Router $router): void
    {
        $router->get('/companion/profile', fn (Request $request): Response => $this->page());
        $router->get('/companion/profile/data', fn (Request $request): Response => $this->show());
        $router->post('/companion/profile/create', fn (Request $request): Response => $this->create());
        $router->post('/companion/profile/save', fn (Request $request): Response => $this->save());
        $router->post('/companion/profile/submit', fn (Request $request): Response => $this->submit());
        $router->post('/companion/profile/withdraw', fn (Request $request): Response => $this->withdraw());
        $router->post('/companion/profile/consent/grant', fn (Request $request): Response => $this->grantConsent());
        $router->post('/companion/profile/consent/revoke', fn (Request $request): Response => $this->revokeConsent());
        $router->post('/companion/profile/media/upload', fn (Request $request): Response => $this->uploadMedia());
        $router->post('/companion/profile/media/rights/grant', fn (Request $request): Response => $this->grantMediaRights());
        $router->post('/companion/profile/media/rights/revoke', fn (Request $request): Response => $this->revokeMediaRights());
        $router->post('/companion/profile/media/attach', fn (Request $request): Response => $this->attachMedia());
        $router->post('/companion/profile/categories/request', fn (Request $request): Response => $this->requestCategory());\n        $router->post('/companion/profile/agency/invite', fn (Request $request): Response => $this->inviteAgency());\n        $router->post('/companion/profile/agency/revoke', fn (Request $request): Response => $this->revokeAgency());\n        $router->post('/agency/profile-affiliation/accept', fn (Request $request): Response => $this->acceptAgencyInvitation());\n        $router->post('/agency/profile-affiliation/revoke', fn (Request $request): Response => $this->revokeAgencyAffiliation());
    }

    private function page(): Response
    {
        if ($this->sessions->authenticate($this->sessionToken()) === null) {
            return Response::text('Authentication required.', 401, $this->privateHeaders());
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow">'
            . '<title>Companion profile — Maison Privé</title>'
            . '<link rel="stylesheet" href="/assets/css/site.css">'
            . '<link rel="stylesheet" href="/assets/css/companion-portal.css">'
            . '<script src="/assets/js/companion-profile.js" defer></script></head><body>'
            . '<main class="companion-portal"><a href="/" class="portal-brand">MAISON PRIVÉ</a>'
            . '<p class="eyebrow">PRIVATE COMPANION PORTAL</p><h1>Your profile</h1>'
            . '<p class="portal-intro">Manage your profile draft, publication permission and media rights. Nothing is public until every required review is complete.</p>'
            . '<p id="portal-status" class="portal-status" role="status" aria-live="polite">Loading your profile…</p>'
            . '<section class="portal-panel"><h2>Profile details</h2>'
            . '<form id="profile-form">'
            . '<input type="hidden" name="profile_id" id="profile-id">'
            . '<label>Display name<input name="display_name" id="display-name" maxlength="100" required></label>'
            . '<label>Headline<input name="headline" id="headline" maxlength="180"></label>'
            . '<label>Biography<textarea name="biography" id="biography" rows="6" maxlength="4000"></textarea></label>'
            . '<div class="portal-fields"><label>Broad region<input name="region_label" id="region-label" maxlength="100"></label>'
            . '<label>Country code<input name="country_code" id="country-code" maxlength="2" pattern="[A-Za-z]{2}" required></label></div>'
            . '<button type="submit" class="portal-primary">Save draft</button></form>'
            . '<div class="portal-actions"><button type="button" id="submit-profile">Submit for review</button>'
            . '<button type="button" id="withdraw-profile" class="portal-secondary">Withdraw profile</button></div>'
            . '<p id="profile-state" class="portal-muted">Profile status: not loaded</p></section>'
            . '<section class="portal-panel"><h2>Publication consent</h2>'
            . '<p>Consent is separate from identity checks and can be withdrawn at any time. Withdrawal immediately blocks public profile delivery.</p>'
            . '<div class="portal-actions"><button type="button" id="grant-consent">Grant publication consent</button>'
            . '<button type="button" id="revoke-consent" class="portal-secondary">Withdraw consent</button></div></section>'
            . '<section class="portal-panel"><h2>Profile media</h2>'
            . '<p>Uploads are re-encoded, stored privately and quarantined. Public use requires a separate rights grant, review and approved rendition.</p>'
            . '<form id="media-upload-form" enctype="multipart/form-data"><label>Image file<input type="file" name="media" accept="image/jpeg,image/png,image/webp" required></label>'
            . '<button type="submit">Upload to private quarantine</button></form>'
            . '<p id="media-asset-state" class="portal-muted">No new asset uploaded.</p>'
            . '<label>Image alt text<input id="media-alt-text" maxlength="180"></label>'
            . '<div class="portal-actions"><button type="button" id="grant-media-rights">Grant public-profile image permission</button>'
            . '<button type="button" id="attach-media">Attach to submitted revision</button></div>'
            . '<p class="portal-muted">The image will not be displayed publicly until staff review, rights checks, profile approval and publication eligibility are complete.</p></section>'
            . '<section class="portal-panel"><h2>Category requests</h2>'
            . '<p>Categories are reviewed before appearing on a public profile. Ask the concierge team for the available category list.</p></section>'
            . '</main></body></html>';

        return Response::html($html, 200, $this->privateHeaders());
    }

    private function show(): Response
    {
        $token = $this->sessionToken();
        if ($this->sessions->authenticate($token) === null) {
            return $this->json(['status' => 'AUTHENTICATION_REQUIRED'], 401);
        }
        $profile = $this->profiles->currentOwnedProfile($token);
        if ($profile === null) {
            return $this->json(['status' => 'PROFILE_NOT_FOUND'], 404);
        }

        return $this->json([
            'status' => 'PROFILE_FOUND',
            'profile' => [
                'id' => (string) $profile['id'],
                'slug' => (string) $profile['slug'],
                'lifecycle_state' => (string) $profile['lifecycle_state'],
                'display_name' => (string) $profile['display_name'],
                'headline' => (string) $profile['headline'],
                'biography' => (string) $profile['biography'],
                'region_label' => (string) $profile['region_label'],
                'country_code' => (string) $profile['country_code'],
                'publication_consent_at' => $profile['publication_consent_at'] === null ? null : (string) $profile['publication_consent_at'],
                'publication_consent_revoked_at' => $profile['publication_consent_revoked_at'] === null ? null : (string) $profile['publication_consent_revoked_at'],
                'jurisdiction_status' => (string) $profile['jurisdiction_status'],
                'published_at' => $profile['published_at'] === null ? null : (string) $profile['published_at'],
            ],
        ]);
    }

    private function create(): Response
    {
        $identity = $this->postIdentity();
        if ($identity === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        try {
            $id = $this->profiles->createDraft($this->sessionToken(), $this->profileInput());
            return $this->json(['status' => 'DRAFT_CREATED', 'profile_id' => $id], 201);
        } catch (RuntimeException) {
            return $this->json(['status' => 'PROFILE_CREATE_REJECTED'], 400);
        }
    }

    private function save(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $id = $this->postString('profile_id');
        if ($id === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $saved = $this->profiles->saveDraft($this->sessionToken(), $id, $this->profileInput());
            return $this->json(['status' => $saved ? 'DRAFT_SAVED' : 'PROFILE_UPDATE_REJECTED'], $saved ? 200 : 404);
        } catch (RuntimeException) {
            return $this->json(['status' => 'INVALID_PROFILE_CONTENT'], 400);
        }
    }

    private function submit(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $id = $this->postString('profile_id');
        if ($id === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $revision = $this->profiles->submit($this->sessionToken(), $id);
        return $this->json(
            ['status' => $revision === null ? 'PROFILE_SUBMISSION_REJECTED' : 'PROFILE_SUBMITTED', 'revision_id' => $revision],
            $revision === null ? 409 : 200
        );
    }

    private function withdraw(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $id = $this->postString('profile_id');
        if ($id === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $withdrawn = $this->profiles->withdraw($this->sessionToken(), $id);
        return $this->json(['status' => $withdrawn ? 'PROFILE_WITHDRAWN' : 'WITHDRAWAL_REJECTED'], $withdrawn ? 200 : 409);
    }

    private function grantConsent(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profileId = $this->postString('profile_id');
        $version = $this->postString('consent_version');
        if ($profileId === null || $version === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $granted = $this->consent->grant($this->sessionToken(), $profileId, $version);
        return $this->json(['status' => $granted ? 'PUBLICATION_CONSENT_RECORDED' : 'CONSENT_REJECTED'], $granted ? 200 : 409);
    }

    private function revokeConsent(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profileId = $this->postString('profile_id');
        $version = $this->postString('consent_version');
        if ($profileId === null || $version === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $revoked = $this->consent->revoke($this->sessionToken(), $profileId, $version);
        return $this->json(['status' => $revoked ? 'PUBLICATION_CONSENT_REVOKED' : 'CONSENT_REVOCATION_REJECTED'], $revoked ? 200 : 409);
    }

    private function uploadMedia(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $file = $_FILES['media'] ?? null;
        if (!is_array($file) || !isset($file['tmp_name'], $file['error'])
            || !is_string($file['tmp_name']) || (int) $file['error'] !== UPLOAD_ERR_OK) {
            return $this->json(['status' => 'INVALID_MEDIA_UPLOAD'], 400);
        }
        try {
            $assetId = $this->mediaIntake->ingestUploadedFile($this->sessionToken(), $file['tmp_name']);
        } catch (RuntimeException) {
            return $this->json(['status' => 'MEDIA_INTAKE_REJECTED'], 400);
        }
        return $this->json(
            ['status' => $assetId === null ? 'MEDIA_INTAKE_REJECTED' : 'MEDIA_QUARANTINED', 'asset_id' => $assetId],
            $assetId === null ? 422 : 201
        );
    }

    private function grantMediaRights(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $assetId = $this->postString('asset_id');
        if ($assetId === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $grantId = $this->mediaRights->grant(
                $this->sessionToken(),
                $assetId,
                $this->currentUserId(),
                'PROFILE_PUBLICATION',
                ['PUBLIC_PROFILE'],
                $this->postString('evidence_reference')
            );
            return $this->json(['status' => 'MEDIA_RIGHTS_GRANTED', 'grant_id' => $grantId], 201);
        } catch (RuntimeException) {
            return $this->json(['status' => 'MEDIA_RIGHTS_REJECTED'], 403);
        }
    }

    private function revokeMediaRights(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $grantId = $this->postString('grant_id');
        $reason = $this->postString('reason_code');
        if ($grantId === null || $reason === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $revoked = $this->mediaRights->revoke($this->sessionToken(), $grantId, $reason);
        return $this->json(['status' => $revoked ? 'MEDIA_RIGHTS_REVOKED' : 'MEDIA_RIGHTS_REVOCATION_REJECTED'], $revoked ? 200 : 409);
    }

    private function attachMedia(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profileId = $this->postString('profile_id');
        $assetId = $this->postString('asset_id');
        $grantId = $this->postString('grant_id');
        $alt = $this->postString('alt_text');
        if ($profileId === null || $assetId === null || $grantId === null || $alt === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        try {
            $association = $this->profileMedia->attach(
                $this->sessionToken(),
                $profileId,
                $assetId,
                $grantId,
                $alt,
                $this->postInt('sort_order') ?? 0,
                $this->postString('is_cover') === '1'
            );
            return $this->json(['status' => 'MEDIA_ATTACHED', 'association_id' => $association], 201);
        } catch (RuntimeException) {
            return $this->json(['status' => 'MEDIA_ASSOCIATION_REJECTED'], 403);
        }
    }

    private function inviteAgency(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profile = $this->postString('profile_id');
        $agency = $this->postString('agency_user_id');
        if ($profile === null || $agency === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $scope = ['profile.read'];
        if ($this->postString('allow_media_read') === '1') {
            $scope[] = 'profile.media.read';
        }
        $id = $this->agencyAffiliations->invite($this->sessionToken(), $profile, $agency, $scope);
        return $this->json(['status' => $id === null ? 'AGENCY_INVITATION_REJECTED' : 'AGENCY_INVITED', 'affiliation_id' => $id], $id === null ? 409 : 201);
    }

    private function revokeAgency(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $id = $this->postString('affiliation_id');
        if ($id === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->agencyAffiliations->revoke($this->sessionToken(), $id, 'OWNER_REVOKED');
        return $this->json(['status' => $ok ? 'AGENCY_ACCESS_REVOKED' : 'AGENCY_REVOCATION_REJECTED'], $ok ? 200 : 409);
    }

    private function acceptAgencyInvitation(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $id = $this->postString('affiliation_id');
        if ($id === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->agencyAffiliations->accept($this->sessionToken(), $id);
        return $this->json(['status' => $ok ? 'AGENCY_INVITATION_ACCEPTED' : 'AGENCY_ACCEPTANCE_REJECTED'], $ok ? 200 : 409);
    }

    private function revokeAgencyAffiliation(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $id = $this->postString('affiliation_id');
        $reason = $this->postString('reason_code');
        if ($id === null || $reason === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $ok = $this->agencyAffiliations->revoke($this->sessionToken(), $id, $reason);
        return $this->json(['status' => $ok ? 'AGENCY_ACCESS_REVOKED' : 'AGENCY_REVOCATION_REJECTED'], $ok ? 200 : 409);
    }

    private function requestCategory(): Response
    {
        if ($this->postIdentity() === null) {
            return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        }
        $profileId = $this->postString('profile_id');
        $categoryId = $this->postInt('category_id');
        if ($profileId === null || $categoryId === null) {
            return $this->json(['status' => 'INVALID_REQUEST'], 400);
        }
        $requested = $this->categories->request($this->sessionToken(), $profileId, $categoryId);
        return $this->json(['status' => $requested ? 'CATEGORY_REQUESTED' : 'CATEGORY_REQUEST_REJECTED'], $requested ? 200 : 409);
    }

    /** @return array<string, string> */
    private function profileInput(): array
    {
        return [
            'display_name' => $this->postString('display_name') ?? '',
            'headline' => $this->postString('headline') ?? '',
            'biography' => $this->postString('biography') ?? '',
            'region_label' => $this->postString('region_label') ?? '',
            'country_code' => $this->postString('country_code') ?? '',
        ];
    }

    private function postIdentity(): ?\Talyvane\Identity\Session\SessionIdentity
    {
        $token = $this->sessionToken();
        $identity = $this->sessions->authenticate($token);
        $submitted = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
        if ($identity === null || !is_string($submitted) || !$this->sameOrigin()
            || !$this->sessions->verifyCsrf($token, $submitted)) {
            return null;
        }
        return $identity;
    }

    private function currentUserId(): string
    {
        $identity = $this->sessions->authenticate($this->sessionToken());
        return $identity?->userId ?? '';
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

    /** @return array<string, string> */
    private function privateHeaders(): array
    {
        return ['Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache', 'X-Robots-Tag' => 'noindex, nofollow'];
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
