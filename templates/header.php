<?php
// templates/header.php — expects $title, $desc, $canonical, $categorias, $partners
require_once __DIR__ . '/../includes/ui_icons.php';
$robotsMeta = $robotsMeta ?? 'index, follow';
$ogImage = $ogImage ?? '';
$ogType = $ogType ?? 'website';
$bodyClass = $bodyClass ?? '';
$keywords = ($route ?? '') === 'produto' ? '' : (($keywords ?? '') !== '' ? $keywords : 'deals Singapore, DHgate deals, compare prices Asia');
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$prevUrl = $prevUrl ?? null;
$nextUrl = $nextUrl ?? null;
?><!DOCTYPE html>
<html lang="en-SG">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="msvalidate.01" content="EB8F20419232E616E31A624D8AEF2E15" />
<?php seoMeta($title ?? 'Deals in Singapore, Malaysia & Philippines | MrHub Compara', $desc ?? 'Compare the best DHgate deals in Singapore, Malaysia & the Philippines. Verified USD prices, real discounts, updated from partner feeds.', $canonical ?? SITE_URL, $ogImage, $robotsMeta, $keywords, $ogType, $prevUrl, $nextUrl); ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;600;700;800&family=Rubik:wght@500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/style.min.css?v=20261230">
<link rel="icon" href="/assets/img/favicon.png" type="image/png">
<?php if (!empty($preloadLcpImage)): ?>
<link rel="preload" as="image" href="<?= esc((string) $preloadLcpImage) ?>" fetchpriority="high">
<?php endif; ?>
<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-KBX2LM8Z"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
</script>
<style id="mrf-conversion-css">
/* Click-focused conversion layer (landing-page-creator) — inlined in <head> for instant above-the-fold CTA paint */
.btn-hero{min-height:52px;padding:14px 26px;font-size:1rem;border-radius:999px;background:linear-gradient(135deg,#D93800 0%,#B32D00 100%);color:#fff;box-shadow:0 12px 26px rgba(217,56,0,.38),inset 0 1px 0 rgba(255,255,255,.2)}
.btn-hero:hover{background:linear-gradient(135deg,#C93200 0%,#9E2600 100%);color:#fff;transform:translateY(-2px);box-shadow:0 16px 32px rgba(217,56,0,.46)}
.btn-hero .icon{width:18px;height:18px}
.btn-ghost-light{min-height:52px;padding:14px 24px;font-size:.98rem;border-radius:999px;background:rgba(255,255,255,.07);color:#fff;border:1.5px solid rgba(255,255,255,.34);box-shadow:none}
.btn-ghost-light:hover{background:rgba(255,255,255,.16);border-color:rgba(255,255,255,.62);color:#fff;transform:translateY(-2px);box-shadow:none}
.card-cta{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:auto;padding-top:10px;border-top:1px solid var(--color-border-soft,#F0ECE6);font-family:var(--font-heading,'Rubik',sans-serif);font-size:.8rem;font-weight:700;letter-spacing:.01em;color:var(--color-primary-hover,#B32D00);min-height:34px}
.card-cta .icon{transition:transform .18s ease}
.card:hover .card-cta,.card-cta:hover{color:var(--color-primary,#D93800)}
.card:hover .card-cta .icon,.card-cta:hover .icon{transform:translateX(3px)}
.cta-band{position:relative;isolation:isolate;overflow:hidden;display:grid;grid-template-columns:1fr;gap:22px;align-items:center;margin:26px 0 22px;padding:28px 22px;border-radius:22px;color:#fff;background:radial-gradient(100% 120% at 100% 0%,rgba(255,90,20,.5) 0%,rgba(255,90,20,0) 58%),linear-gradient(135deg,#12161F 0%,#1C1A20 48%,#3E1708 100%);box-shadow:0 18px 40px rgba(38,24,12,.16)}
.cta-band::before{content:'';position:absolute;right:-90px;bottom:-120px;width:320px;height:320px;border-radius:50%;border:48px solid rgba(255,106,43,.14);z-index:-1;pointer-events:none}
@media(min-width:900px){.cta-band{grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);padding:38px 40px;gap:32px}}
.cta-band-eyebrow{display:inline-block;font-family:var(--font-heading,'Rubik',sans-serif);font-size:.72rem;font-weight:700;letter-spacing:.11em;text-transform:uppercase;color:#FFA36B;margin-bottom:10px}
.cta-band h2{color:#fff;font-size:clamp(1.55rem,2.8vw,2.25rem);line-height:1.1;letter-spacing:-.032em;margin:0 0 10px;max-width:18ch}
.cta-band p{color:rgba(255,255,255,.8);font-size:.95rem;line-height:1.62;margin:0;max-width:54ch}
.cta-band-actions{display:flex;flex-wrap:wrap;gap:10px}
.cta-band-actions .btn{flex:1 1 190px}
.cta-band-note{flex-basis:100%;font-size:.74rem;line-height:1.5;color:rgba(255,255,255,.62);margin:4px 0 0}
.sticky-mobile-cta .btn{background:linear-gradient(135deg,#D93800 0%,#B32D00 100%);box-shadow:0 6px 16px rgba(217,56,0,.32);font-weight:700}
@media (prefers-reduced-motion: reduce){.btn-hero:hover,.btn-ghost-light:hover,.card:hover .card-cta .icon{transform:none}}
</style>
<script type="text/javascript">
    (function(c,l,a,r,i,t,y){
        c[a]=c[a]||function(){(c[a].q=c[a].q||[]).push(arguments)};
        t=l.createElement(r);t.async=1;t.src="https://www.clarity.ms/tag/"+i;
        y=l.getElementsByTagName(r)[0];y.parentNode.insertBefore(t,y);
    })(window, document, "clarity", "script", "zvrzac71mf");
</script>
</head>
<body<?= $bodyClass !== '' ? ' class="' . esc($bodyClass) . '"' : '' ?>>
<a class="skip-link" href="#content">Skip to content</a>

<div class="utility-bar" role="note">
  <div class="container utility-inner">
    <div class="utility-items">
      <span class="utility-item"><?= uiIcon('check', 'icon') ?>Verified USD prices · Updated daily</span>
      <span class="utility-item"><?= uiIcon('shield', 'icon') ?>Real discounts only (max 85%)</span>
      <span class="utility-item"><?= uiIcon('globe', 'icon') ?>Global DHgate shipping</span>
    </div>
    <div class="utility-links">
      <a href="/how-it-works">How it works</a>
      <a href="/about">About</a>
    </div>
  </div>
</div>

<header class="site-header">
  <div class="container header-main">
    <a class="logo" href="/" aria-label="MrHub Compara — Home">
      <span class="logo-mark" aria-hidden="true">M</span>
      <span class="logo-text">
        <span class="logo-brand">MrHub <span class="logo-accent">Finds</span></span>
        <span class="logo-sub">DHgate Deals Portal</span>
      </span>
    </a>

    <form class="search-form" action="/search" method="get" role="search" autocomplete="off">
      <label class="sr-only" for="header-search-input">Search DHgate deals</label>
      <input id="header-search-input" type="search" name="q" placeholder="Search verified DHgate deals (earbuds, smartwatch, jacket, SKU)..." value="<?= esc($_GET['q'] ?? '') ?>" aria-autocomplete="list" aria-controls="search-suggest-list" aria-expanded="false">
      <button type="submit" class="search-submit" aria-label="Search deals">
        <?= uiIcon('search', 'icon') ?><span>Search</span>
      </button>
      <div id="search-suggest-list" class="search-suggest" role="listbox" hidden></div>
    </form>

    <div class="header-actions">
      <a class="header-pill-link" href="/?ordem=priority#title-all">
        <?= uiIcon('bolt', 'icon icon-sm') ?><span>Top Picks</span>
      </a>
    </div>
  </div>

  <?php if (!empty($categorias)): ?>
  <div class="cat-strip-wrap">
    <nav class="container cat-strip" aria-label="Product categories">
      <a href="/"<?= $currentPath === '/' ? ' aria-current="page"' : '' ?>><?= uiIcon('grid', 'icon') ?><span>All Deals</span></a>
      <?php foreach ($categorias as $c): ?>
        <a href="/category/<?= esc($c['slug']) ?>"<?= ($currentPath === '/category/' . $c['slug']) ? ' aria-current="page"' : '' ?>><?= categoryIcon((string) $c['slug'], 'icon') ?><span><?= esc($c['name']) ?></span></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <?php endif; ?>
</header>

<main class="container page-main" id="content">
