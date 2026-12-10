<?php

declare(strict_types=1);

namespace Talyvane\Companion\Discovery;

final class PublicDiscoveryRenderer
{
    /** @var array<string, array<string, string>> */
    private const LABELS = [
        'en' => [
            'listing_title' => 'Discover companionship — Maison Privé',
            'listing_description' => 'Explore approved companionship profiles and considered experiences.',
            'eyebrow' => 'THE MAISON PRIVÉ COLLECTION',
            'heading' => 'Discover considered company.',
            'intro' => 'Explore public profiles that have chosen to be visible. Every introduction remains voluntary and subject to mutual consent.',
            'search' => 'Search names or interests',
            'category' => 'Experience category',
            'all_categories' => 'All categories',
            'country' => 'Country code',
            'region' => 'Broad region',
            'apply' => 'Apply filters',
            'clear' => 'Clear',
            'results' => 'Profiles',
            'no_results' => 'No profiles currently match these filters.',
            'view_profile' => 'View profile',
            'verified' => 'Verified',
            'previous' => 'Previous',
            'next' => 'Next',
            'profile' => 'Companion profile',
            'back' => 'Back to discovery',
            'approach' => 'Every introduction begins with clear expectations, personal autonomy and mutual respect.',
            'enquiry' => 'Explore experiences',
            'not_available' => 'Private enquiry arrangements will be introduced after operational and jurisdiction-specific checks are complete.',
            'language' => 'Language',
            'adults' => 'Adults 18+ only · Participation is voluntary and consent may be withdrawn at any time.',
            'no_prices' => 'No public rates, payment instructions or checkout are provided.',
        ],
        'fr' => [
            'listing_title' => 'Découvrir — Maison Privé',
            'listing_description' => 'Découvrez les profils de compagnie approuvés et les expériences proposées.',
            'eyebrow' => 'LA COLLECTION MAISON PRIVÉ',
            'heading' => 'Découvrez une compagnie choisie.',
            'intro' => 'Explorez les profils publics qui ont choisi d’être visibles. Toute rencontre reste volontaire et soumise au consentement mutuel.',
            'search' => 'Rechercher un nom ou un intérêt',
            'category' => 'Catégorie d’expérience',
            'all_categories' => 'Toutes les catégories',
            'country' => 'Code pays',
            'region' => 'Région générale',
            'apply' => 'Appliquer les filtres',
            'clear' => 'Effacer',
            'results' => 'Profils',
            'no_results' => 'Aucun profil ne correspond actuellement à ces filtres.',
            'view_profile' => 'Voir le profil',
            'verified' => 'Vérifié',
            'previous' => 'Précédent',
            'next' => 'Suivant',
            'profile' => 'Profil',
            'back' => 'Retour à la découverte',
            'approach' => 'Chaque présentation repose sur des attentes claires, l’autonomie et le respect mutuel.',
            'enquiry' => 'Découvrir les expériences',
            'not_available' => 'Les demandes privées seront proposées après les vérifications opérationnelles et juridiques.',
            'language' => 'Langue',
            'adults' => 'Réservé aux adultes de 18 ans et plus · La participation est volontaire.',
            'no_prices' => 'Aucun tarif public, paiement ou paiement en ligne n’est proposé.',
        ],
        'es' => [
            'listing_title' => 'Descubrir — Maison Privé',
            'listing_description' => 'Explora perfiles de acompañamiento aprobados y experiencias cuidadas.',
            'eyebrow' => 'LA COLECCIÓN MAISON PRIVÉ',
            'heading' => 'Descubre compañía con criterio.',
            'intro' => 'Explora perfiles públicos que han elegido ser visibles. Cada presentación es voluntaria y requiere consentimiento mutuo.',
            'search' => 'Buscar nombres o intereses',
            'category' => 'Categoría de experiencia',
            'all_categories' => 'Todas las categorías',
            'country' => 'Código de país',
            'region' => 'Región general',
            'apply' => 'Aplicar filtros',
            'clear' => 'Limpiar',
            'results' => 'Perfiles',
            'no_results' => 'Ningún perfil coincide actualmente con estos filtros.',
            'view_profile' => 'Ver perfil',
            'verified' => 'Verificado',
            'previous' => 'Anterior',
            'next' => 'Siguiente',
            'profile' => 'Perfil',
            'back' => 'Volver al descubrimiento',
            'approach' => 'Cada presentación comienza con expectativas claras, autonomía y respeto mutuo.',
            'enquiry' => 'Explorar experiencias',
            'not_available' => 'Las consultas privadas estarán disponibles tras completar las comprobaciones operativas y legales.',
            'language' => 'Idioma',
            'adults' => 'Solo adultos mayores de 18 años · La participación es voluntaria.',
            'no_prices' => 'No se muestran tarifas públicas, instrucciones de pago ni pagos en línea.',
        ],
        'de' => [
            'listing_title' => 'Entdecken — Maison Privé',
            'listing_description' => 'Entdecken Sie geprüfte Profile und ausgewählte Begleitungserlebnisse.',
            'eyebrow' => 'DIE MAISON PRIVÉ KOLLEKTION',
            'heading' => 'Entdecken Sie ausgewählte Gesellschaft.',
            'intro' => 'Entdecken Sie öffentliche Profile, die sich bewusst für Sichtbarkeit entschieden haben. Jede Vorstellung bleibt freiwillig und setzt gegenseitiges Einverständnis voraus.',
            'search' => 'Namen oder Interessen suchen',
            'category' => 'Erlebniskategorie',
            'all_categories' => 'Alle Kategorien',
            'country' => 'Ländercode',
            'region' => 'Großregion',
            'apply' => 'Filter anwenden',
            'clear' => 'Zurücksetzen',
            'results' => 'Profile',
            'no_results' => 'Derzeit entsprechen keine Profile diesen Filtern.',
            'view_profile' => 'Profil ansehen',
            'verified' => 'Verifiziert',
            'previous' => 'Zurück',
            'next' => 'Weiter',
            'profile' => 'Begleitprofil',
            'back' => 'Zurück zur Entdeckung',
            'approach' => 'Jede Vorstellung beginnt mit klaren Erwartungen, Selbstbestimmung und gegenseitigem Respekt.',
            'enquiry' => 'Erlebnisse entdecken',
            'not_available' => 'Private Anfragen werden nach Abschluss der rechtlichen und betrieblichen Prüfungen eingeführt.',
            'language' => 'Sprache',
            'adults' => 'Nur für Erwachsene ab 18 Jahren · Die Teilnahme ist freiwillig.',
            'no_prices' => 'Es werden keine öffentlichen Preise, Zahlungsanweisungen oder Online-Zahlungen angeboten.',
        ],
    ];

