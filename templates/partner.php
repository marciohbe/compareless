<?php include __DIR__ . '/header.php'; ?>
<?php
jsonLd(breadcrumbLd([
    ['name' => 'Home', 'url' => SITE_URL . '/'],
    ['name' => $partner['name'], 'url' => $canonical],
]));
jsonLd(['@context' => 'https://schema.org', '@type' => 'CollectionPage', 'name' => $partner['name'] . ' deals', 'url' => $canonical, 'description' => $desc]);
$ptH1 = $partnerH1 ?? partnerH1($partner);
?>
<nav class="breadcrumb" aria-label="You are here"><a href="/">Home</a> / <?= esc($partner['name']) ?></nav>
<div class="section-head">
  <h1><?= esc($ptH1) ?></h1>
</div>
<p class="lead">Deals from <?= esc($partner['name']) ?>, curated via Awin for Singapore, Malaysia &amp; the Philippines. Prices in USD, checked daily.<?php if (!empty($partner['commission_note'])): ?> <?= esc($partner['commission_note']) ?>.<?php endif; ?></p>

<form class="filters-bar" method="get">
  <label>Max price (USD) <input type="number" name="price_max" min="0" step="0.01" value="<?= esc($_GET['price_max'] ?? '') ?>"></label>
  <label>Sort by
    <select name="ordem">
      <option value="discount"<?= $order === 'discount' ? ' selected' : '' ?>>Biggest discount</option>
      <option value="price-asc"<?= $order === 'price-asc' ? ' selected' : '' ?>>Lowest price</option>
      <option value="price-desc"<?= $order === 'price-desc' ? ' selected' : '' ?>>Highest price</option>
      <option value="newest"<?= $order === 'newest' ? ' selected' : '' ?>>Newest</option>
      <option value="rating"<?= $order === 'rating' ? ' selected' : '' ?>>Top rated</option>
    </select>
  </label>
  <button type="submit">Filter</button>
</form>

<p class="results-count"><?= $total ?> deals found</p>
<div class="grid">
  <?php foreach ($products as $p) { include __DIR__ . '/card.php'; } ?>
  <?php if (empty($products)): ?><p>No deals from this partner yet.</p><?php endif; ?>
</div>

<?php if ($totalPages > 1): ?>
<nav class="pagination">
  <?php for ($i = 1; $i <= $totalPages; $i++): ?>
    <a href="/partner/<?= esc($partner['slug']) ?>/page/<?= $i ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
  <?php endfor; ?>
</nav>
<?php endif; ?>

<?php include __DIR__ . '/footer.php'; ?>
