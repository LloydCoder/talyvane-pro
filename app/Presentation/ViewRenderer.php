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

    public function render(string $name): string
    {
        if (!array_key_exists($name, self::PAGES)) {
            throw new InvalidArgumentException('Unknown presentation view.');
        }

        $pageTitle = self::PAGES[$name]['title'];
        $pageDescription = self::PAGES[$name]['description'];
        $currentYear = date('Y');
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
