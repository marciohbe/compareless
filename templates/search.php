<?php include __DIR__ . '/header.php'; ?>
<nav class="breadcrumb" aria-label="You are here"><a href="/">Home</a> / Search</nav>
<div class="section-head">
  <h1>Search results<?= $q !== '' ? ' for “' . esc($q) . '”' : '' ?></h1>
</div>
<?php if ($q === ''): ?>
  <p class="lead">Type a product in the search box above — for example “wireless earbuds” or “summer dress”.</p>
<?php else: ?>
  <p class="results-count"><?= $total ?> deals found for “<?= esc($q) ?>”</p>
  <div class="grid">
    <?php foreach ($products as $p) { include __DIR__ . '/card.php'; } ?>
    <?php if (empty($products)): ?><p>No deals matched your search. Try a shorter word, like “earbuds” or “lamp”.</p><?php endif; ?>
  </div>
  <?php if ($totalPages > 1): ?>
  <nav class="pagination">
    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
      <a href="/search?q=<?= urlencode($q) ?>&amp;pagina=<?= $i ?>" class="<?= $i === $page ? 'active' : '' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </nav>
  <?php endif; ?>
<?php endif; ?>
<?php include __DIR__ . '/footer.php'; ?>
