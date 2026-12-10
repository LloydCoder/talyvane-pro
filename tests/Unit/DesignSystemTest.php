<?php

declare(strict_types=1);

return [
    'defines complete accessible color tokens for all five design themes' => static function (): void {
        $css = file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/site.css');
        if (!is_string($css)) {
            throw new RuntimeException('Unable to read the design-system stylesheet.');
        }

        if (!preg_match('/^:root\s*\{([^}]*)\}/m', $css, $baseMatch)) {
            throw new RuntimeException('Base design tokens are missing.');
        }

        $baseTokens = parseDesignTokens($baseMatch[1]);
        $themes = [
            'black-label',
            'international-editorial',
            'modern-boutique',
            'private-members-club',
            'private-concierge',
        ];

        foreach ($themes as $theme) {
            $tokens = $baseTokens;
            if ($theme !== 'black-label') {
                $pattern = '/^:root\[data-theme="' . preg_quote($theme, '/') . '"\]\s*\{([^}]*)\}/m';
                if (!preg_match($pattern, $css, $themeMatch)) {
                    throw new RuntimeException('Missing theme token set: ' . $theme);
                }
                $tokens = array_merge($tokens, parseDesignTokens($themeMatch[1]));
            }

            foreach ([
                '--color-page-bg',
                '--color-page-text',
                '--color-dark-section-bg',
                '--color-muted-on-page',
                '--color-muted-on-dark',
                '--color-paper-bg',
                '--color-paper-text',
                '--color-muted-on-paper',
                '--color-accent-on-page',
                '--color-accent-on-paper',
                '--color-footer-bg',
                '--color-footer-muted',
                '--color-footer-accent',
                '--color-button-primary-bg',
                '--color-button-primary-text',
                '--color-focus',
                '--color-focus-on-paper',
                '--color-focus-on-footer',
            ] as $requiredToken) {
                if (!isset($tokens[$requiredToken])) {
                    throw new RuntimeException($theme . ' is missing ' . $requiredToken);
                }
            }

            assertContrast($tokens['--color-page-text'], $tokens['--color-page-bg'], 4.5, $theme . ' primary text');
            assertContrast($tokens['--color-muted-on-page'], $tokens['--color-page-bg'], 4.5, $theme . ' page-muted text');
            assertContrast($tokens['--color-muted-on-dark'], $tokens['--color-dark-section-bg'], 4.5, $theme . ' section-muted text');
            assertContrast($tokens['--color-paper-text'], $tokens['--color-paper-bg'], 4.5, $theme . ' editorial text');
            assertContrast($tokens['--color-muted-on-paper'], $tokens['--color-paper-bg'], 4.5, $theme . ' editorial-muted text');
            assertContrast($tokens['--color-accent-on-page'], $tokens['--color-page-bg'], 4.5, $theme . ' page accent');
            assertContrast($tokens['--color-accent-on-paper'], $tokens['--color-paper-bg'], 4.5, $theme . ' editorial accent');
            assertContrast($tokens['--color-footer-muted'], $tokens['--color-footer-bg'], 4.5, $theme . ' footer text');
            assertContrast($tokens['--color-footer-accent'], $tokens['--color-footer-bg'], 4.5, $theme . ' footer accent');
            assertContrast($tokens['--color-button-primary-text'], $tokens['--color-button-primary-bg'], 4.5, $theme . ' primary button');
            assertContrast($tokens['--color-focus'], $tokens['--color-page-bg'], 3.0, $theme . ' page focus indicator');
            assertContrast($tokens['--color-focus-on-paper'], $tokens['--color-paper-bg'], 3.0, $theme . ' paper focus indicator');
            assertContrast($tokens['--color-focus-on-footer'], $tokens['--color-footer-bg'], 3.0, $theme . ' footer focus indicator');
        }
    },
    'supports reduced motion and progressive enhancement in the public script and stylesheet' => static function (): void {
        $css = file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/site.css');
        $js = file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/site.js');

        if (!is_string($css) || !str_contains($css, '@media (prefers-reduced-motion: reduce)')) {
            throw new RuntimeException('Reduced-motion CSS support is required.');
        }
        if (!is_string($js) || !str_contains($js, "window.matchMedia('(prefers-reduced-motion: reduce)'")) {
            throw new RuntimeException('Reduced-motion JavaScript support is required.');
        }
        if (!str_contains($js, "event.key === 'Escape'") || !str_contains($js, "classList.toggle('is-open'") || !str_contains($js, "aria-label',\n                nextExpanded ? 'Close navigation' : 'Open navigation'")) {
            throw new RuntimeException('Keyboard-accessible mobile navigation behavior is incomplete.');
        }
    },
];

/** @return array<string, string> */
function parseDesignTokens(string $declarations): array
{
    preg_match_all('/(--[a-z0-9-]+)\s*:\s*(#[0-9a-fA-F]{6})\s*;/i', $declarations, $matches, PREG_SET_ORDER);
    $tokens = [];
    foreach ($matches as $match) {
        $tokens[$match[1]] = strtolower($match[2]);
    }

    return $tokens;
}

function assertContrast(string $foreground, string $background, float $minimum, string $label): void
{
    $ratio = designContrastRatio($foreground, $background);
    if ($ratio < $minimum) {
        throw new RuntimeException(sprintf('%s contrast %.2f:1 is below %.1f:1.', $label, $ratio, $minimum));
    }
}

function designContrastRatio(string $foreground, string $background): float
{
    $luminances = [designRelativeLuminance($foreground), designRelativeLuminance($background)];
    rsort($luminances, SORT_NUMERIC);

    return ($luminances[0] + 0.05) / ($luminances[1] + 0.05);
}

function designRelativeLuminance(string $hex): float
{
    $hex = ltrim($hex, '#');
    $channels = [];
    foreach ([0, 2, 4] as $offset) {
        $value = hexdec(substr($hex, $offset, 2)) / 255;
        $channels[] = $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }

    return (0.2126 * $channels[0]) + (0.7152 * $channels[1]) + (0.0722 * $channels[2]);
}
