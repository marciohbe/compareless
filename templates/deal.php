<?php
$bodyClass = 'has-sticky-cta';
$preloadLcpImage = !empty($p['image_url']) ? (string) $p['image_url'] : '';
include __DIR__ . '/header.php';

$dealH1 = $p['h1'] ?? $p['clean_title'] ?? $p['title'];
$specs = !empty($p['specs']) ? (json_decode((string) $p['specs'], true) ?: []) : [];
$freeShip = ($specs['free_shipping'] ?? null) === true;
$isOutOfStock = $isOutOfStock ?? ((($p['status'] ?? 'active') === 'out_of_stock') || ((int) ($p['active'] ?? 1) === 0));
$savedUsd = (!empty($p['original_price_usd']) && (float) $p['original_price_usd'] > (float) $p['price_usd'])
    ? ((float) $p['original_price_usd'] - (float) $p['price_usd'])
    : null;
$lowest = $history ? min(array_column($history, 'price')) : (float) $p['price_usd'];
$highest = $history ? max(array_column($history, 'price')) : (float) $p['price_usd'];
$productMain = $p;
$checkedIso = gmdate('c', strtotime((string) ($p['last_checked'] ?: ($p['updated_at'] ?? 'now'))));
$checkedDisplay = date('d M Y', strtotime((string) ($p['last_checked'] ?: ($p['updated_at'] ?? 'now'))));
$checkIsOld = !empty($p['last_checked']) && strtotime((string) $p['last_checked']) < time() - 7 * 86400;
$cleanDescription = cleanDisplayDescription($p['description'] ?? null);
$productGeoSummary = buildProductGeoSummary($p, (float) $lowest, (float) $highest, $isOutOfStock);

jsonLd(breadcrumbLd([
    ['name' => 'Home', 'url' => SITE_URL . '/'],
    ['name' => $p['category_name'], 'url' => SITE_URL . '/category/' . $p['category_slug']],
    ['name' => $dealH1, 'url' => $canonical],
]));
$mrhubSeo = $mrhubSeo ?? null;
$hasMrhubSeo = class_exists('MrHubSeoAdapter');
jsonLd($hasMrhubSeo ? MrHubSeoAdapter::enrichProductSchema(productLd($p), $mrhubSeo) : productLd($p));
if ($hasMrhubSeo && !empty($mrhubSeo)) {
    $mrhubFaq = MrHubSeoAdapter::buildFaqSchema($mrhubSeo);
    if ($mrhubFaq !== null) { jsonLd($mrhubFaq); }
}
jsonLd(webPageLd($title ?? $dealH1, $desc ?? '', $canonical, 'ItemPage'));
?>
<nav class="breadcrumb" aria-label="Breadcrumb">
  <a href="/">Home</a>
  <span class="sep" aria-hidden="true">/</span>
  <a href="/category/<?= esc($p['category_slug']) ?>"><?= esc($p['category_name']) ?></a>
  <span class="sep" aria-hidden="true">/</span>
  <span aria-current="page"><?= esc($dealH1) ?></span>
</nav>

