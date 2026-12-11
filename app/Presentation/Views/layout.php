<?php

declare(strict_types=1);

$escape = static fn (string $value): string => htmlspecialchars(
    $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);
$isServices = $name === 'services';
?>
<!doctype html>
<html lang="en" data-theme="black-label">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="<?= $escape($pageDescription) ?>">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#101113">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= $escape($pageTitle) ?>">
    <meta property="og:description" content="<?= $escape($pageDescription) ?>">
    <meta name="twitter:card" content="summary">
    <title><?= $escape($pageTitle) ?></title>
    <link rel="stylesheet" href="/assets/css/site.css">
    <script src="/assets/js/site.js" defer></script>
</head>
<body data-page="<?= $escape($name) ?>">
    <a class="skip-link" href="#main">Skip to content</a>

    <header class="site-header" data-site-header>
        <div class="container header-inner">
            <a class="brand" href="/" aria-label="Maison Privé home">
                <span class="brand-monogram" aria-hidden="true">M<span>P</span></span>
                <span class="brand-name">MAISON PRIVÉ</span>
            </a>

            <button
                class="nav-toggle"
                type="button"
                data-menu-toggle
                aria-controls="primary-navigation"
                aria-expanded="false"
                aria-label="Open navigation"
            >
                <span class="nav-toggle-lines" aria-hidden="true"><span></span><span></span></span>
            </button>

            <nav class="primary-navigation" id="primary-navigation" aria-label="Primary navigation">
                <a href="/services"<?= $isServices ? ' aria-current="page"' : '' ?>>Experiences</a>
                <a href="/#our-approach">Our approach</a>
                <a href="/#private-access">Private access</a>
            </nav>

            <a class="button button-outline header-action" href="/services">Discover the collection</a>
        </div>
    </header>

    <main id="main">
        <?php require __DIR__ . '/pages/' . $name . '.php'; ?>
    </main>

    <footer class="site-footer" id="footer">
        <div class="container footer-main">
            <div class="footer-brand-block">
                <a class="brand footer-brand" href="/" aria-label="Maison Privé home">
                    <span class="brand-monogram" aria-hidden="true">M<span>P</span></span>
                    <span class="brand-name">MAISON PRIVÉ</span>
                </a>
                <p>Considered companionship. Thoughtfully arranged.</p>
            </div>

            <div class="footer-column">
                <span class="footer-label">Explore</span>
                <a href="/services">Experiences</a>
                <a href="/#our-approach">Our approach</a>
                <a href="/#private-access">Private access</a>
            </div>

            <div class="footer-column">
                <span class="footer-label">Our standards</span>
                <span>Adults 18+ only</span>
                <span>Mutual consent</span>
                <span>Respect and discretion</span>
            </div>

            <section class="footer-payment-policy" aria-labelledby="payment-policy-title">
                <h2 class="footer-label" id="payment-policy-title">Payment Methods &amp; Policy</h2>
                <p>Payment arrangements and instructions are provided privately by our administration team. Please confirm the payment method before initiating a transaction and retain your payment confirmation or transaction receipt.</p>
                <p class="footer-payment-note">Payment options depend on jurisdiction and are offered only where the relevant method and provider have been approved. Never rely on payment details that have not been verified through our official communication channels.</p>
                <?php if ($paymentMethodLogos !== []): ?>
                    <div class="footer-payment-logos" aria-label="Approved payment methods">
                        <?php foreach ($paymentMethodLogos as $paymentMethod): ?>
                            <img src="<?= $escape($paymentMethod['asset_url']) ?>" alt="<?= $escape($paymentMethod['alt_text']) ?>" loading="lazy" decoding="async">
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <div class="container footer-bottom">
            <p>© <?= $escape($currentYear) ?> Maison Privé. All rights reserved.</p>
            <p>All arrangements are subject to applicable law, availability and mutually agreed boundaries.</p>
        </div>
    </footer>
</body>
</html>
