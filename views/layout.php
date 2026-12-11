<?php
use App\I18n;
use App\Settings;

$lang = I18n::lang();
$other = $lang === 'vi' ? 'en' : 'vi';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$accepting = Settings::get('accepting') === '1';
?><!doctype html>
<html lang="<?= h($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f8f9fb">
<title><?= h($title ?? Settings::get('shop_name')) ?></title>
<meta name="description" content="<?= h(t('home.lede')) ?>">
<link rel="icon" href="<?= asset('img/icon.svg') ?>" type="image/svg+xml">
<link rel="manifest" href="/manifest.webmanifest">
<link rel="apple-touch-icon" href="<?= asset('img/icon-192.png') ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600&family=Be+Vietnam+Pro:wght@400;500;600&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body>
<header class="top">
  <div class="wrap">
    <a class="brand" href="/">
      <svg width="26" height="26" viewBox="0 0 26 26" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M1 7V1h6M19 1h6v6M25 19v6h-6M7 25H1v-6"/><rect x="7" y="8" width="12" height="10" rx="1" fill="currentColor" stroke="none"/></svg>
      <span><?= h(Settings::get('shop_name')) ?></span>
    </a>
    <nav>
      <a class="lang" href="<?= h($path) ?>?lang=<?= $other ?>" aria-label="<?= h(t('lang.switch')) ?>" data-testid="lang"><?= $lang === 'vi' ? '<b>VI</b>&nbsp;<span>/ EN</span>' : '<span>VI /</span>&nbsp;<b>EN</b>' ?></a>
      <a href="/#tra-cuu" aria-label="<?= h(t('nav.lookup')) ?>"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.2-4.2"/></svg><span class="hide-sm">&nbsp;<?= h(t('nav.lookup')) ?></span></a>
    </nav>
  </div>
</header>
<?php if (empty($hideStrip)): ?>
<div class="strip"><div class="wrap">
  <span class="on"><i class="dot<?= $accepting ? '' : ' off' ?>"></i><?= h(t($accepting ? 'status.accepting' : 'status.paused')) ?></span>
  <span class="hide-sm"><?= h(t('status.cutoff', ['time' => Settings::get('cutoff_time')])) ?></span>
  <span class="show-sm"><?= h(t('status.cutoff_short', ['time' => Settings::get('cutoff_time')])) ?></span>
</div></div>
<?php endif; ?>
<main><?= $content ?></main>
<footer class="foot"><div class="wrap">
  <b><?= h(Settings::get('shop_address')) ?></b>
  <span class="label"><?= h(t('footer.hours', ['open' => Settings::get('open_time'), 'close' => Settings::get('close_time')])) ?><?php if (Settings::get('shop_zalo')): ?> · ZALO <?= h(Settings::get('shop_zalo')) ?><?php endif; ?></span>
</div></footer>
<script src="<?= asset('js/pwa.js') ?>" defer></script>
</body>
</html>
