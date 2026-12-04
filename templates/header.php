<?php
// templates/header.php — expects $title, $desc, $canonical, $categorias, $partners
$robotsMeta = $robotsMeta ?? 'index, follow';
$ogImage = $ogImage ?? '';
$ogType = $ogType ?? 'website';
$keywords = ($keywords ?? '') !== '' ? $keywords : 'deals Singapore, DHgate deals, compare prices Asia';
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
?><!DOCTYPE html>
<html lang="en-SG">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php seoMeta($title ?? 'Deals in Singapore, Malaysia & Philippines | MrHub Compara', $desc ?? 'Compare the best deals in Singapore, Malaysia & the Philippines from DHgate via Awin. Verified USD prices, updated daily.', $canonical ?? SITE_URL, $ogImage, $robotsMeta, $keywords, $ogType); ?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/assets/css/style.css">
<link rel="icon" href="/assets/img/favicon.png" type="image/png">
</head>
<body>
<a class="skip-link" href="#content">Skip to content</a>
<div class="trust-bar" role="note">
  <div class="container">
    <span>✓ Prices checked daily in USD</span>
    <span>✓ Real discounts only — never above 85%</span>
    <span>✓ Secure checkout on the partner store</span>
  </div>
</div>
<header class="site-header">
  <div class="container header-inner">
    <a class="logo" href="/" aria-label="MrHub Compara — home"><span class="logo-mark" aria-hidden="true">M</span>MrHub <span>Compara</span></a>
    <button class="menu-toggle" type="button" aria-expanded="false" aria-controls="main-menu" aria-label="Open menu">
      <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
    </button>
    <nav class="main-nav" id="main-menu" aria-label="Categories">
      <?php foreach (($categorias ?? []) as $c): ?>
        <a href="/category/<?= esc($c['slug']) ?>"<?= ($currentPath === '/category/' . $c['slug']) ? ' aria-current="page"' : '' ?>><?= esc($c['name']) ?></a>
      <?php endforeach; ?>
    </nav>
    <form class="search-form" action="/search" method="get" role="search">
      <input type="search" name="q" placeholder="Search earbuds, dresses, lamps..." aria-label="Search deals" value="<?= esc($_GET['q'] ?? '') ?>">
      <button type="submit" aria-label="Search"><svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg><span aria-hidden="true">Search</span></button>
    </form>
  </div>
</header>
<main class="container" id="content">
