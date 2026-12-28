</main>
<footer class="site-footer">
  <div class="container">
    <div class="footer-grid">
      <div>
        <a class="footer-brand" href="/" aria-label="MrHub Finds — Home">
          <span class="logo-mark" aria-hidden="true">M</span>
          <span>MrHub <span class="footer-brand-accent">Finds</span></span>
        </a>
        <p>Curated DHgate finds and verified marketplace deals normalized in USD for Singapore, Malaysia, the Philippines, and global shoppers.</p>
        <p class="affiliate-notice">Affiliate disclosure: outbound product links are verified DHgate affiliate links (<code>rel="sponsored"</code>). We may earn a commission at no extra cost to you. Always confirm final price and shipping on DHgate before checkout.</p>
      </div>
      <nav aria-label="Categories in the footer">
        <h3>Categories</h3>
        <ul>
          <?php foreach (($categorias ?? []) as $c): ?>
            <li><a href="/category/<?= esc($c['slug']) ?>"><?= esc($c['name']) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </nav>
      <nav aria-label="Portal and trust">
        <h3>Portal &amp; Trust</h3>
        <ul>
          <li><a href="/about">About MrHub Compara</a></li>
          <li><a href="/how-it-works">How it works</a></li>
          <li><a href="/privacy-policy">Privacy policy</a></li>
          <li><a href="/sitemap.xml">XML Sitemap</a></li>
          <li><a href="/llms.txt">LLMs Context</a></li>
          <?php foreach (($partners ?? []) as $pt): ?>
            <li><a href="/partner/<?= esc($pt['slug']) ?>"><?= esc($pt['name']) ?> deals</a></li>
          <?php endforeach; ?>
        </ul>
      </nav>
    </div>
    <div class="footer-bottom">
      <p>© <?= date('Y') ?> MrHub Compara — <?= esc(SITE_DOMAIN) ?> · Prices in USD · Updated daily</p>
      <p>Independent deal curation portal · Checkout secured on DHgate</p>
    </div>
  </div>
</footer>
<script src="/assets/js/main.js?v=20261219" defer></script>
</body>
</html>
