<?php
// Trang báo đang cập nhật CSDL. Không đọc CSDL (CSDL có thể chưa ở bản mới).
use App\I18n;
?><!doctype html>
<html lang="<?= h(I18n::HTML_LANG[I18n::lang()]) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= h(t('maint.title')) ?></title>
<link rel="stylesheet" href="<?= asset('css/fonts.css') ?>">
<link rel="stylesheet" href="<?= asset('css/app.css') ?>">
</head>
<body>
<main>
  <div class="narrow err-page" data-testid="maintenance">
    <span class="label">503</span>
    <h1 style="font-size:32px"><?= h(t('maint.title')) ?></h1>
    <p class="muted" style="margin:0"><?= h(t('maint.body')) ?></p>
  </div>
</main>
</body>
</html>
