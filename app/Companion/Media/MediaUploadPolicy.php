<?php

declare(strict_types=1);

namespace Talyvane\Companion\Media;

final class MediaUploadPolicy
{
    public const MAX_BYTES = 10_485_760;
    public const MAX_DIMENSION = 5_000;
    public const MAX_PIXELS = 20_000_000;

    private const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function allows(string $detectedMime, int $bytes, int $width, int $height): bool
    {
        if (!in_array($detectedMime, self::ALLOWED_MIME_TYPES, true)
            || $bytes < 1
            || $bytes > self::MAX_BYTES
            || $width < 200
            || $height < 200
            || $width > self::MAX_DIMENSION
            || $height > self::MAX_DIMENSION) {
            return false;
        }

        return $width <= intdiv(self::MAX_PIXELS, $height);
    }
}
