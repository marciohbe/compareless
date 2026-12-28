<?php
$activeSearchOrder = $searchOrder ?? ($order ?? 'rating');
include __DIR__ . '/header.php';
?>
<nav class="breadcrumb" aria-label="Breadcrumb">
  <a href="/">Home</a>
  <span class="sep" aria-hidden="true">/</span>
  <span aria-current="page">Search</span>
</nav>

<section class="page-hero">
  <div class="page-hero-main">
    <span class="page-hero-icon" aria-hidden="true"><?= uiIcon('search', 'icon') ?></span>
    <div>
      <span class="page-hero-eyebrow">Search<?= $q !== '' ? ' · ' . number_format((int) $total) . ' matches' : '' ?></span>
      <h1>Search results<?= $q !== '' ? ' for “' . esc($q) . '”' : '' ?></h1>
      <?php if ($q === ''): ?>
        <p class="lead">Type a product in the search bar above — for example “wireless earbuds”, “smartwatch” or “led lamp”.</p>
      <?php else: ?>
        <p class="lead">Showing verified DHgate finds prioritized by customer rating and deal value.</p>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php if ($q !== ''): ?>
<div class="catalog-layout">
  <div class="filter-backdrop" data-filter-backdrop></div>
  <aside class="filter-panel" id="filter-drawer" aria-label="Filter search results">
    <div class="filter-panel-head">
      <h2><?= uiIcon('filter', 'icon icon-sm') ?><span>Filters</span></h2>
      <button type="button" class="filter-close-btn" data-filter-close aria-label="Close filters"><?= uiIcon('close', 'icon') ?></button>
    </div>

    <form class="filters-form" method="get" action="/search">
      <input type="hidden" name="q" value="<?= esc($q) ?>">

      <div class="filter-group">
        <label for="search-sort">Sort by</label>
        <select id="search-sort" name="ordem" data-auto-submit>
          <option value="rating"<?= $activeSearchOrder === 'rating' ? ' selected' : '' ?>>Top rated</option>
          <option value="priority"<?= $activeSearchOrder === 'priority' ? ' selected' : '' ?>>Featured deals</option>
          <option value="discount"<?= $activeSearchOrder === 'discount' ? ' selected' : '' ?>>Biggest discount</option>
          <option value="price-asc"<?= $activeSearchOrder === 'price-asc' ? ' selected' : '' ?>>Lowest price</option>
          <option value="price-desc"<?= $activeSearchOrder === 'price-desc' ? ' selected' : '' ?>>Highest price</option>
          <option value="newest"<?= $activeSearchOrder === 'newest' ? ' selected' : '' ?>>Newest</option>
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
        <label for="search-rating">Minimum rating</label>
        <select id="search-rating" name="rating_min">
          <option value="">Any rating</option>
          <option value="4"<?= (($_GET['rating_min'] ?? '') === '4') ? ' selected' : '' ?>>4.0+ stars</option>
          <option value="4.5"<?= (($_GET['rating_min'] ?? '') === '4.5') ? ' selected' : '' ?>>4.5+ stars</option>
        </select>
      </div>

      <div class="filter-actions">
        <button type="submit" class="btn">Apply filters</button>
        <a class="btn btn-secondary" href="/search?q=<?= urlencode($q) ?>">Reset</a>
      </div>
    </form>
  </aside>

  <div>
    <div class="catalog-toolbar">
      <p class="results-count" role="status" aria-atomic="true"><?= number_format($total) ?> deals found for “<?= esc($q) ?>”</p>
      <div class="toolbar-actions">
        <button type="button" class="filter-open-btn" data-filter-open aria-expanded="false" aria-controls="filter-drawer">
          <?= uiIcon('filter', 'icon icon-sm') ?><span>Filters</span>
        </button>
        <form class="toolbar-sort" method="get" action="/search">
          <input type="hidden" name="q" value="<?= esc($q) ?>">
          <?php if (!empty($_GET['price_min'])): ?><input type="hidden" name="price_min" value="<?= esc($_GET['price_min']) ?>"><?php endif; ?>
          <?php if (!empty($_GET['price_max'])): ?><input type="hidden" name="price_max" value="<?= esc($_GET['price_max']) ?>"><?php endif; ?>
          <?php if (!empty($_GET['rating_min'])): ?><input type="hidden" name="rating_min" value="<?= esc($_GET['rating_min']) ?>"><?php endif; ?>
          <label for="toolbar-sort-search" class="sr-only">Sort search results</label>
          <select id="toolbar-sort-search" name="ordem" data-auto-submit>
            <option value="rating"<?= $activeSearchOrder === 'rating' ? ' selected' : '' ?>>Top rated</option>
            <option value="priority"<?= $activeSearchOrder === 'priority' ? ' selected' : '' ?>>Featured</option>
            <option value="discount"<?= $activeSearchOrder === 'discount' ? ' selected' : '' ?>>Biggest discount</option>
            <option value="price-asc"<?= $activeSearchOrder === 'price-asc' ? ' selected' : '' ?>>Price: Low to High</option>
            <option value="price-desc"<?= $activeSearchOrder === 'price-desc' ? ' selected' : '' ?>>Price: High to Low</option>
          </select>
        </form>
      </div>
    </div>

    <div class="grid">
      <?php foreach ($products as $p) { include __DIR__ . '/card.php'; } ?>
      <?php if (empty($products)): ?><p>No deals matched your search. Try a shorter keyword such as “earbuds”, “watch” or “lamp”.</p><?php endif; ?>
    </div>

    <?php if ($totalPages > 1): ?>
    <nav class="pagination" aria-label="Search pagination">
      <?php
        $startPage = max(1, $page - 3);
        $endPage = min($totalPages, $page + 3);
        $sqs = '&amp;ordem=' . esc($activeSearchOrder)
            . (!empty($_GET['price_min']) ? '&amp;price_min=' . esc($_GET['price_min']) : '')
            . (!empty($_GET['price_max']) ? '&amp;price_max=' . esc($_GET['price_max']) : '')
            . (!empty($_GET['rating_min']) ? '&amp;rating_min=' . esc($_GET['rating_min']) : '');
      ?>
      <?php if ($startPage > 1): ?>
        <a href="/search?q=<?= urlencode($q) ?>&amp;pagina=1<?= $sqs ?>">1</a>
        <?php if ($startPage > 2): ?><span aria-hidden="true">…</span><?php endif; ?>
      <?php endif; ?>
      <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
        <a href="/search?q=<?= urlencode($q) ?>&amp;pagina=<?= $i . $sqs ?>" class="<?= $i === $page ? 'active' : '' ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
      <?php endfor; ?>
      <?php if ($endPage < $totalPages): ?>
        <?php if ($endPage < $totalPages - 1): ?><span aria-hidden="true">…</span><?php endif; ?>
        <a href="/search?q=<?= urlencode($q) ?>&amp;pagina=<?= $totalPages . $sqs ?>"><?= $totalPages ?></a>
      <?php endif; ?>
    </nav>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/footer.php'; ?>
