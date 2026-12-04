<?php
// templates/card.php — expects $p (product)
$discount = $p['discount_pct'] ?? null;
$cardTitle = $p['clean_title'] ?? $p['h1'] ?? $p['title'];
?>
<article class="card">
  <div class="card-media">
    <?php if (!empty($p['image_url'])): ?>
      <a href="/deal/<?= esc($p['slug']) ?>" tabindex="-1" aria-hidden="true"><img src="<?= esc($p['image_url']) ?>" alt="<?= esc($cardTitle) ?>" loading="lazy" width="300" height="300"></a>
    <?php endif; ?>
    <?php if ($discount): ?><span class="badge">-<?= (int) $discount ?>%</span><?php endif; ?>
  </div>
  <div class="card-body">
    <p class="card-partner"><?= esc($p['partner_name'] ?? 'DHgate') ?> · <?= esc($p['category_name'] ?? '') ?></p>
    <h3><a href="/deal/<?= esc($p['slug']) ?>"><?= esc($cardTitle) ?></a></h3>
    <?php if (!empty($p['rating'])): ?>
      <p class="meta"><span class="star">★ <?= number_format((float) $p['rating'], 1) ?></span><?php if (!empty($p['sales'])): ?> · <?= number_format((int) $p['sales']) ?> sold<?php endif; ?></p>
    <?php endif; ?>
    <p class="price">
      <?php if (!empty($p['original_price_usd']) && $p['original_price_usd'] > $p['price_usd']): ?>
        <s><?= formatPriceUSD((float) $p['original_price_usd']) ?></s>
      <?php endif; ?>
      <strong><?= formatPriceUSD((float) $p['price_usd']) ?></strong>
    </p>
    <a class="btn btn-secondary" href="/deal/<?= esc($p['slug']) ?>">View deal</a>
  </div>
</article>
