<?php include __DIR__ . '/header.php'; ?>
<?php
jsonLd(breadcrumbLd([
    ['name' => 'Home', 'url' => SITE_URL . '/'],
    ['name' => $cat['name'], 'url' => $canonical],
]));
$faq = $faq ?? faqForCategory($cat['slug']);
jsonLd(['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']]], $faq)]);
jsonLd(webPageLd($cat['name'] . ' Deals', (string) ($cat['description_seo'] ?? ''), $canonical, 'CollectionPage'));
if (!empty($products)) {
    jsonLd($itemList ?? itemListLd($products, $cat['name'] . ' Deals'));
}
$catH1 = $categoryH1 ?? categoryH1($cat);
$catPriceStats = $catPriceStats ?? null;
$catGeoSummary = buildCategoryGeoSummary($cat, (int) $total, $catPriceStats);
$verifiedDisplay = geoLastVerifiedDisplay();
$verifiedIso = geoLastVerifiedIso();
?>
<nav class="breadcrumb" aria-label="Breadcrumb">
  <a href="/">Home</a>
  <span class="sep" aria-hidden="true">/</span>
  <span aria-current="page"><?= esc($cat['name']) ?></span>
</nav>

<section class="page-hero">
  <div class="page-hero-main">
    <span class="page-hero-icon" aria-hidden="true"><?= categoryIcon((string) $cat['slug'], 'icon') ?></span>
    <div>
      <span class="page-hero-eyebrow"><?= number_format((int) $total) ?> verified deals · USD</span>
      <h1><?= esc($catH1) ?></h1>
      <p class="lead"><?= esc($cat['description_seo']) ?></p>
    </div>
  </div>
  <div class="page-hero-stats">
    <?php if ($catPriceStats): ?>
      <div class="stat-chip"><span>Price range</span><strong><?= formatPriceUSD((float) $catPriceStats['min']) ?> – <?= formatPriceUSD((float) $catPriceStats['max']) ?></strong></div>
      <div class="stat-chip"><span>Average price</span><strong><?= formatPriceUSD((float) $catPriceStats['avg']) ?></strong></div>
    <?php endif; ?>
    <div class="stat-chip"><span>Discount cap</span><strong>&le; <?= (int) MAX_DISCOUNT_PCT ?>%</strong></div>
    <div class="stat-chip"><span>Last verified</span><strong><?= esc($verifiedDisplay) ?></strong></div>
  </div>
</section>

