<?php
use App\Settings;

$shop = Settings::get('shop_name');
$contact = array_filter([Settings::get('shop_address'), Settings::get('shop_phone'), Settings::get('shop_zalo') ? 'Zalo ' . Settings::get('shop_zalo') : '']);
?>
<article class="legal" data-testid="privacy">
  <span class="label"><?= h($shop) ?></span>
  <h1><?= h(t('legal.privacy')) ?></h1>
  <p><?= h(t('legal.privacy_lede')) ?></p>
  <?php foreach (['collect', 'use', 'keep', 'share', 'rights'] as $sec): ?>
    <h2><?= h(t('legal.' . $sec . '_h')) ?></h2>
    <p><?= h(t('legal.' . $sec, ['days' => $keepDays])) ?></p>
    <?php if ($sec === 'keep'): ?><p data-testid="privacy-id"><?= h(t('legal.keep_id', ['days' => $idKeepDays])) ?></p><?php endif; ?>
    <?php if ($sec === 'share'): ?><p data-testid="privacy-notify"><?= h(t('legal.notify')) ?></p><?php endif; ?>
  <?php endforeach; ?>
  <h2><?= h(t('legal.contact_h')) ?></h2>
  <p><?= h(t('legal.contact')) ?></p>
  <?php if ($contact): ?><ul><?php foreach ($contact as $c): ?><li><?= h($c) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <p class="muted draft"><?= h(t('legal.updated', ['date' => App\I18n::date(new DateTimeImmutable('2026-12-11'), 'date')])) ?></p>
</article>
