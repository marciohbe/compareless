# Design System Master File — finds.mrhubcompara.com (MrHub Finds)

> **Methodology:** `ui-ux-pro-max` Design Intelligence (E-commerce Clean + Feature-Rich Showcase / Conversion)
> **Conversion structure:** `landing-page-creator` (AIDA, proof bar, repeated CTA, mobile-first click layer)
> **Brand identity kept:** ember orange, ink charcoal, Rubik + Nunito Sans, logo "MrHub Finds · DHgate Deals Portal"
> **Visual reference:** warm editorial marketplace (premium take on `pt.dhgate.com`)
> **Updated:** 2026-12-19

---

## 1. Color Palette (WCAG AA verified)

| Role | Hex | CSS Variable | Contrast / Usage |
|---|---|---|---|
| Canvas Background | `#F4F2EF` | `--color-bg` | Warm neutral canvas so product photos stand out |
| Surface / Card | `#FFFFFF` | `--color-surface` | Product cards, header, filter sidebar, buy box |
| Surface Soft | `#FAF8F5` | `--color-surface-soft` | Spec strips, subtle chips, table headers |
| Cream Tint | `#FFF4EC` | `--color-cream` | How-it-works band, geo answer, icon tiles |
| Cream Deep | `#FFE6D6` | `--color-cream-deep` | Hover tints on warm pills |
| Primary / CTA | `#D93800` | `--color-primary` | 4.65:1 with `#FFFFFF` — buttons, active links |
| Primary Hover | `#B32D00` | `--color-primary-hover` | 6.38:1 with `#FFFFFF` — hover/active, CTA end-stop |
| Primary Bright | `#FF5A14` | `--color-primary-bright` | Decorative gradient / icon tiles only (never text bg) |
| Primary Soft | `#FFF0E8` | `--color-primary-soft` | Subtle warm pills & hover tint |
| Price Emphasis | `#C42600` | `--color-price` | 5.79:1 on `#FFFFFF` — bold price display |
| Discount Badge | `#DC2626` | `--color-badge-flash` | 4.83:1 with `#FFFFFF` — `-XX%` pills |
| Trust / Verified | `#047857` | `--color-trust` | 5.48:1 on `#FFFFFF` — verified / free shipping |
| Trust Soft | `#E9FBF2` | `--color-trust-soft` | Soft green background for micro-trust signals |
| Rating Star | `#E08A00` | `--color-star` | Star icon fill with `#12161F` numeric text |
| Ink Primary | `#12161F` | `--color-ink` | 17.4:1 on `#FFFFFF` — headings, primary labels |
| Ink Secondary | `#3B4250` | `--color-ink-secondary` | Body copy, descriptions |
| Ink Muted | `#646C7A` | `--color-ink-muted` | 5.29:1 on `#FFFFFF` — metadata, strike-through prices |
| Border | `#E6E0D8` | `--color-border` | Cards, inputs, dividers (warm neutral) |
| Border Soft | `#F0ECE6` | `--color-border-soft` | Inner dividers, card CTA rule |
| Dark Chrome | `#151922` | `--color-dark` | Utility bar, footer, hero & CTA band base |
| Hero Highlight | `#FFA36B` | inline `.hero-highlight` | 8.88:1 on `#151922` — accent words in dark blocks |

**Contrast rules:** white text only on `#D93800`, `#B32D00`, `#C42600`, `#DC2626`, `#047857` or dark ink surfaces. `#FF5A14` is decorative (gradients, icon tiles) and never a text background.

---

## 2. Typography (`ui-ux-pro-max` E-commerce Clean)

- **Heading / Price / Button Font:** `Rubik` (500, 600, 700, 800) — geometric, crisp tabular numerals (`font-variant-numeric: tabular-nums`), tight tracking on hero (`-0.035em`).
- **Body & UI Font:** `Nunito Sans` (400, 600, 700, 800) — high scannability for compact product cards and dense catalogs.
- **Base Size:** `16px` (`1rem`), line-height `1.55`; inputs stay `16px` to prevent iOS zoom.
- **Hero H1:** `clamp(2rem, 5.4vw, 2.55rem)` mobile → `clamp(2.3rem, 3.3vw, 3.15rem)` desktop; headline ≤ 8 words with accent span.
- **Section H2:** `clamp(1.32rem, 2.1vw, 1.78rem)`; eyebrows `0.72rem` uppercase, `letter-spacing: 0.11em`, with a 20px ember rule.
- **Google Fonts (`display=swap`):**
  `https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;600;700;800&family=Rubik:wght@500;600;700;800&display=swap`

---

## 3. Spacing, Radii, Elevation & Breakpoints