    /** @var array<string, array<string, string>> */
    private const CATEGORY_LABELS = [
        'en' => [
            'DINNER_DATES' => 'Dinner Dates & Fine Dining',
            'TRAVEL_COMPANIONSHIP' => 'Travel Companionship',
            'VIP_EVENTS' => 'VIP Events & Social Occasions',
            'EXTENDED_BOOKINGS' => 'Extended Bookings',
            'DATE_TO_DATE' => 'Date-to-Date Companionship',
            'LOCAL_GUIDE' => 'Personal & Local Guide Services',
            'CELEBRATIONS' => 'Birthday & Special Celebrations',
            'PRIVATE_EXPERIENCES' => 'Private & VIP Experiences',
            'CUSTOM_REQUESTS' => 'Customized Requests',
        ],
        'fr' => [
            'DINNER_DATES' => 'Dîners et gastronomie',
            'TRAVEL_COMPANIONSHIP' => 'Accompagnement de voyage',
            'VIP_EVENTS' => 'Événements VIP et occasions sociales',
            'EXTENDED_BOOKINGS' => 'Accompagnements prolongés',
            'DATE_TO_DATE' => 'Accompagnement en tête-à-tête',
            'LOCAL_GUIDE' => 'Guide personnel et local',
            'CELEBRATIONS' => 'Anniversaires et célébrations',
            'PRIVATE_EXPERIENCES' => 'Expériences privées et VIP',
            'CUSTOM_REQUESTS' => 'Demandes personnalisées',
        ],
        'es' => [
            'DINNER_DATES' => 'Cenas y alta gastronomía',
            'TRAVEL_COMPANIONSHIP' => 'Acompañamiento en viajes',
            'VIP_EVENTS' => 'Eventos VIP y ocasiones sociales',
            'EXTENDED_BOOKINGS' => 'Acompañamiento prolongado',
            'DATE_TO_DATE' => 'Acompañamiento individual',
            'LOCAL_GUIDE' => 'Guía personal y local',
            'CELEBRATIONS' => 'Cumpleaños y celebraciones',
            'PRIVATE_EXPERIENCES' => 'Experiencias privadas y VIP',
            'CUSTOM_REQUESTS' => 'Solicitudes personalizadas',
        ],
        'de' => [
            'DINNER_DATES' => 'Dinner und gehobene Gastronomie',
            'TRAVEL_COMPANIONSHIP' => 'Reisebegleitung',
            'VIP_EVENTS' => 'VIP-Events und gesellschaftliche Anlässe',
            'EXTENDED_BOOKINGS' => 'Längere Begleitungen',
            'DATE_TO_DATE' => 'Begleitung zu zweit',
            'LOCAL_GUIDE' => 'Persönlicher lokaler Guide',
            'CELEBRATIONS' => 'Geburtstage und besondere Anlässe',
            'PRIVATE_EXPERIENCES' => 'Private und VIP-Erlebnisse',
            'CUSTOM_REQUESTS' => 'Individuelle Anfragen',
        ],
    ];

