<?php include __DIR__ . '/header.php'; ?>
<?php
$homeFaqs = homeFaqs();
jsonLd(websiteLd());
jsonLd(organizationLd());
jsonLd(webPageLd($title ?? 'Deals in Singapore, Malaysia & Philippines | MrHub Compara', $desc ?? '', $canonical ?? SITE_URL . '/', 'WebPage'));
jsonLd(faqPageLd($homeFaqs));
if (!empty($itemList)) { jsonLd($itemList); }
$spotlightDeals = array_slice($biggest ?? [], 0, 4);
$priceStats = $priceStats ?? [];
$verifiedDisplay = geoLastVerifiedDisplay();
$verifiedIso = geoLastVerifiedIso();
?>

<section class="mkt-hero" aria-label="Marketplace discovery">
  <?php if (!empty($categorias)): ?>
  <aside class="hero-cat-rail" aria-label="Browse categories">
    <div class="hero-cat-title"><?= uiIcon('grid', 'icon') ?><span>Categories</span></div>
    <ul class="hero-cat-list">
      <?php foreach ($categorias as $c): ?>
        <li>
          <a href="/category/<?= esc($c['slug']) ?>">
            <span class="cat-row-left"><?= categoryIcon((string) $c['slug'], 'icon') ?><span><?= esc($c['name']) ?></span></span>
            <span class="cat-row-count"><?= number_format((int) ($counts[(int) $c['id']] ?? 0)) ?></span>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
    <div class="hero-cat-foot"><?= uiIcon('shield', 'icon') ?><span>Prices listed in USD</span></div>
  </aside>
  <?php endif; ?>

  <div class="hero-banner">
    <div>
      <span class="hero-eyebrow"><?= uiIcon('bolt', 'icon icon-sm') ?>DHgate finds · Prices in USD</span>
      <h1>Verified DHgate deals. <span class="hero-highlight">Zero fake discounts.</span></h1>
      <p class="hero-lead">Compare hand-screened finds across electronics, fashion, home, beauty &amp; tech. Every USD price is checked against partner feeds, counterfeit keywords are filtered and markdowns above 85% are blocked automatically.</p>
      <div class="hero-cta-row">
        <a class="btn btn-hero" href="#title-flash"><?= uiIcon('bolt', 'icon icon-sm') ?><span>Shop Flash Deals</span></a>
        <a class="btn btn-ghost-light" href="/?ordem=rating#title-all"><?= uiIcon('star', 'icon icon-sm') ?><span>Top Rated Finds</span></a>
      </div>
      <ul class="hero-assurance" aria-label="Shopping assurances">
        <li><?= uiIcon('check', 'icon') ?>Free to use</li>
        <li><?= uiIcon('check', 'icon') ?>No account needed</li>
        <li><?= uiIcon('check', 'icon') ?>Checkout secured on DHgate</li>
      </ul>
    </div>
    <div class="hero-stats-strip">
      <div class="hero-stat"><strong><?= number_format($total) ?></strong><span>verified deals live</span></div>
      <div class="hero-stat"><strong><?= count($categorias) ?></strong><span>curated departments</span></div>
      <div class="hero-stat"><strong>&le; 85%</strong><span>max realistic discount</span></div>
      <div class="hero-stat"><strong>USD</strong><span>daily price tracking</span></div>
    </div>
  </div>

  <?php if (!empty($spotlightDeals)): ?>
  <aside class="hero-spotlight" aria-label="Today's top picks">
    <div class="spotlight-head">
      <span>Today’s Top Picks</span>
      <span class="spotlight-tag"><?= uiIcon('bolt', 'icon icon-sm') ?>Hot</span>
    </div>
    <div class="spotlight-list">
      <?php foreach ($spotlightDeals as $spIdx => $sp):
        $spTitle = $sp['clean_title'] ?? $sp['h1'] ?? $sp['title'];
      ?>
        <a class="spotlight-item" href="/produto/<?= esc($sp['slug']) ?>">
          <span class="spotlight-thumb">
            <?php if (!empty($sp['image_url'])): ?>
              <img src="<?= esc($sp['image_url']) ?>" alt="<?= esc($spTitle) ?>" loading="eager" decoding="async"<?= $spIdx === 0 ? ' fetchpriority="high"' : '' ?> width="62" height="62">
            <?php endif; ?>
          </span>
          <span class="spotlight-meta">
            <span class="spotlight-name"><?= esc($spTitle) ?></span>
            <span class="spotlight-price">
              <strong><?= formatPriceUSD((float) $sp['price_usd']) ?></strong>
              <?php if (!empty($sp['discount_pct'])): ?><span>-<?= (int) $sp['discount_pct'] ?>%</span><?php endif; ?>
            </span>
          </span>
        </a>
      <?php endforeach; ?>
    </div>
    <a class="btn btn-secondary" href="/?ordem=priority#title-all">View all featured deals</a>
  </aside>
  <?php endif; ?>
