# Phase 2 — Accessibility and Performance Baseline

## Conformance target

Target WCAG 2.2 Level AA for the public experience. The current delivery establishes semantic structure and several technical controls; it is not yet certified or fully audited by assistive-technology users.

## Accessibility requirements implemented

- Semantic header, primary navigation, main landmark, footer and ordered heading hierarchy.
- Skip-to-content link.
- Visible keyboard focus with a 3px outline and offset.
- Accessible mobile navigation with an announced toggle state, Escape-to-close and link activation close behavior.
- Navigation links use a 44px minimum mobile line-box target; this intentionally exceeds WCAG 2.2 AA's 24 by 24 CSS pixel minimum.
- Content and navigation remain visible and usable when JavaScript is unavailable.
- Motion reveal effects activate only when JavaScript is enabled and are disabled for prefers-reduced-motion.
- No color-only status indicators or autoplay media.
- Responsive layout is designed for reflow down to 320 CSS pixels.

## Contrast review

The authored semantic colors were checked against their actual background tokens. Key combinations meet the WCAG AA 4.5:1 text contrast threshold:

| Foreground | Background | Contrast |
|---|---|---:|
| #6f5736 | #e8e1d5 | 5.23:1 |
| #57534d | #e8e1d5 | 5.88:1 |
| #625d55 | #e8e1d5 | 5.03:1 |
| #aaa49a | #17191c | 7.12:1 |
| #94928e | #101113 | 6.08:1 |
| #92908b | #0b0c0d | 6.14:1 |
| #c5a36d | #101113 | 7.95:1 |

This is a token-level contrast check, not a substitute for testing all rendered states, hover/focus combinations, user zoom, or future themes. Alternative theme tokens require their own full contrast audit before activation.

## Motion and progressive enhancement

The site uses a small deferred first-party script. It controls the mobile menu, header scroll state and one shared IntersectionObserver for reveal targets. There are no third-party JavaScript libraries, remote fonts, autoplay video or scroll hijacking. When reduced motion is requested, reveal content is immediately visible and non-essential transitions are minimized. Without JavaScript, the mobile navigation is visible and all page content remains readable.

## Performance targets

Use Google's current Core Web Vitals good thresholds as release targets at the 75th percentile, segmented by mobile and desktop:
- LCP: 2.5 seconds or less.
- INP: 200 milliseconds or less.
- CLS: 0.1 or less.

The current CSS-first hero, system-font stacks, deferred small script and absence of remote media reduce initial network dependencies. These are architectural choices, not measured performance results. Lighthouse/PageSpeed and field data collection are deferred until a staging domain and real hosting environment exist.

## Validation status

Automated in CI:
- PHP lint and 31 unit/integration tests on PHP 8.5 and 8.6.
- MySQL 8.4 migration integration.
- App preflight and database connectivity.
- HTTP smoke tests for homepage, services, 404, HEAD and CSS delivery.
- Semgrep and Gitleaks.

Still required before launch:
- Keyboard-only walkthrough at desktop and mobile breakpoints.
- Screen-reader review with VoiceOver and NVDA.
- Browser-based accessibility scan and manual review of any findings.
- Reflow and text-spacing test at 320 CSS pixels and 200% text zoom.
- Real-device touch-target, orientation and reduced-motion verification.
- Lighthouse/PageSpeed measurements on the selected staging host and Core Web Vitals field data after launch.

## Primary references

- W3C, Web Content Accessibility Guidelines 2.2: https://www.w3.org/TR/WCAG22/
- W3C, Understanding Target Size (Minimum): https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum
- MDN, prefers-reduced-motion: https://developer.mozilla.org/en-US/docs/Web/CSS/Reference/At-rules/@media/prefers-reduced-motion
- MDN, Intersection Observer API: https://developer.mozilla.org/en-US/docs/Web/API/Intersection_Observer_API
- Google Search Central, Core Web Vitals: https://developers.google.com/search/docs/appearance/core-web-vitals
