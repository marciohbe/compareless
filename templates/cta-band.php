<?php
// templates/cta-band.php — reusable final CTA band (landing-page-creator: Action step)
$ctaEyebrow = $ctaEyebrow ?? 'Ready when you are';
$ctaTitle = $ctaTitle ?? 'Your next great find is one click away.';
$ctaText = $ctaText ?? 'Browse verified DHgate deals in USD, updated from partner feeds. Free to use — checkout stays on DHgate with buyer protection.';
$ctaPrimaryHref = $ctaPrimaryHref ?? '/#title-flash';
$ctaPrimaryLabel = $ctaPrimaryLabel ?? 'Shop Flash Deals';
$ctaPrimaryIcon = $ctaPrimaryIcon ?? 'bolt';
$ctaSecondaryHref = $ctaSecondaryHref ?? '/?ordem=rating#title-all';
$ctaSecondaryLabel = $ctaSecondaryLabel ?? 'Browse Top Rated';
$ctaSecondaryIcon = $ctaSecondaryIcon ?? 'star';
$ctaPrimaryExternal = $ctaPrimaryExternal ?? false;
$ctaBandId = $ctaBandId ?? 'title-cta-band';
?>
<section class="cta-band" aria-labelledby="<?= esc($ctaBandId) ?>">
  <div class="cta-band-copy">
    <span class="cta-band-eyebrow"><?= esc($ctaEyebrow) ?></span>
    <h2 id="<?= esc($ctaBandId) ?>"><?= esc($ctaTitle) ?></h2>
    <p><?= esc($ctaText) ?></p>
  </div>
  <div class="cta-band-actions">
    <a class="btn btn-hero" href="<?= esc($ctaPrimaryHref) ?>"<?= $ctaPrimaryExternal ? ' target="_blank" rel="sponsored noopener noreferrer"' : '' ?>>
      <?= uiIcon($ctaPrimaryIcon, 'icon icon-sm') ?><span><?= esc($ctaPrimaryLabel) ?></span>
    </a>
    <a class="btn btn-ghost-light" href="<?= esc($ctaSecondaryHref) ?>">
      <?= uiIcon($ctaSecondaryIcon, 'icon icon-sm') ?><span><?= esc($ctaSecondaryLabel) ?></span>
    </a>
    <p class="cta-band-note">Independent affiliate portal · Prices in USD, checked against partner feeds · We may earn a commission at no extra cost to you.</p>
  </div>
</section>