</section>

<section class="proof-strip" aria-label="Why shop with MrHub Finds">
  <div class="proof-item">
    <span class="proof-icon"><?= uiIcon('shield', 'icon') ?></span>
    <div><strong>Checked in USD, daily</strong><span>Prices and stock verified against live DHgate feeds.</span></div>
  </div>
  <div class="proof-item">
    <span class="proof-icon"><?= uiIcon('bolt', 'icon') ?></span>
    <div><strong>Real discounts only</strong><span>Inflated markdowns above 85% are blocked automatically.</span></div>
  </div>
  <div class="proof-item">
    <span class="proof-icon"><?= uiIcon('trend', 'icon') ?></span>
    <div><strong>Price history tracked</strong><span>See the tracked price range before you commit.</span></div>
  </div>
  <div class="proof-item">
    <span class="proof-icon"><?= uiIcon('external', 'icon') ?></span>
    <div><strong>Checkout on DHgate</strong><span>Payments and buyer protection stay on DHgate.</span></div>
  </div>
</section>

<section class="mkt-section" data-carousel aria-labelledby="title-flash">
  <div class="section-head">
    <div>
      <span class="section-eyebrow">Limited-time markdowns</span>
      <div class="section-title-group">
        <h2 id="title-flash">Hot &amp; Flash Deals</h2>
        <span class="section-pill"><?= uiIcon('bolt', 'icon icon-sm') ?>Top Value</span>
      </div>
    </div>
    <div class="toolbar-actions">
      <div class="carousel-controls">
        <button type="button" class="carousel-btn" data-carousel-prev aria-label="Scroll hot deals left"><?= uiIcon('chevron-l', 'icon') ?></button>
        <button type="button" class="carousel-btn" data-carousel-next aria-label="Scroll hot deals right"><?= uiIcon('chevron-r', 'icon') ?></button>
      </div>
      <a class="section-link" href="/?ordem=priority#title-all">See all <?= uiIcon('chevron-r', 'icon icon-sm') ?></a>
    </div>
  </div>
  <p class="section-sub">High-value DHgate markdowns prioritized for quality and verified discount depth.</p>
  <div class="carousel-track">
    <?php foreach ($biggest as $p) { include __DIR__ . '/card.php'; } ?>
    <?php if (empty($biggest)): ?><p>No active deals yet. The daily sync will populate the portal.</p><?php endif; ?>
  </div>
</section>

<?php if (!empty($topRated)): ?>
<section class="mkt-section mkt-section-warm" data-carousel aria-labelledby="title-top-rated">
  <div class="section-head">
    <div>
      <span class="section-eyebrow">Buyer favourites</span>
      <div class="section-title-group">
        <h2 id="title-top-rated">Most Wanted &amp; Top Rated</h2>
        <span class="section-pill section-pill-trust"><?= uiIcon('star', 'icon icon-sm') ?>4.0+ Rated</span>
      </div>
    </div>
    <div class="toolbar-actions">
      <div class="carousel-controls">
        <button type="button" class="carousel-btn" data-carousel-prev aria-label="Scroll top rated left"><?= uiIcon('chevron-l', 'icon') ?></button>
        <button type="button" class="carousel-btn" data-carousel-next aria-label="Scroll top rated right"><?= uiIcon('chevron-r', 'icon') ?></button>
      </div>
      <a class="section-link" href="/?ordem=rating#title-all">See all <?= uiIcon('chevron-r', 'icon icon-sm') ?></a>
    </div>
  </div>
  <p class="section-sub">Buyer-verified finds with top ratings across our DHgate catalog.</p>
  <div class="carousel-track">
    <?php foreach ($topRated as $p) { include __DIR__ . '/card.php'; } ?>
  </div>
</section>
<?php endif; ?>

