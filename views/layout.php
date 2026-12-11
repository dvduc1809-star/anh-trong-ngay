<?php
use App\I18n;
use App\Seo;
use App\Settings;

$lang = I18n::lang();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$accepting = Settings::get('accepting') === '1';
$noindex = !empty($noindex);
$desc = $description ?? t('home.lede');
$pageTitle = $title ?? Settings::get('shop_name');
?><!doctype html>
<html lang="<?= h(I18n::HTML_LANG[$lang]) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f8f9fb">
<title><?= h($pageTitle) ?></title>
<meta name="description" content="<?= h($desc) ?>">
<?php if ($noindex): ?>
<meta name="robots" content="noindex, nofollow">
<?php else: ?>
<link rel="canonical" href="<?= h(Seo::url($path, $lang)) ?>">
<?php foreach (Seo::alternates($path) as $hl => $u): ?>
<link rel="alternate" hreflang="<?= h($hl) ?>" href="<?= h($u) ?>">
<?php endforeach; ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= h(Settings::get('shop_name')) ?>">
<meta property="og:title" content="<?= h($pageTitle) ?>">
<meta property="og:description" content="<?= h($desc) ?>">
<meta property="og:url" content="<?= h(Seo::url($path, $lang)) ?>">
<meta property="og:image" content="<?= h(Seo::base()) ?>/assets/img/icon-512.png">
<meta property="og:locale" content="<?= h(I18n::LOCALE[$lang]) ?>">
<?php foreach (I18n::LANGS as $l): if ($l !== $lang): ?>
<meta property="og:locale:alternate" content="<?= h(I18n::LOCALE[$l]) ?>">
<?php endif; endforeach; ?>
<?php endif; ?>
<link rel="icon" href="<?= asset('img/icon.svg') ?>" type="image/svg+xml">
<link rel="manifest" href="<?= h($manifest ?? '/manifest.webmanifest') ?>">
<link rel="apple-touch-icon" href="<?= asset('img/icon-192.png') ?>">
<link rel="preload" href="/assets/fonts/be-vietnam-pro-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= asset('css/fonts.css') ?>">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
<?php if (!empty($schema)): ?>
<?= Seo::jsonLd(Seo::localBusiness(Settings::all(), $lang)) ?>
<?php endif; ?>
</head>
<body>
<header class="top">
  <div class="wrap">
    <a class="brand" href="/">
      <svg width="26" height="26" viewBox="0 0 26 26" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M1 7V1h6M19 1h6v6M25 19v6h-6M7 25H1v-6"/><rect x="7" y="8" width="12" height="10" rx="1" fill="currentColor" stroke="none"/></svg>
      <span><?= h(Settings::get('shop_name')) ?></span>
    </a>
    <nav>
      <details class="langs" data-testid="lang">
        <summary aria-label="<?= h(t('lang.switch')) ?>: <?= h(I18n::NAMES[$lang]) ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.6 3.8 5.6 3.8 9s-1.3 6.4-3.8 9c-2.5-2.6-3.8-5.6-3.8-9S9.5 5.6 12 3z"/></svg><b><?= h(I18n::SHORT[$lang]) ?></b></summary>
        <ul role="list">
          <?php foreach (I18n::LANGS as $l): ?>
            <li><a href="<?= h($path) ?>?lang=<?= $l ?>" hreflang="<?= h(I18n::HTML_LANG[$l]) ?>" lang="<?= h(I18n::HTML_LANG[$l]) ?>" data-lang="<?= $l ?>"<?= $l === $lang ? ' aria-current="true"' : '' ?>><?= h(I18n::NAMES[$l]) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </details>
      <a href="/#tra-cuu" aria-label="<?= h(t('nav.lookup')) ?>"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/></svg><span class="hide-sm">&nbsp;<?= h(t('nav.lookup')) ?></span></a>
    </nav>
  </div>
</header>
<?php if (empty($hideStrip)): ?>
<div class="strip"><div class="wrap">
  <span class="on"><i class="dot<?= $accepting ? '' : ' off' ?>"></i><?= h(t($accepting ? 'status.accepting' : 'status.paused')) ?></span>
  <span class="hide-sm"><?= h(t('status.cutoff', ['time' => Settings::get('cutoff_time')])) ?><?= $lang !== 'vi' ? ' · ' . h(t('js.vn_time')) : '' ?></span>
  <span class="show-sm"><?= h(t('status.cutoff_short', ['time' => Settings::get('cutoff_time')])) ?></span>
</div></div>
<?php endif; ?>
<main><?= $content ?></main>
<footer class="foot"><div class="wrap">
  <b><?= h(Settings::get('shop_address')) ?></b>
  <span class="label"><?= h(t('footer.hours', ['open' => Settings::get('open_time'), 'close' => Settings::get('close_time')])) ?><?= $lang !== 'vi' ? ' (' . h(t('js.vn_time')) . ')' : '' ?><?php if (Settings::get('shop_zalo')): ?> · ZALO <?= h(Settings::get('shop_zalo')) ?><?php endif; ?></span>
  <a class="foot-link" href="/chinh-sach-rieng-tu" data-testid="privacy-link"><?= h(t('legal.privacy')) ?></a>
</div></footer>
<script src="<?= asset('js/pwa.js') ?>" defer></script>
</body>
</html>
