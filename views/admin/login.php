<?php use App\Csrf; use App\Settings; ?><!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Đăng nhập · <?= h(Settings::get('shop_name')) ?></title>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;600&family=Be+Vietnam+Pro:wght@400;500;600&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body>
<div class="login">
  <form method="post" action="/admin/login">
    <?= Csrf::field() ?>
    <span class="label">QUẢN LÝ · <?= h(mb_strtoupper(Settings::get('shop_name'))) ?></span>
    <h1 style="font-size:28px">Đăng nhập</h1>
    <?php if ($error): ?><div class="flash err" role="alert"><?= h($error['msg']) ?></div><?php endif; ?>
    <label class="field"><span class="label">TÊN ĐĂNG NHẬP</span><input class="input" name="username" autocomplete="username" required autofocus></label>
    <label class="field"><span class="label">MẬT KHẨU</span><input class="input" type="password" name="password" autocomplete="current-password" required></label>
    <button class="btn block" type="submit">Đăng nhập</button>
  </form>
</div>
</body>
</html>
