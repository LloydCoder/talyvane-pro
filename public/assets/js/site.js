(() => {
    'use strict';

    const root = document.documentElement;
    root.classList.add('js');

    const menuButton = document.querySelector('[data-menu-toggle]');
    const navigation = document.querySelector('#primary-navigation');
    const mobileBreakpoint = window.matchMedia('(max-width: 680px)');

    const closeMenu = (restoreFocus = false) => {
        if (!menuButton || !navigation) {
            return;
        }

        menuButton.setAttribute('aria-expanded', 'false');
        menuButton.setAttribute('aria-label', 'Open navigation');
        navigation.classList.remove('is-open');

        if (restoreFocus) {
            menuButton.focus();
        }
    };

    if (menuButton && navigation) {
        menuButton.addEventListener('click', () => {
            const expanded = menuButton.getAttribute('aria-expanded') === 'true';
            const nextExpanded = !expanded;

            menuButton.setAttribute('aria-expanded', String(nextExpanded));
            menuButton.setAttribute(
                'aria-label',
                nextExpanded ? 'Close navigation' : 'Open navigation'
            );
            navigation.classList.toggle('is-open', nextExpanded);
        });

        navigation.addEventListener('click', (event) => {
            if (event.target instanceof Element && event.target.closest('a')) {
                closeMenu();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && menuButton.getAttribute('aria-expanded') === 'true') {
                closeMenu(true);
            }
        });

        document.addEventListener('click', (event) => {
            if (
                menuButton.getAttribute('aria-expanded') === 'true'
                && event.target instanceof Node
                && !menuButton.contains(event.target)
                && !navigation.contains(event.target)
            ) {
                closeMenu();
            }
        });

        mobileBreakpoint.addEventListener('change', (event) => {
            if (!event.matches) {
                closeMenu();
            }
        });
    }

    const header = document.querySelector('[data-site-header]');
    if (header) {
        const updateHeader = () => {
            header.classList.toggle('is-scrolled', window.scrollY > 12);
        };

        window.addEventListener('scroll', updateHeader, { passive: true });
        updateHeader();
    }

    const revealItems = document.querySelectorAll('[data-reveal]');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    if (!reducedMotion && 'IntersectionObserver' in window) {
        const observer = new IntersectionObserver((entries, activeObserver) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('is-visible');
                    activeObserver.unobserve(entry.target);
                }
            });
        }, { threshold: 0.12 });

        revealItems.forEach((item) => observer.observe(item));
    } else {
        revealItems.forEach((item) => item.classList.add('is-visible'));
    }
})();