<article class="pdp-card">
  <div class="pdp-grid">
    <div class="pdp-gallery">
      <?php if (!empty($p['image_url'])): ?>
        <img src="<?= esc($p['image_url']) ?>" alt="<?= esc($dealH1) ?>" width="600" height="600" fetchpriority="high" decoding="async">
      <?php endif; ?>
      <?php if (!empty($p['discount_pct'])): ?>
        <span class="badge-discount">-<?= (int) $p['discount_pct'] ?>%</span>
      <?php endif; ?>
    </div>

    <div class="pdp-info">
      <p class="pdp-kicker">
        <?php if ($isOutOfStock): ?>
          <span class="badge-oos">Out of stock</span>
        <?php else: ?>
          <span class="badge-verified"><?= uiIcon('check', 'icon icon-sm') ?>Verified offer</span>
        <?php endif; ?>
        <span><?= esc($p['partner_name']) ?></span>
        <span aria-hidden="true">·</span>
        <a href="/category/<?= esc($p['category_slug']) ?>"><?= esc($p['category_name']) ?></a>
        <?php if (!empty($p['brand'])): ?>
          <span aria-hidden="true">·</span>
          <span><?= esc($p['brand']) ?></span>
        <?php endif; ?>
      </p>

      <h1><?= esc($dealH1) ?></h1>

      <?php if (!empty($p['rating']) || !empty($p['sales']) || $freeShip): ?>
        <div class="pdp-meta-row">
          <?php if (!empty($p['rating'])): ?>
            <span class="signal-star"><?= uiIcon('star', 'icon') ?><?= number_format((float) $p['rating'], 1) ?> / 5</span>
          <?php endif; ?>
          <?php if (!empty($p['sales'])): ?>
            <span><?= number_format((int) $p['sales']) ?> sold</span>
          <?php endif; ?>
          <?php if ($freeShip): ?>
            <span class="signal-trust"><?= uiIcon('truck', 'icon icon-sm') ?>Free shipping</span>
          <?php else: ?>
            <span class="signal-ship"><?= uiIcon('globe', 'icon icon-sm') ?>International shipping</span>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <div class="pdp-buy-box">
        <div class="pdp-price-line">
          <strong class="pdp-price-now"><?= formatPriceUSD((float) $p['price_usd']) ?></strong>
          <?php if (!empty($p['original_price_usd']) && (float) $p['original_price_usd'] > (float) $p['price_usd']): ?>
            <span class="pdp-price-old"><?= formatPriceUSD((float) $p['original_price_usd']) ?></span>
          <?php endif; ?>
          <?php if (!empty($p['discount_pct'])): ?>
            <span class="pdp-discount-pill">-<?= (int) $p['discount_pct'] ?>%</span>
          <?php endif; ?>
          <?php if ($savedUsd !== null && $savedUsd >= 0.5): ?>
            <span class="pdp-save-text">Save <?= formatPriceUSD($savedUsd) ?></span>
          <?php endif; ?>
        </div>

        <?php if ($isOutOfStock): ?>
          <p class="lead" style="margin-bottom:14px;">This product is currently marked as out of stock from the latest DHgate feed sync. Browse <a href="#title-related">similar active deals below</a> or check live availability directly on <?= esc($p['partner_name']) ?>.</p>
          <a class="btn btn-secondary" style="width:100%;" href="<?= esc($p['affiliate_link']) ?>" target="_blank" rel="sponsored noopener noreferrer">
            <span>Check availability on <?= esc($p['partner_name']) ?></span><?= uiIcon('external', 'icon icon-sm') ?>
          </a>
        <?php else: ?>
          <a class="btn btn-cta" href="<?= esc($p['affiliate_link']) ?>" target="_blank" rel="sponsored noopener noreferrer">
            <span>View Deal on <?= esc($p['partner_name']) ?></span><?= uiIcon('external', 'icon') ?>
          </a>
          <p class="pdp-cta-note"><?= uiIcon('check', 'icon') ?><span>Secure checkout on <?= esc($p['partner_name']) ?> · No MrHub account needed</span></p>
        <?php endif; ?>

        <ul class="pdp-trust-list">
          <?php if ($checkIsOld): ?><li><?= uiIcon('info', 'icon') ?><span>This feed snapshot is over 7 days old. Confirm current price, availability and shipping on <?= esc($p['partner_name']) ?>.</span></li><?php endif; ?>
          <li><?= uiIcon('check', 'icon') ?><span>Price checked on <?= esc(date('d M Y', strtotime((string) ($p['last_checked'] ?: $p['updated_at'])))) ?> (USD) — confirm final cart total on <?= esc($p['partner_name']) ?>.</span></li>
          <li><?= uiIcon('shield', 'icon') ?><span>Checkout happens directly on <?= esc($p['partner_name']) ?> with marketplace buyer protection.</span></li>
          <li><?= uiIcon('info', 'icon') ?><span>Affiliate disclosure: outbound deal links may earn us a commission at zero extra cost to you.</span></li>
        </ul>
      </div>

      <section class="pdp-facts" aria-labelledby="title-summary">
        <h2 id="title-summary">Key facts &amp; summary</h2>
        <h3>Pricing &amp; store details</h3>
        <ul>
          <li>Current price: <?= formatPriceUSD((float) $p['price_usd']) ?><?php if (!empty($p['discount_pct'])): ?> (<?= (int) $p['discount_pct'] ?>% off the list price)<?php endif; ?>.</li>
          <li>Range in the <?= count($history) ?> most recent recorded price snapshots: <?= formatPriceUSD($lowest) ?> – <?= formatPriceUSD($highest) ?>.</li>
          <li>Department: <?= esc($p['category_name']) ?> · Store: <?= esc($p['partner_name']) ?> · Availability: <?= $isOutOfStock ? 'Out of stock' : 'In stock' ?>.</li>
          <li>Always confirm shipping options, regional plug/voltage, and import duties on <?= esc($p['partner_name']) ?>.</li>
        </ul>
      </section>
    </div>
  </div>
