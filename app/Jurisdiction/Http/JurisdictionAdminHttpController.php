<?php

declare(strict_types=1);

namespace Talyvane\Jurisdiction\Http;

use DomainException;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Identity\Session\SessionCookie;
use Talyvane\Identity\Session\SessionService;
use Talyvane\Jurisdiction\JurisdictionPolicyLifecycleService;
use Talyvane\Jurisdiction\ReferenceDataImportService;
use Talyvane\Jurisdiction\Presentation\JurisdictionAdminRenderer;

final class JurisdictionAdminHttpController
{
    private bool $https;

    public function __construct(
        private readonly JurisdictionPolicyLifecycleService $policies,
        private readonly ReferenceDataImportService $imports,
        private readonly SessionService $sessions,
        private readonly string $applicationUrl,
    ) {
        $parts = parse_url($applicationUrl);
        $this->https = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    public function register(Router $router): void
    {
        $router->get('/admin/jurisdiction', fn (Request $request): Response => $this->workspace());
        $router->get('/admin/jurisdiction/policies', fn (Request $request): Response => $this->listPolicies());
        $router->get('/admin/reference-data/imports', fn (Request $request): Response => $this->listImports());
        $router->post('/admin/jurisdiction/policies', fn (Request $request): Response => $this->createPolicy());
        $router->post('/admin/jurisdiction/policies/{policy_id}/submit', fn (Request $request): Response => $this->submitPolicy($request->routeParameter('policy_id') ?? ''));
        $router->post('/admin/jurisdiction/policies/{policy_id}/approve', fn (Request $request): Response => $this->approvePolicy($request->routeParameter('policy_id') ?? ''));
        $router->post('/admin/jurisdiction/policies/{policy_id}/suspend', fn (Request $request): Response => $this->suspendPolicy($request->routeParameter('policy_id') ?? ''));
        $router->post('/admin/jurisdiction/policies/{policy_id}/expire', fn (Request $request): Response => $this->expirePolicy($request->routeParameter('policy_id') ?? ''));
        $router->post('/admin/reference-data/imports', fn (Request $request): Response => $this->stageImport());
        $router->post('/admin/reference-data/imports/{import_id}/approve', fn (Request $request): Response => $this->approveImport($request->routeParameter('import_id') ?? ''));
        $router->post('/admin/reference-data/imports/{import_id}/promote', fn (Request $request): Response => $this->promoteImport($request->routeParameter('import_id') ?? ''));
    }

    private function workspace(): Response
    {
        $token = $this->sessionToken();
        if ($token === '') {
            return Response::text('Authentication required.', 401, $this->privateHeaders());
        }
        try {
            $policies = $this->policies->adminList($token);
            $imports = $this->imports->adminList($token);
            $csrf = $this->sessions->issueCsrfToken($token);
            if (!is_string($csrf) || $csrf === '') {
                return Response::text('A fresh session CSRF token is required.', 403, $this->privateHeaders());
            }
            return Response::html(
                (new JurisdictionAdminRenderer())->render($policies, $imports, $csrf),
                200,
                $this->privateHeaders()
            );
        } catch (DomainException) {
            return Response::text('Access denied.', 403, $this->privateHeaders());
        }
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

    private function listPolicies(): Response
    {
        try {
            return $this->json(['status' => 'AVAILABLE', 'policies' => $this->policies->adminList($this->sessionToken())]);
        } catch (DomainException) {
            return $this->json(['status' => 'NOT_AVAILABLE'], 403);
        }
    }

    private function listImports(): Response
    {
        try {
            return $this->json(['status' => 'AVAILABLE', 'imports' => $this->imports->adminList($this->sessionToken())]);
        } catch (DomainException) {
            return $this->json(['status' => 'NOT_AVAILABLE'], 403);
        }
    }

    private function createPolicy(): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $id = $this->policies->createDraft(
                $this->sessionToken(),
                $this->postString('jurisdiction_code'),
                $this->postString('jurisdiction_level'),
                $this->postString('service_code'),
                $this->postString('effective_from'),
                $this->postString('effective_until') ?: null,
                $this->postString('legal_evidence_reference'),
                $this->postString('evidence_expires_at'),
                $this->postString('reason'),
            );
            return $this->json(['status' => 'POLICY_DRAFT_CREATED', 'policy_id' => $id], 201);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function submitPolicy(string $id): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->policies->submitForReview($this->sessionToken(), $id, $this->postString('reason'));
            return $this->json(['status' => 'POLICY_SUBMITTED_FOR_REVIEW']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function approvePolicy(string $id): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->policies->approve($this->sessionToken(), $id, $this->postString('reason'));
            return $this->json(['status' => 'POLICY_APPROVED']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function suspendPolicy(string $id): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->policies->suspend($this->sessionToken(), $id, $this->postString('reason'));
            return $this->json(['status' => 'POLICY_SUSPENDED']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function expirePolicy(string $id): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->policies->expire($this->sessionToken(), $id, $this->postString('reason'));
            return $this->json(['status' => 'POLICY_EXPIRED']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function stageImport(): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        $upload = $_FILES['source_artifact'] ?? null;
        if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])
            || !is_int($upload['size'] ?? null) || $upload['size'] < 1 || $upload['size'] > 25 * 1024 * 1024) {
            return $this->json(['status' => 'INVALID_SOURCE_ARTIFACT'], 400);
        }
        $artifact = file_get_contents($upload['tmp_name']);
        $recordsJson = $_POST['records_json'] ?? null;
        if (!is_string($artifact) || !is_string($recordsJson) || strlen($recordsJson) > 5 * 1024 * 1024) {
            return $this->json(['status' => 'INVALID_IMPORT_PAYLOAD'], 400);
        }
        try {
            $records = json_decode($recordsJson, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($records) || !array_is_list($records)) {
                return $this->json(['status' => 'INVALID_IMPORT_RECORDS'], 400);
            }
            $manifest = [
                'dataset_key' => $this->postString('dataset_key'),
                'dataset_mode' => $this->postString('dataset_mode'),
                'schema_version' => $this->postString('schema_version'),
                'source_url' => $this->postString('source_url'),
                'source_publisher' => $this->postString('source_publisher'),
                'upstream_release' => $this->postString('upstream_release'),
                'retrieved_at' => $this->postString('retrieved_at'),
                'source_sha256' => $this->postString('source_sha256'),
                'normalized_records_sha256' => $this->postString('normalized_records_sha256'),
                'license_id' => $this->postString('license_id'),
                'license_url' => $this->postString('license_url'),
                'attribution_text' => $this->postString('attribution_text'),
                'importer_version' => $this->postString('importer_version'),
                'source_revision' => $this->postString('source_revision'),
            ];
            $id = $this->imports->stage($this->sessionToken(), $manifest, $artifact, $records);
            return $this->json(['status' => 'REFERENCE_IMPORT_STAGED', 'import_id' => $id], 201);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        } catch (\JsonException) {
            return $this->json(['status' => 'INVALID_IMPORT_RECORDS'], 400);
        }
    }

    private function approveImport(string $id): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->imports->approve($this->sessionToken(), $id, $this->postString('reason'));
            return $this->json(['status' => 'REFERENCE_IMPORT_APPROVED']);
        } catch (DomainException $exception) {
            return $this->json(['status' => 'REQUEST_REJECTED', 'message' => $exception->getMessage()], 403);
        }
    }

    private function promoteImport(string $id): Response
    {
        if (!$this->validPost()) return $this->json(['status' => 'REQUEST_REJECTED'], 403);
        try {
            $this->imports->promote($this->sessionToken(), $id, $this->postString('reason'));
            return $this->json(['status' => 'REFERENCE_IMPORT_PROMOTED']);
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
        return strtolower($expected['scheme']) === strtolower($actual['scheme'])
            && strtolower($expected['host']) === strtolower($actual['host'])
            && $expectedPort === $actualPort
            && $this->sessions->verifyCsrf($token, $csrf);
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
