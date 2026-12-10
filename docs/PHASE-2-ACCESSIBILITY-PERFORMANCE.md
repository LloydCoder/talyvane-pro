# Phase 2 — Accessibility and Performance Baseline

## Conformance target

Target WCAG 2.2 Level AA for the public experience. WCAG 2.2 is the current W3C Recommendation and adds criteria including Focus Not Obscured (Minimum), Dragging Movements and Target Size (Minimum). The implementation is not certified and has not yet completed a human assistive-technology audit.

## Implemented accessibility controls

- Semantic header, navigation, main and footer landmarks.
- One clear page-level H1 and meaningful section headings.
- Skip-to-content link.
- Visible keyboard focus with a 3px outline and offset.
- Navigation button with an accessible name, `aria-controls` and `aria-expanded`.
- Escape closes the mobile menu and restores focus to the toggle.
- Navigation closes after link activation, outside click and return to the desktop breakpoint.
- Mobile navigation links have a 44 CSS-pixel minimum line-box target.
- Content and navigation remain visible if JavaScript is unavailable.
- Reveal effects use Intersection Observer only as progressive enhancement.
- Reduced-motion preference removes reveal transforms and minimizes transitions.
- Responsive CSS is designed to reflow at 320 CSS pixels.
- No autoplay media, color-only status or drag-only interaction.

## Automated contrast verification

The PHP design-system test calculates relative luminance from the CSS hex tokens and checks these pairs against WCAG contrast thresholds: 4.5:1 for text and 3:1 for the focus indicator. It tests all five token themes.

Black Label representative values:

| Foreground | Background | Contrast |
|---|---|---:|
| #f3efe7 page text | #101113 page background | 16.47:1 |
| #aaa49a muted text | #101113 page background | 7.63:1 |
| #aaa49a muted text | #17191c dark section | 7.12:1 |
| #101113 editorial text | #e8e1d5 paper surface | 14.54:1 |
| #57534d muted editorial text | #e8e1d5 paper surface | 5.88:1 |
| #dfc89f page accent | #101113 page background | 11.60:1 |
| #6f5736 editorial accent | #e8e1d5 paper surface | 5.23:1 |
| #8b8984 footer text | #0b0c0d footer background | 5.60:1 |
| #dfc89f footer accent | #0b0c0d footer background | 12.03:1 |
| #101113 primary button text | #c5a36d primary button | 7.95:1 |

The test also checks the semantic equivalents for International Editorial, Modern Boutique, Private Members Club and Private Concierge. It does not prove every hover, focus, disabled, selected or future component state is compliant. Contrast values are derived from the authored token pairs, not from screenshots of every browser rendering.

## Motion and progressive enhancement

The public site uses a small deferred first-party script. It controls the mobile menu, header scroll state and one shared IntersectionObserver for reveal targets. There are no third-party JavaScript libraries, remote fonts, autoplay video or scroll hijacking. Reduced-motion users see content immediately without reveal transforms. Without JavaScript, the navigation remains visible and the page remains readable.

## Performance targets

Use Google's Core Web Vitals "good" thresholds at the 75th percentile, segmented by mobile and desktop:
- Largest Contentful Paint (LCP): 2.5 seconds or less.
- Interaction to Next Paint (INP): 200 milliseconds or less.
- Cumulative Layout Shift (CLS): 0.1 or less.

The CSS-first hero, system fonts, server-rendered HTML, deferred small script and absence of remote media reduce initial network dependencies. These are design choices, not measured performance results. Lighthouse/PageSpeed and field-data collection remain outstanding until a staging host is selected.

## Validation status

Automated in CI:
- PHP lint and unit/integration tests on PHP 8.5 and 8.6.
- MySQL 8.4 migration integration.
- Application preflight and database connectivity.
- HTTP smoke tests for homepage, services, 404, HEAD and CSS delivery.
- Automated semantic-theme contrast tests.
- Semgrep PHP analysis and Gitleaks full-history scanning.

Manual validation still required:
- Keyboard-only walkthrough on desktop and mobile.
- VoiceOver and NVDA screen-reader review.
- Browser accessibility scan and manual review of all findings.
- 200% text zoom and 320 CSS-pixel reflow.
- Touch-target and orientation review on real devices.
- Reduced-motion testing on supported mobile and desktop browsers.
- Lighthouse/PageSpeed on the chosen staging host and field Core Web Vitals after launch.

## Primary references

- W3C, Web Content Accessibility Guidelines (WCAG) 2.2: https://www.w3.org/TR/WCAG22/
- W3C, Understanding WCAG 2.2: https://www.w3.org/WAI/WCAG22/Understanding/
- W3C, Target Size (Minimum): https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum
- MDN, prefers-reduced-motion: https://developer.mozilla.org/en-US/docs/Web/CSS/Reference/At-rules/@media/prefers-reduced-motion
- MDN, Intersection Observer API: https://developer.mozilla.org/en-US/docs/Web/API/Intersection_Observer_API
- Google Search Central, Core Web Vitals: https://developers.google.com/search/docs/appearance/core-web-vitals
- Google Search Central, Meta robots tag: https://developers.google.com/search/docs/crawling-indexing/robots-meta-tag
- OWASP ASVS 5.0.0: https://asvs.owasp.org/
- OWASP Top 10:2025: https://owasp.org/projects/Top-Ten
