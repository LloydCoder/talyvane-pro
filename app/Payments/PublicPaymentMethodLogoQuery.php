<?php

declare(strict_types=1);

namespace Talyvane\Payments;

use DateTimeImmutable;
use PDO;
use Talyvane\Jurisdiction\JurisdictionPolicyService;

final class PublicPaymentMethodLogoQuery
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $publicRoot,
    ) {
    }

    /** @return list<array{method_code:string,provider_name:string,asset_url:string,alt_text:string}> */
    public function approved(string $jurisdiction, string $legalEntity, string $activityScope, ?int $now = null): array
    {
        $now ??= time();
        if (preg_match('/\A[A-Z]{2}\z/D', $jurisdiction) !== 1
            || trim($legalEntity) === '' || strlen($legalEntity) > 190
            || trim($activityScope) === '' || strlen($activityScope) > 500) {
            return [];
        }
        $timestamp = gmdate('Y-m-d H:i:s', $now);
        $jurisdictionDecision = (new JurisdictionPolicyService($this->pdo))->evaluate(
            $jurisdiction,
            'PAYMENTS',
            new DateTimeImmutable('@' . $now)
        );
        if ($jurisdictionDecision['allowed'] !== true) {
            return [];
        }
        $query = $this->pdo->prepare(
            "SELECT method_code, provider_name, logo_asset_path, logo_alt_text, logo_asset_sha256
             FROM payment_method_approvals
             WHERE jurisdiction_code = :jurisdiction AND legal_entity = :entity
               AND activity_scope = :activity AND status = 'APPROVED'
               AND effective_at <= :effective_now AND expires_at > :expires_now
               AND logo_asset_path IS NOT NULL AND logo_alt_text IS NOT NULL
               AND logo_asset_sha256 IS NOT NULL AND logo_license_reference IS NOT NULL
             ORDER BY method_code, provider_name LIMIT 24"
        );
        $query->execute([
            'jurisdiction' => $jurisdiction, 'entity' => $legalEntity, 'activity' => $activityScope,
            'effective_now' => $timestamp, 'expires_now' => $timestamp,
        ]);

        $root = realpath($this->publicRoot);
        if (!is_string($root) || !is_dir($root)) return [];
        $methods = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $asset = $row['logo_asset_path'] ?? null;
            $alt = $row['logo_alt_text'] ?? null;
            $expectedHash = $row['logo_asset_sha256'] ?? null;
            if (!is_string($asset) || !is_string($alt) || !is_string($expectedHash)
                || preg_match('/\A\/assets\/payment-methods\/[a-z0-9][a-z0-9._-]{0,127}\.(?:png|webp)\z/D', $asset) !== 1
                || preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) !== 1
                || trim($alt) === '' || strlen($alt) > 160) {
                continue;
            }
            $path = realpath(rtrim($root, DIRECTORY_SEPARATOR) . $asset);
            if (!is_string($path)
                || !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
                || !is_file($path)) {
                continue;
            }
            $actualHash = hash_file('sha256', $path);
            $mime = function_exists('mime_content_type') ? mime_content_type($path) : false;
            $expectedMime = str_ends_with($asset, '.png') ? 'image/png' : 'image/webp';
            $bytes = filesize($path);
            $imageInfo = @getimagesize($path);
            if (!is_string($actualHash) || !hash_equals($expectedHash, $actualHash) || $mime !== $expectedMime
                || !is_int($bytes) || $bytes < 1 || $bytes > 524288
                || !is_array($imageInfo) || (int) ($imageInfo[0] ?? 0) < 1 || (int) ($imageInfo[0] ?? 0) > 1600
                || (int) ($imageInfo[1] ?? 0) < 1 || (int) ($imageInfo[1] ?? 0) > 500) {
                continue;
            }
            $methods[] = [
                'method_code' => (string) $row['method_code'],
                'provider_name' => (string) $row['provider_name'],
                'asset_url' => $asset,
                'alt_text' => $alt,
            ];
        }
        return $methods;
    }
}
