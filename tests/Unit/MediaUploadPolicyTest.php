<?php

declare(strict_types=1);

use Talyvane\Companion\Media\MediaUploadPolicy;

return [
    'allows bounded raster image types and dimensions' => static function (): void {
        $policy = new MediaUploadPolicy();
        foreach (['image/jpeg', 'image/png', 'image/webp'] as $mime) {
            if (!$policy->allows($mime, 2_000_000, 1200, 1600)) {
                throw new RuntimeException("Expected {$mime} within policy limits to be accepted.");
            }
        }
    },
    'rejects spoofable or active content and unsafe resource sizes' => static function (): void {
        $policy = new MediaUploadPolicy();
        foreach ([
            ['image/svg+xml', 1000, 1000, 1000],
            ['text/html', 1000, 1000, 1000],
            ['application/octet-stream', 1000, 1000, 1000],
            ['image/jpeg', 20_000_000, 1000, 1000],
            ['image/jpeg', 1000, 0, 1000],
            ['image/jpeg', 1000, 9000, 1000],
            ['image/jpeg', 1000, 6000, 6000],
        ] as [$mime, $bytes, $width, $height]) {
            if ($policy->allows($mime, $bytes, $width, $height)) {
                throw new RuntimeException("Unsafe media input {$mime} {$bytes} {$width}x{$height} was accepted.");
            }
        }
    },
];
