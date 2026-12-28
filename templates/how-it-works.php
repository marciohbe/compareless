<?php include __DIR__ . '/header.php'; ?>
<?php
$verifiedIso = gmdate('c', filemtime(__FILE__));
$verifiedDisplay = date('d M Y', filemtime(__FILE__));
$howFaqs = [
    ['q' => 'Is MrHub Compara free to use?', 'a' => 'Yes. We earn a small affiliate commission from DHgate when you buy through our verified links, at no extra cost to you.'],
    ['q' => 'Why can the final checkout price differ slightly on DHgate?', 'a' => 'Marketplace prices and regional shipping fees update frequently. Each listing shows its actual feed check date in USD; always verify the final cart total on DHgate before paying.'],
    ['q' => 'How does MrHub Compara handle out-of-stock products?', 'a' => 'When an explicit stock signal or a completed full feed confirms unavailability, we mark it as out of stock with Schema.org OutOfStock metadata and show active alternatives instead of returning broken 404 pages.'],
    ['q' => 'Do you ship to Singapore, Malaysia, and the Philippines?', 'a' => 'MrHub Compara does not ship orders — DHgate sellers handle fulfillment and delivery worldwide. Always confirm shipping times and import fees on DHgate before checkout.'],
];
jsonLd(breadcrumbLd([
    ['name' => 'Home', 'url' => SITE_URL . '/'],
    ['name' => 'How it works', 'url' => $canonical],
]));
jsonLd(webPageLd($title ?? 'How MrHub Compara Works', $desc ?? '', $canonical, 'WebPage', $verifiedIso));
jsonLd(faqPageLd($howFaqs));
?>
<nav class="breadcrumb" aria-label="Breadcrumb">
  <a href="/">Home</a>
  <span class="sep" aria-hidden="true">/</span>
  <span aria-current="page">How it works</span>
</nav>

<section class="page-hero">
  <div class="page-hero-main">
    <span class="page-hero-icon" aria-hidden="true"><?= uiIcon('shield', 'icon') ?></span>
    <div>
  <span class="freshness-tag">Methodology verified: <time datetime="<?= esc($verifiedIso) ?>"><?= esc($verifiedDisplay) ?></time></span>
  <h1>How MrHub Compara works</h1>
  <p class="geo-answer">MrHub Compara works through a four-stage automated verification pipeline that imports DHgate affiliate listings in USD, with check dates that vary by item. First, our server streams DHgate’s seven official commission-tier XML feeds (Tiers A through G) using low-memory XMLReader parsing. Second, automated quality gates clean keyword-stuffed titles, block counterfeit or replica listings, and reject inflated discounts above 85%. Third, each verified product is mapped to one of eight categories, assigned a canonical SEO URL, and tracked in a USD price-history ledger whenever its price changes. Fourth, shoppers compare deals and click through to DHgate via verified affiliate links to complete checkout under DHgate buyer protection.</p>
    </div>
  </div>
</section>

<ol class="steps-grid">
  <li class="step-card">
    <span class="step-num">1</span>
    <h2>Stream 7 DHgate XML feeds</h2>
    <p>Our server downloads and streams DHgate’s 7 official affiliate XML feeds (Tiers A–G) in USD; check dates vary by listing.</p>
  </li>
  <li class="step-card">
    <span class="step-num">2</span>
    <h2>Enforce quality filters</h2>
    <p>Counterfeit or replica keywords are blocked, spammy titles and placeholder descriptions are cleaned, and any discount above 85% is rejected automatically.</p>
  </li>
  <li class="step-card">
    <span class="step-num">3</span>
    <h2>Track USD price history</h2>
    <p>Each deal is categorized, prioritized by verified rating and commission tier, and logged in <code>price_history</code> whenever the price moves.</p>
  </li>
  <li class="step-card">
    <span class="step-num">4</span>
    <h2>Shop directly on DHgate</h2>
    <p>Click “View Deal on DHgate” to open the verified DHgate product page through our affiliate link and complete checkout with DHgate buyer protection.</p>
  </li>
</ol>

<?php
$ctaBandId = 'title-how-cta';
$ctaEyebrow = 'Start comparing';
$ctaTitle = 'See today’s verified finds for yourself.';
$ctaText = 'Browse live DHgate deals in USD, sorted by value, rating or discount depth — free to use, updated from partner feeds.';
$ctaPrimaryHref = '/#title-flash';
$ctaPrimaryLabel = 'Shop Flash Deals';
$ctaPrimaryIcon = 'bolt';
$ctaSecondaryHref = '/?ordem=rating#title-all';
$ctaSecondaryLabel = 'Browse Top Rated';
$ctaSecondaryIcon = 'star';
include __DIR__ . '/cta-band.php';
?>

<section class="guide" aria-labelledby="title-how-faq">
  <h2 id="title-how-faq">Frequently asked questions</h2>
  <?php foreach ($howFaqs as $f): ?>
    <details><summary><?= esc($f['q']) ?></summary><p><?= esc($f['a']) ?></p></details>
  <?php endforeach; ?>
  <p style="margin-top:16px;"><a class="btn" href="/">Explore verified deals</a></p>
</section>
<?php include __DIR__ . '/footer.php'; ?>
