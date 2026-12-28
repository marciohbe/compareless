<?php
// templates/card.php — expects $p (product)
$discount = !empty($p['discount_pct']) ? (int) $p['discount_pct'] : null;
$cardTitle = $p['clean_title'] ?? $p['h1'] ?? $p['title'];
$cardSpecs = !empty($p['specs']) && is_string($p['specs']) ? (json_decode($p['specs'], true) ?: []) : [];
$freeShip = ($cardSpecs['free_shipping'] ?? null) === true;
$isTopPick = ((int) ($p['priority_weight'] ?? 0)) >= 6;
$savedUsd = (!empty($p['original_price_usd']) && (float) $p['original_price_usd'] > (float) $p['price_usd'])
    ? ((float) $p['original_price_usd'] - (float) $p['price_usd'])
    : null;
$productUrl = '/produto/' . esc($p['slug']);
?>
<article class="card">
  <div class="card-media">
    <?php if (!empty($p['image_url'])): ?>
      <a href="<?= $productUrl ?>" tabindex="-1" aria-hidden="true">
        <img src="<?= esc($p['image_url']) ?>" alt="<?= esc($cardTitle) ?>" loading="lazy" decoding="async" width="300" height="300">
      </a>
    <?php endif; ?>
    <?php if ($discount): ?>
      <span class="badge-discount">-<?= $discount ?>%</span>
    <?php endif; ?>
    <?php if ($freeShip): ?>
      <span class="badge-hot">Free ship</span>
    <?php elseif ($isTopPick): ?>
      <span class="badge-hot">Top pick</span>
    <?php endif; ?>
  </div>
  <div class="card-body">
    <h3 class="card-title"><a href="<?= $productUrl ?>"><?= esc($cardTitle) ?></a></h3>
    <div class="card-price-row">
      <strong class="card-price"><?= formatPriceUSD((float) $p['price_usd']) ?></strong>
      <?php if (!empty($p['original_price_usd']) && (float) $p['original_price_usd'] > (float) $p['price_usd']): ?>
        <span class="card-price-old"><?= formatPriceUSD((float) $p['original_price_usd']) ?></span>
      <?php endif; ?>
      <?php if ($savedUsd !== null && $savedUsd >= 0.5): ?>
        <span class="card-save">Save <?= formatPriceUSD($savedUsd) ?></span>
      <?php endif; ?>
    </div>
    <div class="card-signals">
      <?php if (!empty($p['rating'])): ?>
        <span class="signal-star"><?= uiIcon('star', 'icon') ?><?= number_format((float) $p['rating'], 1) ?></span>
      <?php else: ?>
        <span class="signal-trust"><?= uiIcon('check', 'icon icon-sm') ?>Verified</span>
      <?php endif; ?>
      <?php if (!empty($p['sales'])): ?>
        <span class="signal-sold"><?= number_format((int) $p['sales']) ?> sold</span>
      <?php else: ?>
        <span class="signal-ship"><?= uiIcon('globe', 'icon icon-sm') ?>Global ship</span>
      <?php endif; ?>
    </div>
    <a class="card-cta" href="<?= $productUrl ?>">
      <span>View deal<span class="sr-only"> — <?= esc($cardTitle) ?></span></span>
      <?= uiIcon('chevron-r', 'icon icon-sm') ?>
    </a>
  </div>
</article>
