<?php
use App\Csrf;
use App\Settings;
?><!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($title ?? 'Quản lý') ?> · <?= h(Settings::get('shop_name')) ?></title>
<link rel="icon" href="<?= asset('img/icon.svg') ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= asset('css/fonts.css') ?>">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body>
<div class="adm">
  <nav class="adm-nav" aria-label="Quản lý">
    <a class="brand" href="/admin"><svg width="24" height="24" viewBox="0 0 26 26" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M1 7V1h6M19 1h6v6M25 19v6h-6M7 25H1v-6"/><rect x="7" y="8" width="12" height="10" rx="1" fill="currentColor" stroke="none"/></svg><span style="font-size:16px">Quản lý tiệm</span></a>
    <a class="it<?= ($nav ?? '') === 'orders' ? ' on' : '' ?>" href="/admin">Đơn hàng</a>
    <?php if (App\Auth::role() === 'owner'): ?>
    <a class="it<?= ($nav ?? '') === 'catalog' ? ' on' : '' ?>" href="/admin/san-pham">Sản phẩm &amp; giá</a>
    <a class="it<?= ($nav ?? '') === 'coupons' ? ' on' : '' ?>" href="/admin/khuyen-mai">Mã giảm giá</a>
    <a class="it<?= ($nav ?? '') === 'printers' ? ' on' : '' ?>" href="/admin/may-in">Máy in</a>
    <a class="it<?= ($nav ?? '') === 'agents' ? ' on' : '' ?>" href="/admin/thiet-bi-in">Thiết bị in</a>
    <a class="it<?= ($nav ?? '') === 'notify' ? ' on' : '' ?>" href="/admin/thong-bao">Thông báo</a>
    <?php endif; ?>
    <a class="it<?= ($nav ?? '') === 'settings' ? ' on' : '' ?>" href="/admin/cai-dat">Cài đặt</a>
    <a class="it" href="/" target="_blank" rel="noopener">Xem trang khách ↗</a>
    <div class="foot2">
      <span class="label"><?= h($user ?? '') ?></span>
      <form method="post" action="/admin/logout"><?= Csrf::field() ?><button class="btn ghost sm" type="submit">Đăng xuất</button></form>
    </div>
  </nav>
  <main class="adm-main">
    <?php if (!empty($flash)): ?><div class="flash <?= h($flash['kind']) ?>" role="status" data-testid="flash"><?= h($flash['msg']) ?></div><?php endif; ?>
    <?= $content ?>
  </main>
</div>
</body>
</html>
