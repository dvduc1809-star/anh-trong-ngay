<?php
use App\I18n;

$lang = $d['lang'];
$token = (string) $o['track_token'];
?><!doctype html>
<html lang="<?= h(I18n::HTML_LANG[$lang]) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($title) ?></title>
<link rel="stylesheet" href="<?= asset('css/fonts.css') ?>">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body class="receipt-page">
<main class="receipt" data-testid="receipt">
  <nav class="receipt-actions" aria-label="<?= h(t('rc.title')) ?>">
    <a class="btn ghost sm" href="/don/<?= h($token) ?>?lang=<?= h($lang) ?>"><?= h(t('back')) ?></a>
    <button type="button" class="btn sm" id="printBtn"><?= h(t('rc.print')) ?></button>
    <a class="btn ghost sm" href="/don/<?= h($token) ?>/bien-nhan.pdf?lang=<?= h($lang) ?>" data-testid="receipt-pdf"><?= h(t('rc.download')) ?></a>
    <details class="langs">
      <summary aria-label="<?= h(t('lang.switch')) ?>"><b><?= h(I18n::SHORT[$lang]) ?></b></summary>
      <ul role="list"><?php foreach (I18n::LANGS as $l): ?><li><a href="?lang=<?= $l ?>" lang="<?= h(I18n::HTML_LANG[$l]) ?>"<?= $l === $lang ? ' aria-current="true"' : '' ?>><?= h(I18n::NAMES[$l]) ?></a></li><?php endforeach; ?></ul>
    </details>
  </nav>
  <header>
    <b class="shop"><?= h($d['shop']['name']) ?></b>
    <?php if ($d['shop']['address'] !== ''): ?><span><?= h($d['shop']['address']) ?></span><?php endif; ?>
    <?php if ($d['shop']['phone'] !== ''): ?><span><?= h($d['shop']['phone']) ?></span><?php endif; ?>
  </header>
  <h1><?= h(t('rc.title')) ?></h1>
  <p class="not-vat" data-testid="not-vat"><?= h(t('rc.not_vat')) ?><?php if ($lang !== 'vi'): ?> · <span lang="vi"><?= h(I18n::t('rc.not_vat', [], 'vi')) ?></span><?php endif; ?></p>
  <dl class="meta">
    <div><dt><?= h(t('rc.no')) ?></dt><dd class="mono"><?= h($d['no']) ?></dd></div>
    <div><dt><?= h(t('rc.issued')) ?></dt><dd><?= h($d['issued']) ?></dd></div>
    <div><dt><?= h(t('rc.customer')) ?></dt><dd><?= h($d['customer']) ?></dd></div>
    <div><dt><?= h(t('rc.phone')) ?></dt><dd class="mono"><?= h($d['phone']) ?></dd></div>
    <div><dt><?= h(t('rc.method')) ?></dt><dd><?= h($d['method']) ?></dd></div>
  </dl>
  <table>
    <thead><tr><th scope="col"><?= h(t('rc.item')) ?></th><th scope="col" class="n"><?= h(t('rc.qty')) ?></th><th scope="col" class="n"><?= h(t('rc.unit')) ?></th><th scope="col" class="n"><?= h(t('rc.amount')) ?></th></tr></thead>
    <tbody>
      <?php foreach ($d['rows'] as $r): ?>
        <tr><td><?= h($r['label']) ?></td><td class="n"><?= (int) $r['qty'] ?></td><td class="n"><?= vnd($r['unit']) ?></td><td class="n"><?= vnd($r['total']) ?></td></tr>
      <?php endforeach; ?>
    </tbody>
    <tfoot>
      <?php foreach ($d['sums'] as [$lab, $val, $strong]): ?>
        <tr<?= $strong ? ' class="strong"' : '' ?>><th scope="row" colspan="3"><?= h($lab) ?></th><td class="n"><?= h($val) ?></td></tr>
      <?php endforeach; ?>
    </tfoot>
  </table>
  <p class="thanks"><?= h(t('rc.thanks')) ?></p>
</main>
<script src="<?= asset('js/receipt.js') ?>" defer></script>
</body>
</html>
