<?php include __DIR__ . '/header.php'; ?>
<nav class="breadcrumb" aria-label="You are here"><a href="/">Home</a> / How it works</nav>
<h1>How MrHub Compara works</h1>
<p class="lead">Four steps, every day — so the price you see is the price we checked.</p>
<ol class="steps">
  <li><strong>We download the Awin feed.</strong> Every day, our server downloads the publisher product feed (JSONL) of each partner in our allowlist — DHgate at launch — using the official Awin API.</li>
  <li><strong>We filter.</strong> Only in-stock products with a title, image and link pass. Replica and counterfeit keywords are removed, and discounts above 85% are rejected as unrealistic.</li>
  <li><strong>We compare.</strong> Each product is mapped to one of our 8 categories, the discount is calculated against the original price, and the price history is recorded — so you can see whether today is really a good day to buy.</li>
  <li><strong>You buy on the partner store.</strong> Click “View deal” and you are taken to the partner store through an Awin tracking link. The purchase, payment and shipping happen there.</li>
</ol>
<h2>Frequently asked questions</h2>
<details><summary>Is MrHub Compara free?</summary><p>Yes. We earn a commission from the partner store when you buy through our links, at no extra cost to you.</p></details>
<details><summary>Why is the price different on the partner store?</summary><p>Prices change often. We check once a day; the partner store price is always the final one. Confirm it before checkout.</p></details>
<details><summary>Which partners do you list?</summary><p>Only partners in our Awin allowlist. At launch: DHgate (advertiser 90689). New partners are added one by one in the config file — never in bulk.</p></details>
<details><summary>Do you ship to Singapore, Malaysia and the Philippines?</summary><p>We do not ship anything — the partner store does. Check shipping options and import fees on the partner store before you buy.</p></details>
<p><a class="btn" href="/">Browse today’s deals</a></p>
<?php include __DIR__ . '/footer.php'; ?>
