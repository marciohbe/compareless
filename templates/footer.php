</main>
<footer class="site-footer">
  <div class="container">
    <div class="footer-grid">
      <div>
        <h3>MrHub Compara</h3>
        <p>Curated deals from Awin affiliate partners — starting with DHgate — for Singapore, Malaysia &amp; the Philippines. Prices in USD, checked daily.</p>
        <p class="affiliate-notice">Affiliate disclosure: links to our partners are affiliate links. We may earn a commission at no extra cost to you. The final price is the one shown on the partner store.</p>
      </div>
      <nav aria-label="Categories in the footer">
        <h3>Categories</h3>
        <ul>
          <?php foreach (($categorias ?? []) as $c): ?>
            <li><a href="/category/<?= esc($c['slug']) ?>"><?= esc($c['name']) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </nav>
      <nav aria-label="About">
        <h3>About</h3>
        <ul>
          <li><a href="/about">About</a></li>
          <li><a href="/how-it-works">How it works</a></li>
          <li><a href="/privacy-policy">Privacy</a></li>
          <li><a href="/sitemap.xml">Sitemap</a></li>
          <?php foreach (($partners ?? []) as $pt): ?>
            <li><a href="/partner/<?= esc($pt['slug']) ?>"><?= esc($pt['name']) ?> deals</a></li>
          <?php endforeach; ?>
        </ul>
      </nav>
    </div>
    <div class="footer-bottom">
      <p class="small">© <?= date('Y') ?> MrHub Compara — mrhubcompara.com · Prices in USD · Singapore time (Asia/Singapore)</p>
    </div>
  </div>
</footer>
<script src="/assets/js/main.js" defer></script>
</body>
</html>