    /** @param array{items:list<array<string,mixed>>,total:int,page:int,per_page:int,pages:int} $result */
    public function listing(
        array $result,
        PublicDiscoveryFilters $filters,
        string $applicationUrl,
        bool $indexingEnabled,
    ): string {
        $labels = self::LABELS[$filters->locale] ?? self::LABELS['en'];
        $categoryLabels = self::CATEGORY_LABELS[$filters->locale] ?? self::CATEGORY_LABELS['en'];
        $canonical = rtrim($applicationUrl, '/') . '/companions';
        $robots = $indexingEnabled && !$filters->hasFilters() && $filters->page === 1 && $filters->locale === 'en' ? 'index,follow' : 'noindex,follow';
        $title = $labels['listing_title'];
        $description = $labels['listing_description'];

        $cards = '';
        foreach ($result['items'] as $profile) {
            $slug = (string) ($profile['slug'] ?? '');
            $name = (string) ($profile['display_name'] ?? '');
            $headline = (string) ($profile['headline'] ?? '');
            $region = trim((string) ($profile['region_label'] ?? ''));
            $country = strtoupper((string) ($profile['country_code'] ?? ''));
            $categoryKey = (string) ($profile['category'] ?? '');
            $category = $categoryLabels[$categoryKey] ?? $categoryKey;
            $cover = is_array($profile['cover'] ?? null) ? $profile['cover'] : null;
            $bio = trim((string) ($profile['biography'] ?? ''));
            if (function_exists('mb_strlen') && mb_strlen($bio, 'UTF-8') > 150) {
                $bio = mb_substr($bio, 0, 147, 'UTF-8') . '…';
            } elseif (strlen($bio) > 150) {
                $bio = substr($bio, 0, 147) . '…';
            }
            $image = $cover === null ? '' : '<img src="' . $this->e((string) $cover['url']) . '" alt="' . $this->e((string) $cover['alt_text']) . '" loading="lazy" decoding="async">';
            $cards .= '<article class="discovery-card">' . $image
                . '<div class="discovery-card-body"><p class="discovery-card-category">' . $this->e($category) . '</p>'
                . '<h2><a href="/companions/' . rawurlencode($slug) . '">' . $this->e($name) . '</a></h2>'
                . '<p class="discovery-card-headline">' . $this->e($headline) . '</p>'
                . '<p class="discovery-card-region">' . $this->e(trim($region . ($country !== '' ? ', ' . $country : ''))) . '</p>'
                . '<p class="discovery-card-bio">' . $this->e($bio) . '</p>'
                . '<span class="discovery-verified">' . $this->e($labels['verified']) . '</span>'
                . '<a class="text-link" href="/companions/' . rawurlencode($slug) . '">' . $this->e($labels['view_profile']) . ' ↗</a>'
                . '</div></article>';
        }
        if ($cards === '') {
            $cards = '<p class="discovery-empty">' . $this->e($labels['no_results']) . '</p>';
        }

        $categoryOptions = '<option value="">' . $this->e($labels['all_categories']) . '</option>';
        foreach (PublicDiscoveryFilters::CATEGORY_KEYS as $key) {
            $selected = $filters->category === $key ? ' selected' : '';
            $categoryOptions .= '<option value="' . $this->e($key) . '"' . $selected . '>'
                . $this->e($categoryLabels[$key] ?? $key) . '</option>';
        }

        $pagination = $this->pagination($result, $filters, $labels, $canonical);
        $language = $this->languageSelector($filters->locale, $labels['language'], '/companions', [
            'q' => $filters->query, 'category' => $filters->category ?? '', 'country' => $filters->countryCode ?? '',
            'region' => $filters->region, 'page' => (string) $filters->page,
        ]);
        $filterQuery = $this->e($filters->query);
        $filterRegion = $this->e($filters->region);
        $filterCountry = $this->e($filters->countryCode ?? '');
        $content = '<main id="main" class="discovery-page"><section class="page-hero"><div class="container page-hero-inner">'
            . '<p class="eyebrow">' . $this->e($labels['eyebrow']) . '</p><h1 class="display-heading">' . $this->e($labels['heading']) . '</h1>'
            . '<p>' . $this->e($labels['intro']) . '</p></div></section>'
            . '<section class="discovery-section section-space"><div class="container">'
            . '<form class="discovery-filters" method="get" action="/companions">'
            . '<label>' . $this->e($labels['search']) . '<input type="search" name="q" maxlength="80" value="' . $filterQuery . '"></label>'
            . '<label>' . $this->e($labels['category']) . '<select name="category">' . $categoryOptions . '</select></label>'
            . '<label>' . $this->e($labels['country']) . '<input type="text" name="country" maxlength="2" pattern="[A-Za-z]{2}" value="' . $filterCountry . '"></label>'
            . '<label>' . $this->e($labels['region']) . '<input type="text" name="region" maxlength="60" value="' . $filterRegion . '"></label>'
            . '<input type="hidden" name="lang" value="' . $this->e($filters->locale) . '">'
            . '<div class="discovery-filter-actions"><button class="button button-dark" type="submit">' . $this->e($labels['apply']) . '</button>'
            . '<a class="text-link" href="/companions?lang=' . rawurlencode($filters->locale) . '">' . $this->e($labels['clear']) . '</a></div></form>'
            . '<div class="discovery-results-heading"><h2>' . $this->e($labels['results']) . '</h2><span>' . (int) $result['total'] . '</span></div>'
            . '<div class="discovery-grid">' . $cards . '</div>' . $pagination
            . '<p class="discovery-disclaimer">' . $this->e($labels['adults']) . ' ' . $this->e($labels['no_prices']) . '</p>'
            . '</div></section></main>';

        return $this->document($filters->locale, $title, $description, $canonical, $robots, $content, $language, null);
    }