<section class="mkt-section" aria-labelledby="title-categories">
  <div class="section-head">
    <div>
      <span class="section-eyebrow">Shop by department</span>
      <div class="section-title-group">
        <h2 id="title-categories">Selection by Category</h2>
      </div>
    </div>
  </div>
  <p class="section-sub">Eight curated departments — every listing is screened for stock, clean titles and realistic pricing before it goes live.</p>
  <ul class="cat-tiles">
    <?php foreach ($categorias as $c): ?>
      <li>
        <a class="cat-tile" href="/category/<?= esc($c['slug']) ?>">
          <span class="cat-tile-icon"><?= categoryIcon((string) $c['slug'], 'icon') ?></span>
          <span class="cat-tile-text">
            <strong><?= esc($c['name']) ?></strong>
            <span><?= number_format((int) ($counts[(int) $c['id']] ?? 0)) ?> verified deals</span>
          </span>
          <?= uiIcon('chevron-r', 'icon icon-sm cat-tile-arrow') ?>
        </a>
      </li>
    <?php endforeach; ?>
  </ul>
</section>

<section class="how-block" aria-labelledby="title-how">
  <div class="section-head">
    <div>
      <span class="section-eyebrow">How it works</span>
      <h2 id="title-how">From scroll to checkout in three simple steps</h2>
    </div>
    <a class="section-link" href="/how-it-works">See our verification process <?= uiIcon('chevron-r', 'icon icon-sm') ?></a>
  </div>
  <p class="section-sub">No account, no markup, no guesswork. Here is exactly what happens between finding a deal and paying on DHgate.</p>
  <ol class="steps-3">
    <li class="how-step">
      <span class="how-step-num">01</span>
      <h3>Browse verified finds</h3>
      <p>Every listing is screened first: in stock, valid image, clean title and no replica or counterfeit keywords.</p>
    </li>
    <li class="how-step">
      <span class="how-step-num">02</span>
      <h3>Compare the real USD price</h3>
      <p>See the current price, reference price and tracked range in USD. Markdowns above 85% never make it to the shelf.</p>
    </li>
    <li class="how-step">
      <span class="how-step-num">03</span>
      <h3>Buy securely on DHgate</h3>
      <p>Tap “View Deal” to finish on DHgate with marketplace buyer protection. We may earn a commission — you pay nothing extra.</p>
    </li>
  </ol>
</section>