<div class="catalog-layout">
  <div class="filter-backdrop" data-filter-backdrop></div>
  <aside class="filter-panel" id="filter-drawer" aria-label="Filter deals">
    <div class="filter-panel-head">
      <h2><?= uiIcon('filter', 'icon icon-sm') ?><span>Filters</span></h2>
      <button type="button" class="filter-close-btn" data-filter-close aria-label="Close filters"><?= uiIcon('close', 'icon') ?></button>
    </div>

    <form class="filters-form" method="get" action="/category/<?= esc($cat['slug']) ?>">
      <div class="filter-group">
        <label for="cat-sort">Sort by</label>
        <select id="cat-sort" name="ordem" data-auto-submit>
          <option value="priority"<?= $order === 'priority' ? ' selected' : '' ?>>Featured deals</option>
          <option value="rating"<?= $order === 'rating' ? ' selected' : '' ?>>Top rated</option>
          <option value="discount"<?= $order === 'discount' ? ' selected' : '' ?>>Biggest discount</option>
          <option value="price-asc"<?= $order === 'price-asc' ? ' selected' : '' ?>>Lowest price</option>
          <option value="price-desc"<?= $order === 'price-desc' ? ' selected' : '' ?>>Highest price</option>
          <option value="newest"<?= $order === 'newest' ? ' selected' : '' ?>>Newest</option>
        </select>
      </div>

      <div class="filter-group">
        <label>Price range (USD)</label>
        <div class="filter-price-row">
          <input type="number" name="price_min" min="0" step="0.01" placeholder="Min" aria-label="Minimum price USD" value="<?= esc($_GET['price_min'] ?? '') ?>">
          <input type="number" name="price_max" min="0" step="0.01" placeholder="Max" aria-label="Maximum price USD" value="<?= esc($_GET['price_max'] ?? '') ?>">
        </div>
      </div>

      <div class="filter-group">
        <label for="cat-rating">Minimum rating</label>
        <select id="cat-rating" name="rating_min">
          <option value="">Any rating</option>
          <option value="4"<?= (($_GET['rating_min'] ?? '') === '4') ? ' selected' : '' ?>>4.0+ stars</option>
          <option value="4.5"<?= (($_GET['rating_min'] ?? '') === '4.5') ? ' selected' : '' ?>>4.5+ stars</option>
        </select>
      </div>

      <?php if (!empty($partners)): ?>
      <div class="filter-group">
        <label for="cat-partner">Store</label>
        <select id="cat-partner" name="partner_id">
          <option value="">All stores</option>
          <?php foreach ($partners as $pt): ?>
            <option value="<?= (int) $pt['id'] ?>"<?= ((int) ($_GET['partner_id'] ?? 0) === (int) $pt['id']) ? ' selected' : '' ?>><?= esc($pt['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>

      <div class="filter-actions">
        <button type="submit" class="btn">Apply filters</button>
        <a class="btn btn-secondary" href="/category/<?= esc($cat['slug']) ?>">Clear</a>
      </div>
    </form>
  </aside>

  <div>
    <div class="catalog-toolbar">
      <p class="results-count" role="status" aria-atomic="true"><?= number_format($total) ?> deals in <?= esc($cat['name']) ?></p>
      <div class="toolbar-actions">
        <button type="button" class="filter-open-btn" data-filter-open aria-expanded="false" aria-controls="filter-drawer">
          <?= uiIcon('filter', 'icon icon-sm') ?><span>Filters</span>
        </button>
        <form class="toolbar-sort" method="get" action="/category/<?= esc($cat['slug']) ?>">
          <?php if (!empty($_GET['price_min'])): ?><input type="hidden" name="price_min" value="<?= esc($_GET['price_min']) ?>"><?php endif; ?>
          <?php if (!empty($_GET['price_max'])): ?><input type="hidden" name="price_max" value="<?= esc($_GET['price_max']) ?>"><?php endif; ?>
          <?php if (!empty($_GET['rating_min'])): ?><input type="hidden" name="rating_min" value="<?= esc($_GET['rating_min']) ?>"><?php endif; ?>
          <label for="toolbar-sort-cat" class="sr-only">Sort deals</label>
          <select id="toolbar-sort-cat" name="ordem" data-auto-submit>
            <option value="priority"<?= $order === 'priority' ? ' selected' : '' ?>>Featured</option>
            <option value="rating"<?= $order === 'rating' ? ' selected' : '' ?>>Top rated</option>
            <option value="discount"<?= $order === 'discount' ? ' selected' : '' ?>>Biggest discount</option>
            <option value="price-asc"<?= $order === 'price-asc' ? ' selected' : '' ?>>Price: Low to High</option>
            <option value="price-desc"<?= $order === 'price-desc' ? ' selected' : '' ?>>Price: High to Low</option>
            <option value="newest"<?= $order === 'newest' ? ' selected' : '' ?>>Newest</option>
          </select>
        </form>
      </div>
    </div>

    <div class="grid">
      <?php foreach ($products as $p) { include __DIR__ . '/card.php'; } ?>
      <?php if (empty($products)): ?><p>No deals matched your filters in this category.</p><?php endif; ?>
    </div>

    <?php if ($totalPages > 1): ?>
    <nav class="pagination" aria-label="Category pagination">
      <?php if ($page > 1): ?><a rel="prev" href="<?= esc(catalogPageUrl('/category/' . $cat['slug'], $page - 1, $_GET)) ?>">Previous</a><?php endif; ?>
      <?php $startPage = max(1, $page - 3); $endPage = min($totalPages, $page + 3); ?>
      <?php if ($startPage > 1): ?>
        <a href="<?= esc(catalogPageUrl('/category/' . $cat['slug'], 1, $_GET)) ?>">1</a>
        <?php if ($startPage > 2): ?><span aria-hidden="true">…</span><?php endif; ?>
      <?php endif; ?>
      <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
        <a href="<?= esc(catalogPageUrl('/category/' . $cat['slug'], $i, $_GET)) ?>" class="<?= $i === $page ? 'active' : '' ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
      <?php endfor; ?>
      <?php if ($endPage < $totalPages): ?>
        <?php foreach (catalogJumpPages($page, $totalPages) as $jumpPage): ?><a href="<?= esc(catalogPageUrl('/category/' . $cat['slug'], $jumpPage, $_GET)) ?>"><?= $jumpPage ?></a><?php endforeach; ?>
        <?php if ($endPage < $totalPages - 1): ?><span aria-hidden="true">…</span><?php endif; ?>
        <a href="<?= esc(catalogPageUrl('/category/' . $cat['slug'], $totalPages, $_GET)) ?>"><?= $totalPages ?></a>
      <?php endif; ?>
      <?php if ($page < $totalPages): ?><a rel="next" href="<?= esc(catalogPageUrl('/category/' . $cat['slug'], $page + 1, $_GET)) ?>">Next</a><?php endif; ?>
    </nav>
    <?php endif; ?>
  </div>
</div>

<?php
$ctaBandId = 'title-cat-cta';
$ctaEyebrow = 'Keep comparing';
$ctaTitle = 'Find the strongest ' . $cat['name'] . ' markdowns first.';
$ctaText = 'Switch the sort order to see the deepest verified discounts or the highest-rated ' . $cat['name'] . ' finds — every price checked in USD.';
$ctaPrimaryHref = '/category/' . $cat['slug'] . '?ordem=discount';
$ctaPrimaryLabel = 'Biggest discounts';
$ctaPrimaryIcon = 'bolt';
$ctaSecondaryHref = '/#title-flash';
$ctaSecondaryLabel = 'Shop Flash Deals';
$ctaSecondaryIcon = 'trend';
include __DIR__ . '/cta-band.php';
?>

<section class="guide" style="margin-top:28px;" aria-labelledby="title-cat-guide">
  <span class="freshness-tag">Catalog snapshot: <time datetime="<?= esc($verifiedIso) ?>"><?= esc($verifiedDisplay) ?></time></span>
  <h2 id="title-cat-guide">What are the best <?= esc($cat['name']) ?> deals on DHgate right now?</h2>
  <p class="geo-answer"><?= esc($catGeoSummary) ?></p>

  <h3><?= esc($cat['name']) ?> catalog snapshot</h3>
  <div class="geo-table-wrap">
    <table class="geo-table">
      <thead>
        <tr>
          <th>Metric</th>
          <th>Value</th>
          <th>Notes</th>
        </tr>
      </thead>
      <tbody>
        <tr><td>Active Verified Deals</td><td><?= number_format((int) $total) ?></td><td>Screened for stock, valid images &amp; non-replica wording</td></tr>
        <?php if ($catPriceStats): ?>
        <tr><td>Price Range (USD)</td><td><?= formatPriceUSD((float) $catPriceStats['min']) ?> – <?= formatPriceUSD((float) $catPriceStats['max']) ?></td><td>Average listing price: <?= formatPriceUSD((float) $catPriceStats['avg']) ?> USD</td></tr>
        <?php endif; ?>
        <tr><td>Maximum Discount Cap</td><td>&le; <?= (int) MAX_DISCOUNT_PCT ?>%</td><td>Unrealistic inflated discounts are blocked automatically</td></tr>
        <tr><td>Catalog Snapshot</td><td><time datetime="<?= esc($verifiedIso) ?>"><?= esc($verifiedDisplay) ?></time></td><td>Catalog snapshot; item check dates vary</td></tr>
      </tbody>
    </table>
  </div>

  <h3>Frequently asked questions</h3>
  <?php foreach ($faq as $f): ?>
    <details><summary><?= esc($f['q']) ?></summary><p><?= esc($f['a']) ?></p></details>
  <?php endforeach; ?>
</section>

<?php include __DIR__ . '/footer.php'; ?>
