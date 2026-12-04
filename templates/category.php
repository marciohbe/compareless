<?php include __DIR__ . '/header.php'; ?>
<?php
jsonLd(breadcrumbLd([
    ['name' => 'Home', 'url' => SITE_URL . '/'],
    ['name' => $cat['name'], 'url' => $canonical],
]));
$faq = $faq ?? faqForCategory($cat['slug']);
jsonLd(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']]], $faq)]);
jsonLd(['@context' => 'https://schema.org', '@type' => 'CollectionPage', 'name' => $cat['name'], 'url' => $canonical, 'description' => $cat['description_seo']]);
if (!empty($products)) {
    jsonLd($itemList ?? itemListLd($products, $cat['name'] . ' Deals'));
}
$catH1 = $categoryH1 ?? categoryH1($cat);
?>
<nav class="breadcrumb" aria-label="You are here"><a href="/">Home</a> / <?= esc($cat['name']) ?></nav>
<div class="section-head">
  <h1><?= esc($catH1) ?></h1>
</div>
<p class="lead"><?= esc($cat['description_seo']) ?></p>

<form class="filters-bar" method="get">
  <label>Partner
    <select name="partner_id">
      <option value="">All partners</option>
      <?php foreach ($partners as $pt): ?>
        <option value="<?= (int) $pt['id'] ?>"<?= ((int) ($_GET['partner_id'] ?? 0) === (int) $pt['id']) ? ' selected' : '' ?>><?= esc($pt['name']) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Max price (USD) <input type="number" name="price_max" min="0" step="0.01" value="<?= esc($_GET['price_max'] ?? '') ?>"></label>
  <label>Min. rating
    <select name="rating_min">
      <option value="">Any</option>
      <option value="4"<?= (($_GET['rating_min'] ?? '') === '4') ? ' selected' : '' ?>>4.0+</option>
      <option value="4.5"<?= (($_GET['rating_min'] ?? '') === '4.5') ? ' selected' : '' ?>>4.5+</option>
    </select>
  </label>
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
  <?php if (empty($products)): ?><p>No deals in this category yet.</p><?php endif; ?>
</div>

<?php if ($totalPages > 1): ?>
<nav class="pagination">
  <?php for ($i = 1; $i <= $totalPages; $i++): ?>
    <a href="/category/<?= esc($cat['slug']) ?>/page/<?= $i ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
  <?php endfor; ?>
</nav>
<?php endif; ?>

<section class="guide">
  <h2>Guide: <?= esc($cat['name']) ?></h2>
  <p><?= nl2br(esc($cat['guide_text'])) ?></p>
  <h3>Frequently asked questions</h3>
  <?php foreach ($faq as $f): ?>
    <details><summary><?= esc($f['q']) ?></summary><p><?= esc($f['a']) ?></p></details>
  <?php endforeach; ?>
</section>

<?php include __DIR__ . '/footer.php'; ?>
