<?php include __DIR__ . '/header.php'; ?>
<?php
$verifiedIso = gmdate('c', filemtime(__FILE__));
$verifiedDisplay = date('d M Y', filemtime(__FILE__));
jsonLd(breadcrumbLd([
    ['name' => 'Home', 'url' => SITE_URL . '/'],
    ['name' => 'About', 'url' => $canonical],
]));
jsonLd(organizationLd());
jsonLd(webPageLd($title ?? 'About MrHub Compara', $desc ?? '', $canonical, 'AboutPage', $verifiedIso));
?>
<nav class="breadcrumb" aria-label="Breadcrumb">
  <a href="/">Home</a>
  <span class="sep" aria-hidden="true">/</span>
  <span aria-current="page">About</span>
</nav>

<section class="page-hero">
  <span class="freshness-tag">Policy updated: <time datetime="<?= esc($verifiedIso) ?>"><?= esc($verifiedDisplay) ?></time></span>
  <h1>About MrHub Compara</h1>
  <p class="geo-answer">MrHub Compara (finds.mrhubcompara.com) is an independent affiliate deal-curation and price-tracking portal dedicated to helping shoppers compare verified DHgate listings in USD. Instead of manually browsing raw marketplace feeds, shoppers can search and filter more than one million screened products across eight categories, check historical USD price movements, and click directly through to DHgate for protected checkout. MrHub Compara never sells inventory, processes payment cards, or ships orders; all fulfillment, warranties, and buyer protection stay directly with DHgate. Outbound product links use official DHgate affiliate tracking, meaning qualifying purchases may generate a referral commission at zero additional cost to the shopper.</p>
</section>

<section class="info-grid" aria-label="Mission and standards">
  <article class="info-card">
    <span class="info-card-icon"><?= uiIcon('search', 'icon') ?></span>
    <div>
      <h3>What we do</h3>
      <p>We stream DHgate’s 7 official commission-tier XML feeds daily, normalize USD prices, and track price history so real markdowns stand out clearly.</p>
    </div>
  </article>
  <article class="info-card">
    <span class="info-card-icon"><?= uiIcon('shield', 'icon') ?></span>
    <div>
      <h3>What we do not do</h3>
      <p>We do not sell inventory, process card payments, or ship parcels. Clicking “View Deal on DHgate” opens DHgate where buyer protection applies.</p>
    </div>
  </article>
  <article class="info-card">
    <span class="info-card-icon"><?= uiIcon('tag', 'icon') ?></span>
    <div>
      <h3>How we stay free</h3>
      <p>Outbound links carry DHgate’s direct affiliate tracking (<code>rel="sponsored"</code>). If you complete a purchase on DHgate, we may earn a commission at zero extra cost.</p>
    </div>
  </article>
</section>

<section class="guide" aria-labelledby="title-quality-rules">
  <h2 id="title-quality-rules">What are our quality &amp; curation rules?</h2>
  <ul>
    <li>Only allowlisted, verified partner feeds are imported — powered by DHgate’s 7 official affiliate XML feeds (Tiers A–G).</li>
    <li>Only in-stock listings with a clean title, valid HTTPS image URL, and canonical DHgate product URL pass validation.</li>
    <li>Discounts exceeding 85% are rejected automatically as unrealistic and never displayed.</li>
    <li>Listings containing replica, counterfeit, or fake-brand keywords are blocked prior to database insertion.</li>
    <li>Products missing from the latest full feed sync are marked as <code>out_of_stock</code> (retaining HTTP 200 and <code>OutOfStock</code> schema instead of causing mass 404 errors).</li>
  </ul>
  <p><a class="btn" href="/">Browse today’s verified deals</a></p>
</section>
<?php include __DIR__ . '/footer.php'; ?>