    /** @param array<string,mixed> $profile */
    public function profile(
        array $profile,
        string $locale,
        string $applicationUrl,
        bool $indexingEnabled,
    ): string {
        $locale = in_array($locale, PublicDiscoveryFilters::LOCALES, true) ? $locale : 'en';
        $labels = self::LABELS[$locale];
        $slug = (string) $profile['slug'];
        $name = (string) $profile['display_name'];
        $headline = (string) ($profile['headline'] ?? '');
        $region = trim((string) ($profile['region_label'] ?? ''));
        $country = strtoupper((string) ($profile['country_code'] ?? ''));
        $canonical = rtrim($applicationUrl, '/') . '/companions/' . rawurlencode($slug);
        $title = $name . ' — Maison Privé';
        $description = $headline !== '' ? $headline : $labels['profile'];
        $robots = $indexingEnabled && $locale === 'en' ? 'index,follow' : 'noindex,follow';

        $media = '';
        foreach (($profile['media'] ?? []) as $image) {
            if (!is_array($image) || !is_string($image['url'] ?? null) || !is_string($image['alt_text'] ?? null)) {
                continue;
            }
            $media .= '<figure class="profile-gallery-item"><img src="' . $this->e($image['url'])
                . '" alt="' . $this->e($image['alt_text']) . '" loading="lazy" decoding="async"></figure>';
        }

        $categoryLabels = self::CATEGORY_LABELS[$locale] ?? self::CATEGORY_LABELS['en'];
        $categories = '';
        foreach (($profile['categories'] ?? []) as $category) {
            if (is_string($category)) {
                $categories .= '<li>' . $this->e($categoryLabels[$category] ?? $category) . '</li>';
            }
        }
        $badges = '';
        foreach (($profile['badges'] ?? []) as $badge) {
            if (is_string($badge)) {
                $badgeLabel = $badge === 'Verified' ? $labels['verified'] : $badge;
                $badges .= '<span class="discovery-verified">' . $this->e($badgeLabel) . '</span>';
            }
        }

        $content = '<main id="main" class="public-profile-page"><section class="profile-page-hero"><div class="container">'
            . '<a class="text-link" href="/companions?lang=' . rawurlencode($locale) . '">← ' . $this->e($labels['back']) . '</a>'
            . '<p class="eyebrow">' . $this->e($labels['profile']) . '</p><h1 class="display-heading">' . $this->e($name) . '</h1>'
            . '<p class="profile-page-headline">' . $this->e($headline) . '</p>'
            . '<p class="profile-page-region">' . $this->e(trim($region . ($country !== '' ? ', ' . $country : ''))) . '</p>'
            . $badges . '</div></section>'
            . '<section class="profile-page-content section-space"><div class="container">'
            . '<div class="profile-gallery">' . $media . '</div>'
            . '<div class="profile-detail-grid"><section><h2>' . $this->e($labels['profile']) . '</h2>'
            . '<div class="profile-biography">' . nl2br($this->e((string) ($profile['biography'] ?? ''))) . '</div></section>'
            . '<aside><h2>' . $this->e($labels['category']) . '</h2><ul>' . $categories . '</ul>'
            . '<p>' . $this->e($labels['approach']) . '</p>'
            . '<a class="button button-dark" href="/services">' . $this->e($labels['enquiry']) . ' ↗</a>'
            . '<p class="profile-enquiry-note">' . $this->e($labels['not_available']) . '</p></aside></div>'
            . '<p class="discovery-disclaimer">' . $this->e($labels['adults']) . ' ' . $this->e($labels['no_prices']) . '</p>'
            . '</div></section></main>';

        $imageUrl = isset($profile['media'][0]['url']) && is_string($profile['media'][0]['url'])
            ? rtrim($applicationUrl, '/') . $profile['media'][0]['url']
            : null;
        $structuredData = [
            '@context' => 'https://schema.org',
            '@type' => 'ProfilePage',
            'name' => $title,
            'url' => $canonical,
            'mainEntity' => [
                '@type' => 'Person',
                'name' => $name,
                'description' => $description,
                'url' => $canonical,
            ],
        ];
        if ($imageUrl !== null) {
            $structuredData['mainEntity']['image'] = $imageUrl;
        }
        return $this->document($locale, $title, $description, $canonical, $robots, $content,
            $this->languageSelector($locale, $labels['language'], '/companions/' . rawurlencode($slug)),
            $imageUrl, $structuredData);
    }

