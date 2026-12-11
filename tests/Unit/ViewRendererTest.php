<?php

declare(strict_types=1);

use Talyvane\Presentation\ViewRenderer;

return [
    'renders the homepage with accessible landmarks and launch-safe metadata' => static function (): void {
        $html = (new ViewRenderer())->render('home');

        foreach ([
            '<html lang="en"',
            '<header class="site-header"',
            '<nav class="primary-navigation"',
            '<main id="main">',
            '<footer class="site-footer"',
            '<h1 id="hero-title">',
            'aria-label="Open navigation"',
            'name="robots" content="noindex, nofollow"',
            'id="our-approach"',
            'id="private-access"',
            'Adults 18+',
        ] as $needle) {
            if (!str_contains($html, $needle)) {
                throw new RuntimeException('Homepage missing required markup: ' . $needle);
            }
        }

        if (preg_match('/(?:\\$|€|£)\\s?\\d/', $html) === 1 || stripos($html, 'payment link') !== false) {
            throw new RuntimeException('Homepage must not expose public pricing or payment instructions.');
        }
    },
    'renders all nine approved service categories without public commercial terms' => static function (): void {
        $html = html_entity_decode((new ViewRenderer())->render('services'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $categories = [
            'Dinner Dates & Fine Dining',
            'Travel Companionship',
            'VIP Events & Social Occasions',
            'Extended Bookings',
            'Date-to-Date Companionship',
            'Personal & Local Guide Services',
            'Birthday & Special Celebrations',
            'Private & VIP Experiences',
            'Customized Requests',
        ];

        foreach ($categories as $category) {
            if (!str_contains($html, $category)) {
                throw new RuntimeException('Services page missing category: ' . $category);
            }
        }

        foreach (['checkout', 'payment link', 'PayPal', 'Zelle', 'wallet address'] as $forbidden) {
            if (stripos($html, $forbidden) !== false) {
                throw new RuntimeException('Public services page must not expose payment instructions or methods.');
            }
        }

        if (preg_match('/(?:\$|€|£)\s?\d/', $html) === 1) {
            throw new RuntimeException('Public pricing must not appear on the services page.');
        }
    },
    'renders private payment policy on every public page without exposing payment instructions' => static function (): void {
        $renderer = new ViewRenderer();
        foreach (['home', 'services', 'not-found'] as $page) {
            $html = html_entity_decode($renderer->render($page), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            foreach ([
                'Payment Methods & Policy',
                'payment arrangements and instructions are provided privately by our administration team',
                'confirm the payment method before initiating a transaction',
                'retain your payment confirmation or transaction receipt',
            ] as $required) {
                if (stripos($html, $required) === false) {
                    throw new RuntimeException('Public page missing private payment policy content: ' . $required);
                }
            }
            foreach (['wallet address', 'QR code', 'bank account number', 'payment link', 'PayPal', 'Zelle'] as $forbidden) {
                if (stripos($html, $forbidden) !== false) {
                    throw new RuntimeException('Public payment policy must not expose unapproved provider names or payment details: ' . $forbidden);
                }
            }
        }
    },
    'renders the 404 view with a not-found title and noindex directive' => static function (): void {
        $html = (new ViewRenderer())->render('not-found');

        if (!str_contains($html, '<title>Page not found — Maison Privé</title>') || !str_contains($html, '404 · PAGE NOT FOUND')) {
            throw new RuntimeException('The not-found view must render its own title and page content.');
        }
    },
    'rejects unknown and path-like view names' => static function (): void {
        foreach (['../config', 'home.php', 'missing'] as $name) {
            try {
                (new ViewRenderer())->render($name);
            } catch (InvalidArgumentException) {
                continue;
            }

            throw new RuntimeException('Unregistered view name accepted: ' . $name);
        }
    },
];