</article>

<?php if ($cleanDescription !== null): ?>
<section class="guide" aria-labelledby="title-description">
  <h2 id="title-description">Product description</h2>
  <p><?= esc($cleanDescription) ?></p>
</section>
<?php endif; ?>

<section class="guide" aria-labelledby="title-geo-verify">
  <span class="freshness-tag">Last checked: <time datetime="<?= esc($checkedIso) ?>"><?= esc($checkedDisplay) ?></time></span>
  <h2 id="title-geo-verify">Is this <?= esc($dealH1) ?> deal verified and in stock?</h2>
  <p class="geo-answer"><?= esc($productGeoSummary) ?></p>
  <h3>Deal verification &amp; pricing summary</h3>
  <div class="geo-table-wrap">
    <table class="geo-table">
      <thead>
        <tr>
          <th>Attribute</th>
          <th>Verified Value</th>
        </tr>
      </thead>
      <tbody>
        <tr><td>Current Price (USD)</td><td><strong><?= formatPriceUSD((float) $p['price_usd']) ?></strong></td></tr>
        <?php if (!empty($p['original_price_usd']) && (float) $p['original_price_usd'] > (float) $p['price_usd']): ?>
        <tr><td>Reference Price (USD)</td><td><?= formatPriceUSD((float) $p['original_price_usd']) ?><?php if (!empty($p['discount_pct'])): ?> (-<?= (int) $p['discount_pct'] ?>%)<?php endif; ?></td></tr>
        <?php endif; ?>
        <tr><td>Range in shown snapshots</td><td><?= formatPriceUSD((float) $lowest) ?> – <?= formatPriceUSD((float) $highest) ?> USD (<?= count($history) ?> recorded price changes, up to 30)</td></tr>
        <tr><td>Availability Status</td><td><?= $isOutOfStock ? 'Out of stock (feed snapshot)' : 'In stock in the last feed snapshot' ?></td></tr>
        <tr><td>Department &amp; Merchant</td><td><?= esc($p['category_name']) ?> · <?= esc($p['partner_name']) ?></td></tr>
        <tr><td>SKU / Feed Identifier</td><td><?= esc((string) ($p['dhgate_id'] ?: ($p['awin_product_id'] ?? $p['id']))) ?></td></tr>
        <tr><td>Last Checked</td><td><time datetime="<?= esc($checkedIso) ?>"><?= esc($checkedDisplay) ?></time></td></tr>
      </tbody>
    </table>
  </div>
</section>

