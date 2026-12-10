<?php

declare(strict_types=1);

namespace Talyvane\Companion\Discovery;

use InvalidArgumentException;
use Talyvane\Companion\Media\MediaDeliveryService;
use Talyvane\Companion\Profile\PublicProfileQueryService;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;

final class PublicDiscoveryHttpController
{
    public function __construct(
        private readonly ?PublicDiscoveryQueryService $discovery,
        private readonly ?PublicProfileQueryService $profiles,
        private readonly ?MediaDeliveryService $media,
        private readonly bool $enabled,
        private readonly bool $indexingEnabled,
        private readonly string $applicationUrl,
        private readonly PublicDiscoveryRenderer $renderer = new PublicDiscoveryRenderer(),
        private readonly ?PublicDiscoveryRateLimiter $rateLimiter = null,
    ) {
    }

    public function register(Router $router): void
    {
        $router->get('/companions', fn (Request $request): Response => $this->listing($request));
        $router->get('/companions/{slug}', fn (Request $request): Response => $this->profile($request));
        $router->get('/media/r/{rendition_id}', fn (Request $request): Response => $this->rendition($request));
        $router->get('/sitemap.xml', fn (Request $request): Response => $this->sitemap());
        $router->get('/robots.txt', fn (Request $request): Response => $this->robots());
    }

    private function listing(Request $request): Response
    {
        if (!$this->ready()) {
            return $this->notFound();
        }
        try {
            $filters = PublicDiscoveryFilters::fromQuery($request->queryParameters());
        } catch (InvalidArgumentException) {
            return Response::text('Invalid discovery filters.', 400, [
                'X-Robots-Tag' => 'noindex, nofollow',
                'Cache-Control' => 'no-store',
            ]);
        }
        if (($limited = $this->rateLimit($request)) !== null) {
            return $limited;
        }
        $result = $this->discovery->search($filters);
        return Response::html($this->renderer->listing(
            $result,
            $filters,
            $this->applicationUrl,
            $this->indexingEnabled
        ), 200, [
            'X-Robots-Tag' => $this->indexingEnabled && !$filters->hasFilters() && $filters->page === 1 && $filters->locale === 'en'
                ? 'index, follow' : 'noindex, follow',
            'Cache-Control' => 'private, no-cache, max-age=0',
            'Vary' => 'Accept-Encoding',
        ]);
    }

    private function profile(Request $request): Response
    {
        if (!$this->ready()) {
            return $this->notFound();
        }
        $locale = $request->query('lang', 'en') ?? 'en';
        if (!in_array($locale, PublicDiscoveryFilters::LOCALES, true)) {
            $locale = 'en';
        }
        if (($limited = $this->rateLimit($request)) !== null) {
            return $limited;
        }
        $slug = $request->routeParameter('slug') ?? '';
        $profile = $this->profiles->findPublishedBySlug($slug);
        if ($profile === null) {
            return $this->notFound();
        }
        return Response::html($this->renderer->profile(
            $profile,
            $locale,
            $this->applicationUrl,
            $this->indexingEnabled
        ), 200, [
            'X-Robots-Tag' => $this->indexingEnabled && $locale === 'en' ? 'index, follow' : 'noindex, follow',
            'Cache-Control' => 'private, no-cache, max-age=0',
        ]);
    }

    private function rendition(Request $request): Response
    {
        if (!$this->ready()) {
            return $this->notFound();
        }
        if (($limited = $this->rateLimit($request)) !== null) {
            return $limited;
        }
        $renditionId = $request->routeParameter('rendition_id') ?? '';
        $result = $this->media->readPublishedRendition($renditionId);
        if ($result === null) {
            return $this->notFound();
        }
        return new Response($result['body'], 200, [
            'Content-Type' => $result['mime'],
            'Content-Length' => (string) strlen($result['body']),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="profile.jpg"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function sitemap(): Response
    {
        $urls = '';
        if ($this->ready() && $this->indexingEnabled) {
            foreach ($this->discovery->sitemapSlugs() as $slug) {
                $location = $this->applicationUrl . '/companions/' . rawurlencode($slug);
                $urls .= '<url><loc>' . htmlspecialchars($location, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc></url>';
            }
            $listing = htmlspecialchars($this->applicationUrl . '/companions', ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $urls = '<url><loc>' . $listing . '</loc></url>' . $urls;
        }
        $body = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . $urls . '</urlset>';
        return new Response($body, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    private function robots(): Response
    {
        if (!$this->ready() || !$this->indexingEnabled) {
            $body = "User-agent: *\nDisallow: /\n";
        } else {
            $body = "User-agent: *\nDisallow: /companions?\nDisallow: /companions/*?\n"
                . 'Sitemap: ' . $this->applicationUrl . "/sitemap.xml\n";
        }
        return Response::text($body, 200, ['Cache-Control' => 'private, no-store, max-age=0']);
    }

    private function ready(): bool
    {
        return $this->enabled && $this->discovery !== null && $this->profiles !== null
            && $this->media !== null && $this->rateLimiter !== null;
    }

    private function rateLimit(Request $request): ?Response
    {
        $address = $request->clientAddress();
        if ($address === null || filter_var($address, FILTER_VALIDATE_IP) === false || $this->rateLimiter === null) {
            return $this->notFound();
        }
        if (!$this->rateLimiter->consume($address)) {
            return Response::text('Too Many Requests', 429, [
                'Retry-After' => '60',
                'Cache-Control' => 'no-store',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
        }
        return null;
    }

    private function notFound(): Response
    {
        return Response::text('Not Found', 404, [
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ]);
    }
}
