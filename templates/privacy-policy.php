<?php include __DIR__ . '/header.php'; ?>
<?php
$verifiedIso = gmdate('c', filemtime(__FILE__));
$verifiedDisplay = date('d M Y', filemtime(__FILE__));
jsonLd(breadcrumbLd([
    ['name' => 'Home', 'url' => SITE_URL . '/'],
    ['name' => 'Privacy Policy', 'url' => $canonical],
]));
jsonLd(webPageLd($title ?? 'Privacy Policy | MrHub Compara', $desc ?? '', $canonical, 'WebPage', $verifiedIso));
?>
<nav class="breadcrumb" aria-label="Breadcrumb">
  <a href="/">Home</a>
  <span class="sep" aria-hidden="true">/</span>
  <span aria-current="page">Privacy Policy</span>
</nav>

<section class="page-hero">
  <span class="freshness-tag">Last updated: <time datetime="<?= esc($verifiedIso) ?>"><?= esc($verifiedDisplay) ?></time></span>
  <h1>Privacy Policy</h1>
  <p class="geo-answer">MrHub Compara (finds.mrhubcompara.com) operates as an independent affiliate deal-comparison portal and collects only minimal operational data needed to keep search, filtering, and referral links working reliably. We never collect payment card details, bank credentials, or shipping addresses because every checkout takes place directly on DHgate under DHgate's own buyer protection and privacy terms.</p>
</section>

<section class="guide">
  <h2>What we collect</h2>
  <p>We collect minimal operational data such as basic access logs and search queries to keep the portal fast and accurate. We never collect payment cards or shipping addresses — all purchases take place on DHgate.</p>

  <h2>Cookies &amp; referral tracking</h2>
  <p>Essential cookies keep search and filter state working smoothly. When you click an outbound deal link, DHgate may set its own referral cookie or apply Server-to-Server (S2S) parameters to attribute the commission. You can disable cookies in your browser settings at any time.</p>

  <h2>Affiliate links</h2>
  <p>All “View deal” buttons on MrHub Compara are DHgate affiliate links. Clicking one sends a referral identifier to DHgate so qualifying purchases may earn us a commission at no extra cost to you.</p>

  <h2>Third-party stores</h2>
  <p>Once you leave MrHub Compara for DHgate or any partner store, that store’s own privacy policy and terms of service apply.</p>

  <h2>Your data rights</h2>
  <p>Under Singapore PDPA, Malaysia PDPA, and Philippines DPA, you may request access to, correction of, or deletion of personal information you have sent us. Contact us at <a href="mailto:<?= esc(SITE_EMAIL) ?>"><?= esc(SITE_EMAIL) ?></a>.</p>
</section>
<?php include __DIR__ . '/footer.php'; ?>
