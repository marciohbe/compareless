<?php include __DIR__ . '/header.php'; ?>
<?php jsonLd(organizationLd()); ?>
<nav class="breadcrumb" aria-label="You are here"><a href="/">Home</a> / About</nav>
<h1>About MrHub Compara</h1>
<p class="lead">MrHub Compara compares daily deals from Awin affiliate partners — starting with DHgate — for shoppers in Singapore, Malaysia and the Philippines.</p>
<h2>What we do</h2>
<p>We curate products from the Awin publisher product feed, check their prices every day, and show the real discount against the original price — all in USD. When you click “View deal”, you go to the partner store, where the purchase is completed.</p>
<h2>What we do not do</h2>
<p>We do not sell products, we do not handle payments or shipping, and we do not set the final price. The partner store does. Prices can change between our daily check and your checkout — always confirm the final price before you buy.</p>
<h2>How we earn</h2>
<p>Links to our partners are affiliate links. If you buy through one, we may earn a commission at no extra cost to you. That is how the portal stays free.</p>
<h2>Our quality rules</h2>
<ul>
  <li>Only partners in our Awin allowlist are ever imported (DHgate, advertiser 90689, at launch).</li>
  <li>Only products in stock, with a title, image and link, are shown.</li>
  <li>Discounts above 85% are rejected as unrealistic and never displayed.</li>
  <li>Counterfeit and replica keywords are filtered out.</li>
  <li>Products not seen for 15 days are deactivated automatically.</li>
</ul>
<p><a class="btn" href="/">Browse today’s deals</a></p>
<?php include __DIR__ . '/footer.php'; ?>
