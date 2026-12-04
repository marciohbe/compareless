<?php include __DIR__ . '/header.php'; ?>
<?php jsonLd(websiteLd()); ?>
<?php jsonLd(organizationLd()); ?>
<?php if (!empty($itemList)): jsonLd($itemList); endif; ?>

<section class="hero">
  <div class="container">
    <span class="hero-eyebrow">Deals compared across Asia · Prices in USD</span>
    <h1>Compare the best deals in Singapore, Malaysia &amp; the Philippines</h1>
    <p class="lead">Electronics, fashion, home, beauty and more — curated from our Awin partners, starting with DHgate. Real discounts, verified prices, updated daily.</p>
    <form class="hero-search" action="/search" method="get" role="search">
      <input type="search" name="q" placeholder="Try “wireless earbuds” or “summer dress”..." aria-label="Search deals">
      <button type="submit">Search deals</button>
    </form>
    <div class="hero-stats">
      <div><strong><?= number_format($total) ?></strong><span>deals compared</span></div>
      <div><strong><?= count($categorias) ?></strong><span>categories</span></div>
      <div><strong>USD</strong><span>prices, daily checks</span></div>
    </div>
  </div>
</section>

<?php if (!empty($partners)): ?>
<section class="partner-strip" aria-label="Our partners">
  <h2>Our partners</h2>
  <ul>
    <?php foreach ($partners as $pt): ?>
      <li><a href="/partner/<?= esc($pt['slug']) ?>"><strong><?= esc($pt['name']) ?></strong><span><?= esc($pt['commission_note'] ?? '') ?></span></a></li>
    <?php endforeach; ?>
  </ul>
  <p class="section-sub">We only list partners in our Awin allowlist. New partners are added one by one — never imported in bulk.</p>
</section>
<?php endif; ?>

<section aria-labelledby="title-discounts">
  <div class="section-head">
    <h2 id="title-discounts">Biggest discounts</h2>
  </div>
  <p class="section-sub">The biggest real discounts today — never above 85%, so you can trust the number.</p>
  <div class="grid">
    <?php foreach ($biggest as $p) { include __DIR__ . '/card.php'; } ?>
    <?php if (empty($biggest)): ?><p>No active deals yet. The daily sync will fill the portal.</p><?php endif; ?>
  </div>
</section>

<section aria-labelledby="title-newest">
  <div class="section-head">
    <h2 id="title-newest">Newest deals</h2>
  </div>
  <p class="section-sub">The freshest deals from our curators.</p>
  <div class="grid">
    <?php foreach ($newest as $p) { include __DIR__ . '/card.php'; } ?>
  </div>
</section>

<section class="cats" aria-labelledby="title-categories">
  <div class="section-head">
    <h2 id="title-categories">Shop by category</h2>
  </div>
  <ul>
    <?php foreach ($categorias as $c): ?>
      <li><a href="/category/<?= esc($c['slug']) ?>"><strong><?= esc($c['name']) ?></strong><span><?= ($counts[(int) $c['id']] ?? 0) ?> deals</span><span><?= esc($c['description_seo']) ?></span></a></li>
    <?php endforeach; ?>
  </ul>
</section>

<?php if (!empty($deals)): ?>
<section aria-labelledby="title-all">
  <div class="section-head">
    <h2 id="title-all">All deals</h2>
  </div>
  <form class="filters-bar" method="get">
    <label>Category
      <select name="category_id">
        <option value="">All categories</option>
        <?php foreach ($categorias as $c): ?>
          <option value="<?= (int) $c['id'] ?>"<?= ((int) ($_GET['category_id'] ?? 0) === (int) $c['id']) ? ' selected' : '' ?>><?= esc($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Partner
      <select name="partner_id">
        <option value="">All partners</option>
        <?php foreach ($partners as $pt): ?>
          <option value="<?= (int) $pt['id'] ?>"<?= ((int) ($_GET['partner_id'] ?? 0) === (int) $pt['id']) ? ' selected' : '' ?>><?= esc($pt['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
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
    <?php foreach ($deals as $p) { include __DIR__ . '/card.php'; } ?>
  </div>
  <?php if ($totalPages > 1): ?>
  <nav class="pagination">
    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
      <a href="/?pagina=<?= $i ?><?= !empty($_GET['category_id']) ? '&amp;category_id=' . (int) $_GET['category_id'] : '' ?><?= !empty($_GET['partner_id']) ? '&amp;partner_id=' . (int) $_GET['partner_id'] : '' ?><?= !empty($_GET['price_max']) ? '&amp;price_max=' . esc($_GET['price_max']) : '' ?>&amp;ordem=<?= esc($order) ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </nav>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php include __DIR__ . '/footer.php'; ?>
