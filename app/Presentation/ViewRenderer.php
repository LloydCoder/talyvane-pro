<?php

declare(strict_types=1);

namespace Talyvane\Presentation;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class ViewRenderer
{
    /**
     * @var array<string, array{title: string, description: string}>
     */
    private const PAGES = [
        'home' => [
            'title' => 'Maison Privé — A more considered way to connect',
            'description' => 'Private companionship for dining, travel, cultural occasions and thoughtfully curated experiences.',
        ],
        'services' => [
            'title' => 'Experiences — Maison Privé',
            'description' => 'Explore considered companionship experiences for dining, travel, events and special occasions.',
        ],
        'not-found' => [
            'title' => 'Page not found — Maison Privé',
            'description' => 'The page you requested could not be found.',
        ],
    ];

    /** @param list<array{method_code:string,provider_name:string,asset_url:string,alt_text:string}> $paymentMethodLogos */
    public function render(string $name, array $paymentMethodLogos = []): string
    {
        if (!array_key_exists($name, self::PAGES)) {
            throw new InvalidArgumentException('Unknown presentation view.');
        }

        $pageTitle = self::PAGES[$name]['title'];
        $pageDescription = self::PAGES[$name]['description'];
        $currentYear = date('Y');
        $paymentMethodLogos = array_values(array_filter($paymentMethodLogos, static fn (mixed $item): bool => is_array($item)
            && isset($item['asset_url'], $item['alt_text'])
            && is_string($item['asset_url']) && is_string($item['alt_text'])
            && preg_match('/\\A\\/assets\\/payment-methods\\/[a-z0-9][a-z0-9._-]{0,127}\\.(?:png|webp)\\z/D', $item['asset_url']) === 1));
        $bufferLevel = ob_get_level();

        ob_start();

        try {
            require __DIR__ . '/Views/layout.php';
            $html = ob_get_contents();

            if (!is_string($html)) {
                throw new RuntimeException('Unable to render the requested page.');
            }

            ob_end_clean();

            return $html;
        } catch (Throwable $exception) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            throw $exception;
        }
    }
}