    private function pagination(array $result, PublicDiscoveryFilters $filters, array $labels, string $canonical): string
    {
        $pages = (int) ($result['pages'] ?? 0);
        $page = (int) ($result['page'] ?? 1);
        if ($pages <= 1) {
            return '';
        }
        $query = [
            'q' => $filters->query,
            'category' => $filters->category ?? '',
            'country' => $filters->countryCode ?? '',
            'region' => $filters->region,
            'lang' => $filters->locale,
        ];
        $links = '<nav class="discovery-pagination" aria-label="Pagination">';
        if ($page > 1) {
            $query['page'] = (string) ($page - 1);
            $links .= '<a href="' . $this->e($canonical . '?' . http_build_query($query)) . '">' . $this->e($labels['previous']) . '</a>';
        }
        if ($page < $pages) {
            $query['page'] = (string) ($page + 1);
            $links .= '<a href="' . $this->e($canonical . '?' . http_build_query($query)) . '">' . $this->e($labels['next']) . '</a>';
        }
        return $links . '</nav>';
    }

    /** @param array<string, string> $preserved */
    private function languageSelector(string $locale, string $label, string $action = '/companions', array $preserved = []): string
    {
        $options = '';
        foreach (PublicDiscoveryFilters::LOCALES as $code) {
            $selected = $locale === $code ? ' selected' : '';
            $options .= '<option value="' . $this->e($code) . '"' . $selected . '>' . strtoupper($code) . '</option>';
        }
        $hidden = '';
        foreach ($preserved as $key => $value) {
            if ($value !== '') {
                $hidden .= '<input type="hidden" name="' . $this->e($key) . '" value="' . $this->e($value) . '">';
            }
        }
        return '<form class="language-selector" method="get" action="' . $this->e($action) . '">' . $hidden . '<label>'
            . $this->e($label) . '<select name="lang">' . $options . '</select></label>'
            . '<button type="submit">OK</button></form>';
    }