<section class="mkt-section" aria-labelledby="title-history">
  <div class="section-head">
    <div class="section-title-group">
      <h2 id="title-history">Price history</h2>
    </div>
  </div>
  <div class="range-summary">
    <div class="range-pill"><span>Lowest tracked</span><strong><?= formatPriceUSD($lowest) ?></strong></div>
    <div class="range-pill range-pill-current"><span>Current price</span><strong><?= formatPriceUSD((float) $p['price_usd']) ?></strong></div>
    <div class="range-pill"><span>Highest tracked</span><strong><?= formatPriceUSD($highest) ?></strong></div>
  </div>
  <?php if (count($history) > 1): ?>
    <table class="price-history">
      <thead><tr><th>Date</th><th>Price (USD)</th></tr></thead>
      <tbody>
        <?php foreach ($history as $h): ?>
          <tr><td><?= esc(date('d M Y', strtotime((string) $h['collected_at']))) ?></td><td><?= formatPriceUSD((float) $h['price']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php else: ?>
    <p class="lead">Price tracking started at <?= formatPriceUSD((float) $p['price_usd']) ?>. Historical snapshots are recorded automatically whenever the price changes.</p>
  <?php endif; ?>
</section>

<?php if (!empty($specs['google_product_category']) || !empty($specs['product_type']) || !empty($specs['item_code']) || !empty($specs['color']) || !empty($p['dhgate_id']) || array_key_exists('free_shipping', $specs)): ?>
<section class="guide" aria-labelledby="title-specs">
  <h2 id="title-specs">Product specifications</h2>
  <h3>Catalog &amp; attributes</h3>
  <ul>
    <?php if (!empty($p['dhgate_id'])): ?><li>DHgate SKU ID: <?= esc((string) $p['dhgate_id']) ?></li><?php endif; ?>
    <?php if (!empty($specs['item_code'])): ?><li>DHgate item code: <?= esc((string) $specs['item_code']) ?></li><?php endif; ?>
    <?php if (!empty($specs['color'])): ?><li>Color: <?= esc((string) $specs['color']) ?></li><?php endif; ?>
    <?php if (($specs['free_shipping'] ?? null) === true): ?><li>Shipping: Free shipping available</li><?php elseif (($specs['free_shipping'] ?? null) === false): ?><li>Shipping: Calculated at <?= esc($p['partner_name']) ?> checkout</li><?php endif; ?>
    <?php if (!empty($specs['google_product_category'])): ?><li>Category path: <?= esc($specs['google_product_category']) ?></li><?php endif; ?>
    <?php if (!empty($specs['product_type'])): ?><li>Type: <?= esc($specs['product_type']) ?></li><?php endif; ?>
    <?php if (!empty($p['brand'])): ?><li>Brand: <?= esc($p['brand']) ?></li><?php endif; ?>
  </ul>
</section>
<?php endif; ?>

<?= $hasMrhubSeo ? MrHubSeoAdapter::renderFaqDetailsHtml($mrhubSeo) : '' ?>

<section class="deal-cta-panel" aria-labelledby="title-deal-cta">
  <div>
    <h2 id="title-deal-cta"><?= $isOutOfStock ? 'Check live availability on ' . esc($p['partner_name']) : 'Ready to grab this deal?' ?></h2>
    <p><?= $isOutOfStock
      ? 'This listing was out of stock at the last sync — confirm live availability and similar offers on ' . esc($p['partner_name']) . '.'
      : 'Finish securely on ' . esc($p['partner_name']) . ' — price checked ' . esc($checkedDisplay) . ' in USD, with marketplace buyer protection at checkout.' ?></p>
  </div>
  <div class="deal-cta-actions">
    <span class="deal-cta-price"><?= formatPriceUSD((float) $productMain['price_usd']) ?></span>
    <a class="btn btn-hero" href="<?= esc($productMain['affiliate_link']) ?>" target="_blank" rel="sponsored noopener noreferrer">
      <span><?= $isOutOfStock ? 'Check on ' . esc($p['partner_name']) : 'View Deal on ' . esc($p['partner_name']) ?></span><?= uiIcon('external', 'icon icon-sm') ?>
    </a>
  </div>
</section>

<section class="mkt-section mkt-section-transparent" aria-labelledby="title-related">
  <div class="section-head">
    <div class="section-title-group">
      <h2 id="title-related">Related deals in <?= esc($productMain['category_name']) ?></h2>
    </div>
    <a class="section-link" href="/category/<?= esc($productMain['category_slug']) ?>">Browse category <?= uiIcon('chevron-r', 'icon icon-sm') ?></a>
  </div>
  <div class="grid">
    <?php foreach ($related as $p) { include __DIR__ . '/card.php'; } ?>
  </div>
</section>

<div class="sticky-mobile-cta" role="region" aria-label="Quick deal action">
  <div class="sticky-cta-price">
    <strong><?= formatPriceUSD((float) $productMain['price_usd']) ?></strong>
    <span><?= $isOutOfStock ? 'Out of stock' : 'Verified USD offer' ?></span>
  </div>
  <a class="btn" href="<?= esc($productMain['affiliate_link']) ?>" target="_blank" rel="sponsored noopener noreferrer">
    <span><?= $isOutOfStock ? 'Check on DHgate' : 'View Deal on DHgate' ?></span><?= uiIcon('external', 'icon icon-sm') ?>
  </a>
</div>

<?php include __DIR__ . '/footer.php'; ?>
