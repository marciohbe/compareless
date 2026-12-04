<?php include __DIR__ . '/header.php'; ?>
<?php
jsonLd(breadcrumbLd([
    ['name' => 'Home', 'url' => SITE_URL . '/'],
    ['name' => $p['category_name'], 'url' => SITE_URL . '/category/' . $p['category_slug']],
    ['name' => $p['h1'] ?? $p['clean_title'] ?? $p['title'], 'url' => $canonical],
]));
jsonLd(productLd($p));
$dealH1 = $p['h1'] ?? $p['clean_title'] ?? $p['title'];
$lowest = $history ? min(array_column($history, 'price')) : (float) $p['price_usd'];
$highest = $history ? max(array_column($history, 'price')) : (float) $p['price_usd'];
?>
<nav class="breadcrumb" aria-label="You are here"><a href="/">Home</a> / <a href="/category/<?= esc($p['category_slug']) ?>"><?= esc($p['category_name']) ?></a> / <?= esc($dealH1) ?></nav>

<article class="deal">
  <div class="deal-img">
    <?php if (!empty($p['image_url'])): ?>
      <img src="<?= esc($p['image_url']) ?>" alt="<?= esc($dealH1) ?>" width="500" height="500" fetchpriority="high">
    <?php endif; ?>
  </div>
  <div class="deal-info">
    <p class="card-partner"><?= esc($p['partner_name']) ?> · <?= esc($p['category_name']) ?><?php if (!empty($p['brand'])): ?> · <?= esc($p['brand']) ?><?php endif; ?></p>
    <h1><?= esc($dealH1) ?></h1>
    <?php if (!empty($p['rating'])): ?>
      <p class="meta"><span class="star">★ <?= number_format((float) $p['rating'], 1) ?> / 5</span><?php if (!empty($p['sales'])): ?> · <?= number_format((int) $p['sales']) ?> sold<?php endif; ?></p>
    <?php endif; ?>
    <?php if (!empty($p['description'])): ?><p class="lead"><?= esc($p['description']) ?></p><?php endif; ?>
    <div class="buy-box">
      <p class="price-big">
        <?php if (!empty($p['original_price_usd']) && $p['original_price_usd'] > $p['price_usd']): ?>
          <s><?= formatPriceUSD((float) $p['original_price_usd']) ?></s>
        <?php endif; ?>
        <strong><?= formatPriceUSD((float) $p['price_usd']) ?></strong>
        <?php if (!empty($p['discount_pct'])): ?><span class="badge badge-inline">-<?= (int) $p['discount_pct'] ?>%</span><?php endif; ?>
      </p>
      <a class="btn btn-cta" href="<?= esc($p['affiliate_link']) ?>" target="_blank" rel="sponsored noopener noreferrer">View deal on <?= esc($p['partner_name']) ?></a>
      <ul class="trust-list">
        <li>✓ Price checked on <?= esc(date('d M Y', strtotime((string) ($p['last_checked'] ?: $p['updated_at'])))) ?> (Singapore time) — confirm the final price on <?= esc($p['partner_name']) ?>.</li>
        <li>✓ Purchase is completed on <?= esc($p['partner_name']) ?>, with that store’s buyer protection.</li>
        <li>✓ Affiliate link: we may earn a commission at no extra cost to you.</li>
      </ul>
      <?php if (!empty($p['partner_commission'])): ?><p class="affiliate-notice">Partner: <?= esc($p['partner_name']) ?> — <?= esc($p['partner_commission']) ?>.</p><?php endif; ?>
    </div>

    <section class="summary" aria-label="Deal summary">
      <h2>Deal summary</h2>
      <ul>
        <li>Current price: <?= formatPriceUSD((float) $p['price_usd']) ?><?php if (!empty($p['discount_pct'])): ?> (<?= (int) $p['discount_pct'] ?>% off the original price)<?php endif; ?>.</li>
        <li>Lowest price tracked: <?= formatPriceUSD($lowest) ?> · Highest: <?= formatPriceUSD($highest) ?>.</li>
        <li>Category: <?= esc($p['category_name']) ?> · Partner: <?= esc($p['partner_name']) ?>.</li>
        <li>Always confirm shipping, import fees and the final price on the partner store before checkout.</li>
      </ul>
    </section>
  </div>
</article>

<section aria-labelledby="title-history">
  <h2 id="title-history">Price history</h2>
  <?php if (count($history) > 1): ?>
    <table class="price-history">
      <thead><tr><th>Date</th><th>Price (USD)</th></tr></thead>
      <tbody>
        <?php foreach ($history as $h): ?>
          <tr><td><?= esc(date('d M Y', strtotime((string) $h['collected_at']))) ?></td><td><?= formatPriceUSD((float) $h['price']) ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p>Lowest: <?= formatPriceUSD($lowest) ?> · Current: <?= formatPriceUSD((float) $p['price_usd']) ?> · Highest: <?= formatPriceUSD($highest) ?></p>
  <?php else: ?>
    <p>Current price: <?= formatPriceUSD((float) $p['price_usd']) ?>. History grows with each daily check.</p>
  <?php endif; ?>
</section>

<?php if (!empty($p['specs'])): $specs = json_decode((string) $p['specs'], true) ?: []; ?>
<?php if (!empty($specs['google_product_category']) || !empty($specs['product_type'])): ?>
<section>
  <h2>Details</h2>
  <ul>
    <?php if (!empty($specs['google_product_category'])): ?><li>Category: <?= esc($specs['google_product_category']) ?></li><?php endif; ?>
    <?php if (!empty($specs['product_type'])): ?><li>Type: <?= esc($specs['product_type']) ?></li><?php endif; ?>
    <?php if (!empty($p['brand'])): ?><li>Brand: <?= esc($p['brand']) ?></li><?php endif; ?>
  </ul>
</section>
<?php endif; ?>
<?php endif; ?>

<section aria-labelledby="title-related">
  <div class="section-head">
    <h2 id="title-related">You may also like</h2>
  </div>
  <div class="grid">
    <?php foreach ($related as $p) { include __DIR__ . '/card.php'; } ?>
  </div>
</section>

<?php include __DIR__ . '/footer.php'; ?>