    private function document(
        string $locale,
        string $title,
        string $description,
        string $canonical,
        string $robots,
        string $content,
        string $languageSelector,
        ?string $image,
        ?array $structuredData = null,
    ): string {
        $ogImage = $image === null ? '' : '<meta property="og:image" content="' . $this->e($image) . '">';
        $jsonLd = $structuredData === null ? '' : '<script type="application/ld+json">'
            . json_encode($structuredData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR)
            . '</script>';
        return '<!doctype html><html lang="' . $this->e($locale) . '" data-theme="black-label"><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="description" content="' . $this->e($description) . '">'
            . '<meta name="robots" content="' . $this->e($robots) . '">'
            . '<meta name="theme-color" content="#101113">'
            . '<meta property="og:type" content="website"><meta property="og:title" content="' . $this->e($title) . '">'
            . '<meta property="og:description" content="' . $this->e($description) . '">'
            . '<meta property="og:url" content="' . $this->e($canonical) . '">' . $ogImage . $jsonLd
            . '<meta name="twitter:card" content="' . ($image === null ? 'summary' : 'summary_large_image') . '">'
            . '<link rel="canonical" href="' . $this->e($canonical) . '">'
            . '<link rel="stylesheet" href="/assets/css/site.css"><link rel="stylesheet" href="/assets/css/discovery.css">'
            . '<script src="/assets/js/site.js" defer></script><title>' . $this->e($title) . '</title></head><body>'
            . '<a class="skip-link" href="#main">Skip to content</a><header class="site-header"><div class="container header-inner">'
            . '<a class="brand" href="/" aria-label="Maison Privé home"><span class="brand-monogram" aria-hidden="true">M<span>P</span></span><span class="brand-name">MAISON PRIVÉ</span></a>'
            . '<nav class="primary-navigation" aria-label="Primary navigation"><a href="/companions" aria-current="page">Discover</a><a href="/services">Experiences</a><a href="/#our-approach">Our approach</a></nav>'
            . $languageSelector . '</div></header>' . $content
            . '<footer class="site-footer"><div class="container footer-bottom"><p>© ' . date('Y') . ' Maison Privé. All rights reserved.</p>'
            . '<p>Adults 18+ only. Participation is voluntary and subject to applicable law and mutual consent.</p></div></footer>'
            . '</body></html>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
