<?php include __DIR__ . '/header.php'; ?>
<?php
jsonLd(breadcrumbLd([
    ['name' => 'Home', 'url' => SITE_URL . '/'],
    ['name' => $partner['name'], 'url' => $canonical],
]));
jsonLd(['@context' => 'https://schema.org', '@type' => 'CollectionPage', 'name' => $partner['name'] . ' deals', 'url' => $canonical, 'description' => $desc]);
if (!empty($products)) {
    jsonLd($itemList ?? itemListLd($products, $partner['name'] . ' Deals'));
}
$ptH1 = $partnerH1 ?? partnerH1($partner);
?>
<nav class="breadcrumb" aria-label="Breadcrumb">
  <a href="/">Home</a>
  <span class="sep" aria-hidden="true">/</span>
  <span aria-current="page"><?= esc($partner['name']) ?></span>
</nav>

<section class="page-hero">
  <div class="page-hero-main">
    <span class="page-hero-icon" aria-hidden="true"><?= uiIcon('tag', 'icon') ?></span>
    <div>
      <span class="page-hero-eyebrow">Store · <?= number_format((int) $total) ?> verified deals</span>
      <h1><?= esc($ptH1) ?></h1>
      <p class="lead">Deals from <?= esc($partner['name']) ?>, curated directly in USD and updated from partner feeds.<?php if (!empty($partner['commission_note'])): ?> <?= esc($partner['commission_note']) ?>.<?php endif; ?></p>
    </div>
  </div>
</section>

<div class="catalog-layout">
  <div class="filter-backdrop" data-filter-backdrop></div>
  <aside class="filter-panel" id="filter-drawer" aria-label="Filter partner deals">
    <div class="filter-panel-head">
      <h2><?= uiIcon('filter', 'icon icon-sm') ?><span>Filters</span></h2>
      <button type="button" class="filter-close-btn" data-filter-close aria-label="Close filters"><?= uiIcon('close', 'icon') ?></button>
    </div>

    <form class="filters-form" method="get" action="/partner/<?= esc($partner['slug']) ?>">
      <div class="filter-group">
        <label for="pt-sort">Sort by</label>
        <select id="pt-sort" name="ordem" data-auto-submit>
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

      <div class="filter-actions">
        <button type="submit" class="btn">Apply filters</button>
        <a class="btn btn-secondary" href="/partner/<?= esc($partner['slug']) ?>">Clear</a>
      </div>
    </form>
  </aside>

  <div>
    <div class="catalog-toolbar">
      <p class="results-count" role="status" aria-atomic="true"><?= number_format($total) ?> deals found</p>
      <div class="toolbar-actions">
        <button type="button" class="filter-open-btn" data-filter-open aria-expanded="false" aria-controls="filter-drawer">
          <?= uiIcon('filter', 'icon icon-sm') ?><span>Filters</span>
        </button>
        <form class="toolbar-sort" method="get" action="/partner/<?= esc($partner['slug']) ?>">
          <label for="toolbar-sort-pt" class="sr-only">Sort partner deals</label>
          <select id="toolbar-sort-pt" name="ordem" data-auto-submit>
            <option value="priority"<?= $order === 'priority' ? ' selected' : '' ?>>Featured</option>
            <option value="rating"<?= $order === 'rating' ? ' selected' : '' ?>>Top rated</option>
            <option value="discount"<?= $order === 'discount' ? ' selected' : '' ?>>Biggest discount</option>
            <option value="price-asc"<?= $order === 'price-asc' ? ' selected' : '' ?>>Price: Low to High</option>
            <option value="price-desc"<?= $order === 'price-desc' ? ' selected' : '' ?>>Price: High to Low</option>
          </select>
        </form>
      </div>
    </div>

    <div class="grid">
      <?php foreach ($products as $p) { include __DIR__ . '/card.php'; } ?>
      <?php if (empty($products)): ?><p>No deals from this store yet.</p><?php endif; ?>
    </div>

    <?php if ($totalPages > 1): ?>
    <nav class="pagination" aria-label="Partner pagination">
      <?php if ($page > 1): ?><a rel="prev" href="<?= esc(catalogPageUrl('/partner/' . $partner['slug'], $page - 1, $_GET)) ?>">Previous</a><?php endif; ?>
      <?php $startPage = max(1, $page - 3); $endPage = min($totalPages, $page + 3); ?>
      <?php if ($startPage > 1): ?>
        <a href="<?= esc(catalogPageUrl('/partner/' . $partner['slug'], 1, $_GET)) ?>">1</a>
        <?php if ($startPage > 2): ?><span aria-hidden="true">…</span><?php endif; ?>
      <?php endif; ?>
      <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
        <a href="<?= esc(catalogPageUrl('/partner/' . $partner['slug'], $i, $_GET)) ?>" class="<?= $i === $page ? 'active' : '' ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
      <?php endfor; ?>
      <?php if ($endPage < $totalPages): ?>
        <?php if ($endPage < $totalPages - 1): ?><span aria-hidden="true">…</span><?php endif; ?>
        <a href="<?= esc(catalogPageUrl('/partner/' . $partner['slug'], $totalPages, $_GET)) ?>"><?= $totalPages ?></a>
      <?php endif; ?>
      <?php if ($page < $totalPages): ?><a rel="next" href="<?= esc(catalogPageUrl('/partner/' . $partner['slug'], $page + 1, $_GET)) ?>">Next</a><?php endif; ?>
    </nav>
    <?php endif; ?>
  </div>
</div>

<?php
$ctaBandId = 'title-partner-cta';
$ctaEyebrow = 'More verified deals';
$ctaTitle = 'Compare beyond one store.';
$ctaText = 'Browse every screened DHgate department in USD, or jump straight to today’s flash markdowns.';
$ctaPrimaryHref = '/#title-flash';
$ctaPrimaryLabel = 'Shop Flash Deals';
$ctaPrimaryIcon = 'bolt';
$ctaSecondaryHref = '/#title-categories';
$ctaSecondaryLabel = 'Browse categories';
$ctaSecondaryIcon = 'grid';
include __DIR__ . '/cta-band.php';
?>

<?php include __DIR__ . '/footer.php'; ?>
