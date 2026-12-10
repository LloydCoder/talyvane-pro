<?php

declare(strict_types=1);

use Talyvane\Companion\Discovery\PublicDiscoveryFilters;
use Talyvane\Companion\Discovery\PublicDiscoveryHttpController;
use Talyvane\Companion\Discovery\PublicDiscoveryRenderer;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Router;

return [
    'public discovery remains non-disclosing while its feature flag is disabled' => static function (): void {
        $router = new Router();
        (new PublicDiscoveryHttpController(null, null, null, false, false, 'https://example.test'))->register($router);
        foreach (['/companions', '/companions/test-profile', '/media/r/00000000-0000-4000-8000-000000000000'] as $path) {
            $response = $router->dispatch(Request::create('GET', $path));
            if ($response->status() !== 404 || ($response->headers()['X-Robots-Tag'] ?? '') !== 'noindex, nofollow') {
                throw new RuntimeException('Disabled public discovery routes must return a non-disclosing noindex 404.');
            }
        }
    },
    'robots disallows crawling while public discovery or indexing is disabled' => static function (): void {
        $router = new Router();
        (new PublicDiscoveryHttpController(null, null, null, false, false, 'https://example.test'))->register($router);
        $response = $router->dispatch(Request::create('GET', '/robots.txt'));
        if ($response->status() !== 200 || !str_contains($response->body(), "User-agent: *\nDisallow: /")) {
            throw new RuntimeException('Robots must disallow crawling while discovery is disabled.');
        }
    },
    'disabled sitemap contains no discoverable URLs' => static function (): void {
        $router = new Router();
        (new PublicDiscoveryHttpController(null, null, null, false, false, 'https://example.test'))->register($router);
        $response = $router->dispatch(Request::create('GET', '/sitemap.xml'));
        if ($response->status() !== 200 || str_contains($response->body(), '<loc>')) {
            throw new RuntimeException('Disabled sitemap must not publish any URLs.');
        }
    },
    'language selector preserves active discovery filters' => static function (): void {
        $renderer = new PublicDiscoveryRenderer();
        $filters = PublicDiscoveryFilters::fromQuery(['q' => 'jazz', 'region' => 'Central District', 'country' => 'NG', 'lang' => 'en', 'page' => '2']);
        $html = $renderer->listing(['items' => [], 'total' => 0, 'page' => 2, 'per_page' => 12, 'pages' => 0], $filters, 'https://example.test', false);
        foreach (['name="q" value="jazz"', 'name="region" value="Central District"', 'name="country" value="NG"', 'name="page" value="2"'] as $expected) {
            if (!str_contains($html, $expected)) {
                throw new RuntimeException('Changing interface language must preserve active discovery filters.');
            }
        }
    },
    'profile detail emits safely encoded ProfilePage structured metadata' => static function (): void {
        $renderer = new PublicDiscoveryRenderer();
        $html = $renderer->profile([
            'slug' => 'amelia-rose', 'display_name' => 'Amelia <Rose>', 'headline' => 'A considered introduction',
            'biography' => 'A public biography.', 'region_label' => 'Central District', 'country_code' => 'NG',
            'categories' => ['DINNER_DATES'], 'media' => [], 'badges' => ['Verified'],
        ], 'en', 'https://example.test', false);
        if (!str_contains($html, 'application/ld+json') || !str_contains($html, 'ProfilePage') || !str_contains($html, '\\u003C')) {
            throw new RuntimeException('ProfilePage metadata must be present and safely JSON-encoded.');
        }
    },
    'request rejects unknown discovery query parameters' => static function (): void {
        try {
            PublicDiscoveryFilters::fromQuery(['q' => 'jazz', 'sort' => 'email']);
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Unknown query parameters must be rejected.');
    },
];
