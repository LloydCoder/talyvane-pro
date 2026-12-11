<?php

declare(strict_types=1);

namespace Talyvane\Admin\Http;

use Talyvane\Admin\Dashboard\AdminDashboardService;
use Talyvane\Admin\Presentation\AdminDashboardRenderer;
use Talyvane\Core\Http\Request;
use Talyvane\Core\Http\Response;
use Talyvane\Core\Http\Router;
use Talyvane\Identity\Session\SessionCookie;

final class AdminHttpController
{
    private bool $https;

    public function __construct(
        private readonly AdminDashboardService $dashboard,
        string $applicationUrl,
        private readonly AdminDashboardRenderer $renderer = new AdminDashboardRenderer(),
        private readonly bool $paymentCoordinationEnabled = false,
    ) {
        $parts = parse_url($applicationUrl);
        $this->https = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    public function register(Router $router): void
    {
        $router->get('/admin', fn (Request $request): Response => $this->overview());
    }

    private function overview(): Response
    {
        $cookieName = SessionCookie::name($this->https);
        $sessionToken = $_COOKIE[$cookieName] ?? null;
        if (!is_string($sessionToken) || $sessionToken === '') {
            return Response::text('Authentication required.', 401, $this->privateHeaders());
        }

        $metrics = $this->dashboard->overview($sessionToken);
        if ($metrics === null) {
            return Response::text('Access denied.', 403, $this->privateHeaders());
        }

        return Response::html($this->renderer->render($metrics, $this->paymentCoordinationEnabled), 200, $this->privateHeaders());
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
}
