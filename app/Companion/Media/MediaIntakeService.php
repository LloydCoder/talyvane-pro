<?php

declare(strict_types=1);

namespace Talyvane\Companion\Media;

use PDO;
use RuntimeException;
use Talyvane\Identity\Authorization\AuthorizationService;
use Talyvane\Identity\Session\SessionService;

final class MediaIntakeService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SessionService $sessions,
        private readonly AuthorizationService $authorization,
        private readonly string $storageRoot,
        private readonly string $publicRoot,
        private readonly MediaUploadPolicy $policy = new MediaUploadPolicy(),
    ) {
    }

    public function ingestUploadedFile(string $sessionToken, string $temporaryPath, ?int $now = null): ?string
    {
        $now ??= time();
        $actor = $this->sessions->authenticate($sessionToken, $now);
        if ($actor === null || !$this->authorization->allows(
            $actor->userId,
            'profile.manage',
            ['owner_id' => $actor->userId],
            $actor->authLevel
        ) || !is_uploaded_file($temporaryPath)) {
            return null;
        }

        $bytes = filesize($temporaryPath);
        if (!is_int($bytes) || $bytes < 1 || $bytes > MediaUploadPolicy::MAX_BYTES) {
            return null;
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($temporaryPath);
        $image = @getimagesize($temporaryPath);
        if (!is_string($mime) || !is_array($image)
            || !isset($image[0], $image[1], $image['mime'])
            || $image['mime'] !== $mime
            || !$this->policy->allows($mime, $bytes, (int) $image[0], (int) $image[1])) {
            return null;
        }

        // Re-encoding is mandatory: no original filename or EXIF/GPS metadata is retained.
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return null;
        }
        $raw = file_get_contents($temporaryPath);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = @imagecreatefromstring($raw);
        unset($raw);
        if (!$decoded instanceof \GdImage) {
            return null;
        }

        $storageRoot = $this->preparePrivateStorage();
        if ($storageRoot === null) {
            imagedestroy($decoded);
            return null;
        }

        $id = self::uuid();
        $key = 'assets/' . $id . '.jpg';
        $destination = $storageRoot . DIRECTORY_SEPARATOR . $key;
        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            imagedestroy($decoded);
            return null;
        }

        $written = @imagejpeg($decoded, $destination, 88);
        imagedestroy($decoded);
        if (!$written || !is_file($destination)) {
            @unlink($destination);
            return null;
        }
        @chmod($destination, 0600);
        $digest = hash_file('sha256', $destination);
        $storedBytes = filesize($destination);
        if (!is_string($digest) || !is_int($storedBytes) || $storedBytes < 1) {
            @unlink($destination);
            return null;
        }

        try {
            $insert = $this->pdo->prepare(
                "INSERT INTO media_assets
                    (id, uploader_user_id, storage_key, content_sha256, detected_mime, byte_size,
                     width, height, scan_status, moderation_status, retention_status, created_at)
                 VALUES (:id, :uploader, :key, :hash, 'image/jpeg', :bytes, :width, :height,
                         'PENDING', 'PENDING', 'ACTIVE', :created)"
            );
            $insert->execute([
                'id' => $id,
                'uploader' => $actor->userId,
                'key' => $key,
                'hash' => $digest,
                'bytes' => $storedBytes,
                'width' => (int) $image[0],
                'height' => (int) $image[1],
                'created' => gmdate('Y-m-d H:i:s', $now),
            ]);
        } catch (\Throwable $exception) {
            @unlink($destination);
            throw $exception;
        }

        return $id;
    }

    private function preparePrivateStorage(): ?string
    {
        if ($this->storageRoot === '' || $this->publicRoot === '') {
            return null;
        }
        if (!is_dir($this->storageRoot) && !mkdir($this->storageRoot, 0700, true) && !is_dir($this->storageRoot)) {
            return null;
        }
        $storage = realpath($this->storageRoot);
        $public = realpath($this->publicRoot);
        if (!is_string($storage) || !is_string($public)) {
            return null;
        }
        $storagePrefix = rtrim($storage, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $publicPrefix = rtrim($public, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($storage === $public || str_starts_with($storagePrefix, $publicPrefix)) {
            return null;
        }
        @chmod($storage, 0700);
        return $storage;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