- **4/8px Spacing Scale:** `--space-1..12` (4 → 48px); sections `28–34px` padding on desktop, `18–22px` on mobile.
- **Radii:** `--radius-sm: 8px`, `--radius-md: 12px`, `--radius-lg: 16px`, `--radius-xl: 22px`, `--radius-pill: 999px`.
- **Container Max Width:** `1320px` (24px lateral padding ≥768px).
- **Shadows:** warm-tinted (`rgba(38, 24, 12, …)`) `xs / sm / md / hover`.
- **Breakpoints:** `640px` (2→3 card cols), `768px`, `900px` (desktop header + 3-step grid), `960px` (catalog sidebar + sticky PDP offset), `1024px` (4-col grid, category rail, 5-col carousel), `1280px` (5-col home grid, hero spotlight).
- **Responsive Grid:** 2 columns mobile (`10px` gap) · 3 columns ≥640 · 4 columns ≥1024/1280; category pages with sidebar: 3 columns ≥640, 4 columns ≥1280.

---

## 4. Conversion Architecture (`landing-page-creator` AIDA)

**Home (`/`)**
1. **Hero (Attention):** category rail + dark ember banner (headline, lead, `Shop Flash Deals` primary CTA, `Top Rated Finds` ghost CTA, 3 assurance checks, 4 live stats) + numbered "Today's Top Picks" (4 items).
2. **Proof bar (Interest/Trust):** 4 proof items — checked in USD daily, real discounts only (≤85%), price history tracked, checkout on DHgate.
3. **Hot & Flash Deals** carousel → **Most Wanted & Top Rated** warm band → **Selection by Category** tiles.
4. **How it works** 3-step block (Browse → Compare → Buy on DHgate) removes objections before the long catalog.
5. **Explore All Verified Deals** filters + 5-col grid + SEO pagination.
6. **Final CTA band (Action):** dark ember band with dual CTA + affiliate disclosure (`templates/cta-band.php`).
7. **GEO answer + price table + FAQ** for AI citation and last-mile objections.

**Deal page (`/produto/{slug}`)**
- 2-column split: sticky 1:1 gallery (`fetchpriority="high"`) + cream "deal ticket" buy box (price, old price, `-XX%`, savings pill, full-width gradient CTA, checkout microcopy, 3 trust lines).
- Bottom `deal-cta-panel` repeats price + CTA before related deals.
- Sticky mobile bottom CTA bar with price + label (`padding-bottom` body offset).

**Category / Partner / Search**
- Ember-tinted `page-hero` with icon tile, eyebrow stat, H1, lead, stat chips (category).
- Sticky filter sidebar ≥960px, slide-over drawer <960px (Escape + backdrop close, 42px targets).
- Category: discount-sorting CTA band before the guide/FAQ.

**Click layer (inline CSS in `templates/header.php` → `<style id="mrf-conversion-css">`)**
- `.btn-hero`, `.btn-ghost-light`, `.card-cta`, `.cta-band*`, `.sticky-mobile-cta .btn` — inlined so above-the-fold CTAs paint immediately; duplicated nowhere else.

---

## 5. Core Component Rules

- **Header:** CSS grid areas — mobile `logo | actions` / `search`; desktop `logo | search | actions` (≥900px). Category strip collapses when `.is-compact` (scroll > 48px). Logo is `<a>`/`<span>`, never `<h1>`.
- **Product Card:** square `aspect-ratio: 1/1` (`loading="lazy"`, `width/height` set, 0 CLS), corner discounts, 2-line title, tabular price + strikethrough + `Save $X` chip, rating/sold signals, persistent `View deal →` CTA row (`.card-cta`, unique `sr-only` suffix). Hover: `translateY(-4px)` + warm shadow + image scale.
- **Carousel rail:** scroll-snap x proximity, `contain: paint` so horizontal scroll never leaks into page-level overflow.
- **Buttons:** min 46px (52px hero, 54px buy box), pill radius, ember gradient `#D93800 → #B32D00`, hover lift + shadow.
- **Accessibility:** one `<h1>` per page, `:focus-visible` outlines, `prefers-reduced-motion`, 44px+ touch targets, no emoji icons (inline SVG `includes/ui_icons.php`), outbound DHgate links always `target="_blank" rel="sponsored noopener noreferrer"`.
- **Analytics:** Google Tag Manager `GTM-KBX2LM8Z` + Microsoft Clarity `zvrzac71mf` (in `templates/header.php` `<head>`; Clarity script placed after the conversion style).

---

## 6. Pre-Delivery Checklist

- [x] Zero emojis as UI icons — uniform inline SVG set (`includes/ui_icons.php`)
- [x] Exactly one `<h1>` per page (verified by `tools/test_ui_templates.php`)
- [x] All outbound DHgate links carry `rel="sponsored noopener noreferrer"` + `target="_blank"`
- [x] `fetchpriority="high"` on main PDP image; `loading="lazy"` on card/related images
- [x] Explicit image dimensions & `aspect-ratio: 1/1` (CLS < 0.1)
- [x] 44x44px minimum touch targets, zero horizontal page overflow at 390 / 1440
- [x] Visible `:focus-visible` outlines and `@media (prefers-reduced-motion: reduce)`
- [x] WCAG AA contrast on all text/CTA pairs
- [x] Clarity tag `zvrzac71mf` present in `<head>` of every route