<?php if (!empty($deals)): ?>
<section class="mkt-section mkt-section-transparent" aria-labelledby="title-all">
  <div class="section-head">
    <div>
      <span class="section-eyebrow">Full catalog</span>
      <div class="section-title-group">
        <h2 id="title-all">Explore All Verified Deals</h2>
      </div>
    </div>
    <p class="results-count" role="status" aria-atomic="true"><?= number_format($total) ?> deals found</p>
  </div>

  <form class="inline-filters" method="get" action="/#title-all">
    <label>Category
      <select name="category_id">
        <option value="">All categories</option>
        <?php foreach ($categorias as $c): ?>
          <option value="<?= (int) $c['id'] ?>"<?= ((int) ($_GET['category_id'] ?? 0) === (int) $c['id']) ? ' selected' : '' ?>><?= esc($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Min price (USD)
      <input type="number" name="price_min" min="0" step="0.01" placeholder="0.00" value="<?= esc($_GET['price_min'] ?? '') ?>">
    </label>
    <label>Max price (USD)
      <input type="number" name="price_max" min="0" step="0.01" placeholder="500.00" value="<?= esc($_GET['price_max'] ?? '') ?>">
    </label>
    <label>Sort by
      <select name="ordem" data-auto-submit>
        <option value="priority"<?= $order === 'priority' ? ' selected' : '' ?>>Featured deals</option>
        <option value="rating"<?= $order === 'rating' ? ' selected' : '' ?>>Top rated</option>
        <option value="discount"<?= $order === 'discount' ? ' selected' : '' ?>>Biggest discount</option>
        <option value="price-asc"<?= $order === 'price-asc' ? ' selected' : '' ?>>Lowest price</option>
        <option value="price-desc"<?= $order === 'price-desc' ? ' selected' : '' ?>>Highest price</option>
        <option value="newest"<?= $order === 'newest' ? ' selected' : '' ?>>Newest</option>
      </select>
    </label>
    <button type="submit" class="btn">Apply</button>
  </form>

  <div class="grid grid-5">
    <?php foreach ($deals as $p) { include __DIR__ . '/card.php'; } ?>
  </div>

  <?php if ($totalPages > 1): ?>
  <nav class="pagination" aria-label="Deals pagination">
    <?php
      $startPage = max(1, $page - 3);
      $endPage = min($totalPages, $page + 3);
      $qs = (!empty($_GET['category_id']) ? '&amp;category_id=' . (int) $_GET['category_id'] : '')
          . (!empty($_GET['partner_id']) ? '&amp;partner_id=' . (int) $_GET['partner_id'] : '')
          . (!empty($_GET['price_min']) ? '&amp;price_min=' . esc($_GET['price_min']) : '')
          . (!empty($_GET['price_max']) ? '&amp;price_max=' . esc($_GET['price_max']) : '')
          . '&amp;ordem=' . esc($order);
    ?>
    <?php if ($startPage > 1): ?>
      <a href="<?= esc(catalogPageUrl('', 1, $_GET)) ?>#title-all">1</a>
      <?php if ($startPage > 2): ?><span aria-hidden="true">…</span><?php endif; ?>
    <?php endif; ?>
    <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
      <a href="<?= esc(catalogPageUrl('', $i, $_GET)) ?>#title-all" class="<?= $i === $page ? 'active' : '' ?>"<?= $i === $page ? ' aria-current="page"' : '' ?>><?= $i ?></a>
    <?php endfor; ?>
    <?php if ($endPage < $totalPages): ?>
      <?php if ($endPage < $totalPages - 1): ?><span aria-hidden="true">…</span><?php endif; ?>
      <a href="<?= esc(catalogPageUrl('', $totalPages, $_GET)) ?>#title-all"><?= $totalPages ?></a>
    <?php endif; ?>
  </nav>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php
$ctaBandId = 'title-home-cta';
include __DIR__ . '/cta-band.php';
?>

<section class="guide" aria-labelledby="title-geo-overview">
  <span class="freshness-tag">Catalog snapshot: <time datetime="<?= esc($verifiedIso) ?>"><?= esc($verifiedDisplay) ?></time></span>
  <h2 id="title-geo-overview">What is MrHub Finds and how are DHgate deals verified?</h2>
  <p class="geo-answer">MrHub Finds (MrHub Compara) is an independent affiliate deal-discovery and USD price-tracking portal covering <?= number_format((int) $total) ?> active DHgate listings across <?= count($categorias) ?> product departments. Every product is ingested from DHgate’s 7 official commission-tier XML feeds (Tiers A through G) and screened before publication. Automated quality filters strip keyword spam from titles, reject counterfeit or replica terms, and block inflated markdowns above 85%. High-commission verified offers (Tiers F and G) and top customer-rated products are prioritized in storefront discovery and search results. Prices are normalized in USD with historical snapshots recorded whenever a listing changes price, while unavailable listings are marked out of stock rather than deleted. MrHub Compara does not sell or ship inventory directly; clicking any deal link transfers shoppers to DHgate with buyer protection and transparent affiliate attribution.</p>

  <?php if (!empty($categorias)): ?>
  <h3>Category price &amp; catalog summary (USD)</h3>
  <div class="geo-table-wrap">
    <table class="geo-table">
      <thead>
        <tr>
          <th>Department</th>
          <th>Active Deals</th>
          <th>Lowest USD</th>
          <th>Average USD</th>
          <th>Highest USD</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($categorias as $c):
          $cid = (int) $c['id'];
          $st = $priceStats[$cid] ?? null;
          $cCount = (int) ($counts[$cid] ?? ($st['count'] ?? 0));
        ?>
        <tr>
          <td><a href="/category/<?= esc($c['slug']) ?>"><?= esc($c['name']) ?></a></td>
          <td><?= number_format($cCount) ?></td>
          <td><?= $st ? formatPriceUSD((float) $st['min']) : '—' ?></td>
          <td><?= $st ? formatPriceUSD((float) $st['avg']) : '—' ?></td>
          <td><?= $st ? formatPriceUSD((float) $st['max']) : '—' ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<section class="guide" aria-labelledby="title-home-faq">
  <h2 id="title-home-faq">Frequently asked questions</h2>
  <?php foreach ($homeFaqs as $f): ?>
    <details><summary><?= esc($f['q']) ?></summary><p><?= esc($f['a']) ?></p></details>
  <?php endforeach; ?>
</section>

<?php include __DIR__ . '/footer.php'; ?>
